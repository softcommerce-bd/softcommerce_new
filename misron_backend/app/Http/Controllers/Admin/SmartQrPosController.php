<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\SmartQr\QrPosService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Session;

/**
 * Smart QR POS: the scanning page and its JSON actions. Everything is a thin layer over QrPosService, which in turn uses the
 * existing POS cart and checkout. Routes sit in the authenticated admin group (see routes/pos.php).
 */
class SmartQrPosController extends Controller
{
    public function __construct(private QrPosService $pos)
    {
        $this->middleware(['permission:smart_qr_pos']);
    }

    /** The page. The cart it opens with is whatever this cashier already has in the POS. */
    public function index()
    {
        $cooldown = (int) get_setting('smart_qr_scan_cooldown', 1000);

        return view('backend.smart_qr.pos', [
            'cart' => $this->pos->cart(),
            'cooldown' => $cooldown,
            // Everything the page script needs: where to call, the cart it opens with, and the messages it can show.
            'config' => [
                'urls' => [
                    'scan' => route('smartqr.scan'),
                    'cart' => route('smartqr.cart'),
                    'quantity' => route('smartqr.cart.quantity'),
                    'remove' => route('smartqr.cart.remove'),
                    'discount' => route('smartqr.cart.discount'),
                    'checkout' => route('poin-of-sales.index'),
                ],
                'cooldown' => $cooldown,
                'cart' => $this->pos->cart(),
                'text' => [
                    'noCamera' => translate('No camera found. Use a USB scanner or type the code below.'),
                    'denied' => translate('Camera permission was denied. Allow camera access for this site in the browser settings, then press Retry.'),
                    'insecure' => translate('The camera works only on a secure (HTTPS) page.'),
                    'busy' => translate('The camera is in use by another app.'),
                    'paused' => translate('Scanner paused'),
                    'expired' => translate('Your session expired. Reload the page and sign in again.'),
                    'network' => translate('Could not reach the server. Check the connection.'),
                    'tooMany' => translate('Too many scans too fast. Wait a moment.'),
                    'forbidden' => translate('You do not have permission to use Smart QR POS.'),
                ],
            ],
        ]);
    }

    /** What a scanned token is, without touching the cart (for previews and the manual field). */
    public function product(string $token)
    {
        return response()->json($this->strip($this->pos->resolve($token)));
    }

    /** Scan: resolve the token and add one unit to the POS cart. A refused scan is a normal answer (ok = false), never an error page. */
    public function scan(Request $request)
    {
        $data = $request->validate([
            'token' => 'required|string|max:200',
            'scan_id' => 'nullable|string|max:64',
        ]);

        return response()->json($this->strip($this->pos->scan($data['token'], $data['scan_id'] ?? null, $request->user())));
    }

    public function cart()
    {
        return response()->json(['ok' => true, 'cart' => $this->pos->cart()]);
    }

    public function quantity(Request $request)
    {
        $data = $request->validate(['cart_id' => 'required|integer', 'quantity' => 'required|integer|min:1|max:100000']);

        return response()->json($this->strip($this->pos->setQuantity((int) $data['cart_id'], (int) $data['quantity'])));
    }

    public function remove(Request $request)
    {
        $data = $request->validate(['cart_id' => 'required|integer']);

        return response()->json($this->strip($this->pos->remove((int) $data['cart_id'])));
    }

    /** The cashier's POS discount (the same session value the POS page uses). */
    public function discount(Request $request)
    {
        $data = $request->validate(['discount' => 'required|numeric|min:0|max:100000000']);
        Session::put('pos.discount', $data['discount']);

        return response()->json(['ok' => true, 'cart' => $this->pos->cart()]);
    }

    /** Internal objects (the QR and stock models) are for the service only; the browser gets plain data. */
    private function strip(array $answer): array
    {
        unset($answer['qr'], $answer['stock']);

        return $answer;
    }
}
