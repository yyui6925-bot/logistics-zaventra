@extends('layouts.app')
@section('title', 'Parcel inventory')
@push('styles')
<link rel="stylesheet" href="{{ asset('pos.css') }}">
@endpush
@section('content')
<div class="counter">
    <header class="counter-head"><div><div class="counter-brand">ZAVENTRA HOLDINGS</div><h1>Parcel inventory</h1><p>Scan parcels in or out and reconcile branch custody.</p></div></header>
    <nav class="counter-links"><a href="{{ route('pos.create') }}">Courier POS</a><a href="{{ route('manifests.index') }}">Manifests</a><a href="{{ route('pos.inventory', array_replace(request()->query(), ['csv'=>1])) }}">Export CSV</a><button onclick="window.print()">Print report</button></nav>
    @if(session('success'))<p class="counter-box" role="status">{{ session('success') }}</p>@endif
    @if($errors->any())<ul class="counter-alert">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>@endif
    <div class="counter-contacts">
        <form id="parcel-scan" method="post" action="{{ route('pos.scan') }}" class="counter-box">@csrf
            <h2>Keyboard barcode scanner</h2>
            <div class="counter-toolbar">
                <label>Branch<select name="branch_id">@foreach($branches as $branch)<option value="{{ $branch->id }}" @selected((old('branch_id', auth()->user()->branch_id)) == $branch->id)>{{ $branch->name }}</option>@endforeach</select></label>
                <label>Movement<select name="action"><option value="receive">Receive</option><option value="dispatch" @selected(old('action') === 'dispatch')>Dispatch transfer</option></select></label>
                <label>Destination<select name="destination_branch_id"><option value="">Choose for dispatch</option>@foreach($destinations as $branch)<option value="{{ $branch->id }}" @selected(old('destination_branch_id') == $branch->id)>{{ $branch->name }}</option>@endforeach</select></label>
                <label>Tracking barcode<input name="awb_number" required autofocus autocomplete="off" maxlength="80" placeholder="Scan or type AWB"></label>
                <button class="counter-primary">Record scan</button>
            </div>
        </form>
        @if(auth()->user()->isAdmin() || in_array(auth()->user()->role, ['branch_manager', 'hub_manager'], true))
        <form method="post" action="{{ route('pos.exception') }}" class="counter-box">@csrf
            <h2>Record a custody exception</h2>
            <div class="counter-toolbar">
                <label>Branch<select name="branch_id">@foreach($branches as $branch)<option value="{{ $branch->id }}">{{ $branch->name }}</option>@endforeach</select></label>
                <label>AWB<input name="awb_number" required></label>
                <label>Condition<select name="kind"><option>damaged</option><option>missing</option></select></label>
                <label>Notes<input name="notes" minlength="5" maxlength="250" required></label>
                <button class="counter-primary">Record</button>
            </div>
        </form>
        @endif
    </div>
    <section class="counter-box mt-4">
        <h2>Custody reconciliation</h2>
        <form class="counter-toolbar" method="get">
            <label>Branch<select name="branch"><option value="">All accessible</option>@foreach($branches as $branch)<option value="{{ $branch->id }}" @selected(request('branch') == $branch->id)>{{ $branch->name }}</option>@endforeach</select></label>
            <label>From<input type="date" name="from" value="{{ $from->toDateString() }}"></label>
            <label>Through<input type="date" name="to" value="{{ $to->copy()->subDay()->toDateString() }}"></label>
            <label>Search AWB<input name="q" value="{{ request('q') }}"></label>
            <label>Movement<select name="kind"><option value="">All movements</option>
            @foreach(['counter_intake','received_at_hub','in_transit','out_for_delivery','delivered','rto_initiated','rto_delivered','missing','damaged','opening_balance'] as $kind)
                <option value="{{ $kind }}" @selected(request('kind') === $kind)>{{ ucfirst(str_replace('_',' ',$kind)) }}</option>
            @endforeach</select></label>
            <button class="counter-primary">Filter</button>
        </form>
        <div class="counter-fields four">
            @foreach(['Opening' => $opening,'Received' => $incoming,'Released' => $outgoing,'Closing' => $closing] as $label => $value)
                <div class="counter-total">{{ $label }} <strong>{{ $value }}</strong></div>
            @endforeach
        </div>
        <p class="text-xs text-slate-500">Totals use the selected dates and branches. Search and movement filters narrow the history below.</p>
    </section>
    <div class="counter-contacts mt-4">
    <section class="counter-box"><h2>On hand now</h2>
        <table class="counter-table"><thead><tr><th>AWB</th><th>Branch</th><th>Status</th></tr></thead><tbody>
            @forelse($onHand as $row)<tr><td>{{ $row->shipment?->awb_number }}</td><td>{{ $row->branch?->name }}</td><td>{{ ucfirst(str_replace('_', ' ', $row->shipment?->status ?? '')) }}</td></tr>
            @empty<tr><td colspan="3">No parcels currently held.</td></tr>@endforelse
        </tbody></table>{{ $onHand->links() }}
    </section>
    <section class="counter-box"><h2>Movement history</h2>
        <table class="counter-table"><thead><tr><th>AWB / branch</th><th>Movement</th><th>Change</th><th>Employee / time</th></tr></thead><tbody>
            @forelse($movements as $event)<tr><td>{{ $event->shipment?->awb_number }}<br>{{ $event->branch?->name }}</td><td>{{ ucfirst(str_replace('_',' ',$event->kind)) }}<br>{{ $event->notes }}</td><td>{{ $event->quantity_delta }}</td><td>{{ $event->employee?->name ?? 'Opening import' }}<br>{{ $event->occurred_at->format('Y-m-d H:i') }}</td></tr>
            @empty<tr><td colspan="4">No movements match the filters.</td></tr>@endforelse
        </tbody></table>{{ $movements->links() }}
    </section>
    </div>
</div>
@endsection
@push('scripts')
<script>
const scan = document.getElementById('parcel-scan');
const kind = scan.elements.action;
const destination = scan.elements.destination_branch_id;
function configureScan() { destination.required = kind.value === 'dispatch'; destination.disabled = !destination.required; }
kind.addEventListener('change', configureScan);
configureScan();
</script>
@endpush
