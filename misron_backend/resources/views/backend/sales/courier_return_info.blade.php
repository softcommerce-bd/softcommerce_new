@php
    $crRec = \Illuminate\Support\Facades\Schema::hasTable('order_courier_returns')
        ? \App\Models\OrderCourierReturn::with(['receiver', 'expensePayment'])->where('order_id', $order->id)->first()
        : null;
    $isReturn = $order->delivery_status === 'courier_return';
@endphp
@if ($isReturn || ($crRec && $crRec->picked_up_at))
    <div class="card p-3 mb-3" id="courier-return-info">
        <h6 class="pb-2 font-weight-bold border-bottom">{{ translate('Courier Return Information') }}</h6>
        <div class="row">
            <div class="col-md-6">
                <table class="table table-sm table-borderless mb-0">
                    <tr><td class="text-muted">{{ translate('Return status') }}</td><td>{{ $isReturn ? translate('Courier Return') : translate('Not returned') }}</td></tr>
                    <tr><td class="text-muted">{{ translate('Pickup scan time') }}</td><td>{{ optional($crRec?->picked_up_at)->format('d M Y, h:i A') ?: '—' }}</td></tr>
                    <tr><td class="text-muted">{{ translate('Return scan date') }}</td><td>{{ optional($crRec?->return_scanned_at)->format('d M Y, h:i A') ?: '—' }}</td></tr>
                    <tr><td class="text-muted">{{ translate('Received by') }}</td><td>{{ $crRec?->receiver?->name ?: '—' }}</td></tr>
                </table>
            </div>
            <div class="col-md-6">
                <table class="table table-sm table-borderless mb-2">
                    <tr><td class="text-muted">{{ translate('Return delivery cost') }}</td><td>{{ $crRec && $crRec->return_cost !== null ? single_price($crRec->return_cost) : '—' }}</td></tr>
                    <tr><td class="text-muted">{{ translate('Linked expense') }}</td><td>
                        @if ($crRec?->expensePayment && $crRec->expensePayment->status === 'approved')
                            <a href="{{ route('accounts.expense-payments.index') }}" target="_blank">{{ $crRec->expensePayment->voucher_no }}</a>
                        @else — @endif
                    </td></tr>
                    <tr><td class="text-muted">{{ translate('Transaction ID') }}</td><td>{{ $crRec?->expense_payment_id ?: '—' }}</td></tr>
                    <tr><td class="text-muted">{{ translate('Cost entry date') }}</td><td>{{ optional($crRec?->cost_entered_at)->format('d M Y, h:i A') ?: '—' }}</td></tr>
                </table>
            </div>
        </div>

        @if ($isReturn)
            @can('manage_courier_return_cost')
                @php
                    $payAccounts = \App\Models\ChartOfAccount::where('status', 'active')->whereIn('sub_type', ['cash', 'bank', 'mobile_bank'])->orderBy('name')->get();
                    $selAccount = old('payment_account_id', $crRec?->payment_account_id);
                @endphp
                <form method="POST" action="{{ route('orders.courier_return_cost', encrypt($order->id)) }}" class="border-top pt-3 mt-2">
                    @csrf
                    <div class="form-row align-items-end">
                        <div class="col-md-4 mb-2">
                            <label class="mb-1">{{ translate('Return delivery cost') }} (৳)</label>
                            <input type="number" name="return_cost" class="form-control" min="0" step="0.01" required
                                value="{{ old('return_cost', $crRec?->return_cost) }}" placeholder="0.00">
                        </div>
                        <div class="col-md-5 mb-2">
                            <label class="mb-1">{{ translate('Paid from (cash / bank account)') }}</label>
                            <select name="payment_account_id" class="form-control">
                                <option value="">{{ translate('Select account') }}</option>
                                @foreach ($payAccounts as $acc)
                                    <option value="{{ $acc->id }}" @selected((string) $selAccount === (string) $acc->id)>{{ $acc->name }} ({{ single_price($acc->current_balance) }})</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-3 mb-2">
                            <button type="submit" class="btn btn-primary btn-block">{{ translate('Save cost') }}</button>
                        </div>
                    </div>
                    <small class="text-muted">{{ translate('Enter the amount actually charged. Saving again updates the same expense; 0 creates no expense.') }}</small>
                </form>
            @endcan
        @endif
    </div>
@endif
