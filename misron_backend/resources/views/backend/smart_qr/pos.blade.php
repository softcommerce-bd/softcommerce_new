@extends('backend.layouts.app')

@section('content')
    <div id="sqp" class="sqp" data-config="{{ json_encode($config) }}">

        <div class="aiz-titlebar text-left mt-2 mb-3">
            <div class="row align-items-center">
                <div class="col">
                    <h1 class="h3 mb-0">{{ translate('Smart QR POS') }}</h1>
                    <p class="text-muted fs-13 mb-0">{{ translate('Scan a product QR: it goes straight into the cart. Scan again to add another.') }}</p>
                </div>
                <div class="col-auto d-none d-md-block">
                    <a href="{{ route('poin-of-sales.index') }}" class="btn btn-light btn-sm">{{ translate('Classic POS') }}</a>
                </div>
            </div>
        </div>

        <div class="row gutters-10">
            {{-- ───────────────────────── scanner ───────────────────────── --}}
            <div class="col-xl-7 mb-3">
                <div class="card mb-3">
                    <div class="sqp-view" id="sqp-view">
                        <video id="sqp-video" playsinline muted autoplay></video>
                        <div class="sqp-frame" aria-hidden="true"><i></i><i></i><i></i><i></i></div>
                        <div class="sqp-state" id="sqp-state" role="status" aria-live="polite">{{ translate('Starting camera...') }}</div>
                        <div class="sqp-toasts" id="sqp-toasts" aria-live="polite"></div>
                        <div class="sqp-overlay" id="sqp-overlay" hidden>
                            <div class="sqp-overlay-msg" id="sqp-overlay-msg"></div>
                            <button type="button" class="btn btn-primary" id="sqp-retry">{{ translate('Retry') }}</button>
                        </div>
                    </div>
                    <div class="card-body">
                        <div class="row gutters-5 align-items-center">
                            <div class="col-12 col-md mb-2 mb-md-0">
                                <select id="sqp-camera" class="form-control" aria-label="{{ translate('Camera') }}">
                                    <option value="">{{ translate('Default camera') }}</option>
                                </select>
                            </div>
                            <div class="col-6 col-md-auto">
                                <button type="button" class="btn btn-light btn-block sqp-big" id="sqp-pause"><i class="las la-pause"></i> <span>{{ translate('Pause') }}</span></button>
                            </div>
                            <div class="col-6 col-md-auto">
                                <button type="button" class="btn btn-light btn-block sqp-big" id="sqp-sound" aria-pressed="true"><i class="las la-volume-up"></i> <span>{{ translate('Sound on') }}</span></button>
                            </div>
                        </div>
                        <form id="sqp-manual" class="mt-3" autocomplete="off">
                            <label class="fs-12 fw-600 mb-1" for="sqp-token">{{ translate('USB scanner or manual code') }}</label>
                            <div class="input-group">
                                <input type="text" id="sqp-token" class="form-control sqp-big" placeholder="SQ1.xxxxxxxxxxxxxxxxxxxxxx" inputmode="text" autocapitalize="off" spellcheck="false">
                                <div class="input-group-append"><button class="btn btn-primary sqp-big" type="submit">{{ translate('Add') }}</button></div>
                            </div>
                            <small class="text-muted">{{ translate('A USB scanner types the code and presses Enter: it works anywhere on this page.') }}</small>
                        </form>
                        <div class="d-flex align-items-center mt-3 fs-12">
                            <label class="mb-0 mr-2" for="sqp-cooldown">{{ translate('Scan cooldown') }}</label>
                            <select id="sqp-cooldown" class="form-control form-control-sm" style="width:auto">
                                @foreach ([800, 1000, 1200, 1500, 2000] as $ms)
                                    <option value="{{ $ms }}" @selected($cooldown == $ms)>{{ $ms }} ms</option>
                                @endforeach
                            </select>
                            <span class="text-muted ml-2">{{ translate('Same code is added again only after this time.') }}</span>
                        </div>
                    </div>
                </div>

                <div class="card">
                    <div class="card-header"><h5 class="mb-0 h6">{{ translate('Recently scanned') }}</h5></div>
                    <ul class="list-group list-group-flush" id="sqp-recent">
                        <li class="list-group-item text-muted fs-13" id="sqp-recent-empty">{{ translate('Nothing scanned yet.') }}</li>
                    </ul>
                </div>
            </div>

            {{-- ───────────────────────── cart ───────────────────────── --}}
            <div class="col-xl-5">
                <div class="card sqp-cart" id="sqp-cart">
                    <div class="card-header d-flex align-items-center">
                        <h5 class="mb-0 h6 flex-grow-1">{{ translate('Cart') }} <span class="badge badge-inline badge-primary ml-1" id="sqp-count">0</span></h5>
                        <button type="button" class="btn btn-icon btn-sm btn-light d-xl-none" id="sqp-cart-close" aria-label="{{ translate('Close cart') }}"><i class="las la-times"></i></button>
                    </div>
                    <div class="sqp-lines" id="sqp-lines"></div>
                    <div class="card-body border-top">
                        <div class="sqp-row"><span>{{ translate('Subtotal') }}</span><strong id="sqp-subtotal"></strong></div>
                        <div class="sqp-row"><span>{{ translate('Tax') }}</span><strong id="sqp-tax"></strong></div>
                        <div class="sqp-row align-items-center">
                            <span>{{ translate('Discount') }}</span>
                            <input type="number" min="0" step="any" id="sqp-discount" class="form-control form-control-sm text-right" style="width:110px" aria-label="{{ translate('Discount') }}">
                        </div>
                        <div class="sqp-row"><span>{{ translate('Shipping') }}</span><strong id="sqp-shipping"></strong></div>
                        <div class="sqp-row sqp-grand"><span>{{ translate('Grand total') }}</span><strong id="sqp-grand"></strong></div>
                        <button type="button" class="btn btn-primary btn-block btn-lg mt-3 sqp-big" id="sqp-checkout" disabled>
                            {{ translate('Checkout') }} <i class="las la-arrow-right"></i>
                        </button>
                        <small class="text-muted d-block mt-2">{{ translate('Checkout opens the POS with this cart for payment. Stock is checked again there.') }}</small>
                    </div>
                </div>
            </div>
        </div>

        <div class="sqp-backdrop d-xl-none" id="sqp-backdrop"></div>
        {{-- phone: a bar that opens the cart as a sheet, so the scanner stays on screen --}}
        <button type="button" class="sqp-bar d-xl-none" id="sqp-bar">
            <span class="sqp-bar-count" id="sqp-bar-count">0</span>
            <span class="sqp-bar-label">{{ translate('View cart') }}</span>
            <strong id="sqp-bar-total"></strong>
            <i class="las la-angle-up"></i>
        </button>
    </div>

    <style>
        .sqp-big { min-height: 46px; font-weight: 600; }
        .sqp-view { position: relative; background: #0b0b0c; border-radius: inherit; overflow: hidden; aspect-ratio: 4 / 3; }
        @media (max-width: 575px) { .sqp-view { aspect-ratio: 3 / 4; max-height: 62vh; } }
        .sqp-view video { width: 100%; height: 100%; object-fit: cover; display: block; }
        .sqp-frame { position: absolute; inset: 14% 14%; pointer-events: none; }
        .sqp-frame i { position: absolute; width: 34px; height: 34px; border: 3px solid rgba(255,255,255,.9); transition: border-color .15s; }
        .sqp-frame i:nth-child(1) { top: 0; left: 0; border-right: 0; border-bottom: 0; border-top-left-radius: 10px; }
        .sqp-frame i:nth-child(2) { top: 0; right: 0; border-left: 0; border-bottom: 0; border-top-right-radius: 10px; }
        .sqp-frame i:nth-child(3) { bottom: 0; left: 0; border-right: 0; border-top: 0; border-bottom-left-radius: 10px; }
        .sqp-frame i:nth-child(4) { bottom: 0; right: 0; border-left: 0; border-top: 0; border-bottom-right-radius: 10px; }
        .sqp-view.sqp-ok .sqp-frame i { border-color: #22c55e; }
        .sqp-view.sqp-err .sqp-frame i { border-color: #ef4444; }
        .sqp-view.sqp-ok::after, .sqp-view.sqp-err::after { content: ""; position: absolute; inset: 0; pointer-events: none; box-shadow: inset 0 0 0 5px #22c55e; animation: sqp-flash .6s ease-out forwards; }
        .sqp-view.sqp-err::after { box-shadow: inset 0 0 0 5px #ef4444; }
        @keyframes sqp-flash { from { opacity: 1; } to { opacity: 0; } }
        .sqp-state { position: absolute; left: 12px; top: 12px; padding: 4px 11px; border-radius: 999px; background: rgba(0,0,0,.55); color: #fff; font-size: 12px; }
        .sqp-toasts { position: absolute; left: 12px; right: 12px; bottom: 12px; display: flex; flex-direction: column; gap: 6px; pointer-events: none; }
        .sqp-toast { padding: 9px 13px; border-radius: 12px; font-size: 13.5px; font-weight: 600; color: #fff; background: rgba(17,17,19,.86); display: flex; gap: 10px; align-items: center; animation: sqp-in .18s ease-out; }
        .sqp-toast.ok { background: rgba(21,128,61,.94); } .sqp-toast.err { background: rgba(185,28,28,.94); }
        .sqp-toast img { width: 34px; height: 34px; border-radius: 8px; object-fit: cover; background: #fff; }
        @keyframes sqp-in { from { opacity: 0; transform: translateY(6px); } }
        .sqp-overlay { position: absolute; inset: 0; background: rgba(11,11,12,.82); color: #fff; display: flex; flex-direction: column; gap: 14px; align-items: center; justify-content: center; text-align: center; padding: 24px; }
        .sqp-overlay[hidden] { display: none; }
        .sqp-overlay-msg { max-width: 420px; line-height: 1.5; }

        .sqp-lines { max-height: 48vh; overflow-y: auto; }
        .sqp-line { display: grid; grid-template-columns: 52px 1fr auto; gap: 10px; padding: 10px 14px; border-bottom: 1px solid rgba(120,110,100,.18); align-items: center; }
        .sqp-line img { width: 52px; height: 52px; object-fit: cover; border-radius: 10px; background: #f1efe9; }
        .sqp-line .nm { font-weight: 600; font-size: 13.5px; line-height: 1.3; }
        .sqp-line .sub { font-size: 11.5px; opacity: .65; }
        .sqp-qty { display: inline-flex; align-items: center; border: 1px solid rgba(120,110,100,.3); border-radius: 12px; overflow: hidden; margin-top: 6px; }
        .sqp-qty button { width: 38px; height: 36px; border: 0; background: transparent; font-size: 18px; line-height: 1; }
        .sqp-qty input { width: 46px; height: 36px; border: 0; text-align: center; font-weight: 700; background: transparent; }
        .sqp-line .tot { text-align: right; font-weight: 700; white-space: nowrap; }
        .sqp-line .del { border: 0; background: transparent; color: #dc2626; font-size: 18px; padding: 4px; }
        .sqp-empty { padding: 34px 16px; text-align: center; opacity: .6; }
        .sqp-row { display: flex; justify-content: space-between; padding: 4px 0; font-size: 13.5px; }
        .sqp-grand { font-size: 17px; border-top: 1px dashed rgba(120,110,100,.4); margin-top: 6px; padding-top: 10px; }
        .sqp-recent-item { display: flex; align-items: center; gap: 10px; }
        .sqp-recent-item img { width: 36px; height: 36px; border-radius: 8px; object-fit: cover; background: #f1efe9; }

        .sqp-bar, .sqp-backdrop { display: none; }
        @media (max-width: 1199px) {
            .sqp-bar { position: fixed; left: 10px; right: 10px; bottom: 10px; z-index: 1030; display: flex; align-items: center; gap: 10px; padding: 12px 16px; border: 0; border-radius: 16px; background: #151517; color: #fff; box-shadow: 0 12px 30px rgba(0,0,0,.35); }
            .sqp-bar-count { min-width: 26px; height: 26px; border-radius: 999px; background: var(--primary, #fa7319); display: grid; place-items: center; font-weight: 700; font-size: 13px; }
            .sqp-bar-label { flex: 1; text-align: left; font-weight: 600; }
            .sqp .sqp-cart { position: fixed; left: 0; right: 0; bottom: 0; z-index: 1040; margin: 0; max-height: 78vh; border-radius: 20px 20px 0 0 !important; transform: translateY(105%); transition: transform .25s ease; overflow-y: auto; }
            .sqp .sqp-cart.open { transform: none; }
            /* the sheet is solid (the theme's cards are glass, which would let the page show through) and dims what is behind it */
            .sqp .sqp-cart.card { background: var(--ui-solid, #fff) !important; -webkit-backdrop-filter: none !important; backdrop-filter: none !important; }
            .sqp-backdrop { display: block; position: fixed; inset: 0; z-index: 1035; background: rgba(11,11,12,.5); opacity: 0; pointer-events: none; transition: opacity .2s; }
            .sqp.cart-open .sqp-backdrop { opacity: 1; pointer-events: auto; }
            .sqp.cart-open .sqp-bar { display: none; }
            .sqp-lines { max-height: 34vh; }
            .sqp { padding-bottom: 72px; }
        }
        @media (prefers-reduced-motion: reduce) { .sqp * { animation: none !important; transition: none !important; } }
    </style>
@endsection

@section('script')
    <script src="{{ static_asset('assets/vendor/zxing/zxing-library-0.21.3.min.js') }}"></script>
    <script src="{{ static_asset('assets/js/smart-qr-pos.js') }}?v={{ @filemtime(public_path('assets/js/smart-qr-pos.js')) ?: 1 }}"></script>
@endsection
