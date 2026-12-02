<?php

namespace App\Services\Laravel;

use App\Models\LaravelApp;
use App\Models\Site;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Customers\UsageNotices;
use App\Services\Settings\OutgoingMail;
use App\Support\Locales;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

/**
 * Applications whose setup is finished in a browser (a template's
 * "Kurulum tarayıcıda tamamlanır"): the address their install command
 * prints for that, and the time they wait for somebody to open it.
 *
 * The address lets whoever opens it take the application over. The agent
 * hides it in the install log and hands it to the panel, which keeps it
 * encrypted, shows it as a button to the people who may see the site and
 * deletes it once the application answers its health check (or after
 * WAITING_DAYS). Until then the application is "Kurulum bekleniyor"
 * rather than unhealthy, and its site is not watched for outages.
 */
class SetupLinks
{
    /** Days a link nobody opened is kept while the application waits. */
    public const WAITING_DAYS = 30;

    /** Days it is kept for an application that answered from the start. */
    public const ANSWERING_DAYS = 7;

    /** The longest address kept, as the agent's. */
    private const MAX = 2048;

    /** Seconds a deleted link can be brought back. */
    private const UNDO_SECONDS = 600;

    public function __construct(private readonly AgentClient $agent) {}

    /**
     * What laravel.setup looks for in the commands' output: an address on
     * one of the site's own names, under the template's path when it
     * names one. Null when the template's setup ends on the server.
     *
     * @return array{hosts: list<string>, prefix: string}|null
     */
    public static function spec(LaravelApp $app): ?array
    {
        if (! $app->template?->browser_setup) {
            return null;
        }

        return ['hosts' => self::hosts($app->site), 'prefix' => (string) $app->template->setup_link_path];
    }

    /**
     * The names the site answers to.
     *
     * @return list<string>
     */
    public static function hosts(Site $site): array
    {
        return array_slice(array_values(array_unique(array_map('strtolower', [$site->domain, ...($site->aliases ?? [])]))), 0, 10);
    }

    /**
     * Whether $link is an address of $site that could finish a setup: the
     * rule the agent applies before it hands a link over, applied again
     * so that nothing else is ever shown as a button.
     */
    public static function accepts(Site $site, string $link, string $prefix = ''): bool
    {
        if ($link === '' || strlen($link) > self::MAX || preg_match('/[\s"\'<>\x00-\x1f\x7f]/', $link)) {
            return false;
        }
        $url = parse_url($link);
        if ($url === false || ! in_array(strtolower((string) ($url['scheme'] ?? '')), ['http', 'https'], true) || isset($url['user']) || isset($url['pass'])) {
            return false;
        }
        if (! in_array(strtolower((string) ($url['host'] ?? '')), self::hosts($site), true)) {
            return false;
        }
        $path = (string) ($url['path'] ?? '');
        if ($prefix !== '') {
            return str_starts_with($path, $prefix);
        }

        return ! in_array($path, ['', '/'], true) || isset($url['query']) || isset($url['fragment']);
    }

    /**
     * The application's link, while it still leads to the site. After the
     * site's domain was changed, the address an install printed is under
     * a name that may be somebody else's: it is no longer shown or mailed.
     */
    public static function current(LaravelApp $app): ?string
    {
        $link = $app->setup_link;
        if ($link === null || $app->site === null) {
            return null;
        }

        return in_array(strtolower((string) parse_url($link, PHP_URL_HOST)), self::hosts($app->site), true) ? $link : null;
    }

    /**
     * "https://kitapkosesi.com/••••••": where the link leads, without
     * what makes it a key.
     */
    public static function masked(string $link): string
    {
        $url = parse_url($link);

        return ($url['scheme'] ?? 'https').'://'.($url['host'] ?? '').(isset($url['port']) ? ':'.$url['port'] : '').'/••••••';
    }

    /**
     * Keeps the link the setup commands printed; one that does not lead
     * to the site is dropped.
     */
    public function keep(LaravelApp $app, string $link): bool
    {
        if (! self::accepts($app->site, $link, (string) $app->template?->setup_link_path)) {
            return false;
        }
        $app->update(['setup_link' => $link, 'setup_link_at' => now(), 'setup_link_sent_at' => null]);

        return true;
    }

    /**
     * Whether an install of $app that ended with $health is waiting for
     * its setup in a browser instead of having failed its health check.
     * Marks the application so.
     *
     * @param  array<string, mixed>|null  $health  laravel.health's answer
     */
    public function waits(LaravelApp $app, ?array $health): bool
    {
        if (! $app->template?->browser_setup || ($health['ok'] ?? false)) {
            return false;
        }
        $app->update(['setup_pending_at' => $app->setup_pending_at ?? now()]);

        return true;
    }

