<?php

use App\Models\User;
use App\Services\CounterCheckoutService;
use Illuminate\Contracts\Console\Kernel;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
[$operator, $order] = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$actor = User::findOrFail($operator);
$sale = app(CounterCheckoutService::class)->checkout($actor, $order);
echo $sale->id;
