<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// adjustBets writes action='adjust', which the enum did not allow ("Data truncated for column 'action'"),
// so every adjust record failed. Appending a value to the end of an ENUM is a metadata-only change in
// MySQL 8 (ALGORITHM=INSTANT): no table copy, no lock on the 5M-row table. INSTANT makes MySQL refuse
// instead of silently copying the table if that ever stops being true.
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE game_logs MODIFY action ENUM('bet','win','refund','bonus','adjust') COLLATE utf8mb4_unicode_ci NOT NULL, ALGORITHM=INSTANT");
    }

    public function down(): void
    {
        // only safe while no row uses 'adjust'
        if (DB::table('game_logs')->where('action', 'adjust')->exists()) {
            throw new RuntimeException("game_logs has action='adjust' rows; keep the enum value");
        }
        DB::statement("ALTER TABLE game_logs MODIFY action ENUM('bet','win','refund','bonus') COLLATE utf8mb4_unicode_ci NOT NULL");
    }
};
