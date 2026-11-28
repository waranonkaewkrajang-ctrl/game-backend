<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ภารกิจรับตั๋ววงล้อ (ตั้งค่าได้จากหลังบ้าน)
 * - spin_missions        : ภารกิจที่แอดมินสร้าง (ประเภท, เป้าหมาย, ตั๋วที่ได้, รายวัน/ครั้งเดียว)
 * - spin_mission_claims  : การรับรางวัลของลูกค้า — unique(mission, user, period) กันรับซ้ำในรอบเดียวกัน
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('spin_missions', function (Blueprint $table) {
            $table->id();
            $table->string('title', 80);
            $table->string('description', 200)->nullable();
            $table->string('type', 30);                         // checkin | deposit_total | deposit_count | bet_total
            $table->decimal('target', 16, 2)->default(0);       // เป้าหมาย (บาท หรือ จำนวนครั้ง)
            $table->unsignedInteger('reward_tickets')->default(1);
            $table->string('period', 10)->default('daily');     // daily | once
            $table->boolean('is_active')->default(true);
            $table->integer('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('spin_mission_claims', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mission_id')->constrained('spin_missions')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('period_key', 20);                   // 'YYYY-MM-DD' (daily) | 'once'
            $table->unsignedInteger('tickets');
            $table->timestamps();

            $table->unique(['mission_id', 'user_id', 'period_key'], 'spin_mission_claims_unique');
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('spin_mission_claims');
        Schema::dropIfExists('spin_missions');
    }
};
