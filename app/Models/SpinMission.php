<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SpinMission extends Model
{
    public const TYPES = ['checkin', 'deposit_total', 'deposit_count', 'bet_total'];
    public const PERIODS = ['daily', 'once'];

    protected $fillable = [
        'title', 'description', 'type', 'target', 'reward_tickets', 'period', 'is_active', 'sort_order',
    ];

    protected $casts = [
        'target'         => 'decimal:2',
        'reward_tickets' => 'integer',
        'is_active'      => 'boolean',
        'sort_order'     => 'integer',
    ];

    public function claims()
    {
        return $this->hasMany(SpinMissionClaim::class, 'mission_id');
    }
}
