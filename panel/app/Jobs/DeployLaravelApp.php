<?php

namespace App\Jobs;

use App\Enums\DeploymentStatus;
use App\Enums\LaravelAppStatus;
use App\Models\LaravelApp;
use App\Models\LaravelDeployment;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Cloudflare\CloudflareException;
use App\Services\Cloudflare\CloudflareSettings;
use App\Services\Cloudflare\CloudflareZones;
use App\Services\Laravel\AppTemplates;
use App\Services\Laravel\Backups;
use App\Services\Laravel\LaravelApps;
use App\Services\Laravel\Processes;
use App\Services\Laravel\SetupLinks;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Deploys a release of a Laravel application with the agent, which writes
 * its progress to the deployment's run log, then records the outcome.
 *
 * The first release of an application (its install, or an application
 * found on the site moving to releases) also points the site at
 * laravel/current/public, starts its queue workers and scheduler, and only
 * then checks its health, since the site served something else before.
 */
class DeployLaravelApp implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 1950;

    public function __construct(public LaravelDeployment $deployment) {}

    public function handle(AgentClient $agent, Processes $processes, Backups $backups): void
    {
        $deployment = $this->deployment->fresh(['app.site.systemUser', 'app.site.certificate', 'app.workers', 'app.previewOf.site']);
        if ($deployment === null || $deployment->status !== DeploymentStatus::Queued) {
            return;
        }
        $app = $deployment->app;
        if ($app->status === LaravelAppStatus::Removing) {
            $deployment->update(['status' => DeploymentStatus::Failed, 'error' => __('Uygulama kaldırılıyor.'), 'finished_at' => now()]);

            return;
        }
        $first = ! $app->isManaged() || $app->current_release === null;
        $deployment->update(['status' => DeploymentStatus::Running, 'started_at' => now()]);

        // Safety net: the database as it was before this deploy's migrations.
        if (! $first && $deployment->kind === 'deploy' && $app->backup_before_deploy) {
            $backup = $backups->createNow($app, ['database'], 'deploy', note: __('Dağıtım #:number öncesi', ['number' => $deployment->number]));
            if ($backup->status !== 'succeeded') {
                $reason = rtrim(__('Dağıtım öncesi veritabanı yedeği alınamadı: :error', ['error' => trim((string) $backup->error)]));
                $this->fail($app, $deployment, $reason.(str_ends_with($reason, '.') ? ' ' : '. ')
                    .__('Dağıtım yapılmadı. Yedeksiz dağıtmak için Dağıtımlar\'daki "Her dağıtımdan önce veritabanını yedekle" kutusunu kaldırın.'));

                return;
            }
        }

        try {
            $result = $agent->call('laravel.deploy', $this->spec($app, $deployment, $first), config('serfex.agent.deploy_timeout'));
        } catch (AgentException $e) {
            $this->fail($app, $deployment, $e->reason ?: $e->getMessage());

            return;
        }

        $health = $result['health'] ?? null;
        $problem = (string) ($result['problem'] ?? '');
        $deployment->fill([
            'commit' => ($result['commit'] ?? '') ?: $deployment->commit,
            'message' => ($result['message'] ?? '') ?: ($app->repository === null ? __('Yeni proje: :package', ['package' => $app->package]) : null),
            'release' => $result['release'] ?? (string) $deployment->number,
        ]);
        $app->fill([
            'laravel_version' => ($result['laravel'] ?? '') ?: $app->laravel_version,
            'php_requirement' => ($result['php_requirement'] ?? '') ?: $app->php_requirement,
            'package_manager' => ($result['package_manager'] ?? '') ?: $app->package_manager,
            'current_release' => ($result['current'] ?? '') ?: $app->current_release,
        ]);

        if ($first) {
            $problem = $this->goLive($agent, $processes, $app, $health);
        }
        // An application template's one-time setup commands, into the same
        // log, once its first release is live.
        if ($first && $problem === '' && ! ($result['rolled_back'] ?? false) && $app->template_setup !== null) {
            $problem = (string) app(AppTemplates::class)->runSetup($app, $deployment->run);
            if ($problem === '' && $app->template?->browser_setup) {
                $health = $this->afterBrowserSetup($agent, $app->refresh(), $health);
            }
        }
        if ($app->app_template_id !== null && ! ($result['rolled_back'] ?? false)) {
            $app->template_version = $app->template?->ref_type === 'tag' ? $deployment->ref : ($deployment->commit ? substr($deployment->commit, 0, 7) : $app->template_version);
        }

        $deployment->fill([
            'health_status' => $health['status'] ?? null,
            'health_ms' => $health['ms'] ?? null,
            'status' => match (true) {
                (bool) ($result['rolled_back'] ?? false) => DeploymentStatus::RolledBack,
                $problem !== '' => DeploymentStatus::Unhealthy,
                default => DeploymentStatus::Succeeded,
            },
            'error' => $problem !== '' ? $problem : null,
            'finished_at' => now(),
        ])->save();
        $app->fill(['last_error' => null, 'install_env' => null])->save();

        // Visitors behind Cloudflare see the new release, not cached pages.
        if ($deployment->status === DeploymentStatus::Succeeded && $app->site !== null && app(CloudflareSettings::class)->purgeAfterDeploy()) {
            try {
                app(CloudflareZones::class)->purge($app->site);
            } catch (CloudflareException $e) {
                // Not at Cloudflare, or the token cannot purge: the release stands.
                Log::info('Cloudflare cache not purged after deploy: '.$e->getMessage());
            }
        }

        // A new preview environment's empty database gets the seed data.
        if ($first && $app->isPreview() && $deployment->status === DeploymentStatus::Succeeded && $app->previewOf?->preview_seed) {
            app(LaravelApps::class)->runCommand($app, 'artisan', 'db:seed --force');
        }
    }

    /**
     * After the first release: the site serves it, workers and scheduler
     * start, and the health check runs. Returns the problem found, if any.
     *
     * @param  array<string, mixed>|null  $health  set to the check's result
     */
    private function goLive(AgentClient $agent, Processes $processes, LaravelApp $app, ?array &$health): string
    {
        $site = $app->site;
        $app->fill([
            'path' => LaravelApp::MANAGED_PATH,
            'status' => LaravelAppStatus::Active,
            'installed_at' => $app->installed_at ?? now(),
        ])->save();
        $problems = [];
        try {
            $site->update(['web_root' => $app->webRoot()]);
            $result = $agent->call('site.apply', $site->agentSpec(), config('serfex.agent.job_timeout'));
            $site->update(['document_root' => $result['document_root'] ?? $site->document_root]);
        } catch (AgentException $e) {
            $problems[] = __('Site yeni sürüme yönlendirilemedi: :reason', ['reason' => ($e->reason ?: $e->getMessage())]);
        }
        try {
            $processes->apply($app);
            $app->update(['processes_state' => 'ok', 'processes_error' => null]);
        } catch (AgentException $e) {
            $app->update(['processes_state' => 'failed', 'processes_error' => $e->reason ?: $e->getMessage()]);
            $problems[] = __('Kuyruk işçileri veya zamanlayıcı başlatılamadı.');
        }
        if ($problems === []) {
            try {
                $health = $agent->call('laravel.health', ['domain' => $site->domain, 'path' => $app->health_path], config('serfex.agent.job_timeout'));
                // A template whose setup ends in a browser is judged after
                // its setup commands, which have not run yet.
                if (! ($health['ok'] ?? false) && ! ($app->template_setup !== null && $app->template?->browser_setup)) {
                    $problems[] = __('Sağlık kontrolü başarısız: :reason', ['reason' => ($health['status'] ?? 0) ? 'HTTP '.$health['status'] : ($health['error'] ?? __('yanıt yok'))]);
                }
            } catch (AgentException $e) {
                $problems[] = __('Sağlık kontrolü yapılamadı: :reason', ['reason' => ($e->reason ?: $e->getMessage())]);
            }
        }

        return implode('; ', $problems);
    }

    /**
     * After the setup commands of a template whose setup ends in a
     * browser: asks the application once more and, when it does not
     * answer yet, marks it as waiting for that instead of unhealthy.
     * Returns the health the deployment records.
     *
     * @param  array<string, mixed>|null  $health
     * @return array<string, mixed>|null
     */
    private function afterBrowserSetup(AgentClient $agent, LaravelApp $app, ?array $health): ?array
    {
        $links = app(SetupLinks::class);
        try {
            $health = $agent->call('laravel.health', ['domain' => $app->site->domain, 'path' => $app->health_path, 'once' => true], config('serfex.agent.job_timeout'));
        } catch (AgentException) {
            // Judged by the check made when the release went live.
        }
        $links->waits($app, $health);
        $links->mailWhenAsked($app->refresh());

        return $health;
    }

    /**
     * @return array<string, mixed>
     */
    private function spec(LaravelApp $app, LaravelDeployment $deployment, bool $first): array
    {
        return $app->target() + [
            'run' => $deployment->run,
            'release' => (string) $deployment->number,
            'source' => $app->repository !== null
                ? ['type' => 'git', 'repository' => $app->repository, 'ref' => (string) ($deployment->ref ?? '')]
                : ['type' => 'create', 'package' => $app->package ?? 'laravel/laravel'],
            'build' => [
                'frontend' => $deployment->frontend,
                'package_manager' => (string) $app->package_manager,
                'migrate' => $deployment->migrate,
            ],
            'hooks' => $app->hookScripts(),
            'env' => (object) ($first ? ($app->install_env ?? []) : []),
            // An application found on the site brings its .env and storage.
            'seed_from' => $app->isManaged() ? '' : $app->path,
            // The first release is checked once the site serves it. An
            // application still waiting for its setup in a browser cannot
            // answer yet: its releases are not judged (or rolled back) by that.
            'health' => $first || $app->setup_pending_at !== null ? null : ['path' => $app->health_path],
            'rollback' => $app->auto_rollback,
            'keep' => $app->keep_releases,
            // A preview environment pulls with its application's deploy key.
            'key_from' => $app->isPreview() ? (string) $app->previewOf?->site?->domain : '',
        ];
    }

    private function fail(LaravelApp $app, LaravelDeployment $deployment, string $error): void
    {
        $deployment->update(['status' => DeploymentStatus::Failed, 'error' => $error, 'finished_at' => now()]);
        if ($deployment->kind === 'install') {
            $app->update(['status' => LaravelAppStatus::Failed, 'last_error' => $error]);
        }
    }

    public function failed(?Throwable $e): void
    {
        $deployment = $this->deployment->fresh('app');
        if ($deployment !== null && $deployment->status->isBusy()) {
            $this->fail($deployment->app, $deployment, $e?->getMessage() ?? __('Dağıtım yarıda kaldı.'));
        }
    }
}
