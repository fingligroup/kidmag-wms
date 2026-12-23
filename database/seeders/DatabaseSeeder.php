<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        if (config('wms.manager_email') && config('wms.manager_password')) {
            DB::table('users')->insertOrIgnore([
                'name' => 'Менеджер склада',
                'email' => config('wms.manager_email'),
                'password' => Hash::make(config('wms.manager_password')),
                'role' => 'manager',
            ]);
        }

        if (!config('wms.demo')) {
            return;
        }

        DB::table('users')->insertOrIgnore([
            'name' => 'Кладовщик',
            'email' => 'worker@kidmag.local',
            'password' => Hash::make('12345678'),
            'role' => 'worker',
        ]);
        DB::table('marketplace_accounts')->insertOrIgnore(['name' => 'Демо Ozon', 'client_id' => 'demo', 'entity' => 'ООО «Пример А»']);
        $accountId = DB::table('marketplace_accounts')->where('client_id', 'demo')->value('id');
        $products = [
            [576454, 'Pituso Роскошь детства', '2050000111111', '02050000111111', 1, 'Детский велосипед'],
            [31055, 'Kid Mag', '2050000111128', '02050000111280', 2, 'Детский велосипед'],
            [50137, 'Maxi Cosi', '2050000111135', '02050000111350', 1, 'Детская коляска'],
            [50141, 'Pituso Explorer', '2050000111142', '02050000111420', 1, 'Детский велосипед'],
            [50142, 'Kid Mag City', '2050000111159', '02050000111590', 1, 'Детский самокат'],
        ];
        foreach ($products as $index => [$id, $name, $barcode, $gtin, $quantity, $category]) {
            DB::table('shipments')->insertOrIgnore([
                'account_id' => $accountId,
                'posting' => (string) (1701 + $index),
                'status' => 'new', 'delivery' => $index === 2 ? 'realFBS' : 'FBS',
                'external_status' => 'awaiting_packaging',
                'deadline' => now()->addDay()->setHour(18)->startOfHour(),
                'products' => json_encode([[
                    'id' => $id,
                    'name' => $name,
                    'category' => $category,
                    'article' => (string) (111111 + $index),
                    'oneArticle' => (string) (222222 + $index),
                    'oneName' => ['Питуссо Роскошь Детства', 'Кид Маг', 'Макси Кози'][$index] ?? $name,
                    'variant' => $index === 0 ? 'Синий' : '',
                    'photo' => $index < 2 ? '/bicycle.svg' : null,
                    'barcode' => $barcode,
                    'gtin' => $gtin,
                    'marked' => true,
                    'quantity' => $quantity,
                ]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'updated_at' => now(),
            ]);
        }
    }
}
