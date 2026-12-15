@extends('backend.layouts.app')

@section('content')
    <div class="aiz-titlebar text-left mt-2 mb-3">
        <div class="row align-items-center">
            <div class="col"><h1 class="h3">{{ translate('QR code history') }}</h1></div>
            <div class="col-auto"><a href="{{ route('qrcodes.index') }}" class="btn btn-light">{{ translate('Back') }}</a></div>
        </div>
    </div>
    <div class="card">
        <form method="GET" class="card-header">
            <select name="action" class="form-control" style="max-width:240px" onchange="this.form.submit()">
                <option value="">{{ translate('All activity') }}</option>
                @foreach (['generated', 'printed', 'enabled', 'disabled'] as $a)
                    <option value="{{ $a }}" @selected($action === $a)>{{ translate(ucfirst($a)) }}</option>
                @endforeach
            </select>
        </form>
        <div class="card-body">
            <div class="table-responsive" style="overflow-x:auto;-webkit-overflow-scrolling:touch">
            <table class="table aiz-table mb-0">
                <thead><tr><th>{{ translate('When') }}</th><th>{{ translate('Action') }}</th><th>{{ translate('Product') }}</th><th class="text-center">{{ translate('Labels') }}</th><th>{{ translate('By') }}</th></tr></thead>
                <tbody>
                    @forelse ($logs as $log)
                        <tr>
                            <td class="text-nowrap">{{ $log->created_at?->format('d M Y H:i') }}</td>
                            <td><span class="badge badge-inline badge-soft-primary">{{ $log->action }}</span></td>
                            <td>{{ optional(optional($log->qr)->product)->getTranslation('name') ?? '-' }}</td>
                            <td class="text-center">{{ $log->copies ?? '' }}</td>
                            <td>{{ optional($log->user)->name ?? '-' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="text-center text-muted py-4">{{ translate('Nothing yet.') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
            </div>
            <div class="aiz-pagination mt-3">{{ $logs->links() }}</div>
        </div>
    </div>
@endsection
