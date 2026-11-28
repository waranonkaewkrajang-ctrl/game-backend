<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\WalletController;
use App\Http\Controllers\Api\DepositController;
use App\Http\Controllers\Api\WithdrawalController;
use App\Http\Controllers\Api\GameController;
use App\Http\Controllers\Api\PromotionController;
use App\Http\Controllers\Admin\AdminAuthController;
use App\Http\Controllers\Admin\AdminDashboardController;
use App\Http\Controllers\Admin\AdminUserController;
use App\Http\Controllers\Admin\AdminDepositController;
use App\Http\Controllers\Admin\AdminWithdrawalController;
use App\Http\Controllers\Admin\AdminPromotionController;
use App\Http\Controllers\Admin\AdminReportController;
use App\Http\Controllers\Api\BannerController;

// API สำหรับฝั่งลูกค้า (ไม่ต้องล็อคอินแอดมินก็ดึงได้)
Route::get('/banners', [BannerController::class, 'index']);
Route::get('/popups', [\App\Http\Controllers\Api\PopupController::class, 'index']);
Route::get('/site/theme', [\App\Http\Controllers\Admin\AdminThemeController::class, 'publicShow']);

// API ให้ระบบ LINE Chat ดึงข้อมูลสมาชิก (ตรวจสิทธิ์ด้วย token ใน body)
Route::post('/member-info', \App\Http\Controllers\Api\MemberInfoController::class);


// กิจกรรมหน้าเว็บลูกค้า
Route::get('/activities', [\App\Http\Controllers\Api\ActivityController::class, 'index']);
Route::post('/activities/{id}/click', [\App\Http\Controllers\Api\ActivityController::class, 'click']);

Route::get('/maintenance/check', function () {
    $mode = \App\Models\Setting::where('key', 'maintenance_mode')->value('value');
    return response()->json(['maintenance' => $mode === 'true']);
});

// =====================================================
//  PUBLIC ROUTES
// =====================================================
Route::prefix('auth')->group(function () {
    Route::post('/register',   [AuthController::class, 'register']);
    Route::post('/login',      [AuthController::class, 'login']);
    Route::post('/verify-2fa', [AuthController::class, 'verifyTwoFactor']);
});

// =====================================================
//  TRUEWALLET WEBHOOK
// =====================================================
Route::post('/truewallet/webhook', [\App\Http\Controllers\Api\TrueWalletWebhookController::class, 'webhook'])->middleware('truewallet.sig');


// =====================================================
//  GAME CALLBACK (ค่ายเกม AMB เรียกมา — Seamless Wallet)
// =====================================================
Route::prefix('game/callback')->middleware('amb.ip')->group(function () {
    Route::post('/checkBalance', [GameController::class, 'getBalance']);
    Route::post('/placeBets',    [GameController::class, 'bet']);
    Route::post('/settleBets',   [GameController::class, 'win']);
    Route::post('/winRewards',   [GameController::class, 'winRewards']);
    Route::post('/cancelBets',   [GameController::class, 'cancelBets']);
    Route::post('/adjustBets',   [GameController::class, 'adjustBets']);
});


Route::get('/contact-links', function () {
    $line = \App\Models\Setting::where('key', 'line_url')->value('value') ?? '#';
    $telegram = \App\Models\Setting::where('key', 'telegram_url')->value('value') ?? '#';
    return response()->json(['line' => $line, 'telegram' => $telegram]);
});

