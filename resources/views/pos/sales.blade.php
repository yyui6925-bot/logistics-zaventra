@extends('layouts.app')
@section('title', 'Counter sales')
@push('styles')
<link rel="stylesheet" href="{{ asset('pos.css') }}">
@endpush
@section('content')
<div class="counter">
    <header class="counter-head"><div><div class="counter-brand">ZAVENTRA HOLDINGS</div><h1>Counter sales</h1><p>Find shipments, invoices and outstanding payments.</p></div></header>
    <nav class="counter-links">
        @if(auth()->user()->role !== 'accountant')<a href="{{ route('pos.create') }}">New booking</a>@endif
        <a href="{{ route('pos.sales', request()->query() + ['csv' => 1]) }}">Export CSV</a>
        <button type="button" onclick="window.print()">Print report</button>
    </nav>
    <section class="counter-box">
        <form method="get" class="counter-toolbar">
            <label>AWB, invoice or customer<input name="q" value="{{ request('q') }}" autofocus placeholder="Type or scan AWB"></label>
            <label>Branch<select name="branch"><option value="">All accessible</option>@foreach($branches as $branch)<option value="{{ $branch->id }}" @selected(request('branch') == $branch->id)>{{ $branch->name }}</option>@endforeach</select></label>
            <label>From<input type="date" name="from" value="{{ request('from') }}"></label>
            <label>Through<input type="date" name="to" value="{{ request('to') }}"></label>
            <label>Status<select name="status"><option value="">All</option>@foreach(['unpaid','partial','paid','void'] as $status)<option @selected(request('status') === $status)>{{ $status }}</option>@endforeach</select></label>
            <button class="counter-primary">Filter</button>
        </form>
        <div class="overflow-x-auto"><table class="counter-table">
            <thead><tr><th>AWB / invoice</th><th>Customer</th><th>Branch / employee</th><th>Charges</th><th>Received</th><th>Outstanding</th><th>Methods</th><th>Status / date</th></tr></thead>
            <tbody>
            @forelse($sales as $sale)
                <tr>
                    <td><a href="{{ route('pos.show', $sale->id) }}">{{ $sale->counterShipment?->awb_number }}</a><br>{{ $sale->invoice_number }}</td>
                    <td>{{ $sale->counterShipment?->sender_name }}</td><td>{{ $sale->branch?->name }}<br>{{ $sale->employee?->name }}</td>
                    <td>{{ $sale->currency }} {{ $sale->total_amount }}</td><td>{{ $sale->paid_amount }}</td><td>{{ $sale->outstanding() }}</td>
                    <td>{{ $sale->payments->whereNull('reverses_id')->pluck('method_label')->unique()->implode(', ') ?: '—' }}</td>
                    <td>{{ ucfirst($sale->payment_status) }}<br>{{ $sale->created_at->format('Y-m-d H:i') }}</td>
                </tr>
            @empty<tr><td colspan="8">No counter sales match these filters.</td></tr>@endforelse
            </tbody>
        </table></div>
        {{ $sales->links() }}
    </section>
</div>
@endsection
