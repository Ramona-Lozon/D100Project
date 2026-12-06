<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/** An invite code: registration needs one. Only a hash is stored; the code is shown once, when made. */
#[Fillable(['code_hash', 'note', 'email', 'created_by', 'used_by', 'used_at', 'expires_at', 'revoked_at'])]
class Invite extends Model
{
    protected function casts(): array
    {
        return ['used_at' => 'datetime', 'expires_at' => 'datetime', 'revoked_at' => 'datetime'];
    }

    public static function hash(string $code): string
    {
        return hash('sha256', strtoupper(trim($code)));
    }

    /** A new random code, e.g. "K7QM-2XHD-PW9R" (no look-alike characters). Returns [invite, code]. */
    public static function generate(User $by, ?string $note = null, ?string $email = null): array
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $code = implode('-', array_map(fn () => implode('', array_map(fn () => $alphabet[random_int(0, strlen($alphabet) - 1)], range(1, 4))), range(1, 3)));
        $invite = self::create([
            'code_hash' => self::hash($code),
            'note' => $note,
            'email' => $email ? Str::lower($email) : null,
            'created_by' => $by->id,
            'expires_at' => now()->addDays(config('d100.invite_days')),
        ]);

        return [$invite, $code];
    }

    /** The unused, unexpired, unrevoked invite for this code, if any. */
    public static function findUsable(?string $code): ?self
    {
        if (! $code) {
            return null;
        }

        return self::where('code_hash', self::hash($code))->whereNull('used_at')->whereNull('revoked_at')
            ->where('expires_at', '>', now())->first();
    }

    public function status(): string
    {
        return match (true) {
            $this->used_at !== null => 'used',
            $this->revoked_at !== null => 'revoked',
            $this->expires_at->isPast() => 'expired',
            default => 'open',
        };
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'used_by');
    }
}
