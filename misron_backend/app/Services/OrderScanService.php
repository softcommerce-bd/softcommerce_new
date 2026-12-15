<?php

namespace App\Services;

use App\Http\Controllers\OrderController;
use App\Models\Order;
use App\Models\OrderCourierReturn;
use App\Models\OrderScanLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Order QR scan workflow. Camera scans and USB/Bluetooth hardware scanners both post here, so the rules live in one place.
 *
 *   confirmed        -> picked_up        (the existing pickup logic: OrderController::update_delivery_status)
 *   picked_up < 24 h -> rejected, nothing changes, the timer is not reset
 *   picked_up >= 24h -> courier_return   (the existing cancel logic: OrderCancellationEffects + per-line StockLedger::give)
 *   courier_return / cancelled / delivered / anything else -> rejected
 *
 * Time is always the server's clock. The order row is locked for the whole transition, so two simultaneous scans
 * of one order serialize and the second one sees the new status.
 */
class OrderScanService
{
    public const HOLD_HOURS = 24;
    public const STATUS_RETURN = 'courier_return';

    /** Turn what the scanner read into an order id: the package QR holds either the invoice URL or the order code. */
    public function resolve(string $raw): ?int
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }
        if (preg_match('#/invoice/(\d+)/?(?:[?\#].*)?$#', $raw, $m)) {
            return Order::whereKey((int) $m[1])->value('id');
        }
        return Order::where('code', $raw)->value('id');
    }

    public function process(string $raw, $user): array
    {
        $raw = trim($raw);
        if (!\Illuminate\Support\Facades\Schema::hasTable('order_courier_returns') || !\Illuminate\Support\Facades\Schema::hasTable('order_scan_logs')) {
            return ['ok' => false, 'result' => 'not_installed', 'message' => 'Scanner database tables are missing. Run sqlupdates/order_courier_return.sql in phpMyAdmin.', 'order' => null, 'old_status' => null, 'new_status' => null];
        }
        if ($raw === '' || mb_strlen($raw) > 300) {
            return $this->fail('invalid', 'Invalid QR code. No order was found.', null, $raw);
        }

        $orderId = $this->resolve($raw);
        if (!$orderId) {
            return $this->fail('not_found', 'Order not found for this QR code.', null, $raw);
        }

        $result = null;
        try {
            DB::transaction(function () use ($orderId, $user, $raw, &$result) {
                $order = Order::with('shop')->lockForUpdate()->find($orderId);
                $old = (string) $order->delivery_status;
                $now = now();

                if ($old === 'confirmed') {
                    $result = $this->pickup($order, $user, $raw, $now);
                } elseif ($old === 'picked_up') {
                    $result = $this->afterPickup($order, $user, $raw, $now);
                } else {
                    $result = $this->fail('not_allowed', $this->rejectMessage($old), $order, $raw, $old);
                }
            });
        } catch (\Throwable $e) {
            report($e);
            return $this->fail('error', 'Scan could not be processed: ' . $e->getMessage(), null, $raw);
        }

        return $result;
    }

    private function pickup(Order $order, $user, string $raw, $now): array
    {
        $request = new Request(['order_id' => $order->id, 'status' => 'picked_up', '_order_scan' => 1]);
        $response = app(OrderController::class)->update_delivery_status($request);
        $payload = $response->getData(true);
        if (!($payload['success'] ?? false)) {
            // roll back whatever the pickup logic did, and report its own reason
            throw new \RuntimeException($payload['message'] ?? $payload['error'] ?? 'Pickup failed');
        }

        OrderCourierReturn::updateOrCreate(['order_id' => $order->id], ['picked_up_at' => $now, 'picked_up_by' => $user->id]);
        $order->refresh();
        OrderScanLog::record([
            'order_id' => $order->id, 'user_id' => $user->id, 'action' => 'pickup', 'old_status' => 'confirmed',
            'new_status' => 'picked_up', 'scanned_code' => $raw, 'message' => 'Pickup Confirmed Successfully!', 'created_at' => $now,
        ]);

        return $this->ok('pickup', 'Pickup Confirmed Successfully!', $order, 'confirmed', 'picked_up', $now);
    }

    private function afterPickup(Order $order, $user, string $raw, $now): array
    {
        $rec = OrderCourierReturn::where('order_id', $order->id)->lockForUpdate()->first();
        if (!$rec || !$rec->picked_up_at) {
            // picked up by hand, never scanned: no trustworthy pickup time. Start the clock now rather than risk returning early.
            $rec = OrderCourierReturn::updateOrCreate(['order_id' => $order->id], ['picked_up_at' => $now, 'picked_up_by' => $user->id]);
        }

        $elapsed = $rec->picked_up_at->diffInSeconds($now, false);
        $limit = self::HOLD_HOURS * 3600;
        if ($elapsed < $limit) {
            $remaining = $limit - max(0, $elapsed);
            $res = $this->fail('too_early', 'Already Scanned! Please try again after 24 hours.', $order, $raw, 'picked_up');
            $res['remaining_seconds'] = (int) $remaining;
            $res['remaining'] = $this->human((int) $remaining);
            $res['picked_up_at'] = $rec->picked_up_at->toDateTimeString();
            return $res;
        }

        // 24 hours or more: Courier Return. Same money side as Cancel, stock back once per line, final status stays courier_return.
        $order->delivery_viewed = '0';
        $order->delivery_status = self::STATUS_RETURN;
        $order->save();

        OrderCancellationEffects::apply($order, 'Courier Return', 'Courier Return: ');
        foreach ($order->orderDetails as $detail) {
            set_order_line_status($detail, 'cancelled');
        }

        $rec->update(['return_scanned_at' => $now, 'received_by' => $user->id]);
        OrderScanLog::record([
            'order_id' => $order->id, 'user_id' => $user->id, 'action' => 'courier_return', 'old_status' => 'picked_up',
            'new_status' => self::STATUS_RETURN, 'scanned_code' => $raw, 'message' => 'Courier Return Processed Successfully!', 'created_at' => $now,
        ]);

        return $this->ok('courier_return', 'Courier Return Processed Successfully!', $order, 'picked_up', self::STATUS_RETURN, $now);
    }

    private function rejectMessage(string $status): string
    {
        return match ($status) {
            self::STATUS_RETURN => 'Already Scanned! This order is already marked as Courier Return.',
            'cancelled' => 'Rejected: this order is Cancelled.',
            'delivered' => 'Rejected: this order is already Delivered.',
            'pending' => 'Rejected: this order is still Pending. Confirm it first.',
            default => 'Rejected: an order with status "' . $status . '" cannot be scanned.',
        };
    }

    private function ok(string $action, string $message, Order $order, string $old, string $new, $now): array
    {
        return ['ok' => true, 'result' => $action, 'message' => $message, 'order' => $this->summary($order), 'old_status' => $old, 'new_status' => $new, 'scanned_at' => $now->toDateTimeString()];
    }

    private function fail(string $result, string $message, ?Order $order, string $raw, ?string $status = null): array
    {
        OrderScanLog::record([
            'order_id' => $order?->id, 'user_id' => auth()->id(), 'action' => 'rejected', 'old_status' => $status,
            'new_status' => $status, 'scanned_code' => mb_substr($raw, 0, 255), 'message' => mb_substr($message, 0, 255),
        ]);
        return ['ok' => false, 'result' => $result, 'message' => $message, 'order' => $order ? $this->summary($order) : null, 'old_status' => $status, 'new_status' => $status];
    }

    private function summary(Order $order): array
    {
        $ship = json_decode((string) $order->shipping_address, true) ?: [];
        return [
            'id' => $order->id,
            'code' => $order->code,
            'customer' => $ship['name'] ?? ($order->user->name ?? ''),
            'phone' => $ship['phone'] ?? '',
            'status' => $order->delivery_status,
            'url' => route('all_orders.show', encrypt($order->id)),
        ];
    }

    private function human(int $seconds): string
    {
        $minutes = (int) ceil($seconds / 60); // round up: never tell someone to come back earlier than allowed
        return sprintf('%dh %02dm', intdiv($minutes, 60), $minutes % 60);
    }
}
