<?php

namespace App\Services\SmartQr;

use App\Models\Cart;
use App\Models\Product;
use App\Models\ProductQrCode;
use App\Models\ProductStock;
use App\Models\User;
use App\Utility\CartUtility;
use App\Utility\PosUtility;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Session;

/**
 * Smart QR POS on top of the existing POS: a scanned token becomes a stock row, and the stock row goes into the POS cart through
 * PosUtility::addToCart, the same call the POS "add" button makes, so price, discount, tax and stock rules are the POS's own.
 *
 * Nothing here creates a sale or changes stock; the sale happens in the existing POS checkout (PosUtility::orderStore). The cart
 * is the POS session cart (session keys pos.user_id / pos.temp_user_id), so two cashiers never share one.
 */
class QrPosService
{
    public function __construct(private QrCodeService $qr)
    {
    }

    /**
     * Looks a scanned text up. Never trusts anything but the token.
     *
     * @return array{ok: bool, code: string, message: string, item?: array, qr?: ProductQrCode, stock?: ProductStock}
     */
    public function resolve(?string $scanned): array
    {
        $token = QrCodeService::extractToken($scanned);
        if ($token === null) {
            return $this->fail('invalid_format', translate('This is not a SoftCommerce QR code.'));
        }

        $qr = ProductQrCode::where('qr_token', $token)->first();
        if ($qr === null) {
            return $this->fail('not_found', translate('QR code not found.'));
        }
        if (!$qr->isActive()) {
            return $this->fail('disabled', translate('This QR code is disabled.'));
        }
        if ($qr->qr_type === ProductQrCode::TYPE_UNIT && (int) get_setting('smart_qr_unit_tracking') !== 1) {
            return $this->fail('unit_tracking_off', translate('Unit tracking is switched off.'));
        }

        // The same products the POS list offers: the shop's own, approved, not auction or wholesale.
        $product = Product::where('id', $qr->product_id)
            ->where('added_by', 'admin')->where('auction_product', 0)->where('wholesale_product', 0)->where('approved', 1)->where('digital', 0)
            ->first();
        if ($product === null) {
            return $this->fail('product_unavailable', translate('This product is not available for sale.'));
        }

        $stock = $this->stockFor($qr, $product);
        if ($stock === null) {
            return $this->fail('variant_required', translate('This product has variations; scan the label of the exact variation.'));
        }

        if ((int) $stock->qty < max(1, (int) $product->min_qty)) {
            return $this->fail('out_of_stock', translate('Out of stock') . ': ' . $product->getTranslation('name'), ['item' => $this->item($product, $stock)]);
        }

        return ['ok' => true, 'code' => 'ok', 'message' => '', 'item' => $this->item($product, $stock), 'qr' => $qr, 'stock' => $stock];
    }

    /**
     * Adds one unit of the scanned product to this cashier's POS cart (or one more of it) and returns the fresh cart.
     * `$scanId` is a random id the page makes per scan: a request that arrives twice (double tap, retry) is applied once.
     *
     * @return array{ok: bool, code: string, message: string, item?: array, cart: array, duplicate?: bool}
     */
    public function scan(?string $scanned, ?string $scanId, User $user): array
    {
        $resolved = $this->resolve($scanned);
        if (!$resolved['ok']) {
            return $resolved + ['cart' => $this->cart()];
        }

        if ($scanId !== null && $scanId !== '' && !Cache::add('smartqr:scan:' . $user->id . ':' . substr($scanId, 0, 64), 1, 120)) {
            return ['ok' => true, 'code' => 'duplicate', 'message' => '', 'duplicate' => true, 'item' => $resolved['item'], 'cart' => $this->cart()];
        }

        $qr = $resolved['qr'];
        $stock = $resolved['stock'];

        // Same ids the POS uses; a cart is created for this session on the first scan.
        $userId = Session::get('pos.user_id');
        $tempId = Session::get('pos.temp_user_id');
        if (!$tempId && !$userId) {
            $tempId = bin2hex(random_bytes(10));
            Session::put('pos.temp_user_id', $tempId);
        }

        if ($qr->qr_type === ProductQrCode::TYPE_UNIT && in_array($qr->id, Session::get('pos.smart_qr_units', []), true)) {
            return $this->fail('unit_in_cart', translate('This unit is already in the cart.'), ['cart' => $this->cart()]);
        }

        $lock = Cache::lock('smartqr:cart:' . ($userId ?: $tempId), 5);
        try {
            $lock->block(3);
            $added = PosUtility::addToCart($stock->id, $userId, $tempId);
        } finally {
            optional($lock)->release();
        }

        if (!(int) $added['success']) {
            // Not enough stock for one more, minimum quantity, etc.: the POS's own wording.
            return $this->fail('cart_refused', (string) $added['message'], ['item' => $resolved['item'], 'cart' => $this->cart()]);
        }

        if ($qr->qr_type === ProductQrCode::TYPE_UNIT) {
            Session::push('pos.smart_qr_units', $qr->id);
        }

        return ['ok' => true, 'code' => 'added', 'message' => (string) $added['message'], 'item' => $resolved['item'], 'cart' => $this->cart()];
    }

