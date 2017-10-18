@extends('layouts.app')
@section('title', 'Counter settings')
@push('styles')
<link rel="stylesheet" href="{{ asset('pos.css') }}">
@endpush
@section('content')
<div class="counter">
    <header class="counter-head"><div><div class="counter-brand">ZAVENTRA HOLDINGS</div><h1>Counter settings</h1><p>Configure the rates, services and checks available at the counter.</p></div></header>
    <nav class="counter-links"><a href="{{ route('pos.create') }}">Courier POS</a><a href="{{ route('branch-staff.index') }}">Branch staff</a></nav>
    @if($errors->any())<ul class="counter-alert" role="alert">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>@endif
    @if(session('success'))<p class="counter-box">{{ session('success') }}</p>@endif

    <form class="counter-box mb-4" enctype="multipart/form-data" method="post" action="{{ route('pos-settings.profile') }}">
        @csrf
        <h2>Company and print templates</h2>
        <div class="counter-fields four">
            <label>Display name<input name="name" value="{{ old('name', $profile['name'] ?? config('app.name')) }}" required></label>
            <label>Print address<input name="address" value="{{ old('address', $profile['address'] ?? '') }}"></label>
            <label>Invoice heading<input name="invoice_title" value="{{ old('invoice_title', $profile['invoice_title'] ?? '') }}"></label>
            <label>Receipt heading<input name="receipt_title" value="{{ old('receipt_title', $profile['receipt_title'] ?? '') }}"></label>
            <label class="span">Footer text<input name="footer" value="{{ old('footer', $profile['footer'] ?? '') }}"></label>
            <label class="span">Logo (PNG or JPEG)<input type="file" name="logo" accept="image/jpeg,image/png"></label>
        </div>
        <button class="counter-primary">Save print profile</button>
    </form>
    <section class="counter-box">
        <h2>Branches and cities</h2>
        @foreach($branches->concat([null]) as $branch)
        <form method="post" action="{{ route('pos-settings.branch') }}" class="counter-toolbar counter-setting">
            @csrf
            <input type="hidden" name="branch_id" value="{{ $branch?->id }}">
            <label>Name<input name="name" value="{{ $branch?->name }}" required></label>
            <label>Code<input name="code" value="{{ $branch?->code }}" required></label>
            <label>City<input name="city" value="{{ $branch?->city }}" required></label>
            <label>Country<input name="country" value="{{ $branch?->country }}" required></label>
            <button class="counter-primary">{{ $branch ? 'Save branch' : 'Add branch' }}</button>
        </form>
        @endforeach
    </section>

    <form class="counter-box mt-4" method="post" action="{{ route('pos-settings.update') }}">
        @csrf
        <label>Currency code<input name="currency" maxlength="3" value="{{ old('currency', $settings['currency'] ?? '') }}" required></label>
        @php
        $sections = [
            'countries' => ['Countries', ['value' => 'Country name']],
            'services' => ['Enabled shipping services', ['code' => 'Code', 'label' => 'Name', 'base' => 'Base charge', 'included' => 'Included kg', 'step' => 'Extra kg increment', 'increment' => 'Price per increment', 'fee' => 'Additional charge', 'tax' => 'Tax % (0 for none)', 'days' => 'Calendar days']],
            'categories' => ['Shipment categories', ['code' => 'Code', 'label' => 'Name', 'fee' => 'Category charge', 'documents' => 'Documents (one per line)']],
            'origins' => ['Origin adjustments', ['branch_id' => 'Branch', 'fee' => 'Origin charge']],
            'destinations' => ['Enabled destinations', ['branch_id' => 'Destination', 'fee' => 'Destination charge', 'days' => 'Extra calendar days', 'documents' => 'Documents (one per line)']],
            'routes' => ['Route overrides', ['origin_id' => 'Origin branch', 'destination_id' => 'Destination branch', 'fee' => 'Route surcharge', 'days' => 'Exact calendar days', 'documents' => 'Documents (one per line)']],
            'methods' => ['Manual payment methods', ['code' => 'Code', 'label' => 'Name', 'reference' => 'Reference required', 'cash' => 'Cash drawer']],
        ];
        @endphp
        @foreach($sections as $key => [$title, $fields])
            <fieldset class="counter-setting" data-settings>
                <legend>{{ $title }}</legend>
                @php($rows = array_values(old($key, $settings[$key] ?? [])))
                <div data-rows>
                    @foreach([...$rows, []] as $index => $row)
                        @php($isTemplate = $index === count($rows))
                        @if($isTemplate)<template data-template>@endif
                        <div class="counter-toolbar counter-setting" data-row>
                            @foreach($fields as $field => $label)
                                @php($name = $key.'['.($isTemplate ? '__index__' : $index).']'.($key === 'countries' ? '' : '['.$field.']'))
                                @php($value = $key === 'countries' ? (is_string($row) ? $row : '') : ($row[$field] ?? ''))
                                <label>{{ $label }}
                                @if(in_array($field, ['branch_id', 'origin_id', 'destination_id'], true))
                                    <select name="{{ $name }}" required><option value="">Choose branch</option>@foreach($branches as $branch)<option value="{{ $branch->id }}" @selected($value == $branch->id)>{{ $branch->name }}</option>@endforeach</select>
                                @elseif($field === 'documents')
                                    <textarea name="{{ $name }}" maxlength="500">{{ is_array($value) ? implode("\n", $value) : $value }}</textarea>
                                @elseif(in_array($field, ['reference', 'cash'], true))
                                    <select name="{{ $name }}"><option value="0">{{ $field === 'cash' ? 'Electronic' : 'Optional' }}</option><option value="1" @selected($value || ($field === 'cash' && $value === '' && ($row['code'] ?? null) === 'cash'))>{{ $field === 'cash' ? 'Cash' : 'Required' }}</option></select>
                                @else
                                    <input name="{{ $name }}" value="{{ $value === '' && in_array($field, ['fee','days','tax','included','increment'], true) ? '0' : $value }}" required>
                                @endif
                                </label>
                            @endforeach
                            <button type="button" data-remove>Remove</button>
                        </div>
                        @if($isTemplate)</template>@endif
                    @endforeach
                </div>
                <button type="button" data-add data-next="{{ count($rows) }}">Add row</button>
            </fieldset>
        @endforeach
        <button class="counter-primary">Save counter settings</button>
    </form>
</div>
@endsection
@push('scripts')
<script>
for (const fieldset of document.querySelectorAll('[data-settings]')) {
    const add = fieldset.querySelector('[data-add]');
    add.addEventListener('click', () => {
        const row = fieldset.querySelector('[data-template]').content.cloneNode(true);
        for (const field of row.querySelectorAll('[name]')) field.name = field.name.replace('__index__', add.dataset.next);
        add.dataset.next = Number(add.dataset.next) + 1;
        fieldset.querySelector('[data-rows]').append(row);
    });
    fieldset.addEventListener('click', (event) => {
        if (event.target.matches('[data-remove]')) event.target.closest('[data-row]').remove();
    });
}
</script>
@endpush
