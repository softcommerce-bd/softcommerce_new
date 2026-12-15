<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductQrCode;
use App\Models\ProductQrLog;
use App\Services\SmartQr\QrCodeService;
use App\Utility\CategoryUtility;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * QR Code Management: find products, generate their QR codes, switch codes on and off, print labels, read the history.
 * Independent of the barcode screens. Printing a QR that already exists reuses its token; only generation makes new ones.
 */
class QrCodeController extends Controller
{
    public function __construct(private QrCodeService $qr)
    {
        $this->middleware(['permission:manage_qr_codes'])->except(['labels', 'printLog']);
        $this->middleware(['permission:print_qr_labels'])->only(['labels', 'printLog']);
    }

    public function index(Request $request)
    {
        $search = trim((string) $request->query('q', ''));
        $status = (string) $request->query('status', 'all');
        $categoryId = $request->query('category');

        $products = Product::query()->physical()->where('added_by', 'admin');

        if ($search !== '') {
            $products->where(function ($q) use ($search) {
                $q->where('name', 'like', '%' . $search . '%')
                    ->orWhere('barcode', $search)
                    ->orWhereIn('id', DB::table('product_stocks')->where('sku', 'like', '%' . $search . '%')->select('product_id'));
            });
        }
        if ($categoryId) {
            $ids = CategoryUtility::children_ids((int) $categoryId);
            $ids[] = (int) $categoryId;
            $products->whereIn('category_id', $ids);
        }
        if ($status === 'none') {
            $products->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('product_qr_codes')->whereColumn('product_qr_codes.product_id', 'products.id'));
        } elseif (in_array($status, ['active', 'disabled'], true)) {
            $products->whereExists(fn ($q) => $q->select(DB::raw(1))->from('product_qr_codes')->whereColumn('product_qr_codes.product_id', 'products.id')->where('status', $status));
        } elseif ($status === 'has') {
            $products->whereExists(fn ($q) => $q->select(DB::raw(1))->from('product_qr_codes')->whereColumn('product_qr_codes.product_id', 'products.id'));
        }

        $products = $products->with('stocks')->orderByDesc('id')->paginate(20)->appends($request->query());

        // One query for every QR on this page, grouped by product.
        $codes = ProductQrCode::whereIn('product_id', $products->pluck('id'))->where('qr_type', ProductQrCode::TYPE_PRODUCT)->get()->groupBy('product_id');

        return view('backend.smart_qr.index', [
            'products' => $products,
            'codes' => $codes,
            'categories' => Category::where('parent_id', 0)->with('childrenCategories')->get(),
            'filters' => ['q' => $search, 'status' => $status, 'category' => $categoryId],
        ]);
    }

    /** Generates (or finds) the QR codes of the chosen products. Safe to repeat: existing codes are reused. */
    public function generate(Request $request)
    {
        $data = $request->validate(['product_ids' => 'required|array|min:1|max:500', 'product_ids.*' => 'integer']);
        $result = $this->qr->generateForProducts($data['product_ids'], $request->user());

        $message = translate('QR codes ready') . ': ' . $result['created'] . ' ' . translate('new') . ', ' . $result['existing'] . ' ' . translate('already existed') . '.';
        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'created' => $result['created'], 'existing' => $result['existing'], 'ids' => $result['codes']->pluck('id'), 'message' => $message]);
        }
        flash($message)->success();

        return back();
    }

    /** Switches one QR on or off. A disabled QR is refused by the POS; its token and history stay. */
    public function status(Request $request, int $id)
    {
        $data = $request->validate(['status' => 'required|in:active,disabled']);
        $qr = ProductQrCode::findOrFail($id);
        $this->qr->setStatus($qr, $data['status'], $request->user());

        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'status' => $qr->status]);
        }
        flash(translate('QR code updated'))->success();

        return back();
    }

    /**
     * Print preview and print page for the 38 x 25 mm label. Takes QR ids with copies (items[id]=copies) or product ids
     * (generating missing QR codes first, as printing a label of a product with no QR yet is what a shop owner means). Nothing
     * about a QR changes by being shown here.
     */
    public function labels(Request $request)
    {
        $copiesById = [];
        foreach ((array) $request->input('items', []) as $id => $copies) {
            $copiesById[(int) $id] = max(1, min(500, (int) $copies));
        }

        if ($request->filled('product_ids')) {
            $perProduct = max(1, min(500, (int) $request->input('copies', 1)));
            $result = $this->qr->generateForProducts((array) $request->input('product_ids'), $request->user());
            foreach ($result['codes'] as $code) {
                $copiesById[$code->id] = $perProduct;
            }
        }

        $codes = ProductQrCode::with(['product', 'stock'])->whereIn('id', array_keys($copiesById))->get()->keyBy('id');
        $labels = [];
        foreach ($copiesById as $id => $copies) {
            $code = $codes->get($id);
            if ($code === null || $code->product === null) {
                continue;
            }
            $data = $this->qr->labelData($code);
            $labels[] = ['qr_id' => $code->id, 'copies' => $copies, 'disabled' => !$code->isActive()] + $data;
        }

        abort_if($labels === [], 404, 'No labels to print.');

        $modules = $this->qr->modules($labels[0]['payload']);

        return view('backend.smart_qr.labels', [
            'labels' => $labels,
            'moduleMm' => 0.5,
            'qrMm' => $modules * 0.5, // the symbol alone: the 1.5 mm label margin and the 2 mm gutter are its quiet zone
            'brand' => trim((string) get_setting('site_name')), // existing System Name setting; empty hides the line
            'total' => array_sum(array_column($labels, 'copies')),
        ]);
    }

    /** Called when the print dialog opens: counts the print and writes it to the history. */
    public function printLog(Request $request)
    {
        $data = $request->validate(['items' => 'required|array|min:1|max:500', 'items.*' => 'integer|min:1|max:500']);
        foreach (ProductQrCode::whereIn('id', array_keys($data['items']))->get() as $code) {
            $this->qr->recordPrint($code, (int) $data['items'][$code->id], $request->user(), count($data['items']) > 1 ? 'bulk' : 'single');
        }

        return response()->json(['ok' => true]);
    }

    public function history(Request $request)
    {
        $logs = ProductQrLog::with(['qr.product', 'user'])
            ->when($request->query('action'), fn ($q, $a) => $q->where('action', $a))
            ->orderByDesc('id')->paginate(40)->appends($request->query());

        return view('backend.smart_qr.history', ['logs' => $logs, 'action' => $request->query('action')]);
    }
}
