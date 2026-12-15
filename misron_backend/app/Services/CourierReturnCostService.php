<?php

namespace App\Services;

use App\Models\AccountStatementLog;
use App\Models\ChartOfAccount;
use App\Models\ExpensePayment;
use App\Models\ExpensePaymentDetail;
use App\Models\Order;
use App\Models\OrderCourierReturn;
use App\Models\OrderScanLog;
use App\Support\NumberSerializer;
use Illuminate\Support\Facades\DB;

/**
 * The manual "return delivery cost" of a courier-return order, posted to the existing Accounting module as ONE expense voucher
 * (ExpensePayment, the same records and statement logs the Expense Payment screen writes).
 *
 *  - first positive cost  -> one voucher is created and linked to the order's return record
 *  - later change         -> the SAME voucher is reversed (-REV logs, like the screen's edit) and re-posted with the new amount
 *  - zero                 -> no voucher; if one existed it is reversed and set to Cancelled
 * Safe to repeat: the return record is row-locked, so a double submit finds the voucher already linked.
 */
class CourierReturnCostService
{
    public const ACCOUNT_NAME = 'Courier Return Delivery Expense';

    public function set(Order $order, float $cost, ?int $paymentAccountId, $user, ?string $date = null): OrderCourierReturn
    {
        if ($cost < 0) {
            throw new \InvalidArgumentException('Return delivery cost cannot be negative.');
        }
        $cost = round($cost, 2);

        return DB::transaction(function () use ($order, $cost, $paymentAccountId, $user, $date) {
            $order = Order::lockForUpdate()->findOrFail($order->id);
            if ($order->delivery_status !== OrderScanService::STATUS_RETURN) {
                throw new \DomainException('Return cost can only be entered for a Courier Return order.');
            }
            $rec = OrderCourierReturn::lockForUpdate()->firstOrCreate(['order_id' => $order->id]);
            $date = $date ?: now()->toDateString();
            $oldCost = $rec->return_cost;
            $voucher = $rec->expense_payment_id ? ExpensePayment::withTrashed()->lockForUpdate()->find($rec->expense_payment_id) : null;
            $live = $voucher && !$voucher->trashed() && $voucher->status === ExpensePayment::STATUS_APPROVED;

            if ($cost <= 0) {
                if ($live) {
                    $this->reverse($voucher, 'Courier return cost removed');
                    $voucher->update(['status' => ExpensePayment::STATUS_CANCELLED]);
                }
            } else {
                $accountId = $paymentAccountId ?: ($live ? $voucher->payment_account_id : null);
                $payAccount = $accountId ? ChartOfAccount::lockForUpdate()->find($accountId) : null;
                if (!$payAccount || !in_array($payAccount->sub_type, ['cash', 'bank', 'mobile_bank'], true) || $payAccount->status !== 'active') {
                    throw new \DomainException('Choose the cash/bank account the return delivery cost was paid from.');
                }
                $expenseAccount = $this->expenseAccount();

                if ($live) {
                    $this->reverse($voucher, 'Reversal for edit of ' . $voucher->voucher_no);
                    $payAccount->refresh();
                }
                $available = $payAccount->current_balance;
                if ($available < $cost) {
                    throw new \DomainException('Insufficient balance in account');
                }

                $note = 'Courier return delivery cost – Order #' . $order->code . ' (Return #' . $rec->id . ')';
                if ($live) {
                    $voucher->update(['date' => $date, 'payment_account_id' => $payAccount->id, 'total_amount' => $cost, 'note' => $note]);
                    ExpensePaymentDetail::where('expense_payment_id', $voucher->id)->delete();
                } else {
                    NumberSerializer::hold(ExpensePayment::voucherSeries());
                    $voucher = ExpensePayment::create([
                        'voucher_no' => ExpensePayment::generateVoucherNo(), 'date' => $date, 'payment_account_id' => $payAccount->id,
                        'total_amount' => $cost, 'note' => $note, 'created_by' => $user->id, 'status' => ExpensePayment::STATUS_APPROVED,
                    ]);
                }
                ExpensePaymentDetail::create(['expense_payment_id' => $voucher->id, 'expense_account_id' => $expenseAccount->id, 'amount' => $cost, 'note' => $note]);
                $voucher->unsetRelation('details');
                $voucher->updateAccountBalance();
                $this->log($payAccount->id, $date, $voucher->voucher_no, 'expense_payment', 0, $cost, $note, $voucher);
                $this->log($expenseAccount->id, $date, $voucher->voucher_no, 'expense', $cost, 0, $note, $voucher);
            }

            $rec->update([
                'return_cost' => $cost,
                'cost_entered_at' => now(),
                'cost_entered_by' => $user->id,
                'payment_account_id' => $cost > 0 ? $voucher->payment_account_id : $rec->payment_account_id,
                'expense_payment_id' => $voucher?->id ?? $rec->expense_payment_id,
            ]);

            OrderScanLog::record([
                'order_id' => $order->id, 'user_id' => $user->id,
                'action' => $oldCost === null ? 'cost_set' : 'cost_changed',
                'old_status' => $order->delivery_status, 'new_status' => $order->delivery_status,
                'message' => 'Return delivery cost ' . ($oldCost === null ? 'set to ' : ($oldCost . ' -> ')) . number_format($cost, 2),
                'meta' => ['old' => $oldCost, 'new' => $cost, 'expense_payment_id' => $voucher?->id],
            ]);

            return $rec->fresh();
        });
    }

    public function expenseAccount(): ChartOfAccount
    {
        $acc = ChartOfAccount::where('type', 'expense')->where(fn ($q) => $q->where('name', self::ACCOUNT_NAME)->orWhere('code', 'SYS-CRET-DLV'))->first();
        return $acc ?: ChartOfAccount::create([
            'code' => 'SYS-CRET-DLV', 'name' => self::ACCOUNT_NAME, 'type' => 'expense', 'sub_type' => 'expense',
            'opening_balance' => 0, 'current_balance' => 0, 'status' => 'active', 'is_deleted' => 0,
            'description' => 'Manual courier return delivery cost, posted from the order page.',
        ]);
    }

    /** Undo a voucher's balances and write the same -REV statement logs the Expense Payment edit writes. */
    private function reverse(ExpensePayment $voucher, string $why): void
    {
        $voucher->load('details');
        $date = $voucher->date ? $voucher->date->toDateString() : now()->toDateString();
        $voucher->reverseAccountBalance();
        $this->log($voucher->payment_account_id, $date, $voucher->voucher_no . '-REV', 'expense_payment_reversal', $voucher->total_amount, 0, $why, $voucher);
        foreach ($voucher->details as $d) {
            $this->log($d->expense_account_id, $date, $voucher->voucher_no . '-REV', 'expense_reversal', 0, $d->amount, $why, $voucher);
        }
    }

    private function log($accountId, $date, $ref, $type, $debit, $credit, $desc, ExpensePayment $voucher): void
    {
        AccountStatementLog::create([
            'account_id' => $accountId, 'transaction_date' => $date, 'reference_no' => $ref, 'transaction_type' => $type,
            'debit' => $debit, 'credit' => $credit, 'balance' => ChartOfAccount::find($accountId)?->current_balance ?? 0,
            'description' => $desc, 'source_id' => $voucher->id, 'source_type' => get_class($voucher),
        ]);
    }
}
