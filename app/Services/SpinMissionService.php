<?php

namespace App\Services;

use App\Models\Deposit;
use App\Models\GameLog;
use App\Models\SpinMission;
use App\Models\SpinMissionClaim;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * ภารกิจรับตั๋ววงล้อ — แอดมินตั้งค่าที่หลังบ้าน ลูกค้ากดรับเองเมื่อทำครบ
 *
 * ประเภท:
 *   checkin       เช็คอิน (กดรับได้เลย)
 *   deposit_total ยอดฝากที่อนุมัติแล้วรวม ≥ เป้า (บาท)
 *   deposit_count จำนวนครั้งฝากที่อนุมัติแล้ว ≥ เป้า (ครั้ง)
 *   bet_total     ยอดเดิมพันรวม ≥ เป้า (บาท)
 * รอบ:
 *   daily  นับเฉพาะวันนี้ (เวลาไทย) รับได้วันละครั้ง
 *   once   นับตั้งแต่สร้างภารกิจ รับได้ครั้งเดียว
 */
class SpinMissionService
{
    public const DEPOSIT_DONE = ['approved', 'auto_approved'];

    public function periodKey(SpinMission $m): string
    {
        return $m->period === 'once' ? 'once' : today()->toDateString();
    }

    /** @return array{0: Carbon, 1: Carbon} */
    private function window(SpinMission $m): array
    {
        if ($m->period === 'once') {
            return [Carbon::parse($m->created_at), now()];
        }

        return [today()->startOfDay(), today()->endOfDay()];
    }

    /** เป้าที่ต้องทำ (เช็คอิน = 1) */
    public function target(SpinMission $m): float
    {
        return $m->type === 'checkin' ? 1.0 : max(0.01, (float) $m->target);
    }

    public function progress(User $user, SpinMission $m): float
    {
        [$from, $to] = $this->window($m);

        switch ($m->type) {
            case 'checkin':
                return 1.0;
            case 'deposit_total':
                return (float) Deposit::where('user_id', $user->id)
                    ->whereIn('status', self::DEPOSIT_DONE)
                    ->whereBetween('approved_at', [$from, $to])
                    ->sum('amount');
            case 'deposit_count':
                return (float) Deposit::where('user_id', $user->id)
                    ->whereIn('status', self::DEPOSIT_DONE)
                    ->whereBetween('approved_at', [$from, $to])
                    ->count();
            case 'bet_total':
                return (float) GameLog::where('user_id', $user->id)
                    ->where('action', 'bet')
                    ->whereBetween('created_at', [$from, $to])
                    ->sum('bet_amount');
            default:
                return 0.0;
        }
    }

    public function listFor(User $user): array
    {
        $missions = SpinMission::where('is_active', true)->orderBy('sort_order')->orderBy('id')->get();
        if ($missions->isEmpty()) {
            return [];
        }

        $claimed = SpinMissionClaim::where('user_id', $user->id)
            ->whereIn('mission_id', $missions->pluck('id'))
            ->whereIn('period_key', ['once', today()->toDateString()])
            ->get(['mission_id', 'period_key'])
            ->map(fn ($c) => $c->mission_id . '|' . $c->period_key)
            ->flip();

        return $missions->map(function (SpinMission $m) use ($user, $claimed) {
            $target = $this->target($m);
            $progress = $this->progress($user, $m);
            $done = $progress >= $target;
            $isClaimed = isset($claimed[$m->id . '|' . $this->periodKey($m)]);

            return [
                'id'             => $m->id,
                'title'          => $m->title,
                'description'    => $m->description,
                'type'           => $m->type,
                'period'         => $m->period,
                'target'         => $target,
                'progress'       => round(min($progress, $target), 2),
                'reward_tickets' => (int) $m->reward_tickets,
                'completed'      => $done,
                'claimed'        => $isClaimed,
                'claimable'      => $done && !$isClaimed,
            ];
        })->values()->all();
    }

    /** รับตั๋วจากภารกิจ — ตรวจเงื่อนไขฝั่งเซิร์ฟเวอร์ทุกครั้ง, กันรับซ้ำด้วย unique key + ล็อกกระเป๋า */
    public function claim(User $user, int $missionId): array
    {
        $fail = fn (string $msg) => throw new HttpResponseException(response()->json(['message' => $msg], 422));

        $mission = SpinMission::where('is_active', true)->find($missionId);
        if (!$mission) {
            $fail('ไม่พบภารกิจนี้');
        }
        if ($this->progress($user, $mission) < $this->target($mission)) {
            $fail('ยังทำภารกิจไม่ครบ');
        }

        $periodKey = $this->periodKey($mission);
        $tickets = max(1, (int) $mission->reward_tickets);

        try {
            return DB::transaction(function () use ($user, $mission, $periodKey, $tickets, $fail) {
                $wallet = Wallet::where('user_id', $user->id)->lockForUpdate()->first();
                if (!$wallet) {
                    $fail('ไม่พบกระเป๋าเงินของบัญชีนี้');
                }
                if (SpinMissionClaim::where(['mission_id' => $mission->id, 'user_id' => $user->id, 'period_key' => $periodKey])->exists()) {
                    $fail('รับรางวัลภารกิจนี้ไปแล้ว');
                }

                SpinMissionClaim::create([
                    'mission_id' => $mission->id,
                    'user_id'    => $user->id,
                    'period_key' => $periodKey,
                    'tickets'    => $tickets,
                ]);
                $wallet->ticket_balance = (int) $wallet->ticket_balance + $tickets;
                $wallet->save();

                return ['mission_id' => $mission->id, 'tickets' => $tickets, 'ticket_balance' => (int) $wallet->ticket_balance];
            });
        } catch (UniqueConstraintViolationException) {
            $fail('รับรางวัลภารกิจนี้ไปแล้ว'); // กดรัวสองแท็บพร้อมกัน — unique key กันไว้
        }
    }
}
