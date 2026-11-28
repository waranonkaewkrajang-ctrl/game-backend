<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// หลักฐานการจ่ายเงินรางวัลวงล้อ: ผูกประวัติการหมุนกับ transaction ที่เงินเข้ากระเป๋า
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('spin_wheel_history', function (Blueprint $table) {
            $table->unsignedBigInteger('transaction_id')->nullable()->after('final_value')->index();
        });
    }

    public function down(): void
    {
        Schema::table('spin_wheel_history', function (Blueprint $table) {
            $table->dropIndex(['transaction_id']);
            $table->dropColumn('transaction_id');
        });
    }
};
