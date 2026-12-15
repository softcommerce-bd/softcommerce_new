<?php

namespace App\Services\SmartQr;

use App\Models\Product;
use App\Models\ProductQrCode;
use App\Models\ProductQrLog;
use App\Models\ProductStock;
use App\Models\User;
use App\Utility\CartUtility;
use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Creates, finds, switches off and draws the permanent QR codes of Smart QR POS.
 *
 * The one place that knows how a token is made and what a QR contains: generation (single and bulk, idempotent), the
 * label data and the SVG. A QR carries only its token (prefixed so a scanner can tell it from a barcode); product, price and
 * stock are looked up on the server when it is scanned.
 */
class QrCodeService
{
    /** Marks a SoftCommerce QR; version number leaves room to change the format later. */
    public const PREFIX = 'SQ1.';
    public const TOKEN_LENGTH = 22;
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';

    // ── Tokens ───────────────────────────────────────────────────────────────────────────────────────────────────────

    /** 22 characters from a 62-letter alphabet, drawn with random_int: about 131 bits, unguessable. */
    public function newToken(): string
    {
        $token = '';
        $max = strlen(self::ALPHABET) - 1;
        for ($i = 0; $i < self::TOKEN_LENGTH; $i++) {
            $token .= self::ALPHABET[random_int(0, $max)];
        }

        return $token;
    }

    /** What is encoded in the QR image. */
    public function payload(string $token): string
    {
        return self::PREFIX . $token;
    }

    /**
     * The token inside whatever a scanner delivered, or null when it is not one of ours. A bare token (typed by hand) is
     * accepted as well as the prefixed form.
     */
    public static function extractToken(?string $scanned): ?string
    {
        $text = trim((string) $scanned);
        if (str_starts_with($text, self::PREFIX)) {
            $text = substr($text, strlen(self::PREFIX));
        }

        return preg_match('/^[A-Za-z0-9]{' . self::TOKEN_LENGTH . '}$/', $text) === 1 ? $text : null;
    }

    // ── Generation ───────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The stock rows a product needs a QR for: none (one QR for the product) when it has a single stock row, otherwise one
     * per variation, so that scanning picks the exact size or colour.
     *
     * @return Collection<int, ProductStock|null>
     */
    public function targets(Product $product): Collection
    {
        $stocks = $product->stocks()->get();

        return $stocks->count() > 1 ? $stocks->values() : collect([null]);
    }

    /**
     * The product-level QR for a product (or one variation), created on first use and reused ever after. Calling it twice, or
     * from two requests at once, returns the same QR: the unique scope_key decides.
     *
     * @return array{0: ProductQrCode, 1: bool} the QR and whether it was created now
     */
    public function ensureProductQr(Product $product, ?ProductStock $stock, ?User $by = null): array
    {
        $scope = 'p' . $product->id . ':' . ($stock->id ?? 0);

        $existing = ProductQrCode::where('scope_key', $scope)->first();
        if ($existing) {
            return [$existing, false];
        }

        for ($attempt = 0; $attempt < 5; $attempt++) {
            try {
                $qr = ProductQrCode::create([
                    'product_id' => $product->id,
                    'variant_id' => $stock->id ?? null,
                    'qr_token' => $this->newToken(),
                    'qr_type' => ProductQrCode::TYPE_PRODUCT,
                    'scope_key' => $scope,
                    'status' => ProductQrCode::ACTIVE,
                    'generated_by' => $by->id ?? null,
                ]);
                $this->log($qr, 'generated', $by);

                return [$qr, true];
            } catch (QueryException $e) {
                // A parallel request created it first, or the token collided: look again, or draw another token.
                $existing = ProductQrCode::where('scope_key', $scope)->first();
                if ($existing) {
                    return [$existing, false];
                }
                if ($attempt === 4) {
                    throw $e;
                }
            }
        }

        throw new \RuntimeException('Could not create a QR code.');
    }

    /**
     * Generates the QR codes for a set of products (all their variations). Existing ones are reused.
     *
     * @param  iterable<int>  $productIds
     * @return array{created: int, existing: int, codes: Collection<int, ProductQrCode>}
     */
    public function generateForProducts(iterable $productIds, ?User $by = null): array
    {
        $created = 0;
        $existing = 0;
        $codes = collect();

        $products = Product::whereIn('id', collect($productIds)->map(fn ($id) => (int) $id)->unique()->all())->physical()->get();
        foreach ($products as $product) {
            foreach ($this->targets($product) as $stock) {
                [$qr, $isNew] = $this->ensureProductQr($product, $stock, $by);
                $isNew ? $created++ : $existing++;
                $codes->push($qr);
            }
        }

        return ['created' => $created, 'existing' => $existing, 'codes' => $codes];
    }

