@php
    /*
     * Courier pay slip, 3 in x 4 in (76.2 x 101.6 mm). One slip = one page: the box below is fixed-height with overflow hidden,
     * so a long address can never push a second page. Printer: 3 x 4 in paper, 100% scale, no margins, no headers/footers.
     */
    $ship = json_decode($order->shipping_address) ?: new \stdClass();
    $cod = $order->due_amount > 0 ? (float) $order->due_amount : (float) $order->grand_total;   // same rule the courier API receives
    $consignment = $order->steadfast_id ?: ($order->pathao_id ?: $order->courier_tracking_id);
    $courier = $order->courier_name ? ucfirst($order->courier_name) : ($order->steadfast_id ? 'Steadfast' : ($order->pathao_id ? 'Pathao' : ''));
    $logoId = get_setting('system_logo_black') ?: get_setting('header_logo');
    $qrUrl = route('invoice.download', $order->id);                                            // the package QR, unchanged
    $qr = str_replace('<?xml version="1.0" encoding="UTF-8"?>', '', QrCode::size(78)->margin(0)->generate($qrUrl));
    $site = get_setting('site_name') ?: config('app.name');
@endphp
<div style="width:72mm; height:95mm; overflow:hidden; font-family:solaiman; font-size:10pt; line-height:1.3;">
    <table style="width:100%; border-collapse:collapse;">
        <tr>
            <td style="width:62%; vertical-align:top;">
                @if ($logoId)
                    <img src="{{ uploaded_asset($logoId) }}" style="height:7mm;" alt="">
                @else
                    <div style="font-size:13pt; font-weight:bold;">{{ $site }}</div>
                @endif
                <div style="font-size:7.5pt; margin-top:1mm;">{{ get_setting('contact_phone') }}</div>
                <div style="font-size:7.5pt;">{{ parse_url(config('app.url'), PHP_URL_HOST) }}</div>
            </td>
            <td style="width:38%; text-align:right; vertical-align:top;">{!! $qr !!}</td>
        </tr>
    </table>

    <table style="width:100%; border-collapse:collapse; margin-top:1.5mm; border-top:0.4mm solid #000; border-bottom:0.4mm solid #000;">
        <tr><td style="padding:1mm 0;"><b>অর্ডার / Order:</b> {{ $order->code }}</td><td style="text-align:right; padding:1mm 0;">{{ date('d M Y', $order->date) }}</td></tr>
        <tr><td style="padding:0 0 1mm;"><b>কুরিয়ার / Courier:</b> {{ $courier ?: '—' }}</td><td style="text-align:right; padding:0 0 1mm;"><b>CN:</b> {{ $consignment ?: '—' }}</td></tr>
    </table>

    <div style="margin-top:1.5mm; font-size:9pt;">
        <b>প্রাপক / Deliver to</b><br>
        <span style="font-size:10.5pt; font-weight:bold;">{{ $ship->name ?? '' }}</span><br>
        <b>মোবাইল / Mobile:</b> {{ $ship->phone ?? '' }}<br>
        <span style="font-size:9.5pt;">{{ \Illuminate\Support\Str::limit($ship->address ?? '', 150, '…') }}</span>
    </div>

    <table style="width:100%; border:0.5mm solid #000; margin-top:2mm; border-collapse:collapse;">
        <tr>
            <td style="padding:1.5mm 2mm;"><b>সংগ্রহযোগ্য টাকা / COD</b></td>
            <td style="padding:1.5mm 2mm; text-align:right; font-size:14pt; font-weight:bold;">{{ number_format($cod, 0) }} Tk</td>
        </tr>
    </table>

    <div style="margin-top:2mm; font-size:7pt; text-align:center;">
        বিঃ দ্রঃ পার্সেল রিটার্ন বা এক্সচেঞ্জ করলে ডেলিভারি চার্জ প্রদান করতে হবে।
    </div>
</div>
