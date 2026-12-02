<?php

namespace Tests\Feature;

use App\Enums\DeploymentStatus;
use App\Enums\LaravelAppStatus;
use App\Enums\SiteStatus;
use App\Jobs\DeployLaravelApp;
use App\Jobs\InstallFromTemplate;
use App\Jobs\RemoveLaravelApp;
use App\Livewire\Settings\AppTemplateShow;
use App\Livewire\Sites\SetupLink;
use App\Livewire\Sites\SitePhp;
use App\Mail\PanelMail;
use App\Models\AppTemplate;
use App\Models\Customer;
use App\Models\Database;
use App\Models\LaravelApp;
use App\Models\Mailbox;
use App\Models\MailDomain;
use App\Models\Package;
use App\Models\Setting;
use App\Models\Site;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Backups\SiteSnapshot;
use App\Services\Databases\Databases;
use App\Services\Laravel\AppTemplates;
use App\Services\Laravel\LaravelApps;
use App\Services\Laravel\SetupLinks;
use App\Services\Mail\MailPassword;
use App\Services\Mail\MailSettings;
use App\Services\Settings\OutgoingMail;
use App\Services\Sites\Uptime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\FakeAgent;
use Tests\TestCase;

/**
 * What a template brings to an install so that it is one click: optional
 * answers that leave no half argument behind, a PostgreSQL database in
 * the locale the application expects, permission to run commands, a
 * mailbox to send with, and the link that finishes the setup in a
 * browser.
 */
class AppTemplateInstallTest extends TestCase
{
    use RefreshDatabase;

