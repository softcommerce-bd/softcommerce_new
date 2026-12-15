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

        .label {
            width: 38mm; height: 25mm; padding: 1.3mm 1.4mm; background: #fff; color: #000; overflow: hidden;
            display: flex; align-items: stretch; gap: 1.2mm;
            page-break-after: always; break-after: page;
        }
        .label:last-child { page-break-after: auto; break-after: auto; }
        /* One module = 0.5 mm = 4 dots at 203 dpi (5.9 at 300 dpi). The box includes a 2-module quiet zone; the label margin adds more. */
        .qr { flex: 0 0 {{ $qrMm }}mm; width: {{ $qrMm }}mm; height: {{ $qrMm }}mm; align-self: center; }
        .qr svg { display: block; width: 100%; height: 100%; }
        .info { flex: 1 1 auto; min-width: 0; display: flex; flex-direction: column; justify-content: space-between; }
        .name { font-size: 5.6pt; font-weight: 700; line-height: 1.14; max-height: 3.42em; overflow: hidden; display: -webkit-box; -webkit-line-clamp: 3; -webkit-box-orient: vertical; word-break: break-word; }
        .meta { font-size: 4.6pt; line-height: 1.2; margin-top: .3mm; }
        .meta .sku { font-family: "Courier New", monospace; letter-spacing: .02em; }
        .price { font-size: 9.2pt; font-weight: 800; line-height: 1; letter-spacing: -.01em; white-space: nowrap; }
        .brand { font-size: 3.3pt; font-weight: 700; letter-spacing: .16em; text-transform: uppercase; }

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
            .sheet { display: flex; flex-wrap: wrap; gap: 14px; padding: 22px 18px; zoom: 3.2; }
            .sheet .label { box-shadow: 0 0 0 .15mm #bbb, 0 .6mm 1.4mm rgba(0,0,0,.15); border-radius: .8mm; page-break-after: auto; position: relative; }
            .off { position: absolute; top: 0; right: 0; background: #e5484d; color: #fff; font: 700 3.4pt Arial; padding: .3mm 1mm; letter-spacing: .08em; }
        }
        @media print { .off { display: none; } .sheet { display: block; zoom: 1; } }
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
        {{ translate('Set the printer paper to 38 x 25 mm, margins none, scale 100% (not "fit to page"). Printing again uses the same QR codes: no new code is made.') }}
    </p>

    <div class="sheet">
        @foreach ($labels as $label)
            @for ($i = 0; $i < $label['copies']; $i++)
                <div class="label">
                    @if ($label['disabled'])<span class="off">{{ translate('DISABLED') }}</span>@endif
                    <div class="qr">{!! $label['svg'] !!}</div>
                    <div class="info">
                        <div>
                            <div class="name">{{ $label['name'] }}</div>
                            <div class="meta">
                                @if ($label['variant'] !== '')<div>{{ $label['variant'] }}</div>@endif
                                <div class="sku">{{ $label['sku'] }}</div>
                            </div>
                        </div>
                        <div>
                            <div class="price">{{ $label['price'] }}</div>
                            <div class="brand">SoftCommerce</div>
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
