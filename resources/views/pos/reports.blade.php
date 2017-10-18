@extends('layouts.app')
@section('title', 'Courier reports')
@push('styles')
<link rel="stylesheet" href="{{ asset('pos.css') }}">
@endpush
@section('content')
<div class="counter">
    <header class="counter-head"><div><div class="counter-brand">ZAVENTRA HOLDINGS</div><h1>Courier reports</h1><p>{{ $start->toDateString() }} through {{ $end->copy()->subDay()->toDateString() }}</p></div></header>
    <nav class="counter-links">
        <a href="{{ route('counter-reports.index',['period'=>'daily','branch'=>request('branch')]) }}">Today</a>
        <a href="{{ route('counter-reports.index',['period'=>'monthly','branch'=>request('branch')]) }}">This month</a>
        <a href="{{ route('counter-reports.index',array_replace(request()->query(),['csv'=>1])) }}">Export summary CSV</a>
        <button type="button" onclick="window.print()">Print report</button>
    </nav>
    <section class="counter-box">
        <h2>Branch operations</h2>
        <form method="get" class="counter-toolbar">
            <label>Branch<select name="branch"><option value="">All accessible</option>@foreach($branches as $b)<option value="{{ $b->id }}" @selected(request('branch') == $b->id)>{{ $b->name }}</option>@endforeach</select></label>
            <label>From<input type="date" name="from" value="{{ $start->toDateString() }}"></label>
            <label>Through<input type="date" name="to" value="{{ $end->copy()->subDay()->toDateString() }}"></label>
            <label>Find shipment by AWB<input name="q" value="{{ request('q') }}" placeholder="Scan or type"></label>
            <button class="counter-primary">Apply</button>
        </form>
        <div class="overflow-x-auto"><table class="counter-table">
            <thead><tr>@foreach(['Branch','Booked','Opening','Received','Released','Closing','On hand now','Transfers out','Transfers in','Delivered','Returned','Exceptions'] as $column)<th>{{ $column }}</th>@endforeach</tr></thead>
            <tbody>@forelse($operations as $row)<tr>@foreach($row as $cell)<td>{{ $cell }}</td>@endforeach</tr>
            @empty<tr><td colspan="12">No branches are available.</td></tr>@endforelse</tbody>
        </table></div>
    </section>
    @if($finance)
    <section class="counter-box mt-4">
        <h2>Sales, purchases and accounts</h2>
        <nav class="counter-links"><a href="{{ route('pos.sales',['branch'=>request('branch'),'from'=>$start->toDateString(),'to'=>$end->copy()->subDay()->toDateString()]) }}">Sales details</a>
            <a href="{{ route('counter-finance.index',['branch'=>request('branch'),'from'=>$start->toDateString(),'to'=>$end->copy()->subDay()->toDateString()]) }}">Purchase details</a></nav>
        <div class="overflow-x-auto"><table class="counter-table">
            <thead><tr>@foreach(['Branch','Currency','Sales incl. tax','Net receipts','Supplier bills','Supplier payments','Paid expenses','Customer outstanding','Supplier outstanding','Operating P&L excl. tax'] as $column)<th>{{ $column }}</th>@endforeach</tr></thead>
            <tbody>@forelse($financeRows as $row)
                <tr><td>{{ $branches->find($row['branch'])?->name }}</td><td>{{ $row['currency'] }}</td>
                @foreach(['sales','income','purchases','supplier_paid','expenses','receivable','payable','profit'] as $metric)<td>{{ \App\Services\CounterMoney::decimal($row[$metric]) }}</td>@endforeach</tr>
            @empty<tr><td colspan="10">No finance entries match the period.</td></tr>@endforelse</tbody>
        </table></div>
        <p class="mt-2 text-xs text-slate-500">Outstanding balances are measured at period end. Operating profit uses posted revenue and expenses, excluding tax and payment transfers. Currency totals are separate.</p>
    </section>
    @endif
    <section class="counter-box mt-4">
        <h2>Shipments booked in the period</h2>
        <table class="counter-table"><thead><tr><th>AWB</th><th>Origin branch</th><th>Current status</th><th>Booked</th></tr></thead><tbody>
        @forelse($shipments as $shipment)<tr><td>{{ $shipment->awb_number }}</td><td>{{ $branches->find($shipment->branch_id)?->name }}</td><td>{{ str_replace('_',' ',$shipment->status) }}</td><td>{{ $shipment->created_at }}</td></tr>
        @empty<tr><td colspan="4">No bookings match these filters.</td></tr>@endforelse</tbody></table>{{ $shipments->links() }}
    </section>
</div>
@endsection
