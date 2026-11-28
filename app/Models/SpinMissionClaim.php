<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SpinMissionClaim extends Model
{
    protected $fillable = ['mission_id', 'user_id', 'period_key', 'tickets'];

    protected $casts = ['tickets' => 'integer'];

    public function mission()
    {
        return $this->belongsTo(SpinMission::class, 'mission_id');
    }
}
