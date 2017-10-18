@extends('layouts.app')
@section('title', 'Courier POS')
@push('styles')
<link rel="stylesheet" href="{{ asset('pos.css') }}">
@endpush
@section('content')
<div class="counter">
    <header class="counter-head">
        <div><div class="counter-brand">{{ $profile['name'] ?? config('app.name') }}</div><h1>Courier POS</h1><p>Prepare a shipment and record its counter payment.</p></div>
        @if($logo)<img src="{{ $logo }}" alt="{{ $profile['name'] ?? config('app.name') }}">@endif
    </header>
    <nav class="counter-links">
        <a href="{{ route('pos.sales') }}">Counter sales</a>
        <a href="{{ route('pos.inventory') }}">Parcel inventory & scanner</a>
        @if(auth()->user()->isAdmin()) <a href="{{ route('pos-settings.edit') }}">Counter settings</a> @endif
        <form method="get" action="{{ route('pos.sales') }}" class="counter-scan-search">
            <label for="counter-lookup">Barcode lookup</label>
            <input id="counter-lookup" name="q" autocomplete="off" maxlength="100" required placeholder="Scan or type AWB">
            <button type="submit">Find</button>
        </form>
    </nav>
    @if($errors->any())
        <ul class="counter-alert" role="alert">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
    @endif
    @if(!$settings || $origins->isEmpty() || $destinations->isEmpty())
        <div class="counter-box">Counter checkout requires configured rates and at least one active destination. @if(auth()->user()->isAdmin()) <a href="{{ route('pos-settings.edit') }}">Open counter settings</a> @endif</div>
    @else
    <form id="counter-checkout" method="post" action="{{ route('pos.store') }}" data-quote="{{ route('pos.quote') }}">
        @csrf
        <input type="hidden" name="checkout_token" value="{{ old('checkout_token', (string) \Illuminate\Support\Str::uuid()) }}">
        <input type="hidden" name="quote_token" value="">
        <div class="counter-grid">
            <div class="counter-left">
                <section class="counter-box">
                    <h2>Route and parcel</h2>
                    <div class="counter-fields four">
                        <label>Origin branch<select name="branch_id" required>@foreach($origins as $branch)<option value="{{ $branch->id }}" @selected(old('branch_id', auth()->user()->branch_id) == $branch->id)>{{ $branch->name }}</option>@endforeach</select></label>
                        <label>Destination branch<select name="destination_branch_id" required><option value="">Choose branch</option>@foreach($destinations as $branch)<option value="{{ $branch->id }}" @selected(old('destination_branch_id') == $branch->id)>{{ $branch->name }} · {{ $branch->city }}</option>@endforeach</select></label>
                        <label>Category<select name="category" required>@foreach($settings['categories'] as $code => $item)<option value="{{ $code }}" @selected(old('category') === $code)>{{ $item['label'] }}</option>@endforeach</select></label>
                        <label>Shipping service<select name="service_code" required>@foreach($settings['services'] as $code => $item)<option value="{{ $code }}" @selected(old('service_code') === $code)>{{ $item['label'] }}</option>@endforeach</select></label>
                        <label>Weight (kg)<input type="number" name="actual_weight" min="0.05" max="500" step="0.01" value="{{ old('actual_weight') }}" placeholder="0.00" required></label>
                        <label class="wide">Parcel description<input name="content_description" maxlength="255" value="{{ old('content_description') }}" required></label>
                    </div>
                </section>
                <div class="counter-contacts">
                    @foreach(['sender' => 'Sender', 'receiver' => 'Receiver'] as $side => $title)
                    <section class="counter-box">
                        <h2>{{ $title }}</h2>
                        <div class="counter-fields">
                            @foreach(['name' => 'Full name', 'phone' => 'Phone', 'address' => 'Street address', 'city' => 'City', 'state' => 'State or region', 'postal_code' => 'Postal code'] as $field => $label)
                            <label @class(['span' => $field === 'address'])>{{ $label }}<input name="{{ $side }}_{{ $field }}" value="{{ old($side.'_'.$field) }}" @required(!in_array($field, ['state','postal_code'], true))></label>
                            @endforeach
                            <label>Country<select name="{{ $side }}_country" required><option value="">Choose country</option>@foreach($settings['countries'] as $code => $country)<option value="{{ $code }}" @selected(old($side.'_country') === $code)>{{ $country }}</option>@endforeach</select></label>
                        </div>
                    </section>
                    @endforeach
                </div>
            </div>
            <aside class="counter-right">
                <section class="counter-box counter-summary">
                    <h2>Shipping quote</h2>
                    <dl>
                        <div><dt>Weight charge</dt><dd data-charge="base_freight">—</dd></div>
                        <div><dt>Destination charge</dt><dd data-charge="destination_fee">—</dd></div>
                        <div><dt>Additional charges</dt><dd data-charge="additional_fee">—</dd></div>
                        <div><dt>Tax</dt><dd data-charge="gst_tax">—</dd></div>
                    </dl>
                    <div class="counter-total"><span>Total payable</span><strong data-charge="total_freight">—</strong></div>
                    <p id="counter-eta" aria-live="polite">Select destination and enter weight.</p>
                    <div class="counter-docs"><h3>Required documents</h3><ul id="counter-documents"><li>Shown with the quote</li></ul>
                        <label class="counter-check" id="counter-confirm" hidden><input type="checkbox" name="documents_checked" value="1"> Documents checked</label>
                    </div>
                </section>
                <section class="counter-box">
                    <h2>Record payment</h2>
                    <label>Amount received<input name="amount_received" type="number" min="0" step="0.01" required value="{{ old('amount_received', '0.00') }}"></label>
                    <label>Payment method<select name="payment_method"><option value="">Select method</option>@foreach($settings['methods'] as $code => $method)<option value="{{ $code }}" @selected(old('payment_method') === $code)>{{ $method['label'] }}</option>@endforeach</select></label>
                    <label>Transaction reference<input name="reference_no" value="{{ old('reference_no') }}" maxlength="100"></label>
                    <div class="counter-balance">Outstanding <strong id="counter-balance">—</strong></div>
                    <p id="counter-error" role="status"></p>
                    <button id="counter-complete" class="counter-primary" disabled>Complete booking</button>
                </section>
            </aside>
        </div>
    </form>
    @endif
</div>
@endsection
@push('scripts')
<script src="{{ asset('pos.js') }}" defer></script>
@endpush
