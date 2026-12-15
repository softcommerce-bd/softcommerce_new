<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderCourierReturn;
use App\Services\CourierReturnCostService;
use App\Services\OrderScanService;
use Illuminate\Http\Request;

/** Orders > QR Scanner (camera and USB/Bluetooth scanners post to the same endpoint) and the manual return delivery cost. */
class OrderScanController extends Controller
{
    public function index(Request $request)
    {
        abort_unless($request->user()->can('scan_orders'), 403);

        $config = [
            'urls' => ['scan' => route('order_scanner.scan')],
            'text' => [
                'network' => translate('Network problem. The scan was NOT recorded. Scan again.'),
                'expired' => translate('Session expired. Reload the page and sign in again.'),
                'forbidden' => translate('You are not allowed to scan orders.'),
                'tooMany' => translate('Too many scans. Wait a moment.'),
                'insecure' => translate('The camera needs HTTPS. Open this page over https:// or use a USB scanner.'),
                'noCamera' => translate('No camera found. Use a USB scanner or type the code.'),
                'denied' => translate('Camera permission was denied. Allow the camera in the browser settings, then retry.'),
                'busy' => translate('The camera is in use by another app. Close it, then retry.'),
                'paused' => translate('Paused'),
            ],
        ];

        return view('backend.sales.order_scanner', compact('config'));
    }

    public function scan(Request $request, OrderScanService $service)
    {
        abort_unless($request->user()->can('scan_orders'), 403);
        $data = $request->validate(['code' => 'required|string|max:300']);

        $result = $service->process($data['code'], $request->user());
        return response()->json($result, $result['ok'] ? 200 : 422);
    }

    /** Save (or change) the return delivery cost of a courier-return order. */
    public function saveCost(Request $request, $id, CourierReturnCostService $costs)
    {
        abort_unless($request->user()->can('manage_courier_return_cost'), 403);
        $data = $request->validate([
            'return_cost' => 'required|numeric|min:0|max:9999999',
            'payment_account_id' => 'nullable|integer|exists:chart_of_accounts,id',
        ]);
        $order = Order::findOrFail(decrypt($id));

        try {
            $costs->set($order, (float) $data['return_cost'], $data['payment_account_id'] ?? null, $request->user());
        } catch (\DomainException|\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage())->withInput();
        }

        return back()->with('success', translate('Courier return delivery cost saved.'));
    }
}