    /** Sets a line's quantity (the POS rule: not above stock). The line must be in this cashier's own cart. */
    public function setQuantity(int $cartId, int $quantity): array
    {
        $cart = $this->ownCart($cartId);
        if ($cart === null) {
            return $this->fail('not_in_cart', translate('That item is not in your cart.'), ['cart' => $this->cart()]);
        }
        $quantity = max(1, $quantity);
        $answer = PosUtility::updateCartItemQuantity($cart, ['cartId' => $cartId, 'quantity' => $quantity]);

        return ['ok' => (bool) $answer['success'], 'code' => $answer['success'] ? 'updated' : 'cart_refused', 'message' => (string) $answer['message'], 'cart' => $this->cart()];
    }

    public function remove(int $cartId): array
    {
        $cart = $this->ownCart($cartId);
        if ($cart !== null) {
            $cart->delete();
        }

        return ['ok' => true, 'code' => 'removed', 'message' => '', 'cart' => $this->cart()];
    }

    /**
     * The cart as the checkout will see it. Totals follow the POS order summary exactly: subtotal and tax from the stored
     * line price and tax, plus shipping and minus discount from the POS session.
     */
    public function cart(): array
    {
        $carts = get_pos_user_cart();
        $subtotal = 0.0;
        $tax = 0.0;
        $items = [];
        $count = 0;

        foreach ($carts as $line) {
            $product = $line->product;
            if ($product === null) {
                continue;
            }
            $stock = $product->stocks->where('variant', $line->variation)->first();
            $qty = (int) $line->quantity;
            $lineTotal = (float) $line->price * $qty;
            $subtotal += $lineTotal;
            $tax += (float) $line->tax * $qty;
            $count += $qty;
            $items[] = [
                'cart_id' => (int) $line->id,
                'product_id' => (int) $product->id,
                'name' => (string) $product->getTranslation('name'),
                'variant' => (string) $line->variation,
                'sku' => (string) ($stock->sku ?? '') !== '' ? (string) $stock->sku : ('P' . $product->id),
                'image' => uploaded_asset($stock && $stock->image ? $stock->image : $product->thumbnail_img),
                'qty' => $qty,
                'max' => (int) ($stock->qty ?? $qty),
                'min' => max(1, (int) $product->min_qty),
                'unit_price' => (float) $line->price,
                'unit_price_text' => single_price($line->price),
                'line_total' => $lineTotal,
                'line_total_text' => single_price($lineTotal),
            ];
        }

        $shipping = (float) Session::get('pos.shipping', 0);
        $discount = (float) Session::get('pos.discount', 0);
        $grand = $subtotal + $tax + $shipping - $discount;

        return [
            'items' => $items,
            'count' => $count,
            'lines' => count($items),
            'subtotal' => $subtotal, 'subtotal_text' => single_price($subtotal),
            'tax' => $tax, 'tax_text' => single_price($tax),
            'shipping' => $shipping, 'shipping_text' => single_price($shipping),
            'discount' => $discount, 'discount_text' => single_price($discount),
            'grand_total' => $grand, 'grand_total_text' => single_price($grand),
        ];
    }

    // ── helpers ──────────────────────────────────────────────────────────────────────────────────────────────────────

    /** The stock row a QR stands for: its own variation, or the product's only stock row. Null when it cannot be decided. */
    private function stockFor(ProductQrCode $qr, Product $product): ?ProductStock
    {
        if ($qr->variant_id) {
            return ProductStock::where('id', $qr->variant_id)->where('product_id', $product->id)->first();
        }
        $stocks = $product->stocks()->get();

        return $stocks->count() === 1 ? $stocks->first() : null;
    }

    private function item(Product $product, ProductStock $stock): array
    {
        $price = CartUtility::get_price($product, $stock, 1);

        return [
            'product_id' => (int) $product->id,
            'stock_id' => (int) $stock->id,
            'name' => (string) $product->getTranslation('name'),
            'variant' => (string) $stock->variant,
            'sku' => (string) ($stock->sku ?? '') !== '' ? (string) $stock->sku : ('P' . $product->id),
            'image' => uploaded_asset($stock->image ?: $product->thumbnail_img),
            'unit_price_text' => single_price($price),
            'stock_qty' => (int) $stock->qty,
        ];
    }

    private function ownCart(int $cartId): ?Cart
    {
        return get_pos_user_cart()->firstWhere('id', $cartId);
    }

    private function fail(string $code, string $message, array $extra = []): array
    {
        return ['ok' => false, 'code' => $code, 'message' => $message] + $extra;
    }
}
