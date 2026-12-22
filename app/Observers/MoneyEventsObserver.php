<?php

namespace App\Observers;

use App\Domain\Events\DomainEvents;
use App\Domain\Events\OutboxRecorder;
use App\Models\Deposit;
use App\Models\UnmatchedDeposit;
use App\Models\Withdrawal;

/**
 * ฝากอนุมัติ / ถอนอนุมัติ / ถอนถูกปฏิเสธ → outbox
 * ไม่แก้ logic การเงินเดิม: แค่ "ฟัง" การเปลี่ยนสถานะที่ flow เดิมทำอยู่แล้วภายใน DB::transaction ของมันเอง
 * (DepositService::approve, AdminUnmatchedDepositController::approve, WithdrawalService::approve/reject)
 *
 * + finance.changed: ทุกครั้งที่มีรายการ ฝาก/ถอน/ยอดค้าง ใหม่ หรือสถานะเปลี่ยน → หน้าหลังบ้านโหลดรายการใหม่เอง
 *   (สัญญาณอย่างเดียว: ชนิด + id + สถานะ — ยอดเงินอ่านจาก API เดิมที่ตรวจสิทธิ์)
 */
class MoneyEventsObserver
{
    public function __construct(private OutboxRecorder $outbox) {}

    public function created($model): void
    {
        $this->financeChanged($model);
        // ยอดค้างที่แอดมินจับคู่: สร้าง Deposit สถานะ approved ทันที
        if ($model instanceof Deposit && $model->status === 'approved') {
            $this->outbox->record(DomainEvents::DEPOSIT_APPROVED, 'member', $model->user_id, DomainEvents::deposit($model));
        }
    }

    public function updated($model): void
    {
        if (!$model->wasChanged('status')) {
            return;
        }
        $this->financeChanged($model);
        if ($model instanceof Deposit && $model->status === 'approved') {
            $this->outbox->record(DomainEvents::DEPOSIT_APPROVED, 'member', $model->user_id, DomainEvents::deposit($model));
        } elseif ($model instanceof Withdrawal && $model->status === 'approved') {
            $this->outbox->record(DomainEvents::WITHDRAWAL_APPROVED, 'member', $model->user_id, DomainEvents::withdrawal($model));
        } elseif ($model instanceof Withdrawal && $model->status === 'rejected') {
            $this->outbox->record(DomainEvents::WITHDRAWAL_REJECTED, 'member', $model->user_id, DomainEvents::withdrawal($model));
        }
    }

    private function financeChanged($model): void
    {
        $kind = match (true) {
            $model instanceof Deposit          => 'deposit',
            $model instanceof Withdrawal       => 'withdrawal',
            $model instanceof UnmatchedDeposit => 'unmatched',
            default                            => null,
        };
        if ($kind === null) {
            return;
        }
        $this->outbox->record(DomainEvents::FINANCE_CHANGED, 'finance', "{$kind}-{$model->id}", DomainEvents::financeChanged($kind, $model));
    }
}
