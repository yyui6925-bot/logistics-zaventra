<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>{{ ucfirst($type) }} {{ $sale->invoice_number }}</title>
<style>
    @page{margin:{{ $thermal ? '4mm' : '14mm' }};size:{{ $thermal ? '80mm 200mm' : 'A4' }};}
    body{font-family:"DejaVu Sans",sans-serif;color:#101820;font-size:{{ $thermal ? '9px' : '12px' }};max-width:{{ $thermal ? '72mm' : '185mm' }};margin:0 auto}
    h1{font-size:{{ $thermal ? '15px' : '24px' }};margin:5px 0}h2{font-size:12px;margin:12px 0 5px}
    .masthead{border-bottom:2px solid #101820;padding-bottom:8px}.masthead img{width:68px}.meta{color:#53636a}
    table{width:100%;border-collapse:collapse}td,th{border-bottom:1px solid #dce7ec;text-align:left;padding:{{ $type==='receipt' ? '2px 0' : '5px 4px' }};vertical-align:top}
    .number{text-align:right} .parties td{width:50%;overflow-wrap:anywhere} .controls{margin:12px 0}.controls a,.controls button{margin-right:5px}
    @media print{.controls{display:none}}
</style>
</head>
<body>
@if(!$pdf)<div class="controls"><button onclick="window.print()">Print</button><a href="{{ route('pos.document', [$sale->id, $type, 'pdf'=>1, 'paper'=>request('paper')]) }}">Download PDF</a></div>@endif
@php($headings = ['receipt' => $profile['receipt_title'] ?? 'Customer payment receipt', 'invoice' => $profile['invoice_title'] ?? 'Shipment invoice', 'waybill' => 'Consignment waybill'])
<header class="masthead">
    @if($logo)<img src="{{ $logo }}" alt="{{ $profile['name'] ?? config('app.name') }}">@endif
    <div><strong>{{ $profile['name'] ?? config('app.name') }}</strong></div>
    @if(!empty($profile['address']))<div>{{ $profile['address'] }}</div>@endif
    <h1>{{ $headings[$type] }}</h1>
    <div>{{ $sale->invoice_number }} · {{ $shipment->awb_number }}</div>
    <div class="meta">{{ $sale->counter_details['origin_branch'] }} · {{ $sale->created_at->format('Y-m-d H:i') }}</div>
</header>
@if($type !== 'receipt')
<h2>Shipping details</h2>
<table class="parties">
<tr><td><strong>Sender</strong><br>{{ $shipment->sender_name }}<br>{{ $shipment->sender_phone }}<br>{{ $shipment->sender_address }}<br>{{ $shipment->sender_city }} {{ $shipment->sender_state }} {{ $shipment->sender_postal_code }}<br>{{ $shipment->sender_country }}</td>
<td><strong>Receiver</strong><br>{{ $shipment->receiver_name }}<br>{{ $shipment->receiver_phone }}<br>{{ $shipment->receiver_address }}<br>{{ $shipment->receiver_city }} {{ $shipment->receiver_state }} {{ $shipment->receiver_postal_code }}<br>{{ $shipment->receiver_country }}</td></tr>
</table>
<p>{{ $sale->counter_details['service'] }} · {{ $sale->counter_details['category'] }} · {{ $shipment->actual_weight }} kg</p>
<p>{{ $shipment->content_description }}</p>
<p>Destination {{ $sale->counter_details['destination_branch'] }} · estimated {{ $sale->counter_details['eta_days'] }} calendar day(s)</p>
@if($sale->counter_details['documents'])<p>Checklist confirmed: {{ implode(' · ', $sale->counter_details['documents']) }}</p>@endif
@else
<p>{{ $shipment->sender_name }}</p>
@endif
<table>
    @if($type!=='receipt')
    @foreach(['base_freight' => 'Weight charge', 'destination_fee' => 'Destination charge', 'additional_fee' => 'Additional charges', 'gst_tax' => 'Tax'] as $key => $title)
    <tr><td>{{ $title }}</td><td class="number">{{ $sale->currency }} {{ $sale->counter_details[$key] }}</td></tr>
    @endforeach
    @endif
    <tr><th>Total payable</th><th class="number">{{ $sale->currency }} {{ $sale->total_amount }}</th></tr>
    <tr><td>Net received</td><td class="number">{{ $sale->currency }} {{ $sale->paid_amount }}</td></tr>
    <tr><th>Outstanding</th><th class="number">{{ $sale->currency }} {{ $sale->outstanding() }}</th></tr>
</table>
@if($type==='receipt')
<h2>Recorded payments</h2>
<table>@foreach($sale->payments->sortBy('id') as $payment)
<tr><td>{{ $payment->created_at->format('Y-m-d H:i') }}<br>{{ $payment->method_label }} · {{ $payment->reverses_id ? 'Reversal' : 'Payment' }}<br>P-{{ $payment->id }} {{ $payment->reference_no }} {{ $payment->employee?->name }}</td><td class="number">{{ $payment->amount }}</td></tr>
@endforeach</table>
@endif
<p class="meta">Booked by {{ $sale->employee?->name }} · {{ ucfirst($sale->payment_status) }}</p>
@if(!empty($profile['footer']))<p class="meta">{{ $profile['footer'] }}</p>@endif
</body>
</html>