    /**
     * Optional unit tracking: one extra QR for one physical unit of a variation. The unit_code is the unit's own identifier
     * (a serial number or a label sequence). Does not touch stock; see QrPosService for how scanning treats it.
     */
    public function createUnitQr(Product $product, ?ProductStock $stock, string $unitCode, ?User $by = null): ProductQrCode
    {
        $qr = ProductQrCode::create([
            'product_id' => $product->id,
            'variant_id' => $stock->id ?? null,
            'qr_token' => $this->newToken(),
            'qr_type' => ProductQrCode::TYPE_UNIT,
            'unit_code' => $unitCode,
            'status' => ProductQrCode::ACTIVE,
            'generated_by' => $by->id ?? null,
        ]);
        $this->log($qr, 'generated', $by, ['unit_code' => $unitCode]);

        return $qr;
    }

    public function setStatus(ProductQrCode $qr, string $status, ?User $by = null): ProductQrCode
    {
        if (!in_array($status, [ProductQrCode::ACTIVE, ProductQrCode::DISABLED], true)) {
            throw new \InvalidArgumentException('Unknown QR status.');
        }
        if ($qr->status !== $status) {
            $qr->status = $status;
            $qr->save();
            $this->log($qr, $status === ProductQrCode::ACTIVE ? 'enabled' : 'disabled', $by);
        }

        return $qr;
    }

    // ── Printing ─────────────────────────────────────────────────────────────────────────────────────────────────────

    /** Counts and logs a print. The QR (and so its token) stays exactly as it was: a reprint never makes a new code. */
    public function recordPrint(ProductQrCode $qr, int $copies, ?User $by = null, string $source = 'single'): void
    {
        $copies = max(1, min(500, $copies));
        DB::table('product_qr_codes')->where('id', $qr->id)->update([
            'print_count' => DB::raw('print_count + ' . $copies),
            'last_printed_at' => now(),
        ]);
        $this->log($qr, 'printed', $by, ['source' => $source], $copies);
    }

    public function log(?ProductQrCode $qr, string $action, ?User $by = null, array $meta = [], ?int $copies = null): void
    {
        ProductQrLog::create([
            'product_qr_code_id' => $qr->id ?? null,
            'user_id' => $by->id ?? null,
            'action' => $action,
            'copies' => $copies,
            'meta' => $meta ? json_encode($meta) : null,
            'ip_address' => request()->ip(),
            'created_at' => now(),
        ]);
    }

    // ── Label content ────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * What a label shows. The price is the same figure the POS would charge for one unit (variation price with the product
     * discount), so a label and the till never disagree.
     *
     * @return array{name: string, variant: string, sku: string, price: string, payload: string, svg: string}
     */
    public function labelData(ProductQrCode $qr): array
    {
        $product = $qr->product;
        $stock = $qr->stock ?: ($product->stocks()->first());
        $price = $stock ? CartUtility::get_price($product, $stock, 1) : $product->unit_price;

        return [
            'name' => self::smartTruncate((string) $product->getTranslation('name'), 30),
            'variant' => $stock && $stock->variant ? self::smartTruncate(str_replace('-', ' / ', $stock->variant), 18) : '',
            'sku' => (string) ($stock->sku ?? '') !== '' ? (string) $stock->sku : ('P' . $product->id),
            'price' => single_price($price),
            'payload' => $this->payload($qr->qr_token),
            'svg' => $this->svg($this->payload($qr->qr_token), 0),
        ];
    }

    /** Cuts at a word boundary and adds an ellipsis; never leaves a dangling "-" or "(". */
    public static function smartTruncate(string $text, int $limit): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text));
        if (mb_strlen($text) <= $limit) {
            return $text;
        }
        $cut = mb_substr($text, 0, $limit - 1);
        $space = mb_strrpos($cut, ' ');
        if ($space !== false && $space > $limit * 0.55) {
            $cut = mb_substr($cut, 0, $space);
        }

        return rtrim($cut, " -–(,.:;/") . '…';
    }

    /**
     * The QR as an SVG made of whole modules, so it prints sharp at any resolution: width and height are set in CSS (mm) by the
     * label; the drawing is crisp-edged with a 2-module quiet zone inside the box. Error correction M.
     */
    public function svg(string $payload, int $quiet = 2): string
    {
        $matrix = Encoder::encode($payload, ErrorCorrectionLevel::M(), 'UTF-8')->getMatrix();
        $size = $matrix->getWidth();
        $total = $size + 2 * $quiet;

        $path = '';
        for ($y = 0; $y < $size; $y++) {
            $x = 0;
            while ($x < $size) {
                if ($matrix->get($x, $y) === 1) {
                    $start = $x;
                    while ($x < $size && $matrix->get($x, $y) === 1) {
                        $x++;
                    }
                    $path .= 'M' . ($start + $quiet) . ' ' . ($y + $quiet) . 'h' . ($x - $start) . 'v1h-' . ($x - $start) . 'z';
                } else {
                    $x++;
                }
            }
        }

        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $total . ' ' . $total . '" shape-rendering="crispEdges" role="img" aria-label="QR code">'
            . '<rect width="' . $total . '" height="' . $total . '" fill="#fff"/><path d="' . $path . '" fill="#000"/></svg>';
    }

    /** Number of modules per side for a payload (used to size the label so a module is a whole number of printer dots). */
    public function modules(string $payload): int
    {
        return Encoder::encode($payload, ErrorCorrectionLevel::M(), 'UTF-8')->getMatrix()->getWidth();
    }
}
