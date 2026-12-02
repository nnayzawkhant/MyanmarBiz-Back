<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            DB::table('shops')->whereIn('status', ['rejected', 'closed'])->update(['status' => 'inactive']);
            Schema::table('shops', function (Blueprint $table): void {
                $table->enum('status', ['pending', 'active', 'suspended', 'inactive'])
                    ->default('pending')
                    ->change();
            });

            return;
        }

        if ($driver !== 'mysql') {
            return;
        }

        DB::statement("UPDATE shops SET status = 'inactive' WHERE status IN ('rejected', 'closed')");
        DB::statement(
            "ALTER TABLE shops MODIFY status ENUM('pending', 'active', 'suspended', 'inactive') NOT NULL DEFAULT 'pending'",
        );
    }

    public function down(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            DB::table('shops')->where('status', 'inactive')->update(['status' => 'closed']);
            Schema::table('shops', function (Blueprint $table): void {
                $table->enum('status', ['pending', 'active', 'suspended', 'rejected', 'closed'])
                    ->default('pending')
                    ->change();
            });

            return;
        }

        if ($driver !== 'mysql') {
            return;
        }

        DB::statement("UPDATE shops SET status = 'closed' WHERE status = 'inactive'");
        DB::statement(
            "ALTER TABLE shops MODIFY status ENUM('pending', 'active', 'suspended', 'rejected', 'closed') NOT NULL DEFAULT 'pending'",
        );
    }
};
