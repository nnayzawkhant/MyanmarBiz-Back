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
        DB::table('shop_domains')->update(['domain' => DB::raw('LOWER(domain)')]);

        if ($driver === 'sqlite') {
            DB::table('shop_domains')->where('status', 'expired')->update(['status' => 'rejected']);
            Schema::table('shop_domains', function (Blueprint $table): void {
                $table->enum('status', [
                    'pending',
                    'verification_required',
                    'verified',
                    'active',
                    'rejected',
                    'suspended',
                ])->default('pending')->change();
            });

            return;
        }

        if ($driver !== 'mysql') {
            return;
        }

        DB::statement("UPDATE shop_domains SET status = 'rejected' WHERE status = 'expired'");
        DB::statement(
            "ALTER TABLE shop_domains MODIFY status ENUM('pending', 'verification_required', 'verified', 'active', 'rejected', 'suspended') NOT NULL DEFAULT 'pending'",
        );
    }

    public function down(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            DB::table('shop_domains')
                ->whereIn('status', ['verification_required', 'verified', 'rejected'])
                ->update(['status' => 'pending']);
            Schema::table('shop_domains', function (Blueprint $table): void {
                $table->enum('status', ['pending', 'active', 'suspended', 'expired'])
                    ->default('pending')
                    ->change();
            });

            return;
        }

        if ($driver !== 'mysql') {
            return;
        }

        DB::statement(
            "UPDATE shop_domains SET status = 'pending' WHERE status IN ('verification_required', 'verified', 'rejected')",
        );
        DB::statement(
            "ALTER TABLE shop_domains MODIFY status ENUM('pending', 'active', 'suspended', 'expired') NOT NULL DEFAULT 'pending'",
        );
    }
};
