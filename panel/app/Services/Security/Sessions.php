<?php

namespace App\Services\Security;

use App\Models\RememberedBrowser;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Where an account is signed in: the panel keeps sessions in its
 * database, so each browser can be listed and signed out from here.
 * Closing a session also forgets its browser when it ticked "Beni
 * hatırla" (RememberedBrowsers); otherwise it would walk back in.
 */
class Sessions
{
    /** How the list names a remembered browser whose session has ended. */
    public const REMEMBERED = 'remembered:';

    public function __construct(private readonly RememberedBrowsers $browsers) {}

    public function available(): bool
    {
        return config('session.driver') === 'database';
    }

    /**
     * The account's sessions, this browser first, and the browsers that
     * are still remembered although their session ended.
     *
     * @return list<array{id: string, ip: ?string, agent: string, last: Carbon, current: bool, remembered: ?Carbon}>
     */
    public function of(User $user, ?string $current): array
    {
        if (! $this->available()) {
            return [];
        }
        $remembered = RememberedBrowser::where('user_id', $user->id)->where('expires_at', '>', now())->get()->keyBy('id');
        $withSession = [];
        $list = $this->table()->where('user_id', $user->id)->orderByDesc('last_activity')->limit(50)->get()
            ->map(function ($s) use ($current, $remembered, &$withSession) {
                // This browser's own session is read as it is now, not as
                // it was stored at the end of the last request.
                $browser = $remembered->get($s->id === $current ? $this->browsers->currentId() : self::browserOf((string) $s->payload));
                $withSession[] = $browser?->id;

                return [
                    'id' => (string) $s->id,
                    'ip' => $s->ip_address,
                    'agent' => self::describe((string) $s->user_agent),
                    'last' => Carbon::createFromTimestamp($s->last_activity),
                    'current' => $s->id === $current,
                    'remembered' => $browser?->expires_at,
                ];
            });
        foreach ($remembered->except(array_filter($withSession)) as $browser) {
            $list->push([
                'id' => self::REMEMBERED.$browser->id,
                'ip' => $browser->ip_address,
                'agent' => self::describe((string) $browser->user_agent),
                'last' => $browser->last_used_at,
                'current' => false,
                'remembered' => $browser->expires_at,
            ]);
        }

        return $list->sortByDesc(fn ($s) => [$s['current'], $s['last']->getTimestamp()])->values()->all();
    }

    /**
     * Signs one session out and forgets its browser; it is gone, there
     * is nothing to undo.
     */
    public function revoke(User $user, string $id): void
    {
        if (str_starts_with($id, self::REMEMBERED)) {
            $this->browsers->forget($user, (int) substr($id, strlen(self::REMEMBERED)));

            return;
        }
        if (! $this->available()) {
            return;
        }
        $session = $this->table()->where('user_id', $user->id)->where('id', $id)->first();
        if ($session !== null) {
            $this->browsers->forget($user, self::browserOf((string) $session->payload));
            $this->table()->where('user_id', $user->id)->where('id', $id)->delete();
        }
    }

    /**
     * Signs out every session of the account except $keep and forgets
     * every remembered browser except $keepBrowser. Returns how many
     * sign-ins that ended.
     */
    public function revokeOthers(User $user, ?string $keep, ?int $keepBrowser = null): int
    {
        $others = RememberedBrowser::where('user_id', $user->id)->where('expires_at', '>', now())
            ->when($keepBrowser, fn ($q) => $q->where('id', '!=', $keepBrowser))->pluck('id')->all();
        $closed = 0;
        if ($this->available()) {
            $sessions = $this->table()->where('user_id', $user->id)->when($keep, fn ($q) => $q->where('id', '!=', $keep))->get(['id', 'payload']);
            // A remembered browser with a session counts once.
            $others = array_diff($others, $sessions->map(fn ($s) => self::browserOf((string) $s->payload))->all());
            $closed = $this->table()->where('user_id', $user->id)->whereIn('id', $sessions->pluck('id'))->delete();
        }
        $this->browsers->forgetOthers($user, $keepBrowser);

        return $closed + count($others);
    }

    private function table(): Builder
    {
        return DB::connection(config('session.connection'))->table(config('session.table', 'sessions'));
    }

    /**
     * The remembered browser a stored session belongs to, read from the
     * session's contents the way the session store writes them.
     */
    private static function browserOf(string $payload): ?int
    {
        try {
            $data = (string) base64_decode($payload, true);
            if (config('session.encrypt')) {
                $data = (string) app('encrypter')->decrypt($data, false);
            }
            $data = config('session.serialization') === 'json' ? json_decode($data, true) : @unserialize($data, ['allowed_classes' => false]);
        } catch (Throwable) {
            return null;
        }
        $id = is_array($data) ? data_get($data, RememberedBrowsers::SESSION_KEY) : null;

        return is_numeric($id) ? (int) $id : null;
    }

    /**
     * "Chrome · Windows" from a user agent.
     */
    public static function describe(string $agent): string
    {
        $browser = match (true) {
            str_contains($agent, 'Edg/') => 'Edge',
            str_contains($agent, 'OPR/') => 'Opera',
            str_contains($agent, 'Firefox/') => 'Firefox',
            str_contains($agent, 'Chrome/') => 'Chrome',
            str_contains($agent, 'Safari/') => 'Safari',
            str_contains($agent, 'curl/') => 'curl',
            default => __('Tarayıcı'),
        };
        $os = match (true) {
            str_contains($agent, 'Windows') => 'Windows',
            str_contains($agent, 'iPhone'), str_contains($agent, 'iPad') => 'iOS',
            str_contains($agent, 'Mac OS X') => 'macOS',
            str_contains($agent, 'Android') => 'Android',
            str_contains($agent, 'Linux') => 'Linux',
            default => null,
        };

        return $os ? $browser.' · '.$os : $browser;
    }
}
