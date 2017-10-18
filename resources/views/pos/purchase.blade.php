@extends('layouts.app')
@section('title', 'Supplier purchase')
@push('styles')
<link rel="stylesheet" href="{{ asset('pos.css') }}">
@endpush
@section('content')
<div class="counter">
    <header class="counter-head"><div><div class="counter-brand">ZAVENTRA HOLDINGS</div><h1>{{ $purchase->reference }}</h1><p>{{ $supplier?->name }} · {{ $purchase->purchase_date }}</p></div></header>
    <nav class="counter-links"><a href="{{ route('counter-finance.index') }}">Purchases and accounts</a></nav>
    @if(session('success'))<p class="counter-box" role="status">{{ session('success') }}</p>@endif
    @if($errors->any())<ul class="counter-alert">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>@endif
    <div class="counter-grid">
        <section class="counter-box">
            <h2>Purchase payment history</h2><p>{{ $purchase->description }} · {{ $purchase->quantity }} × {{ number_format($purchase->unit_cost,2) }}</p>
            <table class="counter-table mt-2"><thead><tr><th>Received</th><th>Method</th><th>Reference</th><th>Amount</th></tr></thead><tbody>
            @forelse($payments as $payment)<tr><td>{{ $payment->created_at }}</td><td>{{ $payment->method_label }}</td><td>{{ $payment->reference }}</td><td>{{ $purchase->currency }} {{ number_format($payment->amount,2) }}</td></tr>
            @empty<tr><td colspan="4">No supplier payments recorded.</td></tr>@endforelse
            </tbody></table>
        </section>
        <section class="counter-box">
            @php($balance = \App\Services\CounterMoney::decimal(\App\Services\CounterMoney::minor((string)$purchase->total_amount) - \App\Services\CounterMoney::minor((string)$purchase->paid_amount)))
            <h2>Supplier balance</h2>
            <div class="counter-total">Total <strong>{{ $purchase->currency }} {{ number_format($purchase->total_amount,2) }}</strong></div>
            <div class="counter-total">Outstanding <strong>{{ $purchase->currency }} {{ $balance }}</strong></div>
            @if($balance !== '0.00' && $methods)
            <form method="post" action="{{ route('counter-finance.purchase.pay', $purchase->id) }}">@csrf
                <input type="hidden" name="token" value="{{ old('token', (string) \Illuminate\Support\Str::uuid()) }}">
                <label>Amount<input name="amount" type="number" min=".01" step=".01" max="{{ $balance }}" required></label>
                <label>Method<select name="method" required>@foreach($methods as $code=>$method)<option value="{{ $code }}">{{ $method['label'] }}</option>@endforeach</select></label>
                <label>Transaction reference<input name="tender_ref"></label>
                <button class="counter-primary">Record supplier payment</button>
            </form>
            @endif
        </section>
    </div>
</div>
@endsection