// =====================================================
//  USER ROUTES (ต้อง login)
// =====================================================
Route::middleware(['auth:sanctum', \App\Http\Middleware\TrackMemberActivity::class])->group(function () {

    // 🆕 ความยินยอมรับข่าวสาร (CRM) — การเปลี่ยนแปลงถูกส่งผ่าน outbox
    Route::get('/member/marketing-consent', [\App\Http\Controllers\Api\MarketingConsentController::class, 'show']);
    Route::put('/member/marketing-consent', [\App\Http\Controllers\Api\MarketingConsentController::class, 'update']);

    // Auth & 2FA
    Route::post('/auth/logout',      [AuthController::class, 'logout']);
    Route::get('/auth/me',           [AuthController::class, 'me']);
    // avatar picked on the website's profile page (เดิมเก็บแค่ใน localStorage ของเบราว์เซอร์)
    Route::put('/member/avatar', [\App\Http\Controllers\Api\MemberAvatarController::class, 'update'])->middleware('throttle:20,1');
    Route::post('/auth/2fa/enable',  [AuthController::class, 'enableTwoFactor']);
    Route::post('/auth/2fa/confirm', [AuthController::class, 'confirmTwoFactor']);
    Route::post('/auth/2fa/disable', [AuthController::class, 'disableTwoFactor']);

    // คำขอเปลี่ยนบัญชีธนาคาร (ลูกค้า)
    Route::post('/bank-change', function (\Illuminate\Http\Request $request) {
        $data = $request->validate([
            'new_bank_code'    => 'required|string|max:20',
            'new_bank_account' => 'required|string|max:30',
            'new_bank_name'    => 'required|string|max:100',
        ]);
        $user = $request->user();
        $pending = \App\Models\BankChangeRequest::where('user_id', $user->id)->where('status', 'pending')->exists();
        if ($pending) {
            return response()->json(['status' => 'error', 'message' => 'คุณมีคำขอที่รอตรวจสอบอยู่แล้ว'], 400);
        }
        \App\Models\BankChangeRequest::create([
            'user_id'          => $user->id,
            'old_bank_code'    => $user->bank_code,
            'old_bank_account' => $user->bank_account,
            'old_bank_name'    => $user->bank_name,
            'new_bank_code'    => $data['new_bank_code'],
            'new_bank_account' => $data['new_bank_account'],
            'new_bank_name'    => $data['new_bank_name'],
            'status'           => 'pending',
        ]);
        // ยิง event real-time ให้แอดมิน
        $pendingCount = \App\Models\BankChangeRequest::where('status', 'pending')->count();
        event(new \App\Events\BankChangeRequested($pendingCount));
        return response()->json(['status' => 'success', 'message' => 'ส่งคำขอเปลี่ยนบัญชีสำเร็จ รอแอดมินตรวจสอบ']);
    });

    Route::get('/bank-change/status', function (\Illuminate\Http\Request $request) {
        $req = \App\Models\BankChangeRequest::where('user_id', $request->user()->id)->latest()->first();
        return response()->json(['status' => 'success', 'data' => $req]);
    });

    // Wallet
    Route::get('/wallet/balance',      [WalletController::class, 'balance']);
    Route::get('/wallet/transactions', [WalletController::class, 'transactions']);

    // Deposit
    Route::post('/deposits',          [DepositController::class, 'store']);
    Route::get('/deposits',           [DepositController::class, 'index']);
    Route::get('/deposits/available-channels', [DepositController::class, 'availableChannels']);
    Route::get('/deposits/{deposit}', [DepositController::class, 'show']);
    
    
    // Withdrawal
    Route::post('/withdrawals',              [WithdrawalController::class, 'store']);
    Route::get('/withdrawals',               [WithdrawalController::class, 'index']);
    Route::get('/withdrawals/{withdrawal}',  [WithdrawalController::class, 'show']);

    Route::get('/turnover/status', [\App\Http\Controllers\Api\TurnoverController::class, 'status']);

    // วงล้อ
    Route::get('/spin-wheel',         [\App\Http\Controllers\Api\SpinWheelController::class, 'index']);
    Route::post('/spin-wheel/spin',   [\App\Http\Controllers\Api\SpinWheelController::class, 'spin']);
    Route::get('/spin-wheel/history', [\App\Http\Controllers\Api\SpinWheelController::class, 'history']);
    Route::get('/spin-wheel/recent-winners', [\App\Http\Controllers\Api\SpinWheelController::class, 'recentWinners']);
    Route::get('/spin-wheel/missions',  [\App\Http\Controllers\Api\SpinWheelController::class, 'missions']);
    Route::post('/spin-wheel/missions/{id}/claim', [\App\Http\Controllers\Api\SpinWheelController::class, 'claimMission'])->whereNumber('id')->middleware('throttle:30,1');

    // Promotions
    Route::get('/promotions',                        [PromotionController::class, 'index']);
    Route::get('/promotions/{promotion}',            [PromotionController::class, 'show']);
    Route::post('/promotions/{promotion}/claim',     [PromotionController::class, 'claim']);

    // Game
    Route::get('/games/products', function () {
        $products = \App\Models\Game::where('is_active', true)
            ->select('product_id')
            ->distinct()
            ->pluck('product_id');
        return response()->json(['status' => 'success', 'data' => $products]);
    });

    Route::get('/games', function (\Illuminate\Http\Request $request) {
        $query = \App\Models\Game::where('is_active', true);
        if ($request->filled('productId')) {
            $query->where('product_id', $request->productId);
        }
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('game_name', 'like', "%{$search}%")
                  ->orWhere('game_name_th', 'like', "%{$search}%");
            });
        }
        return response()->json([
            'status' => 'success',
'data'   => $request->filled('productId') 
    ? $query->orderBy('rank')->get() 
    : $query->orderBy('rank')->get()->unique(function ($g) { return $g->product_id . '|' . $g->category . '|' . $g->type; })->values(),
        ]);
    });

    Route::post('/games/launch',      [GameController::class, 'launchGame']);
    Route::get('/games/recently-played', [GameController::class, 'recentlyPlayed']); 
    Route::get('/games/history',      [GameController::class, 'history']);
    Route::get('/games/product-images', [\App\Http\Controllers\Admin\AdminGameController::class, 'getProductImages']);

    // === Rewards (ยอดเสีย + แนะนำเพื่อน) ===
    Route::get('/rewards/summary', [\App\Http\Controllers\Api\RewardController::class, 'summary']);
    Route::post('/rewards/claim/cashback', [\App\Http\Controllers\Api\RewardController::class, 'claimCashback']);
    Route::post('/rewards/claim/referral', [\App\Http\Controllers\Api\RewardController::class, 'claimReferral']);
    Route::get('/rewards/history', [\App\Http\Controllers\Api\RewardController::class, 'history']);
    Route::get('/rewards/referral/friends', [\App\Http\Controllers\Api\RewardController::class, 'referralFriends']);

    // === User Rank ===
    Route::get('/user/rank', function (\Illuminate\Http\Request $request) {
        $user = $request->user();
        
        $totalDeposit = (float) \App\Models\Deposit::where('user_id', $user->id)
            ->where('status', 'approved')
            ->sum('amount');

        $ranks = json_decode(\App\Models\Setting::getValue('ranks', '[]'), true) ?: [];
        
        usort($ranks, fn($a, $b) => ($b['min_deposit'] ?? 0) - ($a['min_deposit'] ?? 0));

        $currentRank = null;
        $nextRank = null;

        foreach ($ranks as $rank) {
            if ($totalDeposit >= ($rank['min_deposit'] ?? 0)) {
                $currentRank = $rank;
                break;
            }
        }

        if ($currentRank) {
            $ranks2 = json_decode(\App\Models\Setting::getValue('ranks', '[]'), true) ?: [];
            usort($ranks2, fn($a, $b) => ($a['min_deposit'] ?? 0) - ($b['min_deposit'] ?? 0));
            foreach ($ranks2 as $r) {
                if (($r['min_deposit'] ?? 0) > ($currentRank['min_deposit'] ?? 0)) {
                    $nextRank = $r;
                    break;
                }
            }
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'total_deposit' => $totalDeposit,
                'current_rank' => $currentRank,
                'next_rank' => $nextRank,
                'progress' => $nextRank
                    ? min(100, round(($totalDeposit / ($nextRank['min_deposit'] ?? 1)) * 100, 1))
                    : 100,
            ],
        ]);
    });


    
    // === Finance Settings (ลูกค้าดึงค่าตั้งการเงิน) ===
    Route::get('/finance/settings', function () {
        $keys = ['min_deposit', 'max_deposit', 'min_withdraw', 'max_withdraw', 'deposit_banks', 'deposit_channels', 'deposit_amounts', 'truewallet_accounts'];
        $settings = \App\Models\Setting::whereIn('key', $keys)->pluck('value', 'key');

        $banks = json_decode($settings['deposit_banks'] ?? '[]', true) ?: [];
        $channels = json_decode($settings['deposit_channels'] ?? '["bank_transfer","promptpay","truewallet"]', true) ?: ['bank_transfer', 'promptpay', 'truewallet'];
        $amounts = json_decode($settings['deposit_amounts'] ?? '[100,300,500,1000,5000]', true) ?: [100, 300, 500, 1000, 5000];

        $activeBanks = array_values(array_filter($banks, fn($b) => $b['is_active'] ?? false));

        return response()->json([
            'status' => 'success',
            'data' => [
                'min_deposit'  => (float) ($settings['min_deposit'] ?? 100),
                'max_deposit'  => (float) ($settings['max_deposit'] ?? 200000),
                'min_withdraw' => (float) ($settings['min_withdraw'] ?? 300),
                'max_withdraw' => (float) ($settings['max_withdraw'] ?? 200000),
                'banks'        => $activeBanks,
                'channels'     => $channels,
                'amounts'      => $amounts,
                'truewallet_accounts' => json_decode($settings['truewallet_accounts'] ?? '[]', true) ?: [],
                'ranks' => json_decode(\App\Models\Setting::getValue('ranks', '[]'), true) ?: [],
                // ปิดปรับปรุงถอนเงิน: {enabled, title, message} — popup on the customer withdraw button
                'withdraw_maintenance' => \App\Support\WithdrawMaintenance::state(),
            ],
        ]);
    });
});

