<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\AdminSpinWheelController;
use App\Http\Controllers\Api\SpinWheelController;
use App\Models\Setting;
use App\Models\SpinMission;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Bonus\CreatesMoneySchema;
use Tests\TestCase;

/**
 * วงล้อ: หักสิทธิ์ตามประเภทที่เลือก + ค่าหลังบ้าน, สุ่มตามโอกาส, ตัวคูณ, rollback, หมุนฟรีรายวัน
 * ภารกิจรับตั๋ว: ความคืบหน้า, รับได้รอบละครั้ง, ตั้งค่าจากหลังบ้าน. sqlite in-memory เท่านั้น
 */
class SpinWheelLogicTest extends TestCase
{
    use CreatesMoneySchema;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createMoneySchema();
        Schema::table('users', fn ($t) => $t->timestamp('last_activity_at')->nullable());

        Schema::create('spin_wheel_prizes', function ($t) {
            $t->id();
            $t->string('label');
            $t->string('type');
            $t->decimal('value', 15, 2)->default(0);
            $t->string('color')->default('#7c3aed');
            $t->string('icon')->nullable();
            $t->string('image_url')->nullable();
            $t->unsignedSmallInteger('img_scale')->default(100);
            $t->smallInteger('img_x')->default(0);
            $t->smallInteger('img_y')->default(0);
            $t->smallInteger('img_rotate')->default(0);
            $t->decimal('probability', 5, 2)->default(10);
            $t->integer('sort_order')->default(0);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('spin_wheel_multipliers', function ($t) {
            $t->id();
            $t->string('label');
            $t->decimal('value', 8, 2)->default(1);
            $t->string('color')->default('#facc15');
            $t->decimal('probability', 5, 2)->default(10);
            $t->integer('sort_order')->default(0);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('spin_wheel_history', function ($t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('prize_id');
            $t->string('prize_label');
            $t->string('prize_type');
            $t->decimal('prize_value', 15, 2)->default(0);
            $t->boolean('is_claimed')->default(false);
            $t->string('spin_type')->default('free');
            $t->decimal('multiplier', 8, 2)->default(1);
            $t->decimal('final_value', 15, 2)->default(0);
            $t->unsignedBigInteger('transaction_id')->nullable();
            $t->timestamps();
        });
        Schema::create('game_logs', function ($t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('provider')->nullable();
            $t->string('game_id')->nullable();
            $t->string('game_name')->nullable();
            $t->string('round_id')->nullable();
            $t->string('action');
            $t->decimal('bet_amount', 16, 2)->default(0);
            $t->decimal('win_amount', 16, 2)->default(0);
            $t->decimal('balance_before', 16, 2)->default(0);
            $t->decimal('balance_after', 16, 2)->default(0);
            $t->json('raw_data')->nullable();
            $t->timestamps();
        });
        (include database_path('migrations/2026_11_24_000001_create_spin_missions_tables.php'))->up();

        $this->user = User::create(['username' => 'spinner', 'password' => bcrypt('x'), 'phone' => '0800000001']);
        Wallet::create(['user_id' => $this->user->id]);
        $this->wallet(['ticket_balance' => 5, 'point_balance' => 1000, 'balance' => 0]);
        $this->settings([
            'spin_wheel_enabled' => 'true', 'spin_wheel_condition' => 'deposit_min',
            'spin_free_enabled' => 'false', 'spin_ticket_cost' => '1', 'spin_point_cost' => '500',
        ]);
    }

    private function settings(array $kv): void
    {
        foreach ($kv as $k => $v) {
            Setting::setValue($k, $v);
        }
    }

    private function wallet(array $set = []): Wallet
    {
        if ($set) {
            DB::table('wallets')->where('user_id', $this->user->id)->update($set);
        }

        return Wallet::where('user_id', $this->user->id)->first();
    }

    private function prize(array $attrs): int
    {
        return DB::table('spin_wheel_prizes')->insertGetId($attrs + [
            'label' => 'x', 'type' => 'credit', 'value' => 1, 'probability' => 10,
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function multiplier(float $value, float $prob, bool $active = true): void
    {
        DB::table('spin_wheel_multipliers')->insert([
            'label' => "x$value", 'value' => $value, 'probability' => $prob, 'is_active' => $active,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function spin(string $type)
    {
        return $this->actingAs($this->user, 'sanctum')->postJson('/api/spin-wheel/spin', ['spin_type' => $type]);
    }

    // ---------------- spin ----------------

    public function test_ticket_spin_uses_the_admin_ticket_cost_and_lands_on_the_only_weighted_prize(): void
    {
        $this->settings(['spin_ticket_cost' => '2']);
        $this->prize(['label' => '1 บาท', 'value' => 1, 'probability' => 0]);       // โอกาส 0 → ไม่มีทางออก
        $big = $this->prize(['label' => '100 บาท', 'value' => 100, 'probability' => 5]);

        for ($i = 0; $i < 2; $i++) {
            $this->spin('ticket')->assertOk()->assertJsonPath('data.prize.id', $big)->assertJsonPath('data.final_value', 100);
        }

        $w = $this->wallet();
        $this->assertSame(1, (int) $w->ticket_balance);          // 5 − 2×2
        $this->assertEquals(200, (float) $w->balance);           // เครดิตเข้าจริง
        $this->assertEquals(1000, (float) $w->point_balance);    // เพชรไม่ถูกแตะ
        $this->spin('ticket')->assertStatus(422);                // เหลือ 1 < 2
        $this->assertSame(1, (int) $this->wallet()->ticket_balance);
    }

    public function test_credit_prize_is_not_a_deposit_and_leaves_a_linked_record(): void
    {
        $this->settings(['spin_ticket_cost' => '1']);
        $pid = $this->prize(['label' => '100 บาท', 'type' => 'credit', 'value' => 100]);
        $this->multiplier(2, 10);

        $this->spin('ticket')->assertOk()->assertJsonPath('data.final_value', 200);

        $w = $this->wallet();
        $this->assertEquals(200, (float) $w->balance);
        $this->assertEquals(0, (float) $w->total_deposit);   // ไม่ใช่เงินฝาก
        $this->assertEquals(0, (float) $w->bonus_balance);   // เครดิตถอนได้ ไม่ใช่โบนัส
        $this->assertSame(0, DB::table('promotion_claims')->count()); // ไม่ติดเทิร์น

        $h = DB::table('spin_wheel_history')->first();
        $t = DB::table('transactions')->where('id', $h->transaction_id)->first();
        $this->assertNotNull($t, 'history ต้องชี้ไปที่ transaction');
        $this->assertSame('bonus', $t->type);
        $this->assertStringStartsWith('SPN-', $t->reference_id);
        $this->assertEquals(200, (float) $t->amount);
        $this->assertEquals(0, (float) $t->balance_before);
        $this->assertEquals(200, (float) $t->balance_after);
        $meta = json_decode($t->meta, true);
        $this->assertSame('spin_credit', $meta['type']);
        $this->assertSame('spin_wheel', $meta['source']);
        $this->assertSame($h->id, $meta['spin_history_id']);
        $this->assertSame($pid, $meta['prize_id']);
        $this->assertSame('ticket', $meta['spin_type']);
        $this->assertEquals(100, $meta['prize_value']);
        $this->assertEquals(2, $meta['multiplier']);
        $this->assertStringContainsString("#{$h->id}", $t->description);
        $this->assertSame(0, DB::table('transactions')->where('type', 'deposit')->count());
    }

    public function test_bonus_prize_goes_to_bonus_balance_with_turnover_claim(): void
    {
        $this->settings(['spin_ticket_cost' => '1', 'default_turnover_multiplier' => '3']);
        $this->prize(['label' => 'โบนัส 20', 'type' => 'bonus', 'value' => 20]);

        $this->spin('ticket')->assertOk()->assertJsonPath('data.final_value', 20);

        $w = $this->wallet();
        $this->assertEquals(20, (float) $w->balance);
        $this->assertEquals(20, (float) $w->bonus_balance);
        $this->assertEquals(0, (float) $w->total_deposit);

        $h = DB::table('spin_wheel_history')->first();
        $t = DB::table('transactions')->where('id', $h->transaction_id)->first();
        $this->assertSame('bonus', $t->type);
        $this->assertSame('spin_reward', json_decode($t->meta, true)['type']);
        $this->assertSame($h->id, json_decode($t->meta, true)['spin_history_id']);

        $c = DB::table('promotion_claims')->first();
        $this->assertSame('spin_reward', $c->type);
        $this->assertEquals(20, (float) $c->bonus_amount);
        $this->assertEquals(60, (float) $c->turnover_required);   // 20 × 3
        $this->assertSame('active', $c->status);
        $this->assertStringContainsString("#{$h->id}", $c->note);
    }

    public function test_non_money_prizes_create_no_wallet_transaction(): void
    {
        $this->settings(['spin_ticket_cost' => '1']);
        $this->prize(['label' => 'เพชร 50', 'type' => 'points', 'value' => 50]);

        $this->spin('ticket')->assertOk();

        $this->assertSame(0, DB::table('transactions')->count());
        $this->assertNull(DB::table('spin_wheel_history')->first()->transaction_id);
        $this->assertEquals(0, (float) $this->wallet()->balance);
    }

    public function test_points_spin_deducts_diamonds_not_tickets(): void
    {
        $this->prize(['label' => '10 บาท', 'value' => 10]);

        $this->spin('points')->assertOk()->assertJsonPath('data.point_balance', 500)->assertJsonPath('data.ticket_balance', 5);
        $this->spin('points')->assertOk();
        $this->spin('points')->assertStatus(422);                // 0 < 500

        $w = $this->wallet();
        $this->assertEquals(0, (float) $w->point_balance);
        $this->assertSame(5, (int) $w->ticket_balance);
        $this->assertEquals(20, (float) $w->balance);
    }

    public function test_multiplier_scales_numeric_prizes_and_missing_multipliers_mean_x1(): void
    {
        $this->prize(['label' => '5 บาท', 'value' => 5]);
        $this->multiplier(3, 10);
        $this->multiplier(10, 0);              // โอกาส 0
        $this->multiplier(50, 10, false);      // ปิดอยู่

        $this->spin('ticket')->assertOk()->assertJsonPath('data.multiplier', 3)->assertJsonPath('data.final_value', 15);

        DB::table('spin_wheel_multipliers')->update(['probability' => 0]); // ไม่มีตัวคูณที่ออกได้ → ×1 (เดิม 500 หลังหักตั๋ว)
        $this->spin('ticket')->assertOk()->assertJsonPath('data.multiplier', 1)->assertJsonPath('data.final_value', 5);
        $this->assertEquals(20, (float) $this->wallet()->balance);
    }

    public function test_nothing_physical_tickets_and_diamond_prizes(): void
    {
        $id = $this->prize(['label' => 'เสียใจ', 'type' => 'nothing', 'value' => 99]);
        $this->multiplier(2, 10);
        $this->spin('ticket')->assertOk()->assertJsonPath('data.final_value', 0)->assertJsonPath('data.multiplier', 1);

        DB::table('spin_wheel_prizes')->where('id', $id)->update(['type' => 'free_spin', 'value' => 1]);
        $this->spin('ticket')->assertOk()->assertJsonPath('data.final_value', 2); // 1 ตั๋ว ×2
        $this->assertSame(5 - 2 + 2, (int) $this->wallet()->ticket_balance);

        DB::table('spin_wheel_prizes')->where('id', $id)->update(['type' => 'points', 'value' => 50]);
        $this->spin('ticket')->assertOk()->assertJsonPath('data.final_value', 100);
        $this->assertEquals(1100, (float) $this->wallet()->point_balance);

        DB::table('spin_wheel_prizes')->where('id', $id)->update(['type' => 'physical', 'value' => 0]);
        $this->spin('ticket')->assertOk()->assertJsonPath('data.multiplier', 1);
        $this->assertDatabaseHas('spin_wheel_history', ['prize_type' => 'physical', 'is_claimed' => false]);
        $this->assertEquals(0, (float) $this->wallet()->balance);
    }

    public function test_no_weighted_prize_rejects_without_spending_and_bad_type_is_rejected(): void
    {
        $this->prize(['probability' => 0]);
        $this->spin('ticket')->assertStatus(422);
        $this->spin('hack')->assertStatus(422);
        $this->assertSame(5, (int) $this->wallet()->ticket_balance);
        $this->assertDatabaseCount('spin_wheel_history', 0);
    }

    public function test_disabled_wheel_rejects(): void
    {
        $this->prize([]);
        $this->settings(['spin_wheel_enabled' => 'false']);
        $this->spin('ticket')->assertStatus(422);
        $this->assertSame(5, (int) $this->wallet()->ticket_balance);
    }

    public function test_free_daily_spins_follow_admin_settings(): void
    {
        $this->prize([]);
        $this->spin('free')->assertStatus(422);                  // condition = deposit_min → ไม่มีฟรี

        $this->settings(['spin_wheel_condition' => 'free_daily', 'spin_free_enabled' => 'true', 'spin_wheel_daily_limit' => '2']);
        $this->actingAs($this->user, 'sanctum')->getJson('/api/spin-wheel')
            ->assertOk()->assertJsonPath('data.free_remaining', 2)->assertJsonPath('data.free_daily', true);

        $this->spin('free')->assertOk()->assertJsonPath('data.free_remaining', 1);
        $this->spin('free')->assertOk()->assertJsonPath('data.free_remaining', 0);
        $this->spin('free')->assertStatus(422);
        $this->assertSame(5, (int) $this->wallet()->ticket_balance); // ฟรีไม่หักตั๋ว

        $this->settings(['spin_free_enabled' => 'false']);
        $this->spin('free')->assertStatus(422);
    }

    public function test_index_hides_probabilities_and_reports_costs(): void
    {
        $this->prize(['label' => 'A', 'probability' => 33]);
        $this->settings(['spin_point_cost' => '250']);
        $res = $this->actingAs($this->user, 'sanctum')->getJson('/api/spin-wheel')->assertOk();
        $res->assertJsonPath('data.point_cost', 250)->assertJsonPath('data.ticket_cost', 1)->assertJsonPath('data.ticket_balance', 5);
        $this->assertArrayNotHasKey('probability', $res->json('data.prizes.0'));
    }

    public function test_random_by_weight_follows_the_ratio_and_handles_tiny_weights(): void
    {
        $items = collect([(object) ['id' => 'a', 'probability' => '75.00'], (object) ['id' => 'b', 'probability' => '25'], (object) ['id' => 'z', 'probability' => 0]]);
        $hits = ['a' => 0, 'b' => 0];
        for ($i = 0; $i < 4000; $i++) {
            $hits[SpinWheelController::randomByWeight($items)->id]++;
        }
        $this->assertGreaterThan(2700, $hits['a']);
        $this->assertLessThan(3300, $hits['a']);

        $this->assertSame('t', SpinWheelController::randomByWeight(collect([(object) ['id' => 't', 'probability' => '0.01']]))->id);
        $this->assertNull(SpinWheelController::randomByWeight(collect([(object) ['probability' => 0]])));
        $this->assertNull(SpinWheelController::randomByWeight(collect()));
    }

    // ---------------- missions ----------------

    private function mission(array $attrs): SpinMission
    {
        return SpinMission::create($attrs + ['title' => 'm', 'type' => 'checkin', 'target' => 0, 'reward_tickets' => 1, 'period' => 'daily', 'is_active' => true]);
    }

    public function test_checkin_mission_claims_once_per_day(): void
    {
        $m = $this->mission(['reward_tickets' => 3]);
        $this->mission(['title' => 'off', 'is_active' => false]);

        $list = $this->actingAs($this->user, 'sanctum')->getJson('/api/spin-wheel/missions')->assertOk()->json('data');
        $this->assertCount(1, $list);
        $this->assertTrue($list[0]['claimable']);

        $this->actingAs($this->user, 'sanctum')->postJson("/api/spin-wheel/missions/{$m->id}/claim")
            ->assertOk()->assertJsonPath('data.ticket_balance', 8);
        $this->actingAs($this->user, 'sanctum')->postJson("/api/spin-wheel/missions/{$m->id}/claim")->assertStatus(422);
        $this->assertSame(8, (int) $this->wallet()->ticket_balance);

        $this->travel(1)->days();
        $this->actingAs($this->user, 'sanctum')->postJson("/api/spin-wheel/missions/{$m->id}/claim")->assertOk();
        $this->assertSame(11, (int) $this->wallet()->ticket_balance);
    }

    public function test_deposit_and_bet_missions_need_real_progress(): void
    {
        $dep = $this->mission(['title' => 'ฝาก 500', 'type' => 'deposit_total', 'target' => 500, 'reward_tickets' => 2]);
        $bet = $this->mission(['title' => 'เล่น 1000', 'type' => 'bet_total', 'target' => 1000, 'period' => 'once']);
        $claim = fn ($m) => $this->actingAs($this->user, 'sanctum')->postJson("/api/spin-wheel/missions/{$m->id}/claim");

        $claim($dep)->assertStatus(422);
        DB::table('deposits')->insert(['user_id' => $this->user->id, 'reference_id' => 'D1', 'amount' => 300, 'channel' => 'bank', 'status' => 'approved', 'approved_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('deposits')->insert(['user_id' => $this->user->id, 'reference_id' => 'D2', 'amount' => 900, 'channel' => 'bank', 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
        $claim($dep)->assertStatus(422);                         // 300 (pending ไม่นับ)
        DB::table('deposits')->insert(['user_id' => $this->user->id, 'reference_id' => 'D3', 'amount' => 200, 'channel' => 'bank', 'status' => 'auto_approved', 'approved_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $claim($dep)->assertOk();

        DB::table('game_logs')->insert(['user_id' => $this->user->id, 'action' => 'bet', 'bet_amount' => 999, 'created_at' => now(), 'updated_at' => now()]);
        $row = collect($this->actingAs($this->user, 'sanctum')->getJson('/api/spin-wheel/missions')->json('data'))->firstWhere('id', $bet->id);
        $this->assertEquals(999, $row['progress']);
        $this->assertFalse($row['claimable']);
        DB::table('game_logs')->insert(['user_id' => $this->user->id, 'action' => 'bet', 'bet_amount' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $claim($bet)->assertOk();

        $this->travel(1)->days();
        $claim($bet)->assertStatus(422);                         // once = ครั้งเดียวตลอด
        $this->assertSame(5 + 2 + 1, (int) $this->wallet()->ticket_balance);
    }

    public function test_admin_mission_crud_validates_targets(): void
    {
        $admin = new AdminSpinWheelController();

        try {
            $admin->storeMission(Request::create('/', 'POST', ['title' => 'ฝาก', 'type' => 'deposit_total', 'target' => 0, 'reward_tickets' => 1, 'period' => 'daily']));
            $this->fail('target 0 must be rejected');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('target', $e->errors());
        }

        $id = $admin->storeMission(Request::create('/', 'POST', ['title' => 'เช็คอิน', 'type' => 'checkin', 'reward_tickets' => 2, 'period' => 'daily']))->getData(true)['data']['id'];
        $admin->updateMission(Request::create('/', 'PUT', ['title' => 'เช็คอินรายวัน', 'reward_tickets' => 4, 'is_active' => false]), $id);
        $this->assertDatabaseHas('spin_missions', ['id' => $id, 'title' => 'เช็คอินรายวัน', 'reward_tickets' => 4, 'is_active' => false]);

        $this->assertCount(1, $admin->missions()->getData(true)['data']);
        $admin->destroyMission($id);
        $this->assertDatabaseCount('spin_missions', 0);
    }
}
