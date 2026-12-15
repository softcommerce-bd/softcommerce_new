<?php

namespace App\Services;

use App\Models\Order;
use Mpdf\Mpdf;

/**
 * Courier pay slips as ONE combined PDF: exactly 3 in x 4 in (76.2 x 101.6 mm), one slip per page, no margins to scale,
 * no blank pages (each slip is a fixed-height, overflow-hidden box inside the page). Orders are read 50 at a time.
 */
class CourierPaySlipService
{
    public const WIDTH_MM = 76.2;
    public const HEIGHT_MM = 101.6;
    public const MAX_ORDERS = 500;

    /** @param array<int|string> $ids */
    public function render(array $ids): string
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) {
            throw new \InvalidArgumentException('No orders selected.');
        }
        if (count($ids) > self::MAX_ORDERS) {
            throw new \InvalidArgumentException('Select at most ' . self::MAX_ORDERS . ' orders at a time.');
        }

        $defaults = (new \Mpdf\Config\ConfigVariables())->getDefaults();
        $fonts = (new \Mpdf\Config\FontVariables())->getDefaults();
        $mpdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => [self::WIDTH_MM, self::HEIGHT_MM],
            'orientation' => 'P',
            'margin_left' => 2, 'margin_right' => 2, 'margin_top' => 2, 'margin_bottom' => 2,
            'margin_header' => 0, 'margin_footer' => 0,
            'autoPageBreak' => false,
            'fontDir' => array_merge($defaults['fontDir'], [resource_path('fonts')]),
            'fontdata' => $fonts['fontdata'] + ['solaiman' => ['R' => 'SolaimanLipi.ttf', 'B' => 'SolaimanLipi.ttf', 'useOTL' => 0xFF]],
            'default_font' => 'solaiman',
            'default_font_size' => 9,
        ]);
        $mpdf->SetTitle('Courier pay slips');

        $first = true;
        foreach (array_chunk($ids, 50) as $chunk) {
            $orders = Order::whereIn('id', $chunk)->get()->keyBy('id');
            foreach ($chunk as $id) {
                if (!isset($orders[$id])) {
                    continue;
                }
                if (!$first) {
                    $mpdf->AddPage();
                }
                $first = false;
                $mpdf->WriteHTML(view('backend.sales.courier_payslip', ['order' => $orders[$id]])->render());
            }
        }
        if ($first) {
            throw new \InvalidArgumentException('No valid orders found.');
        }

        return $mpdf->Output('', 'S');
    }
}
