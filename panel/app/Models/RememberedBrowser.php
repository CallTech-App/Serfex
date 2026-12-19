<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A browser that ticked "Beni hatırla" at sign-in: until expires_at it
 * is let back in without the password when its session has ended
 * (RememberedBrowsers).
 */
#[Fillable(['user_id', 'token_hash', 'password_hash', 'ip_address', 'user_agent', 'last_used_at', 'expires_at'])]
#[Hidden(['token_hash', 'password_hash'])]
class RememberedBrowser extends Model
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'last_used_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