    /**
     * Mails the link to the customer at the end of an install when the
     * template says so. A mail that cannot be sent is not a problem of
     * the install: the button on the page stays.
     */
    public function mailWhenAsked(LaravelApp $app): void
    {
        if ($app->template?->setup_link_mail && self::current($app) !== null && $app->setup_link_sent_at === null) {
            $this->send($app);
        }
    }

    /**
     * One run of serfex:laravel-watch: asks each waiting application
     * once whether it answers now, and deletes links that outlived their
     * days. Returns how many setups were found finished.
     */
    public function check(): int
    {
        $finished = 0;
        foreach (LaravelApp::with('site')->whereNotNull('setup_pending_at')->get() as $app) {
            if ($app->site === null) {
                continue;
            }
            try {
                $health = (array) $this->agent->call('laravel.health', ['domain' => $app->site->domain, 'path' => $app->health_path, 'once' => true], config('serfex.agent.job_timeout'));
            } catch (AgentException) {
                continue;
            }
            if ($health['ok'] ?? false) {
                $this->finish($app);
                $finished++;
            }
        }
        LaravelApp::whereNotNull('setup_link')
            ->where(fn ($q) => $q
                ->where(fn ($w) => $w->whereNotNull('setup_pending_at')->where('setup_link_at', '<', now()->subDays(self::WAITING_DAYS)))
                ->orWhere(fn ($a) => $a->whereNull('setup_pending_at')->where('setup_link_at', '<', now()->subDays(self::ANSWERING_DAYS))))
            ->update(['setup_link' => null, 'setup_link_at' => null]);

        return $finished;
    }

    /**
     * The application answers: its setup is done and the link is no
     * longer needed.
     */
    public function finish(LaravelApp $app): void
    {
        $app->update(['setup_pending_at' => null, 'setup_link' => null, 'setup_link_at' => null]);
    }

    /**
     * Deletes the link. Returns a token restore() brings it back with
     * for a few minutes, or null when there was none.
     */
    public function forget(LaravelApp $app): ?string
    {
        if ($app->setup_link === null) {
            return null;
        }
        $token = Str::random(32);
        Cache::put('setup-link-undo:'.$token, Crypt::encrypt(['app' => $app->id, 'link' => $app->setup_link, 'at' => $app->setup_link_at?->toIso8601String(), 'sent' => $app->setup_link_sent_at?->toIso8601String()]), self::UNDO_SECONDS);
        $app->update(['setup_link' => null, 'setup_link_at' => null, 'setup_link_sent_at' => null]);

        return $token;
    }

    /**
     * Undo forget().
     */
    public function restore(LaravelApp $app, string $token): bool
    {
        $saved = Cache::pull('setup-link-undo:'.$token);
        $saved = $saved === null ? null : Crypt::decrypt($saved);
        if ($saved === null || $saved['app'] !== $app->id || $app->setup_link !== null) {
            return false;
        }
        $app->update(['setup_link' => $saved['link'], 'setup_link_at' => $saved['at'], 'setup_link_sent_at' => $saved['sent']]);

        return true;
    }

    /**
     * Who the link is mailed to: the logins of the customer who owns the
     * site, or their contact address.
     *
     * @return list<string>
     */
    public function recipients(LaravelApp $app): array
    {
        $customer = $app->site?->customer();

        return $customer === null ? [] : app(UsageNotices::class)->recipients($customer);
    }

    /**
     * Mails the link to the customer, each login in its own language.
     * Returns why it could not be sent, or null.
     */
    public function send(LaravelApp $app): ?string
    {
        $customer = $app->site?->customer();
        $link = self::current($app);
        if ($link === null || $customer === null) {
            return __('Gönderilecek bir bağlantı ya da müşteri yok.');
        }
        $groups = app(UsageNotices::class)->recipientsByLocale($customer);
        if ($groups === []) {
            return __('Müşterinin e-posta adresi yok.');
        }
        $mail = app(OutgoingMail::class);
        $domain = $app->site->domain;
        foreach ($groups as $locale => $to) {
            $error = Locales::using($locale, fn () => $mail->send($to, __(':domain kurulumunu tamamlayın', ['domain' => $domain]),
                __('Merhaba :name,', ['name' => $customer->name])."\n\n"
                .__('Uygulamanız :domain sitesine kuruldu. Kurulumu tamamlamak için bu bağlantıyı tarayıcınızda açın:', ['domain' => $domain])."\n\n"
                .$link."\n\n"
                .__('Bağlantıyı açan kişi uygulamanın kurulumunu tamamlar; başkasıyla paylaşmayın.')."\n"));
            if ($error !== null) {
                return $error;
            }
        }
        $app->update(['setup_link_sent_at' => now()]);

        return null;
    }
}
