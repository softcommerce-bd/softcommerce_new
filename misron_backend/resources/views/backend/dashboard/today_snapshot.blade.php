{{-- Today's Snapshot: cards filled by GET dashboard.today.stats (Asia/Dhaka days, cached 60 s, refreshed every 2 minutes). --}}
@php
    $snapCards = [
        ['key' => 'orders', 'icon' => 'fa-shopping-bag', 'title' => translate("Today's Orders"), 'delta' => 'orders',
            'tip' => translate('All orders created in this period except cancelled ones (pending and delivered both count).')],
        ['key' => 'value', 'icon' => 'fa-money-bill-wave', 'title' => translate("Today's Order Value"), 'delta' => 'value',
            'tip' => translate('Total amount of the orders in this period, cancelled orders excluded.')],
        ['key' => 'average', 'icon' => 'fa-chart-line', 'title' => translate("Today's Average Order Value"), 'delta' => 'average',
            'tip' => translate('Order value divided by the number of orders in this period (0 when there are none).')],
        ['key' => 'pending', 'icon' => 'fa-hourglass-half', 'title' => translate('Pending to Confirm'), 'href' => route('all_orders.index', ['delivery_status' => 'pending']), 'note' => translate('right now'),
            'tip' => translate('Orders still waiting for confirmation (status pending), whatever day they came in. Click to open them.')],
        ['key' => 'delivered', 'icon' => 'fa-truck', 'title' => translate("Today's Delivered / Cancelled"),
            'tip' => translate('Orders created in this period that are now delivered, and those that were cancelled.')],
        ['key' => 'profit', 'icon' => 'fa-coins', 'title' => translate("Today's Estimated Profit"), 'delta' => 'profit',
            'tip' => translate('(Selling price - product cost) x quantity for the non-cancelled orders of this period. It is an estimate: products without a recorded cost count as zero cost.')],
        ['key' => 'customers', 'icon' => 'fa-user-plus', 'title' => translate("Today's New Customers"), 'delta' => 'new_customers',
            'tip' => translate('Customers who registered in this period, plus customers whose first ever order was placed in it.')],
        ['key' => 'cod', 'icon' => 'fa-box', 'title' => translate('COD in Transit'), 'note' => translate('right now'),
            'tip' => translate('Cash-on-delivery amount of orders that have been shipped but not delivered or paid out by the courier yet.')],
    ];
@endphp

<div class="snap" id="snapshot" data-url="{{ route('dashboard.today.stats') }}" data-symbol="{{ optional(get_system_default_currency())->symbol ?: '৳' }}">
    <div class="snap-head">
        <div>
            <h3 class="snap-title">{{ translate("Today's Snapshot") }}</h3>
            <span class="snap-sub" id="snap-sub"></span>
        </div>
        <div class="snap-toggle" role="group" aria-label="{{ translate('Period') }}">
            <button type="button" class="active" data-range="today">{{ translate('Today') }}</button>
            <button type="button" data-range="yesterday">{{ translate('Yesterday') }}</button>
            <button type="button" data-range="7days">{{ translate('7 Days') }}</button>
        </div>
    </div>

    <div class="snap-grid" id="snap-grid">
        @foreach ($snapCards as $c)
            @php($tag = isset($c['href']) ? 'a' : 'div')
            <{{ $tag }} class="snap-card" data-card="{{ $c['key'] }}" @if (isset($c['href'])) href="{{ $c['href'] }}" @endif>
                <span class="snap-icon"><i class="fas {{ $c['icon'] }}"></i></span>
                <div class="snap-body">
                    <div class="snap-label">{{ $c['title'] }}
                        <span class="snap-info" tabindex="0" data-tip="{{ $c['tip'] }}" aria-label="{{ $c['tip'] }}">&#9432;</span>
                    </div>
                    <div class="snap-value" data-v>0</div>
                    <div class="snap-foot">
                        @if (isset($c['delta']))
                            <span class="snap-delta" data-delta="{{ $c['delta'] }}"></span><span class="snap-vs"></span>
                        @elseif (isset($c['note']))
                            <span class="snap-vs">{{ $c['note'] }}</span>
                        @else
                            <span class="snap-vs" data-extra></span>
                        @endif
                    </div>
                </div>
            </{{ $tag }}>
        @endforeach
    </div>

    <div class="snap-alerts" id="snap-alerts" hidden>
        <a class="snap-alert" id="alert-low" href="{{ route('stock_report.index') }}" hidden>
            <i class="fas fa-exclamation-triangle"></i> <b data-n>0</b> {{ translate('items low on stock') }} <u>{{ translate('View inventory') }}</u>
        </a>
        <a class="snap-alert" id="alert-old" href="{{ route('all_orders.index', ['delivery_status' => 'pending']) }}" hidden>
            <i class="fas fa-clock"></i> <b data-n>0</b> {{ translate('orders pending for more than 24 hours') }} <u>{{ translate('View orders') }}</u>
        </a>
    </div>
</div>

<style>
    .dashboard-container canvas { max-width: 100%; }
    .snap { margin: 6px 8px 18px; }
    .snap-head { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 10px; margin-bottom: 12px; }
    .snap-title { font-size: 18px; font-weight: 700; margin: 0; color: var(--ui-text, #16120e); }
    .snap-sub { font-size: 12px; color: var(--ui-muted, #6f675f); }
    .snap-toggle { display: inline-flex; padding: 3px; border-radius: 999px; background: var(--ui-line, rgba(24, 18, 12, .08)); }
    .snap-toggle button { border: 0; background: transparent; padding: 6px 14px; border-radius: 999px; font-size: 13px; font-weight: 600; color: var(--ui-muted, #6f675f); cursor: pointer; transition: background .2s, color .2s; }
    .snap-toggle button.active { background: linear-gradient(135deg, #ff9a3c, #fa7319); color: #fff; box-shadow: 0 4px 12px -4px rgba(250, 115, 25, .7); }

    .snap-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 14px; }
    @media (max-width: 1199px) { .snap-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
    @media (max-width: 575px) { .snap-grid { gap: 10px; } .snap-value { font-size: 20px !important; } .snap-icon { flex-basis: 32px !important; width: 32px !important; height: 32px !important; font-size: 13px !important; } .snap-card { padding: 12px; gap: 8px; } .snap-card[data-card="delivered"] .snap-value { font-size: 14px; overflow-wrap: normal; } }

    .snap-card { display: flex; align-items: flex-start; gap: 12px; padding: 16px; border-radius: 20px; background: var(--ui-solid, #fff); color: inherit; text-decoration: none; border: 1px solid var(--ui-line, #f1ece6); box-shadow: 0 8px 24px -14px rgba(30, 20, 10, .28); min-width: 0; position: relative; }
    a.snap-card { cursor: pointer; transition: transform .2s ease, box-shadow .2s ease; }
    a.snap-card:hover { transform: translateY(-2px); box-shadow: 0 14px 28px -14px rgba(250, 115, 25, .45); color: inherit; text-decoration: none; }
    .snap-icon { flex: 0 0 44px; width: 44px; height: 44px; border-radius: 50%; display: flex; align-items: center; justify-content: center; color: #fff; font-size: 17px; background: linear-gradient(135deg, #ffb066, #fa7319); box-shadow: 0 6px 14px -6px rgba(250, 115, 25, .8); }
    .snap-body { min-width: 0; flex: 1; }
    .snap-label { font-size: 12.5px; font-weight: 600; color: var(--ui-muted, #6f675f); line-height: 1.3; }
    .snap-value { font-size: 24px; font-weight: 800; line-height: 1.2; margin: 3px 0 2px; color: var(--ui-text, #16120e); overflow-wrap: anywhere; }
    .snap-card[data-card="delivered"] .snap-value { font-size: 17px; line-height: 1.5; margin: 6px 0 3px; }
    .snap-foot { font-size: 12px; color: var(--ui-muted, #6f675f); }
    .snap-delta { font-weight: 700; margin-right: 4px; }
    .snap-delta.up { color: #16a34a; }
    .snap-delta.down { color: #dc2626; }
    .snap-delta.flat { color: var(--ui-muted, #6f675f); }

    /* info tooltip: pure CSS, works on hover, keyboard focus and tap */
    .snap-info { position: relative; display: inline-block; margin-left: 3px; cursor: help; color: #fa7319; font-size: 13px; outline: none; }
    /* display:none (not just invisible) so a hidden tooltip never widens the page and causes sideways scrolling on phones */
    .snap-info::after { content: attr(data-tip); display: none; position: absolute; left: 50%; bottom: calc(100% + 8px); transform: translateX(-50%); width: 220px; max-width: 68vw; padding: 9px 11px; border-radius: 10px; background: #1b1713; color: #f6f1ea; font-size: 12px; font-weight: 500; line-height: 1.4; text-align: left; box-shadow: 0 12px 28px -10px rgba(0, 0, 0, .5); z-index: 30; pointer-events: none; white-space: normal; }
    .snap-info:hover::after, .snap-info:focus::after { display: block; }
    .snap-card:nth-child(4n+1) .snap-info::after { left: 0; transform: none; }
    .snap-card:nth-child(4n) .snap-info::after { left: auto; right: 0; transform: none; }
    @media (max-width: 1199px) { .snap-card:nth-child(odd) .snap-info::after { left: 0; transform: none; right: auto; } .snap-card:nth-child(even) .snap-info::after { left: auto; right: 0; transform: none; } }

    /* loading skeleton */
    .snap.loading .snap-value, .snap.loading .snap-foot { color: transparent !important; border-radius: 8px; background: linear-gradient(90deg, rgba(128, 118, 108, .16), rgba(128, 118, 108, .30), rgba(128, 118, 108, .16)); background-size: 200% 100%; animation: snapShimmer 1.1s linear infinite; }
    .snap.loading .snap-value { width: 70%; }
    .snap.loading .snap-foot { width: 50%; min-height: 14px; }
    .snap.loading .snap-delta, .snap.loading .snap-vs { visibility: hidden; }
    @keyframes snapShimmer { to { background-position: -200% 0; } }

    .snap-alerts { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 12px; }
    .snap-alert { display: inline-flex; align-items: center; gap: 8px; padding: 8px 14px; border-radius: 999px; font-size: 13px; background: rgba(250, 115, 25, .12); color: #b45309; text-decoration: none; border: 1px solid rgba(250, 115, 25, .25); }
    .snap-alert:hover { color: #92400e; text-decoration: none; }
    .snap-alert u { margin-left: 4px; font-weight: 600; }
    html[data-ui-theme="dark"] .snap-alert { color: #ffb066; }
    .snap [hidden] { display: none !important; }
    .snap-card .snap-value.error { font-size: 14px; font-weight: 600; color: #dc2626; }
</style>

<script>
    (function () {
        var root = document.getElementById('snapshot');
        if (!root) return;
        var url = root.dataset.url, sym = root.dataset.symbol || '৳', range = 'today', timer = null, seq = 0;
        var VS = { today: @json(translate('vs yesterday')), yesterday: @json(translate('vs day before')), '7days': @json(translate('vs previous 7 days')) };
        var TITLES = {
            today: [@json(translate("Today's Orders")), @json(translate("Today's Order Value")), @json(translate("Today's Average Order Value")), @json(translate("Today's Delivered / Cancelled")), @json(translate("Today's Estimated Profit")), @json(translate("Today's New Customers"))],
            yesterday: [@json(translate("Yesterday's Orders")), @json(translate("Yesterday's Order Value")), @json(translate("Yesterday's Average Order Value")), @json(translate("Yesterday's Delivered / Cancelled")), @json(translate("Yesterday's Estimated Profit")), @json(translate("Yesterday's New Customers"))],
            '7days': [@json(translate('Orders (7 days)')), @json(translate('Order Value (7 days)')), @json(translate('Average Order Value (7 days)')), @json(translate('Delivered / Cancelled (7 days)')), @json(translate('Estimated Profit (7 days)')), @json(translate('New Customers (7 days)'))]
        };
        var TITLED = ['orders', 'value', 'average', 'delivered', 'profit', 'customers'];
        var DELIVERED = @json(translate('delivered')), CANCELLED = @json(translate('cancelled')), ORDERS = @json(translate('orders'));

        function money(n) { n = Number(n) || 0; return (n < 0 ? '-' : '') + sym + Math.abs(Math.round(n)).toLocaleString('en-US'); }
        function int(n) { return (Number(n) || 0).toLocaleString('en-US'); }
        function q(sel, el) { return (el || root).querySelector(sel); }
        function set(card, text) { var e = q('[data-card="' + card + '"] [data-v]'); if (e) { e.classList.remove('error'); e.textContent = text; } }

        function delta(el, pct) {
            pct = Number(pct); if (!isFinite(pct)) pct = 0;
            el.className = 'snap-delta ' + (pct > 0 ? 'up' : pct < 0 ? 'down' : 'flat');
            el.textContent = (pct > 0 ? '↑ ' : pct < 0 ? '↓ ' : '') + Math.abs(pct).toLocaleString('en-US', { maximumFractionDigits: 1 }) + '%';
        }

        function paint(d) {
            var c = d.current || {}, ch = d.change || {};
            set('orders', int(c.orders)); set('value', money(c.value)); set('average', money(c.average));
            set('pending', int(d.pending_to_confirm));
            set('delivered', int(c.delivered) + ' ' + DELIVERED + ' • ' + int(c.cancelled) + ' ' + CANCELLED);
            set('profit', money(c.profit)); set('customers', int(c.new_customers));
            set('cod', money((d.cod_in_transit || {}).amount));
            var cod = q('[data-card="cod"] .snap-vs'); if (cod) cod.textContent = int((d.cod_in_transit || {}).orders) + ' ' + ORDERS;
            root.querySelectorAll('[data-delta]').forEach(function (el) { delta(el, ch[el.dataset.delta]); });
            root.querySelectorAll('.snap-delta + .snap-vs').forEach(function (el) { el.textContent = VS[range]; });
            TITLED.forEach(function (k, i) { var l = q('[data-card="' + k + '"] .snap-label'); if (l && l.firstChild) l.firstChild.nodeValue = TITLES[range][i] + ' '; });
            document.getElementById('snap-sub').textContent = (d.timezone || 'Asia/Dhaka') + ' • ' + (d.generated_at || '');

            // other dashboard cards that show the same feed
            document.querySelectorAll('[data-snap]').forEach(function (el) {
                var k = el.dataset.snap;
                if (k === 'orders_total') el.textContent = int(d.orders_total);
                if (k === 'pending_value') el.textContent = money(d.pending_value);
            });

            var a = d.alerts || {}, low = Number(a.low_stock) || 0, old = Number(a.pending_over_24h) || 0;
            var lowEl = document.getElementById('alert-low'), oldEl = document.getElementById('alert-old');
            lowEl.hidden = !low; oldEl.hidden = !old; lowEl.querySelector('[data-n]').textContent = int(low); oldEl.querySelector('[data-n]').textContent = int(old);
            document.getElementById('snap-alerts').hidden = !(low || old);
        }

        function load(showSkeleton) {
            var mine = ++seq;
            if (showSkeleton) root.classList.add('loading');
            fetch(url + '?range=' + encodeURIComponent(range), { credentials: 'same-origin', headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
                .then(function (r) { if (!r.ok) throw new Error(r.status); return r.json(); })
                .then(function (d) { if (mine === seq) paint(d); })
                .catch(function () {
                    if (mine !== seq || !showSkeleton) return;
                    root.querySelectorAll('[data-v]').forEach(function (e) { e.textContent = '—'; });
                })
                .then(function () { if (mine === seq) root.classList.remove('loading'); });
        }

        root.querySelectorAll('.snap-toggle button').forEach(function (b) {
            b.addEventListener('click', function () {
                if (b.dataset.range === range) return;
                root.querySelectorAll('.snap-toggle button').forEach(function (x) { x.classList.toggle('active', x === b); });
                range = b.dataset.range; load(true);
            });
        });

        load(true);
        // refresh every 2 minutes, only while the tab is visible
        timer = setInterval(function () { if (!document.hidden) load(false); }, 120000);
        document.addEventListener('visibilitychange', function () { if (!document.hidden) load(false); });
    })();
</script>
