<?php

namespace App\Http\Controllers\Api;

use App\Support\CustomerAvatar;
use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Models\SpinWheelHistory;
use App\Models\SpinWheelMultiplier;
use App\Models\SpinWheelPrize;
use App\Models\Wallet;
use App\Services\SpinMissionService;
use App\Services\WalletService;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class SpinWheelController extends Controller
{
    /** spin types the wheel accepts — anything else is rejected (ไม่ fallback เงียบๆ) */
    public const SPIN_TYPES = ['ticket', 'points', 'free'];

    /** prize types whose reward is a number that the multiplier scales */
    private const SCALED_TYPES = ['credit', 'bonus', 'points', 'free_spin'];

    /** ค่าตั้งวงล้อทั้งหมดจากหลังบ้าน (อ่านที่เดียว ใช้ทั้ง index และ spin ให้ตรงกันเสมอ) */
    public static function config(): array
    {
        $condition = Setting::getValue('spin_wheel_condition', 'free_daily');
        $freeEnabled = Setting::getValue('spin_free_enabled', 'true') === 'true';

        return [
            'enabled'      => Setting::getValue('spin_wheel_enabled', 'true') === 'true',
            'condition'    => $condition,
            'deposit_min'  => (float) Setting::getValue('spin_wheel_deposit_min', 0),
            'daily_limit'  => max(0, (int) Setting::getValue('spin_wheel_daily_limit', 3)),
            'ticket_cost'  => max(1, (int) Setting::getValue('spin_ticket_cost', 1)),
            'point_cost'   => max(1, (int) Setting::getValue('spin_point_cost', 500)),
            'free_enabled' => $freeEnabled,
            // หมุนฟรีรายวันใช้ได้เมื่อเปิด "หมุนฟรี" และเงื่อนไขเป็น "หมุนฟรีทุกวัน" เท่านั้น
            // (เงื่อนไข "ฝากขั้นต่ำ" = ได้ตั๋วตอนฝาก ไม่มีโควตาฟรีรายวัน)
            'free_daily'   => $freeEnabled && $condition === 'free_daily',
        ];
    }

    private static function todayFreeSpins(int $userId): int
    {
        return SpinWheelHistory::where('user_id', $userId)
            ->where('spin_type', 'free')
            ->whereBetween('created_at', [today()->startOfDay(), today()->endOfDay()])
            ->count();
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $wallet = Wallet::where('user_id', $user->id)->first();
        $cfg = self::config();

        $prizes = SpinWheelPrize::where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get(['id', 'label', 'type', 'value', 'color', 'icon', 'image_url', 'img_scale', 'img_x', 'img_y', 'img_rotate', 'sort_order']);

        $multipliers = SpinWheelMultiplier::where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get(['id', 'label', 'value', 'color', 'sort_order']);

        $todaySpins = SpinWheelHistory::where('user_id', $user->id)
            ->whereBetween('created_at', [today()->startOfDay(), today()->endOfDay()])
            ->count();
        $freeRemaining = $cfg['free_daily'] ? max(0, $cfg['daily_limit'] - self::todayFreeSpins($user->id)) : 0;

        return response()->json([
            'status' => 'success',
            'data' => [
                'prizes'         => $prizes,
                'multipliers'    => $multipliers,
                'today_spins'    => $todaySpins,
                'daily_limit'    => $cfg['daily_limit'],
                'remaining'      => $freeRemaining,       // = หมุนฟรีที่เหลือวันนี้
                'free_remaining' => $freeRemaining,
                'free_daily'     => $cfg['free_daily'],
                'enabled'        => $cfg['enabled'],
                'condition'      => $cfg['condition'],
                'deposit_min'    => $cfg['deposit_min'],
                'ticket_balance' => (int) ($wallet->ticket_balance ?? 0),
                'point_balance'  => (float) ($wallet->point_balance ?? 0),
                'ticket_cost'    => $cfg['ticket_cost'],
                'point_cost'     => $cfg['point_cost'],
                'free_enabled'   => $cfg['free_enabled'],
            ],
        ]);
    }

    public function spin(Request $request, WalletService $walletService): JsonResponse
    {
        $user = $request->user();
        $spinType = (string) $request->input('spin_type', 'ticket');
        if (!in_array($spinType, self::SPIN_TYPES, true)) {
            return response()->json(['message' => 'ประเภทการหมุนไม่ถูกต้อง'], 422);
        }

        $cfg = self::config();
        if (!$cfg['enabled']) {
            return response()->json(['message' => 'วงล้อปิดให้บริการชั่วคราว'], 422);
        }

        $fail = fn (string $message) => throw new HttpResponseException(response()->json(['message' => $message], 422));

        // ทุกขั้น (หักสิทธิ์ → สุ่ม → บันทึก → ให้รางวัล) อยู่ใน transaction เดียว + ล็อกกระเป๋า
        // → กดรัวพร้อมกันก็หักสิทธิ์ได้ครั้งเดียว และถ้าขั้นไหนพัง สิทธิ์ที่หักไปจะถูกคืนอัตโนมัติ (rollback)
        $result = DB::transaction(function () use ($user, $spinType, $cfg, $walletService, $fail) {
            $wallet = Wallet::where('user_id', $user->id)->lockForUpdate()->first();
            if (!$wallet) {
                $fail('ไม่พบกระเป๋าเงินของบัญชีนี้');
            }

            // === หักสิทธิ์ตามประเภทที่ลูกค้าเลือก (ตามค่าหลังบ้าน) ===
            switch ($spinType) {
                case 'free':
                    if (!$cfg['free_daily']) {
                        $fail('ตอนนี้ไม่มีสิทธิ์หมุนฟรี');
                    }
                    if (self::todayFreeSpins($user->id) >= $cfg['daily_limit']) {
                        $fail('ใช้สิทธิ์หมุนฟรีของวันนี้ครบแล้ว');
                    }
                    break;
                case 'points':
                    if ((float) $wallet->point_balance < $cfg['point_cost']) {
                        $fail("เพชรไม่พอ (ต้องใช้ {$cfg['point_cost']})");
                    }
                    $wallet->point_balance = bcsub((string) $wallet->point_balance, (string) $cfg['point_cost'], 2);
                    break;
                default: // ticket
                    if ((int) $wallet->ticket_balance < $cfg['ticket_cost']) {
                        $fail("ตั๋วไม่พอ (ต้องใช้ {$cfg['ticket_cost']} ใบ)");
                    }
                    $wallet->ticket_balance = (int) $wallet->ticket_balance - $cfg['ticket_cost'];
            }

            // === สุ่มรางวัล (เฉพาะรางวัลที่เปิดอยู่และมีโอกาส > 0) ===
            $prize = self::randomByWeight(SpinWheelPrize::where('is_active', true)->get());
            if (!$prize) {
                $fail('ยังไม่มีรางวัลที่เปิดโอกาสไว้'); // rollback → สิทธิ์ไม่ถูกหัก
            }

            // === สุ่มตัวคูณ (ไม่มีตัวคูณที่เปิด/มีโอกาส = ×1) — ใช้กับรางวัลที่เป็นตัวเลขเท่านั้น ===
            $multiplierValue = 1.0;
            if (in_array($prize->type, self::SCALED_TYPES, true)) {
                $m = self::randomByWeight(SpinWheelMultiplier::where('is_active', true)->get());
                if ($m) {
                    $multiplierValue = (float) $m->value;
                }
            }

            $finalValue = round((float) $prize->value * $multiplierValue, 2);
            $claimed = true;

            switch ($prize->type) {
                case 'credit':
                    $message = 'ได้รับ ' . self::num($finalValue) . ' บาท!';
                    break;
                case 'bonus':
                    $message = 'ได้รับโบนัส ' . self::num($finalValue) . ' บาท!';
                    break;
                case 'free_spin':
                    $finalValue = (float) max(1, (int) floor($finalValue)); // ตั๋วเป็นจำนวนเต็มเสมอ — บันทึกตามที่ได้จริง
                    $wallet->ticket_balance = (int) $wallet->ticket_balance + (int) $finalValue;
                    $message = 'ได้ตั๋วหมุนฟรี ' . (int) $finalValue . ' ใบ!';
                    break;
                case 'points':
                    $finalValue = (float) max(1, (int) floor($finalValue));
                    $wallet->point_balance = bcadd((string) $wallet->point_balance, (string) $finalValue, 2);
                    $message = 'ได้รับ ' . (int) $finalValue . ' เพชร!';
                    break;
                case 'physical':
                    $multiplierValue = 1.0;
                    $finalValue = round((float) $prize->value, 2);
                    $claimed = false;
                    $message = "ยินดีด้วย! ได้รับ {$prize->label} — แอดมินจะติดต่อกลับ";
                    break;
                case 'nothing':
                    $finalValue = 0.0;
                    $message = 'เสียใจด้วย ไม่ได้รางวัล';
                    break;
                default:
                    $finalValue = 0.0;
                    $message = "ได้รับ {$prize->label}";
            }

            // บันทึกการหักสิทธิ์ + ตั๋ว/เพชรที่ได้ ก่อนเรียก WalletService (ล็อกแถวเดียวกันใน transaction เดียวกัน)
            $wallet->save();

            $history = SpinWheelHistory::create([
                'user_id'     => $user->id,
                'prize_id'    => $prize->id,
                'prize_label' => $prize->label,
                'prize_type'  => $prize->type,
                'prize_value' => $prize->value,
                'is_claimed'  => $claimed,
                'spin_type'   => $spinType,
                'multiplier'  => $multiplierValue,
                'final_value' => $finalValue,
            ]);

            // เงินรางวัลไม่ใช่เงินฝาก: ไม่บวก total_deposit, มีหลักฐานโยงสองทาง (meta.spin_history_id ↔ history.transaction_id)
            if (in_array($prize->type, ['credit', 'bonus'], true) && $finalValue > 0) {
                $isBonus = $prize->type === 'bonus';
                $desc = ($isBonus ? 'วงล้อโบนัส' : 'วงล้อ') . ": {$prize->label} ×" . self::num($multiplierValue) . " (หมุน #{$history->id})";
                $meta = [
                    'type'            => $isBonus ? 'spin_reward' : 'spin_credit',
                    'source'          => 'spin_wheel',
                    'spin_history_id' => $history->id,
                    'spin_type'       => $spinType,
                    'prize_id'        => $prize->id,
                    'prize_label'     => $prize->label,
                    'prize_type'      => $prize->type,
                    'prize_value'     => (float) $prize->value,
                    'multiplier'      => (float) $multiplierValue,
                    'final_value'     => $finalValue,
                ];
                $txn = $isBonus
                    // โบนัสเข้า bonus_balance + PromotionClaim (spin_reward) ติดเทิร์นตาม default_turnover_multiplier เหมือนโบนัสอื่น
                    ? $walletService->addBonus($user, $finalValue, $desc, $meta, null, ['type' => 'spin_reward', 'note' => "วงล้อ หมุน #{$history->id}"])
                    : $walletService->rewardCredit($user, $finalValue, $desc, $meta, 'SPN');
                $history->update(['transaction_id' => $txn->id]);
            }

            return compact('prize', 'multiplierValue', 'finalValue', 'message', 'history');
        });

        $wallet = Wallet::where('user_id', $user->id)->first();
        $freeRemaining = $cfg['free_daily'] ? max(0, $cfg['daily_limit'] - self::todayFreeSpins($user->id)) : 0;

        return response()->json([
            'status' => 'success',
            'data' => [
                'prize'          => $result['prize']->only(['id', 'label', 'type', 'value', 'color', 'icon', 'image_url']),
                'spin_type'      => $spinType,
                'multiplier'     => $result['multiplierValue'],
                'final_value'    => $result['finalValue'],
                'message'        => $result['message'],
                'history'        => $result['history'],
                'ticket_balance' => (int) ($wallet->ticket_balance ?? 0),
                'point_balance'  => (float) ($wallet->point_balance ?? 0),
                'free_remaining' => $freeRemaining,
            ],
        ]);
    }

    /** 12 → "12", 1200 → "1,200", 12.5 → "12.50" */
    private static function num(float $v): string
    {
        return floor($v) == $v ? number_format($v, 0, '.', ',') : number_format($v, 2, '.', ',');
    }

    public function history(Request $request): JsonResponse
    {
        $history = SpinWheelHistory::where('user_id', $request->user()->id)
            ->with('prize')
            ->orderBy('created_at', 'desc')
            ->paginate(20);

        return response()->json(['status' => 'success', 'data' => $history]);
    }

    public function recentWinners(): JsonResponse
    {
        $winners = SpinWheelHistory::with('user:id,username,phone,avatar')
            ->where('prize_type', '!=', 'nothing')
            ->where('final_value', '>', 0)
            ->orderBy('created_at', 'desc')
            ->limit(20)
            ->get()
            ->map(function ($h) {
                $username = $h->user->username ?? 'User';
                $masked = mb_substr($username, 0, 3) . '****';
                $phone = $h->user->phone ?? '';
                $maskedPhone = $phone ? substr($phone, -4) : '';

                return [
                    'id'          => $h->id,
                    'username'    => $masked,
                    'phone_tail'  => $maskedPhone,
                    'prize_label' => $h->prize_label,
                    'prize_type'  => $h->prize_type,
                    'final_value' => (float) $h->final_value,
                    'multiplier'  => (float) $h->multiplier,
                    'image_url'   => $h->prize->image_url ?? null,
                    // same avatar the member sees on the website (/avatars/{id}.webp): picked one, else the site default
                    'avatar_id'   => CustomerAvatar::isValid($h->user->avatar ?? null)
                        ? $h->user->avatar
                        : CustomerAvatar::defaultId((string) ($h->user->username ?? '')),
                    'created_at'  => $h->created_at->diffForHumans(),
                ];
            });

        return response()->json(['status' => 'success', 'data' => $winners]);
    }

    // === ภารกิจรับตั๋ว ===

    public function missions(Request $request, SpinMissionService $missions): JsonResponse
    {
        return response()->json(['status' => 'success', 'data' => $missions->listFor($request->user())]);
    }

    public function claimMission(Request $request, int $id, SpinMissionService $missions): JsonResponse
    {
        $result = $missions->claim($request->user(), $id);

        return response()->json(['status' => 'success', 'data' => $result, 'message' => "ได้รับตั๋ว {$result['tickets']} ใบ!"]);
    }

    /**
     * สุ่มตามน้ำหนัก "โอกาส (%)" จากหลังบ้าน — ตัวที่โอกาส 0 ไม่มีทางออก
     * โอกาสเก็บทศนิยม 2 ตำแหน่ง → แปลงเป็นจำนวนเต็ม (×100) แล้วสุ่มด้วย random_int (CSPRNG) — ไม่มีปัดเศษคลาด
     * ผลรวมไม่จำเป็นต้องเท่ากับ 100: ใช้สัดส่วนของแต่ละตัวต่อผลรวม
     */
    public static function randomByWeight(Collection $items)
    {
        $pool = [];
        $total = 0;
        foreach ($items as $item) {
            $w = (int) round(((float) $item->probability) * 100);
            if ($w > 0) {
                $pool[] = [$item, $w];
                $total += $w;
            }
        }
        if ($total <= 0) {
            return null;
        }

        $r = random_int(1, $total);
        foreach ($pool as [$item, $w]) {
            $r -= $w;
            if ($r <= 0) {
                return $item;
            }
        }

        return $pool[count($pool) - 1][0]; // unreachable
    }
}