// =====================================================
//  ADMIN ROUTES
// =====================================================
Route::prefix('admin')->group(function () {

    Route::post('/login',      [AdminAuthController::class, 'login']);
    Route::post('/verify-2fa', [AdminAuthController::class, 'verifyTwoFactor']);

    Route::middleware(['auth:sanctum', 'admin'])->group(function () {

        // Auth & 2FA
        Route::post('/logout',      [AdminAuthController::class, 'logout']);
        Route::get('/me',           [AdminAuthController::class, 'me']);
        Route::post('/2fa/enable',  [AdminAuthController::class, 'enableTwoFactor']);
        Route::post('/2fa/confirm', [AdminAuthController::class, 'confirmTwoFactor']);

        // Dashboard
        Route::get('/dashboard', [AdminDashboardController::class, 'index']);

        // Marketing (การตลาด)
        Route::get('/marketing/users',  [\App\Http\Controllers\Admin\AdminMarketingController::class, 'users']);
        Route::get('/marketing/export', [\App\Http\Controllers\Admin\AdminMarketingController::class, 'export']);

        // Bank Statements
        Route::get('/bank-statements',         [\App\Http\Controllers\Admin\AdminBankStatementController::class, 'index']);
        Route::get('/bank-statements/summary', [\App\Http\Controllers\Admin\AdminBankStatementController::class, 'summary']);

        // 🟢 นำ Route แบนเนอร์มาวางไว้ตรงนี้ครับ 🟢
        Route::get('/banners', [BannerController::class, 'adminIndex']);
        Route::post('/banners/upload-image', [BannerController::class, 'uploadImage']);
        Route::post('/banners', [BannerController::class, 'store']);
        Route::delete('/banners/{id}', [BannerController::class, 'destroy']);

        // Unmatched Deposits (ยอดค้าง)
        Route::get('/unmatched-deposits', [\App\Http\Controllers\Admin\AdminUnmatchedDepositController::class, 'index']);
        Route::post('/unmatched-deposits', [\App\Http\Controllers\Admin\AdminUnmatchedDepositController::class, 'store']);
        Route::post('/unmatched-deposits/{unmatchedDeposit}/approve', [\App\Http\Controllers\Admin\AdminUnmatchedDepositController::class, 'approve']);
        Route::post('/unmatched-deposits/{unmatchedDeposit}/reject', [\App\Http\Controllers\Admin\AdminUnmatchedDepositController::class, 'reject']);

        // Bank incoming (เงินเข้าจาก bot LINE ธนาคาร — กันซ้ำ + จับคู่ฝั่งเซิร์ฟเวอร์)
        Route::post('/bank-incoming',        [\App\Http\Controllers\Admin\AdminBankIncomingController::class, 'ingest']);
        Route::get('/bank-incoming',         [\App\Http\Controllers\Admin\AdminBankIncomingController::class, 'index']);
        Route::get('/bank-incoming/status',  [\App\Http\Controllers\Admin\AdminBankIncomingController::class, 'status']);
        Route::post('/bank-incoming/resume', [\App\Http\Controllers\Admin\AdminBankIncomingController::class, 'resume']);

        // เพิ่ม Route สำหรับจัดการแอดมิน
        Route::get('/admins', [AdminUserController::class, 'getAdmins']); // ดูรายชื่อแอดมิน
        Route::post('/admins', [AdminUserController::class, 'storeAdmin']); // เพิ่มแอดมิน
        Route::put('/admins/{id}', [AdminUserController::class, 'updateAdmin']); // แก้ไขแอดมิน

        // คำขอเปลี่ยนบัญชีธนาคาร (แอดมิน)
        Route::get('/bank-changes', function (\Illuminate\Http\Request $request) {
            $query = \App\Models\BankChangeRequest::with('user:id,username,full_name,phone')
                ->orderBy('created_at', 'desc');
            if ($request->filled('status')) {
                $query->where('status', $request->status);
            }
            return response()->json($query->paginate(20));
        });

        Route::post('/bank-changes/{id}/approve', function (\Illuminate\Http\Request $request, $id) {
            $req = \App\Models\BankChangeRequest::findOrFail($id);
            if ($req->status !== 'pending') {
                return response()->json(['status' => 'error', 'message' => 'คำขอนี้ถูกดำเนินการแล้ว'], 400);
            }
            \App\Models\User::where('id', $req->user_id)->update([
                'bank_code'    => $req->new_bank_code,
                'bank_account' => $req->new_bank_account,
                'bank_name'    => $req->new_bank_name,
            ]);
            $req->update([
                'status'      => 'approved',
                'reviewed_by' => $request->user()->id,
                'reviewed_at' => now(),
                'admin_note'  => $request->input('note'),
            ]);
            return response()->json(['status' => 'success', 'message' => 'อนุมัติเปลี่ยนบัญชีสำเร็จ']);
        });

        Route::post('/bank-changes/{id}/reject', function (\Illuminate\Http\Request $request, $id) {
            $req = \App\Models\BankChangeRequest::findOrFail($id);
            if ($req->status !== 'pending') {
                return response()->json(['status' => 'error', 'message' => 'คำขอนี้ถูกดำเนินการแล้ว'], 400);
            }
            $req->update([
                'status'      => 'rejected',
                'reviewed_by' => $request->user()->id,
                'reviewed_at' => now(),
                'admin_note'  => $request->input('note', 'ข้อมูลไม่ตรงกับที่สมัคร'),
            ]);
            return response()->json(['status' => 'success', 'message' => 'ปฏิเสธคำขอแล้ว']);
        });

        // Users
        Route::post('/users',               [AdminUserController::class, 'store']); 
        Route::get('/users',                [AdminUserController::class, 'index']);
        Route::get('/users/{user}',         [AdminUserController::class, 'show']);
        Route::put('/users/{user}',         [AdminUserController::class, 'update']);
        Route::post('/users/{user}/adjust', [AdminUserController::class, 'adjustBalance']);
        Route::post('/users/{user}/adjust-tickets', [AdminUserController::class, 'adjustTickets']);
        Route::post('/users/{user}/adjust-points', [AdminUserController::class, 'adjustPoints']);
        
        Route::post('/users/{user}/adjust', [AdminUserController::class, 'adjustBalance']);
        Route::post('/users/{user}/adjust-tickets', [AdminUserController::class, 'adjustTickets']);
        Route::post('/users/{user}/adjust-points', [AdminUserController::class, 'adjustPoints']);
        Route::post('/users/{user}/bonus', [AdminUserController::class, 'giveBonus']);  // 🆕 ให้เครดิตฟรี

        Route::post('/users/{user}/reset-password', function (\Illuminate\Http\Request $request, \App\Models\User $user) {
            $data = $request->validate(['password' => 'required|string|min:6|max:50']);
            $user->update(['password' => \Illuminate\Support\Facades\Hash::make($data['password'])]);
            return response()->json(['status' => 'success', 'message' => 'รีเซ็ตรหัสผ่านสำเร็จ']);
        });

         // Turnover (เทิร์นโอเวอร์)
        Route::get('/users/{user}/turnover', [\App\Http\Controllers\Admin\AdminUserController::class, 'turnover']);
        Route::post('/users/{user}/turnover/{claim}/cancel', [\App\Http\Controllers\Admin\AdminUserController::class, 'cancelTurnover']);
        Route::get('/users/{user}/top-games', [\App\Http\Controllers\Admin\AdminUserController::class, 'topGames']);
        Route::get('/users/{user}/play-heatmap', [\App\Http\Controllers\Admin\AdminUserController::class, 'playHeatmap']);

        // Transactions
        Route::get('/transactions', function (\Illuminate\Http\Request $request) {
            $query = \DB::table('transactions')
                ->join('users', 'transactions.user_id', '=', 'users.id')
                ->leftJoin('admins', 'transactions.processed_by', '=', 'admins.id')
                ->select('transactions.*', 'users.username', 'users.phone', 'admins.name as admin_name')
                ->orderBy('transactions.created_at', 'desc');
            if ($request->filled('type')) {
                $query->where('transactions.type', $request->type);
            }
            if ($request->filled('search')) {
                $s = $request->search;
                $query->where(function ($q) use ($s) {
                    $q->where('users.username', 'like', "%{$s}%")
                      ->orWhere('users.phone', 'like', "%{$s}%")
                      ->orWhere('transactions.reference_id', 'like', "%{$s}%");
                });
            }
            return response()->json([
                'status' => 'success',
                'data' => $query->paginate(min((int) $request->input('per_page', 20), 1000)),
            ]);
        });

        // Deposits

        // Deposits
        Route::get('/deposits',                    [AdminDepositController::class, 'index']);
        Route::post('/deposits/{deposit}/approve', [AdminDepositController::class, 'approve']);
        Route::post('/deposits/{deposit}/reject',  [AdminDepositController::class, 'reject']);

        // Withdrawals
        Route::get('/withdrawals',                       [AdminWithdrawalController::class, 'index']);
        Route::post('/withdrawals/{withdrawal}/approve', [AdminWithdrawalController::class, 'approve']);
        Route::post('/withdrawals/{withdrawal}/reject',  [AdminWithdrawalController::class, 'reject']);
        Route::post('/withdrawals/{withdrawal}/lock',   [AdminWithdrawalController::class, 'lock']);
        Route::post('/withdrawals/{withdrawal}/unlock', [AdminWithdrawalController::class, 'unlock']);

        // Promotions
        Route::apiResource('/promotions', AdminPromotionController::class);
        Route::post('/promotions/upload-image', [AdminPromotionController::class, 'uploadImage']);

        // Reports
        Route::get('/reports/daily',   [AdminReportController::class, 'daily']);
        Route::get('/reports/monthly', [AdminReportController::class, 'monthly']);
        Route::get('/reports/profit',  [AdminReportController::class, 'profitLoss']);

        // Settings
        Route::get('/settings', function () {
            return response()->json(\App\Models\Setting::pluck('value', 'key'));
        });
        Route::post('/settings', function (\Illuminate\Http\Request $request) {
            foreach ($request->all() as $key => $value) {
                \App\Models\Setting::updateOrCreate(['key' => $key], ['value' => $value]);
            }
            return response()->json(['message' => 'success']);
        });

        Route::post('/settings/telegram-test', function (\Illuminate\Http\Request $request) {
            $service = new \App\Services\TelegramService();
            $result = $service->sendTest($request->bot_token, $request->chat_id);
            if ($result) {
                return response()->json(['status' => 'success', 'message' => 'ส่งสำเร็จ']);
            }
            return response()->json(['status' => 'error', 'message' => 'ส่งไม่สำเร็จ เช็ค Token กับ Chat ID'], 400);
        });

        Route::post('/settings/telegram-fetch-chats', function (\Illuminate\Http\Request $request) {
            $token = $request->input('bot_token') ?: \App\Models\Setting::getValue('telegram_bot_token');
            if (!$token) {
                return response()->json(['status' => 'error', 'message' => 'กรุณาใส่ Bot Token ก่อน'], 400);
            }
            return response()->json(app(\App\Services\TelegramService::class)->fetchChatIds($token));
        });

        // Game (Admin) — AMB Seamless
        Route::get('/games/agent-credit', [GameController::class, 'agentCredit']);
        Route::get('/games/bet-records',  [GameController::class, 'betRecords']);

        // Referrals (ระบบแนะนำเพื่อน)
        Route::get('/referrals', [\App\Http\Controllers\Internal\InternalAdminController::class, 'referrals']);

                // อัปโหลดรูปแรงค์
        Route::post('/ranks/upload-image', [\App\Http\Controllers\Admin\AdminRankController::class, 'uploadImage']);

                // รายการค่าย/เกม สำหรับตั้งค่าโปรโมชัน
        Route::get('/game-catalog/providers',     [\App\Http\Controllers\Admin\AdminGameCatalogController::class, 'providers']);
        Route::get('/game-catalog/games',         [\App\Http\Controllers\Admin\AdminGameCatalogController::class, 'games']);
        Route::post('/game-catalog/games-by-keys',[\App\Http\Controllers\Admin\AdminGameCatalogController::class, 'gamesByKeys']);

        // เดิมพันค้าง (อ่านอย่างเดียว)
        Route::get('/users/{id}/stuck-bets', [\App\Http\Controllers\Admin\AdminStuckBetController::class, 'byUser']);

                // กิจกรรม (Activities)
        Route::get('/activities',              [\App\Http\Controllers\Admin\AdminActivityController::class, 'index']);
        Route::post('/activities',             [\App\Http\Controllers\Admin\AdminActivityController::class, 'store']);
        Route::post('/activities/upload-image',[\App\Http\Controllers\Admin\AdminActivityController::class, 'uploadImage']);
        Route::post('/activities/reorder',     [\App\Http\Controllers\Admin\AdminActivityController::class, 'reorder']);
        Route::put('/activities/{id}',         [\App\Http\Controllers\Admin\AdminActivityController::class, 'update']);
        Route::post('/activities/{id}/toggle', [\App\Http\Controllers\Admin\AdminActivityController::class, 'toggle']);
        Route::delete('/activities/{id}',      [\App\Http\Controllers\Admin\AdminActivityController::class, 'destroy']);

                // API Tokens (ให้ระบบภายนอกเรียก)
        Route::get('/api-tokens',          [\App\Http\Controllers\Admin\AdminApiTokenController::class, 'index']);
        Route::post('/api-tokens',         [\App\Http\Controllers\Admin\AdminApiTokenController::class, 'store']);
        Route::put('/api-tokens/{id}',     [\App\Http\Controllers\Admin\AdminApiTokenController::class, 'update']);
        Route::delete('/api-tokens/{id}',  [\App\Http\Controllers\Admin\AdminApiTokenController::class, 'destroy']);
        Route::get('/api-tokens/logs/all', [\App\Http\Controllers\Admin\AdminApiTokenController::class, 'logs']);

        // Top bar (ลูกค้าออนไลน์ / พนักงานออนไลน์ / เครดิต)
        Route::get('/topbar', [\App\Http\Controllers\Admin\AdminTopbarController::class, 'index']);

        // Theme (ธีมหน้าเว็บลูกค้า)
        Route::get('/theme', [\App\Http\Controllers\Admin\AdminThemeController::class, 'show']);
        Route::put('/theme', [\App\Http\Controllers\Admin\AdminThemeController::class, 'update']);

        // Rewards (ยอดเสีย / ค่าแนะนำ)
        Route::get('/rewards/summary', [\App\Http\Controllers\Admin\AdminRewardController::class, 'summary']);
        Route::get('/rewards/by-user', [\App\Http\Controllers\Admin\AdminRewardController::class, 'byUser']);
        Route::get('/rewards/{id}',    [\App\Http\Controllers\Admin\AdminRewardController::class, 'show']);
        Route::get('/rewards',         [\App\Http\Controllers\Admin\AdminRewardController::class, 'index']);

        // Game Logs (ประวัติเดิมพัน)
        Route::get('/game-logs', function (\Illuminate\Http\Request $request) {
            $query = \App\Models\GameLog::with('user')->orderBy('created_at', 'desc');
            if ($request->filled('search')) {
                $search = $request->search;
                $query->where('game_name', 'like', "%{$search}%")
                      ->orWhere('round_id', 'like', "%{$search}%")
                      ->orWhereHas('user', function ($u) use ($search) {
                          $u->where('username', 'like', "%{$search}%");
                      });
            }
            return response()->json(['data' => $query->paginate(50)]);
        });

        // IP Check (ตรวจสอบ IP)
        Route::get('/ip-check', function (\Illuminate\Http\Request $request) {
            $query = \App\Models\User::whereNotNull('last_login_ip')->orderBy('last_login_at', 'desc');
            if ($request->filled('search')) {
                $search = $request->search;
                $query->where('username', 'like', "%{$search}%")
                      ->orWhere('last_login_ip', 'like', "%{$search}%");
            }
            return response()->json(['data' => $query->paginate(50)]);
        });

        // TrueWallet เดินบัญชี
        Route::get('/truewallet/transactions', [\App\Http\Controllers\Admin\AdminTruewalletController::class, 'index']);
        Route::get('/truewallet/summary',      [\App\Http\Controllers\Admin\AdminTruewalletController::class, 'summary']);
        Route::get('/truewallet/unmatched',     [\App\Http\Controllers\Admin\AdminTruewalletController::class, 'unmatched']);
        Route::post('/truewallet/{id}/match',   [\App\Http\Controllers\Admin\AdminTruewalletController::class, 'match']);
        Route::post('/truewallet/{id}/ignore',  [\App\Http\Controllers\Admin\AdminTruewalletController::class, 'ignore']);

        // วงล้อ (Admin)
        Route::get('/spin-wheel/prizes',           [\App\Http\Controllers\Admin\AdminSpinWheelController::class, 'prizes']);
        Route::post('/spin-wheel/prizes',          [\App\Http\Controllers\Admin\AdminSpinWheelController::class, 'storePrize']);
        Route::put('/spin-wheel/prizes/{id}',      [\App\Http\Controllers\Admin\AdminSpinWheelController::class, 'updatePrize']);
        Route::delete('/spin-wheel/prizes/{id}',   [\App\Http\Controllers\Admin\AdminSpinWheelController::class, 'destroyPrize']);
        Route::post('/spin-wheel/upload-image',    [\App\Http\Controllers\Admin\AdminSpinWheelController::class, 'uploadImage']);
        Route::get('/spin-wheel/settings',         [\App\Http\Controllers\Admin\AdminSpinWheelController::class, 'settings']);
        Route::post('/spin-wheel/settings',        [\App\Http\Controllers\Admin\AdminSpinWheelController::class, 'updateSettings']);

        // Popups
        Route::get('/popups',                 [\App\Http\Controllers\Admin\AdminPopupController::class, 'index']);
        Route::post('/popups',                [\App\Http\Controllers\Admin\AdminPopupController::class, 'store']);
        Route::post('/popups/upload-image',   [\App\Http\Controllers\Admin\AdminPopupController::class, 'uploadImage']);
        Route::put('/popups/{popup}',         [\App\Http\Controllers\Admin\AdminPopupController::class, 'update']);
        Route::delete('/popups/{popup}',      [\App\Http\Controllers\Admin\AdminPopupController::class, 'destroy']);
        Route::post('/popups/{popup}/toggle', [\App\Http\Controllers\Admin\AdminPopupController::class, 'toggle']);
        
        Route::get('/spin-wheel/history',          [\App\Http\Controllers\Admin\AdminSpinWheelController::class, 'history']);
        Route::get('/spin-wheel/summary',          [\App\Http\Controllers\Admin\AdminSpinWheelController::class, 'summary']);
        Route::get('/spin-wheel/multipliers',          [\App\Http\Controllers\Admin\AdminSpinWheelController::class, 'multipliers']);
        Route::post('/spin-wheel/multipliers',         [\App\Http\Controllers\Admin\AdminSpinWheelController::class, 'storeMultiplier']);
        Route::put('/spin-wheel/multipliers/{id}',     [\App\Http\Controllers\Admin\AdminSpinWheelController::class, 'updateMultiplier']);
        Route::delete('/spin-wheel/multipliers/{id}',  [\App\Http\Controllers\Admin\AdminSpinWheelController::class, 'destroyMultiplier']);
        Route::post('/spin-wheel/give-tickets',        [\App\Http\Controllers\Admin\AdminSpinWheelController::class, 'giveTickets']);
        Route::get('/spin-wheel/missions',             [\App\Http\Controllers\Admin\AdminSpinWheelController::class, 'missions']);
        Route::post('/spin-wheel/missions',            [\App\Http\Controllers\Admin\AdminSpinWheelController::class, 'storeMission']);
        Route::put('/spin-wheel/missions/{id}',        [\App\Http\Controllers\Admin\AdminSpinWheelController::class, 'updateMission'])->whereNumber('id');
        Route::delete('/spin-wheel/missions/{id}',     [\App\Http\Controllers\Admin\AdminSpinWheelController::class, 'destroyMission'])->whereNumber('id');

        // Game Management (Admin)
        Route::get('/games',                  [\App\Http\Controllers\Admin\AdminGameController::class, 'index']);
        Route::get('/games/products',         [\App\Http\Controllers\Admin\AdminGameController::class, 'getProducts']);
        Route::post('/games/sync',            [\App\Http\Controllers\Admin\AdminGameController::class, 'syncGames']);
        Route::post('/games/{game}/toggle',   [\App\Http\Controllers\Admin\AdminGameController::class, 'toggleGame']);
        Route::post('/games/toggle-product',  [\App\Http\Controllers\Admin\AdminGameController::class, 'toggleProduct']);
        Route::get('/games/agent-credit',     [\App\Http\Controllers\Admin\AdminGameController::class, 'agentCredit']);
        Route::get('/games/product-images',   [\App\Http\Controllers\Admin\AdminGameController::class, 'getProductImages']);
        Route::post('/games/product-image',   [\App\Http\Controllers\Admin\AdminGameController::class, 'updateProductImage']);

    });
});