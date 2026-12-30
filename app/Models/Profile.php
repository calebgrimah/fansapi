<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Laravel\Scout\Searchable;

class Profile extends Model
{
    use Searchable;

    protected $guarded = [];

    protected $casts = [
        'payload' => 'array',
        'is_verified' => 'boolean',
        'subscribe_price' => 'float',
        'last_attempt_at' => 'datetime',
        'last_fetched_at' => 'datetime',
        'last_success_at' => 'datetime',
        'last_failure_at' => 'datetime',
        'next_refresh_at' => 'datetime',
        'refresh_queued_at' => 'datetime',
    ];

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(RefreshAttempt::class);
    }

    /** Create-if-missing, safe under concurrency: the UNIQUE(username) index decides, losers no-op. */
    public static function ensure(int $accountId, string $username, array $attributes = []): self
    {
        static::query()->insertOrIgnore($attributes + [
            'account_id' => $accountId,
            'username' => $username,
            'next_refresh_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return static::where('username', $username)->firstOrFail();
    }

    /**
     * Refresh cadence: strictly above the threshold => every 24h, otherwise (including
     * exactly 100,000) every 72h.
     */
    public static function nextRefreshAt(int $likes): CarbonImmutable
    {
        $cfg = config('fansapi.refresh');
        $hours = $likes > $cfg['threshold'] ? $cfg['hot_hours'] : $cfg['cold_hours'];

        return CarbonImmutable::now()->addHours($hours);
    }

    /** Scout (database driver) searches these columns. */
    public function toSearchableArray(): array
    {
        return [
            'id' => $this->id,
            'username' => $this->username,
            'name' => $this->name,
            'about' => $this->about,
            'location' => $this->location,
        ];
    }
}
