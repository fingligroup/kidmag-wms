<?php

use App\Services\Catalog;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('catalog:sync', function (Catalog $catalog) {
    $count = $catalog->sync();
    $this->info("Загружено товаров 1С — {$count}");
})->purpose('Загрузить номенклатуру из XML 1С');

Schedule::command('catalog:sync')->dailyAt('07:00')->timezone('Europe/Moscow')->withoutOverlapping(60);
