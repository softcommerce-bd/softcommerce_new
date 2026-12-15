<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Indexes the dashboard snapshot queries use. Each one is added only when no index already starts with those columns. */
return new class extends Migration {
    private array $wanted = [
        'orders' => [
            'orders_created_at_idx' => ['created_at'],
            'orders_status_created_idx' => ['delivery_status', 'created_at'],
        ],
        'order_details' => [],
    ];

    public function up(): void
    {
        foreach ($this->wanted as $table => $indexes) {
            if (!Schema::hasTable($table)) {
                continue;
            }
            foreach ($indexes as $name => $columns) {
                if ($this->covered($table, $columns)) {
                    continue;
                }
                Schema::table($table, fn ($t) => $t->index($columns, $name));
            }
        }
    }

    public function down(): void
    {
        foreach ($this->wanted as $table => $indexes) {
            foreach (array_keys($indexes) as $name) {
                if (Schema::hasTable($table) && collect(DB::select("SHOW INDEX FROM `$table`"))->contains('Key_name', $name)) {
                    Schema::table($table, fn ($t) => $t->dropIndex($name));
                }
            }
        }
    }

    private function covered(string $table, array $columns): bool
    {
        $byIndex = [];
        foreach (DB::select("SHOW INDEX FROM `$table`") as $row) {
            $byIndex[$row->Key_name][(int) $row->Seq_in_index] = $row->Column_name;
        }
        foreach ($byIndex as $cols) {
            ksort($cols);
            if (array_slice(array_values($cols), 0, count($columns)) === $columns) {
                return true;
            }
        }

        return false;
    }
};
