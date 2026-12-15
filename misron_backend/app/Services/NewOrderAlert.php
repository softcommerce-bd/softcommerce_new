<?php

namespace App\Services;

use App\Models\Order;
use App\Models\User;
use App\Notifications\OrderNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/**
 * Tells the shop team about a new order: a bell notification for every admin and for every staff member who may see notifications,
 * plus a phone/desktop push. Used by every place that creates a customer order (storefront and app API, funnel checkout, chat).
 * The work runs after the HTTP response has been sent, so a slow push service never slows down the customer's checkout, and it only
 * acts on orders that really exist (a rolled-back order is skipped).
 */
class NewOrderAlert
{
    public static function forCombinedOrder(int $combinedOrderId): void
    {
        app()->terminating(function () use ($combinedOrderId) {
            try {
                foreach (Order::where('combined_order_id', $combinedOrderId)->get() as $order) {
                    (new self)->alert($order);
                }
            } catch (\Throwable $e) {
                Log::warning('New order alert failed: ' . $e->getMessage());
            }
        });
    }

    /** Everyone who works in the admin panel and may see notifications. */
    public function recipients()
    {
        $admins = User::where('user_type', 'admin')->get();
        $staff = User::where('user_type', 'staff')->get()->filter(fn ($u) => $u->can('view_notifications'));

        return $admins->concat($staff)->unique('id')->values();
    }

    public function alert(Order $order): void
    {
        $payload = [
            'order_id' => $order->id, 'order_code' => $order->code, 'user_id' => $order->user_id,
            'seller_id' => $order->seller_id, 'status' => 'placed',
        ];

        // not twice for the same order (the classic web checkout already notifies the admin itself)
        $recipients = $this->recipients()->reject(function ($u) use ($order) {
            return DB::table('notifications')->where('notifiable_id', $u->id)->where('type', OrderNotification::class)
                ->where('data', 'like', '%"order_id":' . $order->id . ',%')->where('data', 'like', '%"status":"placed"%')->exists();
        });
        if ($recipients->isEmpty()) {
            return;
        }

        Notification::send($recipients, new OrderNotification($payload));

        app(WebPushService::class)->sendTo($recipients->pluck('id')->all());
    }
}
