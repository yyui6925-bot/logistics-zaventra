@extends('layouts.app')
@section('title', 'Counter booking')
@push('styles')
<link rel="stylesheet" href="{{ asset('pos.css') }}">
@endpush
@section('content')
<div class="counter">
    <header class="counter-head"><div><div class="counter-brand">ZAVENTRA HOLDINGS</div><h1>{{ $sale->counterShipment->awb_number }}</h1><p>{{ $sale->invoice_number }} · {{ $sale->branch?->name }} · {{ ucfirst($sale->payment_status) }}</p></div></header>
    <nav class="counter-links"><a href="{{ route('pos.sales') }}">Counter sales</a>@if(auth()->user()->role !== 'accountant')<a href="{{ route('pos.create') }}">New booking</a>@endif
    <a href="{{ route('shipments.show', $sale->counter_shipment_id) }}">Shipment record</a></nav>
    @if(session('success'))<p class="counter-box">{{ session('success') }}</p>@endif
    @if($errors->any())<ul class="counter-alert" role="alert">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>@endif
    <div class="counter-grid">
    <div class="counter-left">
        <section class="counter-box">
            <h2>Print documents</h2>
            @foreach(['invoice' => 'A4 invoice', 'receipt' => 'Thermal receipt', 'waybill' => 'Waybill', 'label' => 'Code 128 label'] as $type => $label)
                @continue($type === 'receipt' && $sale->payments->isEmpty())
                <div class="counter-total">{{ $label }}
                <span><a target="_blank" rel="noopener" href="{{ route('pos.document', [$sale->id, $type]) }}">Print</a> · <a href="{{ route('pos.document', [$sale->id, $type, 'pdf'=>1]) }}">PDF</a>@if($type === 'receipt') · <a href="{{ route('pos.document', [$sale->id, $type, 'paper'=>'a4']) }}">A4</a>@endif</span></div>
            @endforeach
        </section>
        <section class="counter-box">
            <h2>Payment history</h2>
            <table class="counter-table"><thead><tr><th>Recorded</th><th>Method / reference</th><th>Amount</th><th>Employee</th><th>Reversal</th></tr></thead><tbody>
            @forelse($sale->payments->sortBy('id') as $payment)
                <tr>
                    <td>{{ $payment->created_at->format('Y-m-d H:i:s') }}</td><td>{{ $payment->method_label }}<br>{{ $payment->reference_no }}</td>
                    <td>{{ $sale->currency }} {{ $payment->amount }}</td><td>{{ $payment->employee?->name }}</td>
                    <td>
                        @if($payment->reverses_id) {{ $payment->notes }}
                        @elseif($sale->payments->contains('reverses_id', $payment->id)) Reversed
                        @elseif(auth()->user()->isAdmin() || auth()->user()->role === 'accountant')
                        <form action="{{ route('pos.reverse', [$sale->id, $payment->id]) }}" method="post">@csrf
                            <label>Reason<input name="reason" minlength="5" maxlength="255" required></label>
                            <button type="submit">Record reversal</button>
                        </form>
                        @endif
                    </td>
                </tr>
            @empty<tr><td colspan="5">No payments recorded.</td></tr>@endforelse
            </tbody></table>
        </section>
    </div>
    <section class="counter-box">
        <h2>Balance</h2>
        <div class="counter-total">Invoice <strong>{{ $sale->currency }} {{ $sale->total_amount }}</strong></div>
        <div class="counter-total">Net received <strong>{{ $sale->currency }} {{ $sale->paid_amount }}</strong></div>
        <div class="counter-total">Outstanding <strong>{{ $sale->currency }} {{ $sale->outstanding() }}</strong></div>
        @if($sale->payment_status !== 'paid' && $sale->counterShipment->status !== 'cancelled' && $methods)
        <form class="mt-4" method="post" action="{{ route('pos.payment', $sale->id) }}">@csrf
            <input type="hidden" name="payment_token" value="{{ old('payment_token', (string) \Illuminate\Support\Str::uuid()) }}">
            <label>Amount received<input name="amount_received" type="number" min="0.01" step="0.01" max="{{ $sale->outstanding() }}" required></label>
            <label>Method<select name="payment_method" required>@foreach($methods as $code => $method)<option value="{{ $code }}">{{ $method['label'] }}{{ $method['reference'] ? ' · reference required' : '' }}</option>@endforeach</select></label>
            <label>Transaction reference<input name="reference_no" maxlength="100"></label>
            <button class="counter-primary">Record payment</button>
        </form>
        @endif
    </section>
    </div>
</div>
@endsection
