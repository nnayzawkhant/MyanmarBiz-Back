<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('shop_domains')
            ->select('shop_id')
            ->selectRaw('MIN(id) AS keep_id')
            ->where('is_primary', true)
            ->groupBy('shop_id')
            ->get()
            ->each(function (object $row): void {
                DB::table('shop_domains')
                    ->where('shop_id', $row->shop_id)
                    ->where('is_primary', true)
                    ->where('id', '<>', $row->keep_id)
                    ->update(['is_primary' => false]);
            });

        if (DB::connection()->getDriverName() === 'sqlite') {
            Schema::table('shop_domains', function (Blueprint $table): void {
                $table->unsignedBigInteger('primary_shop_id')
                    ->nullable()
                    ->storedAs('CASE WHEN is_primary = 1 THEN shop_id ELSE NULL END');
                $table->unique('primary_shop_id', 'shop_domains_one_primary_per_shop_unique');
            });

            return;
        }

        if (DB::connection()->getDriverName() === 'mysql') {
            DB::statement(
                'CREATE UNIQUE INDEX shop_domains_one_primary_per_shop_unique '
                .'ON shop_domains ((CASE WHEN is_primary = 1 THEN shop_id ELSE NULL END))',
            );
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            Schema::table('shop_domains', function (Blueprint $table): void {
                $table->dropUnique('shop_domains_one_primary_per_shop_unique');
                $table->dropColumn('primary_shop_id');
            });

            return;
        }

        if (DB::connection()->getDriverName() === 'mysql') {
            DB::statement('DROP INDEX shop_domains_one_primary_per_shop_unique ON shop_domains');
        }
    }
};
