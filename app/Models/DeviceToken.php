<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeviceToken extends Model
{
    /**
     * @var array<int, string>
     */
    protected $fillable = [
        'user_id',
        'platform',
        'token',
        'device_name',
        'app_version',
        'last_seen_at',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'last_seen_at' => 'datetime',
    ];

    /**
     * @var array<int, string>
     */
    protected $hidden = [
        'token',
    ];

    /**
     * Authenticated owner of this registered mobile device.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
