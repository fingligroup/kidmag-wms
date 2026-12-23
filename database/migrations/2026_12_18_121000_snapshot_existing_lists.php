<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        foreach (DB::table('picking_lists')->whereNull('snapshot')->get() as $list) {
            $rows = DB::table('shipments as s')->join('marketplace_accounts as a', 'a.id', '=', 's.account_id')
                ->where('s.list_id', $list->id)->orderBy('s.id')->select('s.*', 'a.name as account', 'a.entity')->get();
            foreach ($rows as $row) {
                $row->products = json_decode($row->products, true, flags: JSON_THROW_ON_ERROR);
            }
            DB::table('picking_lists')->where('id', $list->id)->update([
                'snapshot' => $rows->toJson(JSON_THROW_ON_ERROR),
                'pick_date' => substr($list->created_at, 0, 10),
            ]);
        }
    }

    public function down(): void
    {
        // Keep historical snapshots until the columns themselves are rolled back.
    }
};
