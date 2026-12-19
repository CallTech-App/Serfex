<?php

namespace App\Services\Security;

use App\Models\RememberedBrowser;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\Settings\PanelSettings;
use App\Support\Locales;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * "Beni hatırla" on the sign-in page. A browser that ticked it is let
 * back in without the password after its session ended, for a number of
 * days counted from that sign-in (Araçlar ve Ayarlar → Genel; 30 unless
 * changed, 0 turns it off). Using it does not extend it.
 *
 * Each browser has its own record, so one can be forgotten without the
 * others (Hesap güvenliği → Açık oturumlar), and the server checks the
 * date itself instead of trusting the cookie's expiry. The cookie holds
 * the record's id and a secret; the record holds the secret's hash.
 *
 * This replaces Laravel's own remember cookie, which lasted 400 days,
 * was one token for all of an account's browsers and could not be ended
 * for one browser.
 */
class RememberedBrowsers
{
    public const COOKIE = 'serfex_remember';

    /** Where a session keeps the id of its browser's record. */
    public const SESSION_KEY = 'auth.remembered';

    /**
     * Days a browser is remembered for; 0 when it is turned off.
     */
    public function days(): int
    {
        return app(PanelSettings::class)->rememberDays();
    }

    /**
     * Remembers the browser that has just signed in as $user.
     */
    public function remember(User $user, Request $request): void
    {
        $days = $this->days();
        if ($days < 1) {
            return;
        }
        // A browser signing in again starts over with a new record.
        $this->forgetCurrent($request);
        RememberedBrowser::where('expires_at', '<=', now())->delete();

        $secret = Str::random(64);
        $browser = RememberedBrowser::create([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', $secret),
            'password_hash' => self::fingerprint($user),
            'ip_address' => $request->ip(),
            'user_agent' => Str::limit((string) $request->userAgent(), 500, ''),
            'last_used_at' => now(),
            'expires_at' => now()->addDays($days),
        ]);
        $request->session()->put(self::SESSION_KEY, $browser->id);
        Cookie::queue(Cookie::make(self::COOKIE, $browser->id.'|'.$secret, $days * 1440));
    }

    /**
     * Signs a browser whose session ended back in when its cookie still
     * stands for a remembered browser. A cookie that no longer does is
     * dropped. The two-step code is not asked again: it was given when
     * the browser was remembered.
     */
    public function signIn(Request $request): ?User
    {
        $cookie = $request->cookie(self::COOKIE);
        if (! is_string($cookie) || $cookie === '') {
            return null;
        }
        $browser = $this->fromCookie($cookie);
        $user = $browser?->user;
        if ($browser === null || $user === null || ! $this->stillGood($browser, $user)) {
            // A wrong secret finds no record, so guessing cannot make
            // the real browser forgotten.
            $browser?->delete();
            Cookie::queue(Cookie::forget(self::COOKIE));

            return null;
        }

        Auth::guard('web')->login($user);
        $request->session()->put(self::SESSION_KEY, $browser->id);
        $browser->forceFill(['last_used_at' => now(), 'ip_address' => $request->ip(), 'user_agent' => Str::limit((string) $request->userAgent(), 500, '')])->save();
        $user->forceFill(['last_login_at' => now(), 'last_login_ip' => $request->ip()])->saveQuietly();
        Locales::apply(Locales::forUser($user));
        AuditLog::record(__('Hatırlanan tarayıcıyla yeniden giriş yaptı.'), $user);

        return $user;
    }

    /**
     * The record of the browser this session belongs to.
     */
    public function currentId(): ?int
    {
        $id = session(self::SESSION_KEY);

        return is_numeric($id) ? (int) $id : null;
    }

    /**
     * Forgets the browser making the request (signing out).
     */
    public function forgetCurrent(Request $request): void
    {
        $ids = [];
        if ($request->hasSession() && is_numeric($id = $request->session()->pull(self::SESSION_KEY))) {
            $ids[] = (int) $id;
        }
        $cookie = $request->cookie(self::COOKIE);
        if (is_string($cookie) && $cookie !== '') {
            $ids[] = $this->fromCookie($cookie)?->id;
            Cookie::queue(Cookie::forget(self::COOKIE));
        }
        if ($ids = array_filter($ids)) {
            RememberedBrowser::whereIn('id', $ids)->delete();
        }
    }

    /**
     * Forgets one of the account's browsers.
     */
    public function forget(User $user, ?int $id): void
    {
        if ($id !== null) {
            RememberedBrowser::where('user_id', $user->id)->where('id', $id)->delete();
        }
    }

    /**
     * Forgets every browser of the account except $keep.
     */
    public function forgetOthers(User $user, ?int $keep): void
    {
        RememberedBrowser::where('user_id', $user->id)->when($keep, fn ($q) => $q->where('id', '!=', $keep))->delete();
    }

    /**
     * Keeps the browser in use remembered through the account's own
     * password change; a new password ends every other one.
     */
    public function keepThroughPasswordChange(User $user): void
    {
        $this->forgetOthers($user, $keep = $this->currentId());
        if ($keep !== null) {
            RememberedBrowser::where('user_id', $user->id)->where('id', $keep)->update(['password_hash' => self::fingerprint($user)]);
        }
    }

    /**
     * The setting changed: nothing stays remembered for longer than
     * $days from its sign-in, and nothing at all when it is 0. A longer
     * setting only counts for sign-ins from now on.
     */
    public function limitTo(int $days): void
    {
        if ($days < 1) {
            RememberedBrowser::query()->delete();

            return;
        }
        RememberedBrowser::query()->update(['expires_at' => DB::raw("LEAST(expires_at, created_at + interval '1 day' * ".$days.')')]);
        RememberedBrowser::where('expires_at', '<=', now())->delete();
    }

    private function fromCookie(string $cookie): ?RememberedBrowser
    {
        [$id, $secret] = array_pad(explode('|', $cookie, 2), 2, '');
        if (! ctype_digit($id) || strlen($id) > 18 || $secret === '') {
            return null;
        }
        $browser = RememberedBrowser::find((int) $id);

        return $browser !== null && hash_equals($browser->token_hash, hash('sha256', $secret)) ? $browser : null;
    }

    /**
     * The rules a password sign-in follows, and the dates.
     */
    private function stillGood(RememberedBrowser $browser, User $user): bool
    {
        return $this->days() > 0
            && $browser->expires_at->isFuture()
            && $user->removed_at === null
            && hash_equals($browser->password_hash, self::fingerprint($user))
            && ($user->customer_id === null || ($user->customer !== null && ! $user->customer->isSuspended()));
    }

    private static function fingerprint(User $user): string
    {
        return hash_hmac('sha256', (string) $user->password, (string) config('app.key'));
    }
}
