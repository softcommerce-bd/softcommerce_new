@extends('backend.layouts.app')

@section('content')
    <div class="aiz-titlebar text-left mt-2 mb-3">
        <div class="row align-items-center">
            <div class="col-md-8">
                <h1 class="h3">{{ translate('Order QR Scanner') }}</h1>
                <p class="text-muted mb-0 fs-13">{{ translate('Scan the QR on the package slip. Confirmed orders become Pickup. A Pickup order scanned again after 24 hours becomes Courier Return and its stock goes back.') }}</p>
            </div>
            <div class="col-md-4 text-md-right mt-2 mt-md-0">
                <a href="{{ route('all_orders.index') }}" class="btn btn-light"><i class="las la-list"></i> {{ translate('All Orders') }}</a>
            </div>
        </div>
    </div>

    <div id="osc" class="osc" data-config='@json($config)'>
        <div class="row gutters-10">
            <div class="col-xl-7 mb-3">
                <div class="card mb-0">
                    <div class="osc-view" id="osc-view">
                        <video id="osc-video" playsinline muted></video>
                        <div class="osc-frame"><i></i><i></i><i></i><i></i></div>
                        <div class="osc-state" id="osc-state"></div>
                        <div class="osc-overlay" id="osc-overlay" hidden>
                            <div class="osc-overlay-msg" id="osc-overlay-msg"></div>
                            <button type="button" class="btn btn-primary" id="osc-retry">{{ translate('Retry camera') }}</button>
                        </div>
                    </div>
                    <div class="card-body">
                        <div class="row gutters-5">
                            <div class="col-sm-6 mb-2">
                                <select id="osc-camera" class="form-control" aria-label="{{ translate('Camera') }}"><option value="">{{ translate('Default camera') }}</option></select>
                            </div>
                            <div class="col-6 col-sm-3 mb-2"><button type="button" class="btn btn-light btn-block" id="osc-pause"><i class="las la-pause"></i> <span>{{ translate('Pause') }}</span></button></div>
                            <div class="col-6 col-sm-3 mb-2"><button type="button" class="btn btn-light btn-block" id="osc-sound" aria-pressed="true"><i class="las la-volume-up"></i> <span>{{ translate('Sound on') }}</span></button></div>
                        </div>
                        <div class="row gutters-5 align-items-center">
                            <div class="col-sm-6 mb-2 mb-sm-0">
                                <label class="fs-12 text-muted mb-1">{{ translate('USB / wireless scanner ends each scan with') }}</label>
                                <select id="osc-suffix" class="form-control">
                                    <option value="Enter">Enter</option>
                                    <option value="Tab">Tab</option>
                                    <option value="none">{{ translate('Nothing (auto after a short pause)') }}</option>
                                </select>
                            </div>
                            <div class="col-sm-6">
                                <form id="osc-manual" autocomplete="off" class="mt-sm-4">
                                    <div class="input-group">
                                        <input type="text" id="osc-code" class="form-control" placeholder="{{ translate('Type or paste order code / link') }}" inputmode="text">
                                        <div class="input-group-append"><button class="btn btn-primary" type="submit">{{ translate('Scan') }}</button></div>
                                    </div>
                                </form>
                            </div>
                        </div>
                        <p class="fs-12 text-muted mt-2 mb-0">{{ translate('A hardware scanner works anywhere on this page: just scan.') }}</p>
                    </div>
                </div>
            </div>

            <div class="col-xl-5 mb-3">
                <div class="card mb-3" id="osc-result" aria-live="polite">
                    <div class="card-body text-center text-muted" id="osc-result-empty">{{ translate('Scan an order to see the result here.') }}</div>
                    <div class="card-body" id="osc-result-body" hidden></div>
                </div>
                <div class="card mb-0">
                    <div class="card-header"><h6 class="mb-0">{{ translate('This session') }}</h6></div>
                    <div class="card-body">
                        <div class="row text-center">
                            <div class="col-4"><div class="osc-stat" id="osc-n-pickup">0</div><div class="fs-12 text-muted">{{ translate('Pickup') }}</div></div>
                            <div class="col-4"><div class="osc-stat" id="osc-n-return">0</div><div class="fs-12 text-muted">{{ translate('Courier Return') }}</div></div>
                            <div class="col-4"><div class="osc-stat" id="osc-n-rej">0</div><div class="fs-12 text-muted">{{ translate('Rejected') }}</div></div>
                        </div>
                        <ul class="list-unstyled mt-3 mb-0" id="osc-recent"></ul>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <style>
        .osc-view { position: relative; background: #0b0b0c; border-radius: inherit; overflow: hidden; aspect-ratio: 4 / 3; }
        @media (max-width: 575px) { .osc-view { aspect-ratio: 3 / 4; max-height: 56vh; } }
        .osc-view video { width: 100%; height: 100%; object-fit: cover; display: block; }
        .osc-frame { position: absolute; inset: 14%; pointer-events: none; }
        .osc-frame i { position: absolute; width: 34px; height: 34px; border: 3px solid rgba(255,255,255,.9); transition: border-color .15s; }
        .osc-frame i:nth-child(1) { top: 0; left: 0; border-right: 0; border-bottom: 0; }
        .osc-frame i:nth-child(2) { top: 0; right: 0; border-left: 0; border-bottom: 0; }
        .osc-frame i:nth-child(3) { bottom: 0; left: 0; border-right: 0; border-top: 0; }
        .osc-frame i:nth-child(4) { bottom: 0; right: 0; border-left: 0; border-top: 0; }
        .osc-view.ok .osc-frame i { border-color: #22c55e; } .osc-view.err .osc-frame i { border-color: #ef4444; }
        .osc-state { position: absolute; left: 12px; top: 12px; padding: 4px 11px; border-radius: 999px; background: rgba(0,0,0,.55); color: #fff; font-size: 12px; }
        .osc-overlay { position: absolute; inset: 0; background: rgba(11,11,12,.82); color: #fff; display: flex; flex-direction: column; gap: 14px; align-items: center; justify-content: center; text-align: center; padding: 24px; }
        .osc-overlay[hidden] { display: none; }
        .osc-stat { font-size: 26px; font-weight: 700; line-height: 1.1; }
        .osc-res { border-radius: 12px; padding: 14px 16px; border: 2px solid; }
        .osc-res.ok { border-color: #16a34a; background: rgba(22,163,74,.1); } .osc-res.err { border-color: #dc2626; background: rgba(220,38,38,.09); }
        .osc-res h5 { margin: 0 0 8px; font-weight: 700; word-break: break-word; }
        .osc-res dl { display: grid; grid-template-columns: auto 1fr; gap: 3px 12px; margin: 0; font-size: 13.5px; }
        .osc-res dt { font-weight: 500; opacity: .7; } .osc-res dd { margin: 0; word-break: break-word; }
        #osc-recent li { display: flex; justify-content: space-between; gap: 8px; padding: 6px 0; border-top: 1px solid rgba(120,110,100,.18); font-size: 13px; }
        #osc-recent .bad { color: #dc2626; } #osc-recent .good { color: #16a34a; }
    </style>
@endsection

@section('script')
    <script src="{{ static_asset('assets/vendor/zxing/zxing-library-0.21.3.min.js') }}"></script>
    <script src="{{ static_asset('assets/js/order-scanner.js') }}?v={{ @filemtime(public_path('assets/js/order-scanner.js')) ?: 1 }}"></script>
@endsection
