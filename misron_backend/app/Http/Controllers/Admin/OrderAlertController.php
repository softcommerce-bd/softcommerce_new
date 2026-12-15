<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Notifications\OrderNotification;
use App\Services\WebPushService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Live new-order alerts for the admin panel: polling feed, and the phone/desktop push subscription. */
class OrderAlertController extends Controller
{
    private function allowed(Request $request): void
    {
        abort_unless($request->user() && $request->user()->can('view_notifications'), 403);
    }

    private function unread(Request $request)
    {
        return $request->user()->unreadNotifications()->where('type', OrderNotification::class);
    }

    private function item($n): array
    {
        return [
            'id' => $n->id,
            'order_id' => $n->data['order_id'] ?? null,
            'code' => $n->data['order_code'] ?? '',
            'status' => $n->data['status'] ?? '',
            'at' => $n->created_at->timestamp,
            'url' => route('admin.notification.read-and-redirect', encrypt($n->id)),
        ];
    }

    /** GET admin/order-alerts/poll?since=<unix time> : unread order notifications, and the ones newer than `since`. */
    public function poll(Request $request)
    {
        $this->allowed($request);
        $since = (int) $request->query('since', 0);
        $list = $this->unread($request)->latest()->take(20)->get();

        return response()->json([
            'now' => now()->timestamp,
            'unread' => $request->user()->unreadNotifications()->count(),
            'fresh' => $list->filter(fn ($n) => $n->created_at->timestamp > $since && ($n->data['status'] ?? '') === 'placed')->map(fn ($n) => $this->item($n))->values(),
            'html' => view('components.unread_notification', ['notifications' => $list])->render(),
        ]);
    }

    /** GET admin/order-alerts/latest : what the service worker shows when a push arrives. */
    public function latest(Request $request)
    {
        $this->allowed($request);
        $n = $this->unread($request)->latest()->first();
        $count = $this->unread($request)->count();

        return response()->json($n ? [
            'title' => $count > 1 ? $count . ' new orders' : 'New order ' . ($n->data['order_code'] ?? ''),
            'body' => $count > 1 ? 'Latest: ' . ($n->data['order_code'] ?? '') . '. Tap to open.' : 'Tap to open the order.',
            'url' => $this->item($n)['url'],
            'tag' => 'new-order',
        ] : ['title' => 'New order', 'body' => 'A new order has arrived.', 'url' => route('all_orders.index'), 'tag' => 'new-order']);
    }

    public function key(Request $request, WebPushService $push)
    {
        $this->allowed($request);

        return response()->json(['key' => $push->keys()['public']]);
    }

    public function subscribe(Request $request)
    {
        $this->allowed($request);
        $data = $request->validate(['endpoint' => 'required|url|max:1000']);
        $now = now();
        DB::table('push_subscriptions')->updateOrInsert(
            ['endpoint_hash' => hash('sha256', $data['endpoint'])],
            ['user_id' => $request->user()->id, 'endpoint' => $data['endpoint'], 'user_agent' => substr((string) $request->userAgent(), 0, 250), 'updated_at' => $now, 'created_at' => $now]
        );

        return response()->json(['ok' => true]);
    }

    public function unsubscribe(Request $request)
    {
        $this->allowed($request);
        $data = $request->validate(['endpoint' => 'required|string|max:1000']);
        DB::table('push_subscriptions')->where('endpoint_hash', hash('sha256', $data['endpoint']))->where('user_id', $request->user()->id)->delete();

        return response()->json(['ok' => true]);
    }
}
