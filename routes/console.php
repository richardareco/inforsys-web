<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Facturación electrónica: estado SIFEN de las facturas enviadas desde el POS (requiere el cron de "schedule:run")
\Illuminate\Support\Facades\Schedule::command('facturas:estado')->everyMinute()->withoutOverlapping(5);