    private FakeAgent $agent;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->agent = new FakeAgent([
            'laravel.package.install' => ['version' => '1.2.0', 'files' => 4],
            'laravel.setup' => ['failed' => -1, 'exit_code' => 0, 'millis' => 900],
            'site.apply' => ['document_root' => '/home/magaza/web/kitapkosesi.com/app/public'],
            'laravel.health' => ['ok' => true, 'status' => 200, 'ms' => 40],
        ]);
        $this->app->instance(AgentClient::class, $this->agent);
        $this->admin = User::factory()->create(['name' => 'Aylin']);
        $this->actingAs($this->admin);
    }

    /**
     * A release package downloaded from a typed address.
     *
     * @param  array<string, mixed>  $values
     */
    private function template(array $values = []): AppTemplate
    {
        return AppTemplate::create([
            'name' => 'Magaza',
            'source' => 'package',
            'provider' => 'other',
            'ref_type' => 'tag',
            'package_url' => 'https://indir.ornek.com/magaza-latest.zip',
            'database' => 'none',
            'package_manager' => 'npm',
            'worker' => false,
            'scheduler' => false,
            'setup_commands' => 'php artisan shop:install --no-interaction --url={site.url}',
            ...$values,
        ]);
    }

    private function site(): Site
    {
        $customer = Customer::factory()->create(['company' => 'Atlas Yayıncılık', 'name' => 'Selin Kaya', 'email' => 'selin@atlas.example']);
        $site = Site::factory()->create(['domain' => 'kitapkosesi.com', 'aliases' => ['www.kitapkosesi.com']]);
        $site->systemUser->update(['name' => 'magaza', 'customer_id' => $customer->id]);

        return $site->fresh();
    }

    /**
     * Installs $template on a new site and runs the install job.
     *
     * @param  array<string, string>  $answers
     */
    private function install(AppTemplate $template, array $answers = [], ?Site $site = null): LaravelApp
    {
        Queue::fake();
        $app = app(AppTemplates::class)->install($template->fresh(), $site ?? $this->site(), $answers, [], null, $this->admin);
        app()->call([new InstallFromTemplate($app->deployments()->sole()), 'handle']);

        return $app->fresh();
    }

    public function test_an_argument_whose_optional_question_was_left_empty_is_left_out(): void
    {
        $template = $this->template([
            'fields' => [
                ['key' => 'STORE_NAME', 'label' => 'Mağaza adı', 'default' => '', 'required' => true, 'secret' => false, 'type' => 'text'],
                ['key' => 'NOTE', 'label' => 'Not', 'default' => '', 'required' => false, 'secret' => false, 'type' => 'text'],
                ['key' => 'LICENSE', 'label' => 'Lisans', 'default' => '', 'required' => false, 'secret' => false, 'type' => 'file'],
            ],
            'setup_commands' => "php artisan shop:install --no-interaction --url={site.url} --store={ask.STORE_NAME} --note={ask.NOTE} --license={file.LICENSE} --force {file.LICENSE} '--title={ask.STORE_NAME} {ask.NOTE}' --mode=live {ask.UNKNOWN}\n"
                ."php artisan shop:license {file.LICENSE}\n"
                .'php artisan shop:warm',
            'env_template' => "LICENSE_PATH={file.LICENSE}\nSTORE_NOTE={ask.NOTE}\nSTORE_NAME={ask.STORE_NAME}",
        ]);

        $this->install($template, ['STORE_NAME' => 'Atlas', 'NOTE' => '']);

        $commands = $this->agent->called('laravel.setup')[0]['commands'];
        // No "--license=" and no "{file.LICENSE}" as text are left behind.
        // The switch in front of an argument that went stays, and so does
        // a placeholder no question stands for.
        $this->assertSame(['shop:install', '--no-interaction', '--url=http://kitapkosesi.com', '--store=Atlas', '--force', '--mode=live', '{ask.UNKNOWN}'], $commands[0]['args']);
        // A command with nothing but its name left still runs.
        $this->assertSame(['shop:license'], $commands[1]['args']);
        $this->assertSame(['shop:warm'], $commands[2]['args']);
        $env = (array) $this->agent->called('laravel.package.install')[0]['env'];
        $this->assertSame('', $env['LICENSE_PATH']);
        $this->assertSame('', $env['STORE_NOTE']);
        $this->assertSame('Atlas', $env['STORE_NAME']);
    }

    public function test_a_template_creates_its_postgresql_database_in_the_locale_it_names(): void
    {
        Setting::put('databases.products', ['postgresql' => 'postgresql']);
        $template = $this->template(['database' => 'postgresql', 'pg_locale' => 'tr-TR']);

        $app = $this->install($template);

        $created = $this->agent->called('db.database.create')[0];
        $this->assertSame('tr-TR', $created['locale']);
        $this->assertSame('tr-TR', $app->database->locale);

        // Without a locale the agent is asked as before.
        $plain = $this->template(['name' => 'Blog', 'database' => 'postgresql']);
        $site = Site::factory()->create(['domain' => 'blog.example']);
        $app = $this->install($plain, [], $site);
        $this->assertArrayNotHasKey('locale', $this->agent->called('db.database.create')[1]);
        $this->assertNull($app->database->locale);
    }

    public function test_the_locale_is_saved_only_for_a_postgresql_database_and_must_be_an_icu_name(): void
    {
        $template = $this->template(['database' => 'postgresql']);

        Livewire::test(AppTemplateShow::class, ['template' => $template])
            ->set('pgLocale', 'tr_TR; drop')
            ->call('saveGeneral')
            ->assertHasErrors('pgLocale');
        Livewire::test(AppTemplateShow::class, ['template' => $template])
            ->set('pgLocale', ' tr_TR ')
            ->call('saveGeneral')
            ->assertHasNoErrors();
        $this->assertSame('tr-TR', $template->fresh()->pg_locale);

        Livewire::test(AppTemplateShow::class, ['template' => $template->fresh()])
            ->assertSet('pgLocale', 'tr-TR')
            ->set('database', 'mysql')
            ->call('saveGeneral')
            ->assertHasNoErrors();
        $this->assertNull($template->fresh()->pg_locale);
    }

    public function test_a_copy_and_a_restore_create_the_database_in_the_same_locale(): void
    {
        $site = $this->site();
        $database = Database::create(['server' => 'postgresql', 'name' => 'magaza_shop', 'system_user_id' => $site->system_user_id, 'site_id' => $site->id, 'locale' => 'tr-TR']);

        // A backup remembers it, for a server that never had the database.
        $meta = app(SiteSnapshot::class)->meta($site);
        $this->assertSame([['server' => 'postgresql', 'name' => 'magaza_shop', 'locale' => 'tr-TR']], $meta['databases']);

        // A database made for a copy of the site is created like its source.
        $copy = Site::factory()->create(['domain' => 'staging.kitapkosesi.com', 'system_user_id' => $site->system_user_id]);
        $twin = app(Databases::class)->create($copy, 'postgresql', 'magaza_shop_copy', locale: $database->locale);
        $this->assertSame('tr-TR', $this->agent->called('db.database.create')[0]['locale']);
        $this->assertSame('tr-TR', $twin->locale);
    }

    public function test_a_template_can_let_its_sites_run_commands_and_removing_the_application_takes_that_back(): void
    {
        $template = $this->template(['allow_functions' => true]);

        $app = $this->install($template);

        $site = $app->site->fresh();
        $this->assertTrue($site->php_settings['allow_functions']);
        $this->assertTrue($app->granted_functions);
        // The site went live without the list of functions it may not call.
        $this->assertArrayNotHasKey('disable_functions', (array) ($this->agent->called('site.apply')[0]['php'] ?? []));

        (new RemoveLaravelApp($app))->handle($this->agent);

        $site->refresh();
        $this->assertFalse((bool) ($site->php_settings['allow_functions'] ?? false));
        $applied = $this->agent->called('site.apply');
        $this->assertContains('proc_open', (array) end($applied)['php']['disable_functions']);
    }

    public function test_a_site_that_could_already_run_commands_keeps_that_when_the_application_goes(): void
    {
        $site = $this->site();
        $site->update(['php_settings' => ['allow_functions' => true, 'max_children' => 8]]);

        $app = $this->install($this->template(['allow_functions' => true]), [], $site);
        $this->assertFalse($app->granted_functions);
        (new RemoveLaravelApp($app))->handle($this->agent);

        $this->assertSame(['allow_functions' => true, 'max_children' => 8], $site->fresh()->php_settings);
    }

    public function test_a_permission_an_administrator_set_again_by_hand_is_no_longer_the_templates(): void
    {
        $this->agent->answers['php.versions'] = [];
        $app = $this->install($this->template(['allow_functions' => true]));
        $site = $app->site->fresh();
        $site->update(['status' => SiteStatus::Active]);

        // The page says where the permission came from.
        $page = Livewire::test(SitePhp::class, ['site' => $site->id])
            ->assertSet('allowFunctions', true)
            ->assertSee('Magaza şablonuyla geldi');
        $page->set('allowFunctions', false)->call('save')->assertHasNoErrors();
        $this->assertFalse($app->fresh()->granted_functions);
        $page->set('allowFunctions', true)->call('save')->assertHasNoErrors()->assertDontSee('şablonuyla geldi');

        (new RemoveLaravelApp($app->fresh()))->handle($this->agent);

        $this->assertTrue($site->fresh()->php_settings['allow_functions']);
    }

    public function test_a_template_without_the_switch_leaves_the_site_as_it_is(): void
    {
        $app = $this->install($this->template());

        $this->assertNull($app->site->fresh()->php_settings);
        $this->assertFalse($app->granted_functions);
        $this->assertContains('proc_open', (array) $this->agent->called('site.apply')[0]['php']['disable_functions']);
    }

    public function test_the_switches_are_saved_and_an_imported_template_starts_with_the_risky_ones_off(): void
    {
        $template = $this->template();

        Livewire::test(AppTemplateShow::class, ['template' => $template])
            ->set('allowFunctions', true)
            ->call('saveGeneral')
            ->assertHasNoErrors();
        $this->assertTrue($template->fresh()->allow_functions);

        $templates = app(AppTemplates::class);
        $export = $templates->export($template->fresh());
        $this->assertTrue($export['allow_functions']);
        // Letting sites run commands is decided on each panel.
        $this->assertFalse($templates->import($export)->allow_functions);
    }

    /**
     * The server has a mail server, named mail.ornek.com.
     */
    private function mailServer(): void
    {
        app(MailSettings::class)->saveServer(['setup_at' => now()->toIso8601String()]);
        Setting::put('mail.hostname', 'mail.ornek.com');
    }

    public function test_a_template_opens_a_mailbox_and_the_application_sends_with_it(): void
    {
        $this->mailServer();
        $template = $this->template([
            'mailbox' => 'noreply',
            'env_template' => "STORE_SENDER={mail.from}\nSTORE_SMTP={mail.host}:{mail.port}",
            'setup_commands' => 'php artisan shop:install --from={mail.from} --smtp-user={mail.username} --smtp-password={mail.password}',
        ]);

        $app = $this->install($template);

        $box = Mailbox::sole();
        $this->assertSame('noreply@kitapkosesi.com', $box->address());
        $this->assertSame($app->site_id, $box->domain->site_id);
        // The mail server knows the mailbox before the application is set up.
        $methods = $this->agent->methods();
        $this->assertLessThan(array_search('laravel.setup', $methods, true), array_search('mail.domain.apply', $methods, true));

        $env = (array) $this->agent->called('laravel.package.install')[0]['env'];
        $this->assertSame(['smtp', 'mail.ornek.com', '587', 'noreply@kitapkosesi.com', 'noreply@kitapkosesi.com'],
            [$env['MAIL_MAILER'], $env['MAIL_HOST'], $env['MAIL_PORT'], $env['MAIL_USERNAME'], $env['MAIL_FROM_ADDRESS']]);
        $this->assertTrue(MailPassword::verify($env['MAIL_PASSWORD'], $box->password_hash));
        $this->assertSame('noreply@kitapkosesi.com', $env['STORE_SENDER']);
        $this->assertSame('mail.ornek.com:587', $env['STORE_SMTP']);

        $setup = $this->agent->called('laravel.setup')[0];
        $this->assertSame(['shop:install', '--from=noreply@kitapkosesi.com', '--smtp-user=noreply@kitapkosesi.com', '--smtp-password='.$env['MAIL_PASSWORD']], $setup['commands'][0]['args']);
        // Its password is hidden in the log and forgotten with the answers.
        $this->assertContains($env['MAIL_PASSWORD'], $setup['redact']);
        $this->assertNull($app->template_setup);
    }

    public function test_an_address_already_taken_gets_a_number_and_a_retry_keeps_the_mailbox(): void
    {
        $this->mailServer();
        $site = $this->site();
        $domain = MailDomain::factory()->create(['name' => 'kitapkosesi.com', 'site_id' => $site->id]);
        Mailbox::factory()->create(['mail_domain_id' => $domain->id, 'name' => 'noreply']);
        $this->agent->answers['laravel.setup'] = ['failed' => 0, 'exit_code' => 1, 'millis' => 10];

        $app = $this->install($this->template(['mailbox' => 'noreply']), [], $site);

        $this->assertSame(['noreply', 'noreply2'], $domain->mailboxes()->pluck('name')->all());
        // "Tekrar dene" sets up with the same mailbox instead of a third.
        $templates = app(AppTemplates::class);
        $mail = $templates->mailbox($app, $app->template);
        $this->assertSame('noreply2@kitapkosesi.com', $mail['address']);
        $this->assertSame($mail, $templates->mailbox($app->fresh(), $app->template));
        $this->assertSame(2, $domain->mailboxes()->count());
    }

    public function test_without_a_mailbox_the_arguments_that_need_one_are_left_out(): void
    {
        $template = $this->template(['setup_commands' => 'php artisan shop:install --from={mail.from} --force', 'env_template' => 'STORE_SENDER={mail.from}']);

        $this->install($template);

        $this->assertSame(['shop:install', '--force'], $this->agent->called('laravel.setup')[0]['commands'][0]['args']);
        $env = (array) $this->agent->called('laravel.package.install')[0]['env'];
        $this->assertSame('', $env['STORE_SENDER']);
        $this->assertArrayNotHasKey('MAIL_USERNAME', $env);
        $this->assertSame(0, Mailbox::count());
        $this->assertNotContains('mail.domain.apply', $this->agent->methods());
    }

    public function test_a_package_that_writes_its_own_env_gets_the_mailbox_after_its_setup(): void
    {
        $this->mailServer();
        $this->agent->answers['laravel.env.get'] = ['env' => "APP_NAME=Magaza\nMAIL_MAILER=log\nMAIL_FROM_ADDRESS=hello@example.com\n", 'example' => null];
        $template = $this->template(['mailbox' => 'noreply', 'env_template' => null]);

        $this->install($template);

        // No .env from Serfex: the package's installer writes it.
        $this->assertSame([], (array) $this->agent->called('laravel.package.install')[0]['env']);
        $written = $this->agent->called('laravel.env.set')[0]['content'];
        $this->assertStringContainsString('APP_NAME=Magaza', $written);
        $this->assertStringContainsString('MAIL_MAILER=smtp', $written);
        $this->assertStringContainsString('MAIL_USERNAME=noreply@kitapkosesi.com', $written);
        $this->assertStringContainsString('MAIL_FROM_ADDRESS=noreply@kitapkosesi.com', $written);
        $methods = $this->agent->methods();
        $this->assertGreaterThan(array_search('laravel.setup', $methods, true), array_search('laravel.env.set', $methods, true));
    }

    public function test_an_install_that_cannot_have_its_mailbox_is_refused_before_it_starts(): void
    {
        $template = $this->template(['mailbox' => 'noreply']);
        $site = $this->site();
        $install = fn () => Livewire::test(AppTemplateShow::class, ['template' => $template])
            ->call('openInstall')
            ->set('siteId', $site->id)
            ->call('install');

        // No mail server on this server yet.
        $install()->assertHasErrors('siteId');
        $this->assertSame(0, LaravelApp::count());

        // The customer's package is out of mailboxes, or has no e-mail.
        $this->mailServer();
        $package = Package::factory()->create(['max_mailboxes' => 0]);
        $site->customer()->update(['package_id' => $package->id]);
        $install()->assertHasErrors('siteId');
        $package->update(['max_mailboxes' => null, 'allow_mail' => false]);
        $install()->assertHasErrors('siteId');
        $this->assertSame(0, LaravelApp::count());

        $package->update(['allow_mail' => true]);
        Queue::fake();
        $install()->assertHasNoErrors();
        $this->assertSame(1, LaravelApp::count());
    }

    public function test_a_mailbox_that_cannot_be_opened_stops_the_install_with_the_reason(): void
    {
        $this->mailServer();
        $this->agent->answers['mail.domain.apply'] = AgentException::rpcError('mail.domain.apply', AgentException::OPERATION_FAILED, 'dovecot yeniden yüklenemedi');

        $app = $this->install($this->template(['mailbox' => 'noreply']));

        $this->assertSame(LaravelAppStatus::Failed, $app->status);
        $this->assertStringContainsString('Posta kutusu açılamadı', $app->last_error);
        $this->assertStringContainsString('dovecot yeniden yüklenemedi', $app->last_error);
        $this->assertNotContains('laravel.package.install', $this->agent->methods());
    }

    public function test_the_mailbox_name_is_saved_checked_and_travels_with_an_export(): void
    {
        $template = $this->template();

        Livewire::test(AppTemplateShow::class, ['template' => $template])
            ->set('openMailbox', true)
            ->set('mailbox', 'No Reply')
            ->call('saveGeneral')
            ->assertHasErrors('mailbox');
        Livewire::test(AppTemplateShow::class, ['template' => $template])
            ->assertSet('openMailbox', false)
            ->assertSet('mailbox', 'noreply')
            ->set('openMailbox', true)
            ->set('mailbox', ' Siparis ')
            ->call('saveGeneral')
            ->assertHasNoErrors();
        $this->assertSame('siparis', $template->fresh()->mailbox);

        $templates = app(AppTemplates::class);
        $this->assertSame('siparis', $templates->import($templates->export($template->fresh()))->mailbox);

        Livewire::test(AppTemplateShow::class, ['template' => $template->fresh()])
            ->assertSet('openMailbox', true)
            ->set('openMailbox', false)
            ->call('saveGeneral');
        $this->assertNull($template->fresh()->mailbox);
    }

    /**
     * The application answers 503 until its setup is finished in a
     * browser, and its installer printed the link for that.
     */
    private function waitingForTheBrowser(string $link = 'https://kitapkosesi.com/setup/4f9a1c7e2b'): void
    {
        $this->agent->answers['laravel.setup'] = ['failed' => -1, 'exit_code' => 0, 'millis' => 900, 'link' => $link];
        $this->agent->answers['laravel.health'] = ['ok' => false, 'status' => 503, 'ms' => 12];
    }

    public function test_a_setup_that_ends_in_the_browser_keeps_its_link_and_waits_instead_of_failing(): void
    {
        $this->waitingForTheBrowser();

        $app = $this->install($this->template(['browser_setup' => true, 'setup_link_path' => '/setup']));

        // The agent is told which links count: the site's own, under /setup.
        $this->assertSame(['hosts' => ['kitapkosesi.com', 'www.kitapkosesi.com'], 'prefix' => '/setup'], $this->agent->called('laravel.setup')[0]['link']);
        $this->assertSame('https://kitapkosesi.com/setup/4f9a1c7e2b', $app->setup_link);
        $this->assertNotNull($app->setup_pending_at);
        // The link is not readable in the database.
        $this->assertStringNotContainsString('4f9a1c7e2b', (string) $app->getRawOriginal('setup_link'));

        // 503 is what "not set up yet" looks like: nothing went wrong.
        $deployment = $app->deployments()->sole();
        $this->assertSame(DeploymentStatus::Succeeded, $deployment->status);
        $this->assertNull($deployment->error);
        $this->assertSame(503, $deployment->health_status);
        $this->assertSame(0, LaravelApp::attentionCount());
        // And nobody is told the site is down.
        $this->assertSame('Kurulum bekleniyor', app(Uptime::class)->skipped($app->site->fresh()));
    }

    public function test_a_link_that_does_not_lead_to_the_site_is_not_kept(): void
    {
        $this->waitingForTheBrowser('https://baska-site.example/setup/4f9a1c7e2b');

        $app = $this->install($this->template(['browser_setup' => true]));

        $this->assertNull($app->setup_link);
        // Still waiting: the application says so, and its page points at the site.
        $this->assertNotNull($app->setup_pending_at);

        $site = $app->site;
        foreach (['https://kitapkosesi.com.baska.example/setup/x', 'javascript:alert(1)', 'https://selin@kitapkosesi.com/setup/x', 'ftp://kitapkosesi.com/setup/x',
            'https://kitapkosesi.com/', 'https://kitapkosesi.com', 'https://kitapkosesi.com/setup/"onmouseover="x', 'https://kitapkosesi.com/'.str_repeat('a', 2100)] as $link) {
            $this->assertFalse(SetupLinks::accepts($site, $link), $link);
        }
        $this->assertTrue(SetupLinks::accepts($site, 'http://www.kitapkosesi.com/?setup=4f9a'));
        // With a path named, only an address under it.
        $this->assertTrue(SetupLinks::accepts($site, 'https://kitapkosesi.com/setup/4f9a', '/setup'));
        $this->assertFalse(SetupLinks::accepts($site, 'https://kitapkosesi.com/admin/login', '/setup'));
    }

    public function test_a_template_whose_setup_ends_on_the_server_is_checked_as_before(): void
    {
        $this->waitingForTheBrowser();

        $app = $this->install($this->template());

        $this->assertArrayNotHasKey('link', $this->agent->called('laravel.setup')[0]);
        $this->assertNull($app->setup_link);
        $this->assertNull($app->setup_pending_at);
        $this->assertSame(DeploymentStatus::Unhealthy, $app->deployments()->sole()->status);
        $this->assertSame(1, LaravelApp::attentionCount());
    }

    public function test_an_application_that_already_answers_is_not_waiting_but_keeps_its_link_for_a_week(): void
    {
        $this->agent->answers['laravel.setup'] = ['failed' => -1, 'exit_code' => 0, 'millis' => 900, 'link' => 'https://kitapkosesi.com/setup/4f9a1c7e2b'];

        $app = $this->install($this->template(['browser_setup' => true]));

        $this->assertNull($app->setup_pending_at);
        $this->assertNotNull($app->setup_link);
        $links = app(SetupLinks::class);
        $this->travel(SetupLinks::ANSWERING_DAYS)->days();
        $links->check();
        $this->assertNotNull($app->fresh()->setup_link);
        $this->travel(2)->hours();
        $links->check();
        $this->assertNull($app->fresh()->setup_link);
    }

    public function test_the_link_goes_and_the_waiting_ends_once_the_application_answers(): void
    {
        $this->waitingForTheBrowser();
        $app = $this->install($this->template(['browser_setup' => true]));
        $links = app(SetupLinks::class);
        $this->agent->calls = [];

        // Asked once a minute, one request each time.
        $this->assertSame(0, $links->check());
        $this->assertSame([['domain' => 'kitapkosesi.com', 'path' => '/up', 'once' => true]], $this->agent->called('laravel.health'));
        $this->assertNotNull($app->fresh()->setup_pending_at);

        $this->agent->answers['laravel.health'] = ['ok' => true, 'status' => 200, 'ms' => 31];
        $this->assertSame(1, $links->check());
        $app->refresh();
        $this->assertNull($app->setup_pending_at);
        $this->assertNull($app->setup_link);
        $this->assertNull(app(Uptime::class)->skipped($app->site->fresh()));
    }

    public function test_a_link_nobody_used_is_deleted_after_a_month_while_the_application_keeps_waiting(): void
    {
        $this->waitingForTheBrowser();
        $app = $this->install($this->template(['browser_setup' => true]));
        $links = app(SetupLinks::class);

        $this->travel(SetupLinks::WAITING_DAYS)->days();
        $links->check();
        $this->assertNotNull($app->fresh()->setup_link);
        $this->travel(2)->hours();
        $links->check();
        $this->assertNull($app->fresh()->setup_link);
        $this->assertNotNull($app->fresh()->setup_pending_at);
    }

    public function test_the_application_and_the_site_show_the_button_to_the_customer_too(): void
    {
        $this->waitingForTheBrowser();
        $app = $this->install($this->template(['browser_setup' => true]));
        $site = $app->site;

        $this->get(route('laravel.show', $app))->assertOk()->assertSee('Kurulum bekleniyor')->assertSeeLivewire(SetupLink::class);
        Livewire::test(SetupLink::class, ['appId' => $app->id])
            ->assertSee('Kurulumu tamamla')
            ->assertSeeHtml('href="https://kitapkosesi.com/setup/4f9a1c7e2b"')
            // Written out, the link shows where it leads and nothing more.
            ->assertSee('https://kitapkosesi.com/••••••')
            ->assertSee('selin@atlas.example');

        // The customer, whose package has no Laravel toolkit, on the site's page.
        $package = Package::factory()->create(['allow_laravel' => false]);
        $site->customer()->update(['package_id' => $package->id]);
        $this->actingAs(User::factory()->create(['is_admin' => false, 'customer_id' => $site->customer()->id]));
        $this->get(route('sites.show', $site))->assertOk()->assertSeeLivewire(SetupLink::class);
        Livewire::test(SetupLink::class, ['appId' => $app->id])
            ->assertSee('Kurulumu tamamla')
            ->assertSeeHtml('href="https://kitapkosesi.com/setup/4f9a1c7e2b"')
            ->assertDontSee('e-postayla gönder');

        // Somebody else's customer sees nothing of it.
        $other = Customer::factory()->create();
        $this->actingAs(User::factory()->create(['is_admin' => false, 'customer_id' => $other->id]));
        Livewire::test(SetupLink::class, ['appId' => $app->id])->assertDontSee('Kurulumu tamamla')->assertDontSeeHtml('4f9a1c7e2b');
    }

    public function test_an_administrator_mails_the_link_to_the_customer_and_only_an_administrator(): void
    {
        Mail::fake();
        app(OutgoingMail::class)->save(['mode' => 'smtp', 'host' => 'smtp.ornek.com']);
        $this->waitingForTheBrowser();
        $app = $this->install($this->template(['browser_setup' => true]));

        Livewire::test(SetupLink::class, ['appId' => $app->id])->call('send')->assertSee('gönderildi');

        Mail::assertSent(PanelMail::class, fn (PanelMail $m) => $m->hasTo('selin@atlas.example')
            && str_contains($m->title, 'kitapkosesi.com')
            && str_contains($m->body, 'https://kitapkosesi.com/setup/4f9a1c7e2b'));
        $this->assertNotNull($app->fresh()->setup_link_sent_at);

        $this->actingAs(User::factory()->create(['is_admin' => false, 'customer_id' => $app->site->customer()->id]));
        Livewire::test(SetupLink::class, ['appId' => $app->id])->call('send');
        Mail::assertSentCount(1);
    }

    public function test_a_template_can_mail_the_link_as_soon_as_the_install_ends(): void
    {
        Mail::fake();
        app(OutgoingMail::class)->save(['mode' => 'smtp', 'host' => 'smtp.ornek.com']);
        $this->waitingForTheBrowser();

        $app = $this->install($this->template(['browser_setup' => true, 'setup_link_mail' => true]));

        Mail::assertSent(PanelMail::class, fn (PanelMail $m) => $m->hasTo('selin@atlas.example') && str_contains($m->body, '/setup/4f9a1c7e2b'));
        $this->assertNotNull($app->setup_link_sent_at);
    }

    public function test_deleting_the_link_can_be_undone(): void
    {
        $this->waitingForTheBrowser();
        $app = $this->install($this->template(['browser_setup' => true]));

        $page = Livewire::test(SetupLink::class, ['appId' => $app->id])->call('forget');
        $this->assertNull($app->fresh()->setup_link);
        $page->assertDontSee('Kurulumu tamamla')->assertSee('Kurulum bekleniyor');

        $undo = collect($page->effects['dispatches'] ?? [])->firstWhere('name', 'toast')['params']['undo'];
        $page->call($undo['method'], ...$undo['args']);
        $this->assertSame('https://kitapkosesi.com/setup/4f9a1c7e2b', $app->fresh()->setup_link);
    }

    public function test_a_link_to_a_name_the_site_no_longer_has_is_neither_shown_nor_mailed(): void
    {
        Mail::fake();
        app(OutgoingMail::class)->save(['mode' => 'smtp', 'host' => 'smtp.ornek.com']);
        $this->waitingForTheBrowser();
        $app = $this->install($this->template(['browser_setup' => true]));

        // The site's domain was changed since: the link leads somewhere
        // that is not this site any more.
        $app->site->update(['domain' => 'yenikitap.com', 'aliases' => ['www.yenikitap.com']]);

        Livewire::test(SetupLink::class, ['appId' => $app->id])
            ->assertSee('Kurulum bekleniyor')
            ->assertDontSee('Kurulumu tamamla')
            ->assertDontSeeHtml('4f9a1c7e2b')
            ->assertSee('Siteyi aç')
            ->call('send');
        Mail::assertNothingSent();
        $this->assertNull(SetupLinks::current($app->fresh()));

        // Kept as an alias, the old name still is the site.
        $app->site->update(['aliases' => ['www.yenikitap.com', 'kitapkosesi.com']]);
        $this->assertSame('https://kitapkosesi.com/setup/4f9a1c7e2b', SetupLinks::current($app->fresh()));
        Livewire::test(SetupLink::class, ['appId' => $app->id])->assertSee('Kurulumu tamamla');
    }

    public function test_a_git_template_runs_its_setup_although_the_application_does_not_answer_yet(): void
    {
        $this->waitingForTheBrowser();
        $this->agent->answers['laravel.deploy'] = ['commit' => '9f2c1ab77d0e', 'release' => '1', 'current' => '1', 'laravel' => '13.4.0'];
        $template = $this->template(['source' => 'git', 'provider' => 'github', 'repository' => 'ajans/magaza', 'ref_type' => 'branch', 'ref' => 'main',
            'package_url' => null, 'frontend' => false, 'browser_setup' => true]);

        $app = $this->install($template);

        $this->assertCount(1, $this->agent->called('laravel.setup'));
        $this->assertSame('https://kitapkosesi.com/setup/4f9a1c7e2b', $app->setup_link);
        $this->assertNotNull($app->setup_pending_at);
        $this->assertSame(DeploymentStatus::Succeeded, $app->deployments()->sole()->status);

        // Without the switch a first release that does not answer stops there.
        $site = Site::factory()->create(['domain' => 'blog.example']);
        $plain = $this->install($this->template(['name' => 'Blog', 'source' => 'git', 'provider' => 'github', 'repository' => 'ajans/blog', 'ref_type' => 'branch', 'ref' => 'main',
            'package_url' => null, 'frontend' => false]), [], $site);
        $this->assertCount(1, $this->agent->called('laravel.setup'));
        $this->assertSame(DeploymentStatus::Unhealthy, $plain->deployments()->sole()->status);
    }

    public function test_an_update_of_an_application_that_still_waits_is_not_rolled_back_for_not_answering(): void
    {
        $this->waitingForTheBrowser();
        $this->agent->answers['laravel.deploy'] = ['commit' => '9f2c1ab77d0e', 'release' => '1', 'current' => '1', 'laravel' => '13.4.0'];
        $app = $this->install($this->template(['source' => 'git', 'provider' => 'github', 'repository' => 'ajans/magaza', 'ref_type' => 'branch', 'ref' => 'main',
            'package_url' => null, 'frontend' => false, 'browser_setup' => true]));
        $this->assertNotNull($app->setup_pending_at);

        // The template gets a new version before anybody opened the link:
        // the application cannot answer yet, so the release is not judged
        // by its health check (the agent would switch back to the old one).
        $this->agent->answers['laravel.deploy'] = ['commit' => 'b81d0c2e5a77', 'release' => '2', 'current' => '2', 'laravel' => '13.4.0'];
        $update = app(LaravelApps::class)->newDeploy($app, null, null);
        app()->call([new DeployLaravelApp($update), 'handle']);

        $this->assertNull($this->agent->called('laravel.deploy')[1]['health']);
        $this->assertSame(DeploymentStatus::Succeeded, $update->fresh()->status);
        $this->assertNotNull($app->fresh()->setup_pending_at);

        // Once the setup is done, releases are checked again.
        app(SetupLinks::class)->finish($app->fresh());
        $next = app(LaravelApps::class)->newDeploy($app->fresh(), null, null);
        app()->call([new DeployLaravelApp($next), 'handle']);
        $this->assertSame(['path' => '/up'], $this->agent->called('laravel.deploy')[2]['health']);
    }

    public function test_the_browser_setup_switches_are_saved_with_a_path_that_starts_with_a_slash(): void
    {
        $template = $this->template();

        Livewire::test(AppTemplateShow::class, ['template' => $template])
            ->set('browserSetup', true)
            ->set('setupLinkPath', 'setup?token=')
            ->call('saveSetup')
            ->assertHasErrors('setupLinkPath');
        Livewire::test(AppTemplateShow::class, ['template' => $template])
            ->set('browserSetup', true)
            ->set('setupLinkPath', ' /setup ')
            ->set('setupLinkMail', true)
            ->call('saveSetup')
            ->assertHasNoErrors();
        $template->refresh();
        $this->assertSame([true, '/setup', true], [$template->browser_setup, $template->setup_link_path, $template->setup_link_mail]);

        // On another panel mailing customers is decided again.
        $templates = app(AppTemplates::class);
        $copy = $templates->import($templates->export($template));
        $this->assertSame([true, '/setup', false], [$copy->browser_setup, $copy->setup_link_path, $copy->setup_link_mail]);

        Livewire::test(AppTemplateShow::class, ['template' => $template])
            ->assertSet('browserSetup', true)
            ->set('browserSetup', false)
            ->call('saveSetup');
        $template->refresh();
        $this->assertSame([false, null, false], [$template->browser_setup, $template->setup_link_path, $template->setup_link_mail]);
    }
}
