<!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><title>Private delivery code</title>
<style>
body{font:16px system-ui,sans-serif;color:#101820;max-width:520px;margin:3rem auto;padding:1rem}h1{font-size:24px}.code{font:700 38px monospace;letter-spacing:.15em}
@media print{.controls{display:none}}
</style></head>
<body>
<p>{{ config('app.name') }}</p>
<h1>Private delivery code</h1>
<p>Shipment {{ $shipment->awb_number }}</p>
<p class="code">{{ $code }}</p>
<p>Hand this slip to the authorized sender for the recipient. A new code replaces any previous one.</p>
<div class="controls"><button type="button" onclick="window.print()">Print private slip</button> <a href="{{ route('shipments.show', $shipment->id) }}">Return to shipment</a></div>
</body></html>
