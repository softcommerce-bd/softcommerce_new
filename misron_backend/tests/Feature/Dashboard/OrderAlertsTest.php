<?php

namespace Tests\Feature\Dashboard;

use App\Models\Order;
use App\Models\User;
use App\Notifications\OrderNotification;
use App\Services\NewOrderAlert;
use App\Services\WebPushService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Inventory\InventoryTestCase;

/** Order Status chart adds up for every channel; new orders reach the bell, the live poll and the push. */
class OrderAlertsTest extends InventoryTestCase
{
    private $admin;
    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $_SERVER['SERVER_NAME'] = 'localhost';
        Cache::flush();
        $this->admin = $this->makeAdmin();
    }

    private function order(string $status = 'pending', string $from = 'app'): Order
    {
        $this->n++;
        $id = DB::table('orders')->insertGetId([
            'combined_order_id' => 900 + $this->n, 'user_id' => $this->admin->id, 'seller_id' => $this->admin->id, 'code' => 'A' . $this->n, 'grand_total' => 100,
            'delivery_status' => $status, 'payment_type' => 'cash_on_delivery', 'payment_status' => 'unpaid', 'order_from' => $from,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return Order::find($id);
    }

    private function staff(bool $canSee): User
    {
        $u = $this->makeUser('staff');
        if ($canSee) {
            \Spatie\Permission\Models\Permission::findOrCreate('view_notifications', 'web');
            $u->givePermissionTo('view_notifications');
        }

        return $u;
    }

    public function test_order_status_slices_add_up_to_the_total_for_every_channel(): void
    {
        foreach (['pending' => 'app', 'confirmed' => 'app', 'on_the_way' => 'web', 'picked_up' => 'app', 'steadfast' => 'web', 'delivered' => 'pos', 'cancelled' => 'app', 'partial_delivered' => 'app'] as $status => $from) {
            $this->order($status, $from);
        }
        $this->order('pending', 'app');

        $j = $this->actingAs($this->admin)->getJson(route('dashboard.doughnut.get', ['filter' => 'month']))->assertOk()->json();
        $this->assertSame(9, $j['total']);
        $this->assertSame(9, array_sum($j['values']), 'every order is in a slice');
        $this->assertSame(['Pending', 'Confirmed', 'On the way', 'Delivered', 'Cancelled', 'Others'], $j['labels']);
        $this->assertSame([2, 1, 3, 1, 1, 1], $j['values']);
    }

    public function test_a_new_order_notifies_admins_and_permitted_staff_once(): void
    {
        $allowed = $this->staff(true);
        $blocked = $this->staff(false);
        $order = $this->order();

        (new NewOrderAlert)->alert($order);
        (new NewOrderAlert)->alert($order); // a second call must not duplicate

        foreach ([$this->admin, $allowed] as $u) {
            $this->assertSame(1, $u->fresh()->notifications()->where('type', OrderNotification::class)->count(), $u->user_type);
        }
        $this->assertSame(0, $blocked->fresh()->notifications()->count());
    }

    public function test_alert_runs_after_the_response_and_skips_orders_that_do_not_exist(): void
    {
        $order = $this->order();
        DB::table('orders')->where('id', $order->id)->update(['combined_order_id' => 777]);
        NewOrderAlert::forCombinedOrder(777);
        NewOrderAlert::forCombinedOrder(778); // nothing was created (rolled back)
        $this->app->terminate();

        $this->assertSame(1, DB::table('notifications')->where('notifiable_id', $this->admin->id)->count());
    }

    public function test_bell_poll_and_notification_pages_work_for_admin_and_staff(): void
    {
        $staff = $this->staff(true);
        $order = $this->order();
        (new NewOrderAlert)->alert($order);

        $poll = $this->actingAs($this->admin)->getJson(route('admin.order_alerts.poll', ['since' => now()->subMinute()->timestamp]))->assertOk()->json();
        $this->assertSame(1, $poll['unread']);
        $this->assertCount(1, $poll['fresh']);
        $this->assertStringContainsString($order->code, $poll['html']);
        $this->assertCount(0, $this->actingAs($this->admin)->getJson(route('admin.order_alerts.poll', ['since' => now()->addMinute()->timestamp]))->json('fresh'));

        $this->actingAs($this->admin)->get(route('admin.all-notifications'))->assertOk()->assertSee($order->code);
        $this->actingAs($this->admin)->get(route('admin.dashboard'))->assertOk()->assertSee('ORDER_ALERTS', false);

        // opening a notification goes to the order, for staff too, and a stale link does not crash
        $id = $staff->notifications()->first()->id;
        foreach ([1, 2] as $_) { // the second visit is a stale (already read) link
            $go = $this->actingAs($staff)->get(route('admin.notification.read-and-redirect', encrypt($id)))->assertRedirect();
            preg_match('#/admin/orders/([^/]+)/show#', $go->headers->get('Location'), $m);
            $this->assertSame($order->id, decrypt(urldecode($m[1])));
        }
        $this->actingAs($staff)->get(route('admin.notification.read-and-redirect', encrypt('does-not-exist')))->assertRedirect(route('admin.all-notifications'));

        $this->actingAs($this->staff(false))->getJson(route('admin.order_alerts.poll'))->assertStatus(403);
    }

    public function test_push_subscription_vapid_signature_and_delivery(): void
    {
        $push = app(WebPushService::class);
        $keys = $push->keys();
        $this->assertSame($keys, $push->keys(), 'the key pair is made once');
        $this->assertSame(65, strlen(base64_decode(strtr($keys['public'], '-_', '+/') . '=')));

        // the JWT verifies with the public key
        [$h, $c, $sig] = explode('.', $push->jwt('https://push.example'));
        $raw = base64_decode(strtr($sig, '-_', '+/'));
        $this->assertSame(64, strlen($raw));
        $der = fn (string $i) => "\x02" . chr(strlen($i = (ord($i[0]) & 0x80 ? "\0" : '') . ltrim($i, "\0"))) . $i;
        $body = $der(substr($raw, 0, 32)) . $der(substr($raw, 32));
        $pem = openssl_pkey_get_details(openssl_pkey_get_private($keys['private']))['key'];
        $this->assertSame(1, openssl_verify("$h.$c", "\x30" . chr(strlen($body)) . $body, $pem, OPENSSL_ALGO_SHA256));
        $this->assertSame('https://push.example', json_decode(base64_decode(strtr($c, '-_', '+/')), true)['aud']);

        $this->actingAs($this->admin)->postJson(route('admin.order_alerts.subscribe'), ['endpoint' => 'https://fcm.example/send/abc'])->assertOk();
        $this->actingAs($this->admin)->postJson(route('admin.order_alerts.subscribe'), ['endpoint' => 'https://fcm.example/send/abc'])->assertOk();
        $this->assertSame(1, DB::table('push_subscriptions')->count());

        Http::fake(['fcm.example/*' => Http::sequence()->push('', 201)->push('', 410)]);
        (new NewOrderAlert)->alert($this->order());
        Http::assertSent(fn ($r) => str_starts_with($r->header('Authorization')[0], 'vapid t=') && $r->header('Urgency')[0] === 'high');

        $push->sendTo([$this->admin->id]);
        $this->assertSame(0, DB::table('push_subscriptions')->count(), 'a gone subscription is removed');

        $this->assertSame('New order A' . $this->n, $this->actingAs($this->admin)->getJson(route('admin.order_alerts.latest'))->json('title'));
    }
}
