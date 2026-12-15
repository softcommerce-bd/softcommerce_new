<!DOCTYPE html>
{{-- 38 x 25 mm QR label sheet. Same page for preview (on screen, enlarged) and print (real size, one label per page). --}}
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ translate('QR labels') }} - {{ $total }}</title>
    <style>
        /* Paper: the label itself. Margins are zero so the printer's own 3 mm gaps are the only whitespace. */
        @page { size: 38mm 25mm; margin: 0; }
        * { box-sizing: border-box; }
        html, body { margin: 0; padding: 0; background: #fff; }
        body { font-family: Arial, Helvetica, sans-serif; color: #000; -webkit-print-color-adjust: exact; print-color-adjust: exact; }

        /* 38 x 25 mm, 1.5 mm margin on every side. Left: QR (14.5 mm = 29 whole modules of 0.5 mm = 4 dots at 203 dpi). Right: text column. */
        .label {
            width: 38mm; height: 25mm; padding: 1.5mm; background: #fff; color: #000; overflow: hidden; position: relative;
            display: flex; align-items: stretch; gap: 2mm;
            page-break-after: always; break-after: page;
            font-family: Arial, Helvetica, "Noto Sans Bengali", "Nirmala UI", "Kalpurush", "SolaimanLipi", sans-serif;
        }
        .label:last-child { page-break-after: auto; break-after: auto; }
        .qr { flex: 0 0 {{ $qrMm }}mm; width: {{ $qrMm }}mm; height: {{ $qrMm }}mm; align-self: center; }
        .qr svg { display: block; width: 100%; height: 100%; }
        .info { flex: 1 1 0; min-width: 0; display: flex; flex-direction: column; justify-content: space-between; }
        .top, .bottom { min-width: 0; }
        .name { font-size: 7pt; font-weight: 700; line-height: 1.2; max-height: 2.4em; overflow: hidden; display: -webkit-box; -webkit-line-clamp: 2; line-clamp: 2; -webkit-box-orient: vertical; overflow-wrap: anywhere; }
        .sku, .variant { display: block; font-size: 6.5pt; line-height: 1.25; color: #3c3c3c; font-weight: 400; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .sku { margin-top: .5mm; }
        .price { display: block; font-size: 14pt; font-weight: 700; line-height: 1.05; white-space: nowrap; overflow: hidden; }
        .brand { display: block; margin-top: .9mm; font-size: 5.5pt; font-weight: 600; letter-spacing: .12em; line-height: 1.2; text-transform: uppercase; white-space: nowrap; overflow: hidden; color: #222; }

        /* ---- screen only: a toolbar and an enlarged preview ---- */
        .toolbar, .note { display: none; }
        @media screen {
            body { background: #e9e6e0; padding-bottom: 40px; }
            .toolbar { display: flex; flex-wrap: wrap; align-items: center; gap: 12px; position: sticky; top: 0; z-index: 5; padding: 12px 18px; background: #151517; color: #fff; }
            .toolbar h1 { font-size: 15px; margin: 0; font-weight: 700; }
            .toolbar .spacer { flex: 1; }
            .toolbar a, .toolbar button { font: 600 13px Arial; border: 0; border-radius: 10px; padding: 9px 16px; cursor: pointer; text-decoration: none; }
            .toolbar .back { background: rgba(255,255,255,.12); color: #fff; }
            .toolbar .print { background: #fa7319; color: #fff; }
            .note { display: block; max-width: 760px; margin: 16px auto 0; padding: 0 18px; font-size: 12.5px; line-height: 1.5; color: #4a423a; }
            .sheet { display: flex; flex-direction: column; align-items: center; gap: 3px; padding: 22px 18px; zoom: 3.2; } /* one label under the other, like the roll leaving the printer */
            .sheet .label { box-shadow: 0 0 0 .15mm #bbb, 0 .6mm 1.4mm rgba(0,0,0,.15); border-radius: .8mm; page-break-after: auto; position: relative; }
            .off { position: absolute; top: 0; right: 0; background: #e5484d; color: #fff; font: 700 3.4pt Arial; padding: .3mm 1mm; letter-spacing: .08em; }
        }
        @media print { .off { display: none; } .sheet { display: block; zoom: 1; padding: 0; margin: 0; width: 38mm; } }
    </style>
</head>
<body>
    <div class="toolbar">
        <h1>{{ translate('QR labels') }} &middot; {{ $total }} &times; 38 &times; 25 mm</h1>
        <span class="spacer"></span>
        <a class="back" href="{{ route('qrcodes.index') }}">{{ translate('Back') }}</a>
        <button class="print" id="print-btn" type="button">{{ translate('Print') }}</button>
    </div>
    <p class="note">
        {{ translate('Roll printing: every label is one 38 x 25 mm page and the printer feeds the roll label by label. Choose the label roll (38 x 25 mm, gap/label sensor) as paper, margins none, scale 100% (not "fit to page"). Printing again uses the same QR codes: no new code is made.') }}
    </p>

    <div class="sheet">
        @foreach ($labels as $label)
            @for ($i = 0; $i < $label['copies']; $i++)
                <div class="label">
                    @if ($label['disabled'])<span class="off">{{ translate('DISABLED') }}</span>@endif
                    <div class="qr">{!! $label['svg'] !!}</div>
                    <div class="info">
                        <div class="top">
                            <div class="name">{{ $label['name'] }}</div>
                            <span class="sku fit" data-min="4.8">{{ $label['sku'] }}</span>
                            @if ($label['variant'] !== '')<span class="variant">{{ $label['variant'] }}</span>@endif
                        </div>
                        <div class="bottom">
                            @php($len = max(1, mb_strlen($label['price'])))
                            <span class="price fit" data-min="8" style="font-size: {{ number_format(max(8, min(14, 18.5 / ($len * 0.2046))), 1) }}pt">{{ $label['price'] }}</span>
                            @if ($brand !== '')<span class="brand fit" data-min="4" data-brand="1">{{ $brand }}</span>@endif
                        </div>
                    </div>
                </div>
            @endfor
        @endforeach
    </div>

    <script>
        (function () {
            var items = @json(collect($labels)->mapWithKeys(fn ($l) => [$l['qr_id'] => $l['copies']]));
            var logged = false;
            // Shrinks text that would not fit the 18.5 mm column (long SKU, big price, long system name). Brand first tightens its letter spacing.
            function fit() {
                document.querySelectorAll('.fit').forEach(function (el) {
                    var size = parseFloat(getComputedStyle(el).fontSize) * 0.75, min = parseFloat(el.dataset.min) || 4, ls = 0.12;
                    el.style.fontSize = ''; el.style.letterSpacing = '';
                    size = parseFloat(getComputedStyle(el).fontSize) * 0.75;
                    var guard = 120, wrapped = false;
                    el.style.whiteSpace = ''; el.style.display = ''; el.style.webkitLineClamp = ''; el.style.maxHeight = '';
                    function over() { return wrapped ? el.scrollHeight > el.clientHeight + 0.5 : el.scrollWidth > el.clientWidth + 0.5; }
                    while (over() && guard-- > 0) {
                        if (el.dataset.brand && ls > 0.02) { ls -= 0.02; el.style.letterSpacing = ls + 'em'; continue; }
                        if (el.dataset.brand && !wrapped && size <= 4.8) {
                            // a very long System Name: two short lines instead of unreadably small type
                            wrapped = true; size = 5; el.style.fontSize = '5pt'; el.style.letterSpacing = '.06em'; el.style.whiteSpace = 'normal';
                            el.style.display = '-webkit-box'; el.style.webkitBoxOrient = 'vertical'; el.style.webkitLineClamp = '2'; el.style.maxHeight = '2.4em'; el.style.lineHeight = '1.2'; continue;
                        }
                        if (size <= min) break;
                        size -= 0.2; el.style.fontSize = size + 'pt';
                    }
                });
            }
            fit();
            window.addEventListener('load', fit);
            window.addEventListener('beforeprint', fit);
            if (document.fonts && document.fonts.ready) document.fonts.ready.then(fit);

            // The print is written to the history once per opening of the print dialog.
            function logPrint() {
                if (logged) return; logged = true;
                fetch(@json(route('qrcodes.print.log')), {
                    method: 'POST', credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content },
                    body: JSON.stringify({ items: items })
                }).catch(function () {});
            }
            document.getElementById('print-btn').addEventListener('click', function () { logPrint(); window.print(); });
            window.addEventListener('afterprint', function () { logged = false; });
        })();
    </script>
</body>
</html>
