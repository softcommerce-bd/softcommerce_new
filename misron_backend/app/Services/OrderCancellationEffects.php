<?php

namespace App\Services;

use App\Models\AccountStatementLog;
use App\Models\ChartOfAccount;
use App\Models\Order;

/**
 * The money side of cancelling an order: wallet refund, seller earning deduction and the reversal of the
 * accounting entries the order posted. This is the block that used to live inline in
 * OrderController::update_delivery_status (status "cancelled"); it was moved here unchanged so the same
 * logic serves a normal cancel and a courier return. Stock goes back separately, line by line, through
 * set_order_line_status() -> StockLedger::give() (idempotent).
 *
 * The caller owns the transaction and must make sure it runs once per order (the status transition is the guard).
 */
class OrderCancellationEffects
{
    public static function apply(Order $order, string $referenceLabel = 'Order Cancelled', string $descriptionPrefix = 'Cancelled: '): void
    {
        // Update user's wallet balance if payment type is wallet
        if ($order->payment_type === 'wallet') {
            $user = $order->user;
            if ($user) {
                $user->balance += $order->grand_total;
                $user->save();
            }
        }

        // Deduct seller earnings if applicable
        if ($order->shop && $order->shop->user->user_type === 'seller' && $order->payment_status === 'paid' && $order->commission_calculated === 1) {
            $sellerEarning = $order->commissionHistory->seller_earning;
            $order->shop->admin_to_pay -= $sellerEarning;
            $order->shop->save();
        }

        // Reverse accounting entries for POS orders
        $orderLogs = AccountStatementLog::where('order_id', $order->id)->get();
        foreach ($orderLogs as $log) {
            $account = ChartOfAccount::find($log->account_id);
            if (!$account) continue;

            // Reverse the balance change based on what PosUtility did
            switch ($log->transaction_type) {
                case 'order_payment':
                case 'order_due':
                case 'order_cogs':
                case 'order_sales':
                    $account->current_balance -= $log->debit + $log->credit;
                    break;
                case 'order_inventory':
                    $account->current_balance += $log->debit + $log->credit;
                    break;
            }
            $account->save();

            // Create reversal statement log
            AccountStatementLog::create([
                'account_id' => $log->account_id,
                'transaction_date' => now()->toDateString(),
                'reference_no' => $referenceLabel . ' - ' . $order->code,
                'transaction_type' => 'order_cancelled',
                'debit' => $log->credit,
                'credit' => $log->debit,
                'balance' => $account->current_balance,
                'description' => $descriptionPrefix . $log->description,
                'source_id' => $order->id,
                'source_type' => get_class($order),
                'order_id' => $order->id,
            ]);
        }
    }
}
