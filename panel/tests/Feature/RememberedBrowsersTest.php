<?php

namespace Tests\Feature;

use App\Livewire\Account\AccountSecurity;
use App\Livewire\Settings\GeneralSettings;
use App\Models\AuditEntry;
use App\Models\Customer;
use App\Models\Setting;
use App\Models\User;
use App\Services\Security\PasswordReset;
use App\Services\Security\Sessions;
use App\Services\Security\TwoFactor;
use App\Services\Settings\Administrators;
use App\Services\Settings\PanelSettings;
use App\Services\Setup\FirstRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/**
 * "Beni hatırla": a browser is remembered for a set number of days from
 * the sign-in (30 unless Araçlar ve Ayarlar → Genel says otherwise), the
 * server keeps one record per browser and checks the date itself, and
 * closing a session forgets its browser too.
 */
class RememberedBrowsersTest extends TestCase
{
    use RefreshDatabase;

    private const COOKIE = 'serfex_remember';

    private const PASSWORD = 'correct-horse-battery';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        // Sessions are rows, as on a real server, so they can be closed.
        // The store the sign-in writes to was made for phpunit's array
        // driver while the panel started; it is made again for this one.
        config(['session.driver' => 'database']);
        $this->app->forgetInstance('session.store');
        $this->app['auth']->forgetGuards();
        $this->admin = User::factory()->create(['name' => 'Aylin', 'email' => 'aylin@example.test', 'role' => 'full', 'password' => self::PASSWORD]);
        app(FirstRun::class)->complete();
    }

    /**
     * A browser nobody is signed in on: no session, no cookies.
     */
    private function newBrowser(): void
    {
        $this->defaultCookies = [];
        $this->app['cookie']->flushQueuedCookies();
        $this->app['session']->driver()->flush();
        $this->app['session']->driver()->setId(null);
        $this->app['auth']->forgetGuards();
    }

    /**
     * Signs in on a new browser with "Beni hatırla" ticked.
     *
     * @return array{cookie: string, session: string, id: int} the cookie the browser keeps, its session and its record
     */
    private function signInRemembered(?User $user = null): array
    {
        $this->newBrowser();
        $response = $this->post('/login', ['email' => ($user ?? $this->admin)->email, 'password' => self::PASSWORD, 'remember' => '1']);
        $response->assertRedirect('/');
        $cookie = $response->getCookie(self::COOKIE);
        $this->assertNotNull($cookie, 'Signing in with "Beni hatırla" must give the browser its cookie.');

        return ['cookie' => (string) $cookie->getValue(), 'session' => session()->getId(), 'id' => (int) DB::table('remembered_browsers')->max('id')];
    }

    /**
     * The browser comes back after its session ended: all it still has
     * is its "Beni hatırla" cookie.
     */
    private function comeBack(?string $cookie): TestResponse
    {
        $this->newBrowser();
        if ($cookie !== null) {
            $this->withCookie(self::COOKIE, $cookie);
        }

        return $this->get('/account/security');
    }

    public function test_a_browser_is_remembered_for_thirty_days_from_the_sign_in(): void
    {
        $this->freezeSecond();
        $this->newBrowser();
        $response = $this->post('/login', ['email' => 'aylin@example.test', 'password' => self::PASSWORD, 'remember' => '1']);

        $cookie = $response->getCookie(self::COOKIE);
        $this->assertNotNull($cookie);
        $this->assertSame(now()->addDays(30)->getTimestamp(), $cookie->getExpiresTime());
        $this->assertTrue($cookie->isHttpOnly());
        // Laravel's own 400-day cookie is no longer handed out.
        $this->assertNull($response->getCookie(Auth::guard('web')->getRecallerName()));
        $record = DB::table('remembered_browsers')->where('user_id', $this->admin->id)->sole();
        $this->assertSame(now()->addDays(30)->toDateTimeString(), $record->expires_at);
        // Only a hash of the cookie's secret is kept.
        $this->assertStringNotContainsString($record->token_hash, (string) $cookie->getValue());

        // Day 29: no password asked. That visit does not extend the 30 days.
        $this->travel(29)->days();
        $this->comeBack($cookie->getValue())->assertOk();
        $this->assertAuthenticatedAs($this->admin);

        // Day 31: the password is asked again, whatever the cookie says.
        $this->travel(2)->days();
        $this->comeBack($cookie->getValue())->assertRedirect('/login');
        $this->assertGuest();
        $this->assertSame(0, DB::table('remembered_browsers')->count());
    }

    public function test_signing_in_without_the_box_remembers_nothing(): void
    {
        $this->newBrowser();
        $response = $this->post('/login', ['email' => 'aylin@example.test', 'password' => self::PASSWORD]);

        $response->assertRedirect('/');
        $this->assertNull($response->getCookie(self::COOKIE));
        $this->assertSame(0, DB::table('remembered_browsers')->count());
        $this->comeBack(null)->assertRedirect('/login');
    }

    public function test_the_old_four_hundred_day_cookie_no_longer_signs_in(): void
    {
        // A cookie from before the update: Laravel's "id|token|password".
        $guard = Auth::guard('web');
        $name = $guard->getRecallerName();
        $old = $this->admin->id.'|'.$this->admin->remember_token.'|'.$guard->hashPasswordForCookie($this->admin->password);
        $this->newBrowser();

        $response = $this->withCookie($name, $old)->get('/account/security');

        $response->assertRedirect('/login');
        $this->assertGuest();
        // The browser is told to drop it.
        $response->assertCookieExpired($name);
    }

    public function test_closing_a_session_also_forgets_its_browser(): void
    {
        $a = $this->signInRemembered();

        // From another browser: Hesap güvenliği → Açık oturumlar → Oturumu kapat.
        $this->newBrowser();
        $this->actingAs($this->admin);
        Livewire::test(AccountSecurity::class)->call('revoke', $a['session']);

        $this->assertSame(0, DB::table('sessions')->where('id', $a['session'])->count());
        $this->comeBack($a['cookie'])->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_closing_every_other_session_keeps_only_this_browser_remembered(): void
    {
        $a = $this->signInRemembered();
        $b = $this->signInRemembered();

        // Browser B is the one in use.
        Livewire::test(AccountSecurity::class)->call('revokeOthers');

        $this->assertSame([$b['id']], DB::table('remembered_browsers')->pluck('id')->all());
        $this->comeBack($a['cookie'])->assertRedirect('/login');
        $this->comeBack($b['cookie'])->assertOk();
    }

    public function test_signing_out_forgets_this_browser_and_leaves_the_others(): void
    {
        $a = $this->signInRemembered();
        $b = $this->signInRemembered();

        $response = $this->withCookie(self::COOKIE, $b['cookie'])->post('/logout');

        $response->assertRedirect('/login')->assertCookieExpired(self::COOKIE);
        $this->assertSame([$a['id']], DB::table('remembered_browsers')->pluck('id')->all());
        $this->comeBack($b['cookie'])->assertRedirect('/login');
        $this->comeBack($a['cookie'])->assertOk();
    }

    public function test_turning_two_step_login_on_forgets_the_other_browsers(): void
    {
        $a = $this->signInRemembered();
        $b = $this->signInRemembered();

        $page = Livewire::test(AccountSecurity::class)->call('startSetup');
        $page->set('code', (new Google2FA)->getCurrentOtp($page->get('secret')))->call('confirmSetup')->assertHasNoErrors();

        $this->assertTrue($this->admin->fresh()->hasTwoFactor());
        $this->assertSame([$b['id']], DB::table('remembered_browsers')->pluck('id')->all());
        $this->comeBack($a['cookie'])->assertRedirect('/login');
    }

    public function test_a_remembered_browser_is_not_asked_for_the_code_until_its_days_end(): void
    {
        $google = new Google2FA;
        $secret = $google->generateSecretKey(32);
        $codes = app(TwoFactor::class)->enable($this->admin, $secret, $google->getCurrentOtp($secret));
        $this->newBrowser();
        $this->post('/login', ['email' => 'aylin@example.test', 'password' => self::PASSWORD, 'remember' => '1'])->assertRedirect(route('login.two-factor'));
        // The password alone remembers nothing.
        $this->assertSame(0, DB::table('remembered_browsers')->count());
        $response = $this->post('/login/two-factor', ['code' => TwoFactor::format($codes[0])]);
        $response->assertRedirect('/');
        $cookie = (string) $response->getCookie(self::COOKIE)?->getValue();

        $this->comeBack($cookie)->assertOk();

        $this->travel(31)->days();
        $this->comeBack($cookie)->assertRedirect('/login');
    }

    public function test_changing_the_password_keeps_this_browser_and_forgets_the_others(): void
    {
        $a = $this->signInRemembered();
        $b = $this->signInRemembered();

        Livewire::test(AccountSecurity::class)->call('openPassword')
            ->set('currentPassword', self::PASSWORD)->set('newPassword', 'new-password-123')->set('newPassword_confirmation', 'new-password-123')
            ->call('changePassword')->assertHasNoErrors();

        $this->assertSame([$b['id']], DB::table('remembered_browsers')->pluck('id')->all());
        $this->comeBack($a['cookie'])->assertRedirect('/login');
        $this->comeBack($b['cookie'])->assertOk();
    }

    public function test_a_password_reset_forgets_every_browser(): void
    {
        $a = $this->signInRemembered();

        app(PasswordReset::class)->reset($this->admin, 'new-password-123', '203.0.113.9');

        $this->assertSame(0, DB::table('remembered_browsers')->count());
        $this->comeBack($a['cookie'])->assertRedirect('/login');
    }

    public function test_a_password_changed_any_other_way_stops_remembered_browsers(): void
    {
        $a = $this->signInRemembered();

        // For example `serfex:admin` on the server.
        $this->admin->forceFill(['password' => 'set-on-the-server-1'])->save();

        $this->comeBack($a['cookie'])->assertRedirect('/login');
    }

    public function test_a_removed_administrator_is_not_let_back_in(): void
    {
        $other = User::factory()->create(['email' => 'deniz@example.test', 'role' => 'support', 'password' => self::PASSWORD]);
        $a = $this->signInRemembered($other);

        app(Administrators::class)->remove($other);

        $this->assertSame(0, DB::table('remembered_browsers')->count());
        $this->comeBack($a['cookie'])->assertRedirect('/login');
        // Undoing the removal does not bring the remembered browser back.
        app(Administrators::class)->restore($other);
        $this->comeBack($a['cookie'])->assertRedirect('/login');
    }

    public function test_a_suspended_customer_is_not_let_back_in(): void
    {
        $customer = Customer::factory()->withLogin()->create();
        $customer->user->forceFill(['password' => self::PASSWORD])->save();
        $a = $this->signInRemembered($customer->user);

        $customer->forceFill(['suspended_at' => now()])->save();

        $this->comeBack($a['cookie'])->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_a_cookie_with_the_wrong_secret_is_refused_and_dropped(): void
    {
        $a = $this->signInRemembered();
        [$id] = explode('|', $a['cookie']);

        $response = $this->comeBack($id.'|'.str_repeat('x', 64));

        $response->assertRedirect('/login')->assertCookieExpired(self::COOKIE);
        $this->assertGuest();
        // A wrong guess does not cost the real browser its place.
        $this->comeBack($a['cookie'])->assertOk();
    }

    public function test_coming_back_is_written_to_the_activity_log(): void
    {
        $this->freezeSecond();
        $a = $this->signInRemembered();
        $this->travel(3)->hours();

        $this->newBrowser();
        $this->withCookie(self::COOKIE, $a['cookie'])->withServerVariables(['REMOTE_ADDR' => '203.0.113.50'])->get('/account/security')->assertOk();

        $entry = AuditEntry::where('user_id', $this->admin->id)->latest('id')->first();
        $this->assertSame('Hatırlanan tarayıcıyla yeniden giriş yaptı.', $entry->message);
        $this->admin->refresh();
        $this->assertSame('203.0.113.50', $this->admin->last_login_ip);
        $this->assertTrue($this->admin->last_login_at->equalTo(now()));
        // The next page of the same visit is not a new sign-in.
        $this->get('/account/security')->assertOk();
        $this->assertSame(1, AuditEntry::where('message', 'Hatırlanan tarayıcıyla yeniden giriş yaptı.')->count());
    }

    public function test_coming_back_through_the_sign_in_page_is_logged_once(): void
    {
        $a = $this->signInRemembered();
        AuditEntry::query()->delete();

        // A bookmark of the sign-in page: the browser is let in and sent on.
        $this->newBrowser();
        $this->withCookie(self::COOKIE, $a['cookie'])->get('/login')->assertRedirect('/');

        $this->assertSame(['Hatırlanan tarayıcıyla yeniden giriş yaptı.'], AuditEntry::pluck('message')->all());
    }

    public function test_remember_me_can_be_turned_off(): void
    {
        $a = $this->signInRemembered();

        app(PanelSettings::class)->setRememberDays(0);

        // Browsers remembered so far are forgotten.
        $this->assertSame(0, DB::table('remembered_browsers')->count());
        $this->comeBack($a['cookie'])->assertRedirect('/login');
        // The sign-in page no longer offers it, and a forged tick does nothing.
        $this->newBrowser();
        $this->get('/login')->assertOk()->assertDontSee('name="remember"', false)->assertDontSee('beni hatırla');
        $response = $this->post('/login', ['email' => 'aylin@example.test', 'password' => self::PASSWORD, 'remember' => '1']);
        $response->assertRedirect('/');
        $this->assertNull($response->getCookie(self::COOKIE));
        $this->assertSame(0, DB::table('remembered_browsers')->count());
    }

    public function test_a_shorter_setting_shortens_the_browsers_already_remembered(): void
    {
        $this->freezeSecond();
        $a = $this->signInRemembered();
        $this->travel(2)->days();

        app(PanelSettings::class)->setRememberDays(7);

        // Seven days from its sign-in, not from the change.
        $this->assertSame(now()->addDays(5)->toDateTimeString(), DB::table('remembered_browsers')->value('expires_at'));
        $this->travel(4)->days();
        $this->comeBack($a['cookie'])->assertOk();
        $this->travel(2)->days();
        $this->comeBack($a['cookie'])->assertRedirect('/login');
    }

    public function test_a_longer_setting_does_not_extend_the_browsers_already_remembered(): void
    {
        $this->freezeSecond();
        $this->signInRemembered();

        app(PanelSettings::class)->setRememberDays(90);

        $this->assertSame(now()->addDays(30)->toDateTimeString(), DB::table('remembered_browsers')->value('expires_at'));
    }

    public function test_the_sign_in_page_says_for_how_long(): void
    {
        $this->newBrowser();
        $this->get('/login')->assertOk()->assertSee('name="remember"', false)->assertSee('Bu tarayıcıda 30 gün beni hatırla');

        app(PanelSettings::class)->setRememberDays(1);
        $this->get('/login')->assertSee('Bu tarayıcıda 1 gün beni hatırla');

        $this->withHeader('Accept-Language', 'en')->get('/login?lang=en')->assertSee('Remember me on this browser for 1 day');
    }

    public function test_the_length_is_a_general_setting_with_undo(): void
    {
        $this->actingAs($this->admin);
        $this->get(route('settings.general'))->assertOk()->assertSee('Beni hatırla süresi')->assertSee('30 gün')->assertSee('Kapalı');

        $page = Livewire::test(GeneralSettings::class)->assertSet('rememberDays', '30');
        $page->set('rememberDays', '45')->call('save')->assertHasErrors('rememberDays');
        $this->assertNull(Setting::get('panel.remember_days'));

        $page->set('rememberDays', '7')->call('save')->assertHasNoErrors();
        $this->assertSame(7, Setting::get('panel.remember_days'));
        $this->assertSame(7, app(PanelSettings::class)->rememberDays());

        $page->call('undoSave', ['hostname' => null, 'timezone' => 'UTC', 'locale' => 'tr', 'session' => 120, 'remember' => 30]);
        $this->assertSame(30, app(PanelSettings::class)->rememberDays());
    }

    public function test_open_sessions_show_which_browsers_are_remembered(): void
    {
        $this->freezeSecond();
        $a = $this->signInRemembered();
        $b = $this->signInRemembered();
        // Browser A has been away for longer than the session length: its
        // session is gone, the browser is still remembered.
        DB::table('sessions')->where('id', $a['session'])->delete();

        $list = app(Sessions::class)->of($this->admin, session()->getId());

        $this->assertCount(2, $list);
        $this->assertTrue($list[0]['current']);
        $this->assertTrue($list[0]['remembered']->equalTo(now()->addDays(30)));
        $this->assertSame('remembered:'.$a['id'], $list[1]['id']);
        $this->assertFalse($list[1]['current']);
        $this->assertTrue($list[1]['remembered']->equalTo(now()->addDays(30)));

        $page = Livewire::test(AccountSecurity::class)->assertSee('tarihine kadar hatırlanıyor');
        // "Oturumu kapat" on the remembered browser without a session.
        $page->call('revoke', 'remembered:'.$a['id']);
        $this->assertSame([$b['id']], DB::table('remembered_browsers')->pluck('id')->all());
        $this->comeBack($a['cookie'])->assertRedirect('/login');
    }

    public function test_one_account_cannot_forget_another_account_s_browser(): void
    {
        $a = $this->signInRemembered();
        $other = User::factory()->create(['role' => 'full']);

        $this->newBrowser();
        $this->actingAs($other);
        Livewire::test(AccountSecurity::class)->call('revoke', 'remembered:'.$a['id'])->call('revoke', $a['session']);

        $this->assertSame([$a['id']], DB::table('remembered_browsers')->pluck('id')->all());
    }
}
