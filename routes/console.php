<?php

use App\Services\Catalog;
use App\Services\Journal;
use App\Services\OrderSync;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('catalog:sync', function (Catalog $catalog) {
    $count = $catalog->sync();
    $this->info("Загружено товаров 1С — {$count}");
})->purpose('Загрузить номенклатуру из XML 1С');

Schedule::command('catalog:sync')->dailyAt('07:00')->timezone('Europe/Moscow')->withoutOverlapping(60);

Artisan::command('orders:sync', function (OrderSync $orders, Journal $journal) {
    $result = $orders->run(scheduled: true);
    if ($result === null) {
        return;
    }
    $journal->record([
        'description' => 'Автоматическое обновление заказов Ozon',
        'actor' => 'Планировщик',
        'details' => ['Обработано отправлений' => $result['updated'], 'Ошибок' => count($result['errors'])],
        'outcome' => $result['errors'] ? 'partial' : ($result['simulated'] ? 'simulated' : 'done'),
    ]);
    $this->info($result['simulated'] ? 'Тестовый режим. Запросы к Ozon записаны в журнал.'
        : "Обработано отправлений — {$result['updated']}");
    foreach ($result['errors'] as $error) {
        $this->warn($error);
    }
})->purpose('Обновить заказы Ozon, если истёк настроенный интервал');

Schedule::command('orders:sync')->everyMinute();
