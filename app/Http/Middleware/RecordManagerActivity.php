<?php

namespace App\Http\Middleware;

use App\Services\Journal;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RecordManagerActivity
{
    public function __construct(private Journal $journal) {}

    public function handle(Request $request, Closure $next): Response
    {
        $manager = $request->user();
        $response = $next($request);
        $manager ??= $request->user();
        if ($manager?->role !== 'manager' || !$response->isSuccessful() || $request->isMethod('GET')) {
            return $response;
        }

        $id = $request->route('id');
        $data = $response instanceof JsonResponse ? $response->getData(true) : [];
        $action = $request->route()->getActionMethod();
        $description = match ($action) {
            'managerLogin' => 'Вход в WMS',
            'logout' => 'Выход из WMS',
            'settings' => 'Изменён тестовый режим',
            'journalSettings' => 'Изменена видимость журнала',
            'orderSyncSettings' => 'Изменён интервал обновления заказов',
            'catalogSettings' => 'Изменён адрес каталога 1С',
            'catalogSync' => 'Обновлён каталог 1С',
            'account' => $id ? "Изменён кабинет Ozon #{$id}" : 'Добавлен кабинет Ozon',
            'deleteAccount' => "Удалён кабинет Ozon #{$id}",
            'markingAccount' => $id ? "Изменена учётная запись маркировки #{$id}" : 'Добавлена учётная запись маркировки',
            'deleteMarkingAccount' => "Удалена учётная запись маркировки #{$id}",
            'worker' => $id ? "Изменён кладовщик #{$id}" : 'Добавлен кладовщик',
            'deleteWorker' => "Удалён кладовщик #{$id}",
            'sync' => 'Выполнено обновление заказов Ozon',
            'createList' => 'Создан сборочный лист №'.$data['number'],
            'deleteList' => 'Удалён сборочный лист №'.$request->route('number'),
            'barcodes' => "Сохранены штрихкоды строки #{$id}",
            'reopen' => "Отправление #{$id} возвращено в очередь",
            'start' => 'Запрошено обновление WMS',
            default => null,
        };
        if ($description !== null) {
            $details = match ($action) {
                'settings' => ['Тестовый режим' => $data['test_mode'] ? 'Включён' : 'Выключен'],
                'journalSettings' => ['Раздел «Журнал»' => $data['journal_enabled'] ? 'Включён' : 'Выключен'],
                'orderSyncSettings' => ['Интервал в минутах' => $data['interval']],
                'catalogSync' => ['Товаров' => $data['count']],
                'account' => ['Кабинет' => $request->input('name')],
                'markingAccount' => ['Организация или ИП' => $request->input('name')],
                'worker' => ['Кладовщик' => $request->input('name')],
                'sync' => ['Обработано отправлений' => $data['updated'], 'Ошибок' => count($data['errors'])],
                default => [],
            };
            $this->journal->record([
                'description' => $description,
                'actor_id' => $manager->id,
                'actor' => $manager->name,
                'actor_role' => 'manager',
                'details' => $details,
                'outcome' => $action === 'sync' && $data['errors'] ? 'partial' : 'done',
            ]);
        }

        return $response;
    }
}
