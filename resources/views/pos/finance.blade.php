@extends('layouts.app')
@section('title', 'Purchases and accounts')
@push('styles')
<link rel="stylesheet" href="{{ asset('pos.css') }}">
@endpush
@section('content')
<div class="counter">
    <header class="counter-head"><div><div class="counter-brand">ZAVENTRA HOLDINGS</div><h1>Purchases and accounts</h1><p>Supplier bills, operating expenses and the daily cashier close.</p></div></header>
    <nav class="counter-links"><a href="{{ route('pos.sales') }}">Counter sales</a><a href="{{ route('billing.ledger') }}">General ledger</a><a href="{{ route('counter-finance.index', array_replace(request()->query(), ['csv'=>1])) }}">Export purchases CSV</a><button onclick="window.print()">Print</button></nav>
    @if(session('success'))<p class="counter-box" role="status">{{ session('success') }}</p>@endif
    @if($errors->any())<ul class="counter-alert">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>@endif
    <div class="counter-contacts">
        <form class="counter-box" method="post" action="{{ route('counter-finance.supplier') }}">@csrf
            <h2>Add supplier</h2>
            <label>Name<input name="name" required maxlength="120"></label>
            <div class="counter-fields"><label>Email<input type="email" name="email"></label><label>Phone<input name="phone"></label></div>
            <button class="counter-primary">Save supplier</button>
        </form>
        <form class="counter-box" method="post" action="{{ route('counter-finance.purchase') }}">@csrf
            <h2>Record purchase</h2>
            <div class="counter-fields">
                <label>Supplier<select name="supplier_id" required><option value="">Choose supplier</option>@foreach($suppliers as $supplier)<option value="{{ $supplier->id }}">{{ $supplier->name }}</option>@endforeach</select></label>
                <label>Branch<select name="branch_id" required>@foreach($branches as $branch)<option value="{{ $branch->id }}">{{ $branch->name }}</option>@endforeach</select></label>
                <label>Supplier reference<input name="reference" required></label>
                <label>Purchase date<input type="date" name="purchase_date" value="{{ today()->toDateString() }}" required></label>
                <label>Quantity<input type="number" name="quantity" min="1" value="1" required></label>
                <label>Unit cost {{ $settings['currency'] ?? '' }}<input type="number" name="unit_cost" min=".01" step=".01" required></label>
                <label class="span">Description<input name="description" required></label>
            </div>
            <button class="counter-primary" @disabled($suppliers->isEmpty() || !$settings)>Record purchase</button>
        </form>
        <form class="counter-box" method="post" action="{{ route('counter-finance.expense') }}">@csrf
            <h2>Record paid operating expense</h2>
            <input type="hidden" name="token" value="{{ old('token', (string) \Illuminate\Support\Str::uuid()) }}">
            <div class="counter-fields">
                <label>Branch<select name="branch_id" required>@foreach($branches as $branch)<option value="{{ $branch->id }}">{{ $branch->name }}</option>@endforeach</select></label>
                <label>Category<input name="category" required></label>
                <label class="span">Description<input name="description" required></label>
                <label>Amount {{ $settings['currency'] ?? '' }}<input name="amount" type="number" step=".01" min=".01" required></label>
                <label>Method<select name="method" required>@foreach($settings['methods'] ?? [] as $code=>$method)<option value="{{ $code }}">{{ $method['label'] }}</option>@endforeach</select></label>
                <label class="span">Tender reference<input name="tender_ref"></label>
            </div>
            <button class="counter-primary" @disabled(!$settings)>Record expense</button>
        </form>
        <form class="counter-box" method="post" action="{{ route('counter-finance.close') }}">@csrf
            <h2>Close today's cashier totals</h2>
            <div class="counter-fields">
                <label>Branch<select name="branch_id" required>@foreach($branches as $branch)<option value="{{ $branch->id }}">{{ $branch->name }}</option>@endforeach</select></label>
                <label>Currency<input name="currency" maxlength="3" value="{{ $settings['currency'] ?? '' }}" required></label>
                <label>Opening cash<input name="opening_cash" type="number" min="0" step=".01" value="0.00"></label>
                <label>Cash counted<input name="counted_cash" type="number" min="0" step=".01" required></label>
                <label>Notes<input name="notes"></label>
            </div>
            <p class="mb-2 text-xs text-slate-500">Closing locks today's payment, reversal and paid expense postings for this branch and currency.</p>
            <button class="counter-primary" @disabled(!$settings)>Close cashier totals</button>
        </form>
    </div>

    <section class="counter-box mt-4">
        <h2>Supplier purchases</h2>
        <form class="counter-toolbar" method="get">
            <label>Search<input name="q" value="{{ request('q') }}"></label>
            <label>Branch<select name="branch"><option value="">All accessible</option>@foreach($branches as $branch)<option value="{{ $branch->id }}" @selected(request('branch') == $branch->id)>{{ $branch->name }}</option>@endforeach</select></label>
            <label>From<input type="date" name="from" value="{{ request('from') }}"></label>
            <label>Through<input type="date" name="to" value="{{ request('to') }}"></label>
            <button class="counter-primary">Filter</button>
        </form>
        <table class="counter-table"><thead><tr><th>Reference</th><th>Supplier / description</th><th>Branch / date</th><th>Total</th><th>Paid</th><th>Outstanding</th></tr></thead><tbody>
        @forelse($purchases as $purchase)<tr>
            <td><a href="{{ route('counter-finance.purchase.show', $purchase->id) }}">{{ $purchase->reference }}</a></td>
            <td>{{ $suppliers->firstWhere('id', $purchase->supplier_id)?->name }}<br>{{ $purchase->description }}</td>
            <td>{{ $branches->get($purchase->branch_id)?->name }}<br>{{ $purchase->purchase_date }}</td>
            <td>{{ $purchase->currency }} {{ number_format($purchase->total_amount,2) }}</td><td>{{ number_format($purchase->paid_amount,2) }}</td>
            <td>{{ \App\Services\CounterMoney::decimal(\App\Services\CounterMoney::minor((string)$purchase->total_amount) - \App\Services\CounterMoney::minor((string)$purchase->paid_amount)) }}</td>
        </tr>@empty<tr><td colspan="6">No matching purchases.</td></tr>@endforelse
        </tbody></table>
        {{ $purchases->links() }}
    </section>

    <div class="counter-contacts mt-4">
    <section class="counter-box"><h2>Recent paid expenses</h2>
        <table class="counter-table"><thead><tr><th>Description</th><th>Tender</th><th>Total</th></tr></thead><tbody>
        @forelse($expenses as $expense)<tr><td>{{ $expense->description }}<br>{{ $expense->expense_date }}</td><td>{{ $expense->counter_method_label }} {{ $expense->counter_reference }}</td><td>{{ $expense->counter_currency }} {{ number_format($expense->amount,2) }}</td></tr>
        @empty<tr><td colspan="3">No counter expenses recorded.</td></tr>@endforelse
        </tbody></table>
    </section>
    <section class="counter-box"><h2>Cashier closings</h2>
        <table class="counter-table"><thead><tr><th>Branch and date</th><th>Expected</th><th>Counted</th><th>Difference</th></tr></thead><tbody>
        @forelse($closings as $closing)<tr><td>{{ $branches->get($closing->branch_id)?->name }}<br>{{ $closing->closing_date }} · {{ $closing->currency }}</td><td>{{ number_format($closing->expected_cash,2) }}</td><td>{{ number_format($closing->counted_cash,2) }}</td><td>{{ number_format($closing->difference,2) }}</td></tr>
        @empty<tr><td colspan="4">No closures recorded.</td></tr>@endforelse
        </tbody></table>
    </section>
    </div>
</div>
@endsection
