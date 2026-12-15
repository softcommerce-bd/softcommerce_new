@extends('backend.layouts.app')

@section('content')
    <div class="aiz-titlebar text-left mt-2 mb-3">
        <div class="row align-items-center">
            <div class="col-md-6">
                <h1 class="h3">{{ translate('QR Code Management') }}</h1>
                <p class="text-muted mb-0 fs-13">{{ translate('Generate permanent QR codes for products and variations, and print 38 x 25 mm labels. Printing again reuses the same code.') }}</p>
            </div>
            <div class="col-md-6 text-md-right mt-2 mt-md-0">
                @can('smart_qr_pos')
                    <a href="{{ route('smartqr.pos') }}" class="btn btn-soft-primary mr-2"><i class="las la-qrcode"></i> {{ translate('Smart QR POS') }}</a>
                @endcan
                <a href="{{ route('qrcodes.history') }}" class="btn btn-light"><i class="las la-history"></i> {{ translate('History') }}</a>
            </div>
        </div>
    </div>

    <div class="card">
        <form method="GET" action="{{ route('qrcodes.index') }}" class="card-header row gutters-5">
            <div class="col-md-4 mb-2 mb-md-0">
                <input type="text" class="form-control" name="q" value="{{ $filters['q'] }}"
                    placeholder="{{ translate('Search by product name or SKU') }}">
            </div>
            <div class="col-md-3 mb-2 mb-md-0">
                <select name="category" class="form-control">
                    <option value="">{{ translate('All categories') }}</option>
                    @foreach ($categories as $cat)
                        <option value="{{ $cat->id }}" @selected((string) $filters['category'] === (string) $cat->id)>{{ $cat->getTranslation('name') }}</option>
                        @foreach ($cat->childrenCategories as $child)
                            <option value="{{ $child->id }}" @selected((string) $filters['category'] === (string) $child->id)>&nbsp;&nbsp;&mdash; {{ $child->getTranslation('name') }}</option>
                        @endforeach
                    @endforeach
                </select>
            </div>
            <div class="col-md-3 mb-2 mb-md-0">
                <select name="status" class="form-control">
                    @foreach (['all' => 'All', 'none' => 'No QR yet', 'has' => 'Has QR', 'active' => 'Active QR', 'disabled' => 'Disabled QR'] as $value => $label)
                        <option value="{{ $value }}" @selected($filters['status'] === $value)>{{ translate($label) }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-2">
                <button class="btn btn-primary btn-block" type="submit">{{ translate('Filter') }}</button>
            </div>
        </form>

        {{-- One form for the bulk actions; the checkboxes below belong to it. --}}
        <form method="POST" id="bulk-form" action="{{ route('qrcodes.generate') }}">
            @csrf
            <div class="card-body pb-0">
                <div class="d-flex flex-wrap align-items-center" style="gap:10px">
                    <label class="mb-0 fw-600"><input type="checkbox" id="select-all"> {{ translate('Select all on this page') }}</label>
                    <span class="flex-grow-1"></span>
                    <label class="mb-0 fs-13">{{ translate('Labels per QR') }}
                        <input type="number" name="copies" value="1" min="1" max="500" class="form-control form-control-sm d-inline-block ml-1" style="width:76px">
                    </label>
                    @can('manage_qr_codes')
                        <button type="submit" class="btn btn-soft-primary"><i class="las la-qrcode"></i> {{ translate('Generate QR for selected') }}</button>
                    @endcan
                    @can('print_qr_labels')
                        <button type="submit" formaction="{{ route('qrcodes.labels') }}" formtarget="_blank" class="btn btn-primary"><i class="las la-print"></i> {{ translate('Print labels for selected') }}</button>
                    @endcan
                </div>
                <small class="text-muted d-block mt-2">{{ translate('Printing labels for a product that has no QR yet creates it first.') }}</small>
            </div>

            <div class="card-body">
                <div class="table-responsive">
                    <table class="table aiz-table mb-0">
                        <thead>
                            <tr>
                                <th style="width:34px"></th>
                                <th>{{ translate('Product') }}</th>
                                <th>{{ translate('Variation / SKU') }}</th>
                                <th>{{ translate('QR status') }}</th>
                                <th class="text-center">{{ translate('Prints') }}</th>
                                <th class="text-right">{{ translate('Actions') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($products as $product)
                                @php
                                    $productCodes = $codes->get($product->id, collect());
                                    $targets = $product->stocks->count() > 1 ? $product->stocks->values() : collect([null]);
                                @endphp
                                @foreach ($targets as $i => $stock)
                                    @php
                                        $code = $productCodes->first(fn ($c) => $stock ? (int) $c->variant_id === (int) $stock->id : $c->variant_id === null);
                                    @endphp
                                    <tr>
                                        <td>
                                            @if ($i === 0)
                                                <input type="checkbox" class="row-check" name="product_ids[]" value="{{ $product->id }}">
                                            @endif
                                        </td>
                                        <td>
                                            @if ($i === 0)
                                                <div class="d-flex align-items-center">
                                                    <img src="{{ uploaded_asset($product->thumbnail_img) }}" alt="" class="size-40px img-fit rounded mr-2" onerror="this.style.visibility='hidden'">
                                                    <span class="text-truncate-2 fw-600">{{ $product->getTranslation('name') }}</span>
                                                </div>
                                            @endif
                                        </td>
                                        <td>
                                            @if ($stock && $stock->variant)<span class="badge badge-inline badge-soft-secondary">{{ $stock->variant }}</span>@endif
                                            <span class="text-muted fs-12">{{ ($stock && $stock->sku) ? $stock->sku : 'P' . $product->id }}</span>
                                        </td>
                                        <td>
                                            @if (!$code)
                                                <span class="badge badge-inline badge-soft-secondary">{{ translate('No QR yet') }}</span>
                                            @elseif ($code->isActive())
                                                <span class="badge badge-inline badge-success">{{ translate('Active') }}</span>
                                            @else
                                                <span class="badge badge-inline badge-danger">{{ translate('Disabled') }}</span>
                                            @endif
                                        </td>
                                        <td class="text-center">{{ $code->print_count ?? 0 }}</td>
                                        <td class="text-right text-nowrap">
                                            @if ($code)
                                                @can('print_qr_labels')
                                                    <a class="btn btn-soft-primary btn-icon btn-circle btn-sm" target="_blank" title="{{ translate('Print / reprint label') }}"
                                                        href="{{ route('qrcodes.labels', ['items' => [$code->id => 1]]) }}"><i class="las la-print"></i></a>
                                                @endcan
                                                @can('manage_qr_codes')
                                                    <button type="button" class="btn btn-soft-{{ $code->isActive() ? 'danger' : 'success' }} btn-icon btn-circle btn-sm js-qr-status"
                                                        data-id="{{ $code->id }}" data-status="{{ $code->isActive() ? 'disabled' : 'active' }}"
                                                        title="{{ $code->isActive() ? translate('Disable') : translate('Enable') }}">
                                                        <i class="las {{ $code->isActive() ? 'la-ban' : 'la-check' }}"></i>
                                                    </button>
                                                @endcan
                                            @else
                                                @can('manage_qr_codes')
                                                    <button type="button" class="btn btn-soft-primary btn-sm js-qr-generate" data-product="{{ $product->id }}">{{ translate('Generate') }}</button>
                                                @endcan
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            @empty
                                <tr><td colspan="6" class="text-center text-muted py-4">{{ translate('No products found.') }}</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                <div class="aiz-pagination mt-3">{{ $products->links() }}</div>
            </div>
        </form>
    </div>
@endsection

@section('script')
    <script>
        (function () {
            var csrf = document.querySelector('meta[name="csrf-token"]').getAttribute('content');
            document.getElementById('select-all').addEventListener('change', function () {
                document.querySelectorAll('.row-check').forEach(function (c) { c.checked = this.checked; }, this);
            });
            function post(url, method, body) {
                return fetch(url, {
                    method: method, credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
                    body: JSON.stringify(body)
                }).then(function (r) { return r.json(); });
            }
            document.querySelectorAll('.js-qr-status').forEach(function (b) {
                b.addEventListener('click', function () {
                    post(@json(url('admin/qr-codes')) + '/' + b.dataset.id + '/status', 'PATCH', { status: b.dataset.status })
                        .then(function () { location.reload(); });
                });
            });
            document.querySelectorAll('.js-qr-generate').forEach(function (b) {
                b.addEventListener('click', function () {
                    b.disabled = true;
                    post(@json(route('qrcodes.generate')), 'POST', { product_ids: [parseInt(b.dataset.product, 10)] })
                        .then(function () { location.reload(); });
                });
            });
        })();
    </script>
@endsection
