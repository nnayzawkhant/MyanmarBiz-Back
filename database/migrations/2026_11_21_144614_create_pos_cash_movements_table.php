<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('pos_cash_movements', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('shop_id');
            $table->unsignedBigInteger('pos_session_id');
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->string('direction', 8);
            $table->decimal('amount', 15, 2);
            $table->string('reason', 500);
            $table->string('idempotency_hash', 64);
            $table->string('request_hash', 64);
            $table->timestamp('recorded_at');
            $table->timestamps();

            $table->unique(
                ['shop_id', 'pos_session_id', 'recorded_by', 'idempotency_hash'],
                'pos_cash_movements_idempotency_unique',
            );
            $table->index(
                ['shop_id', 'pos_session_id', 'recorded_at'],
                'pos_cash_movements_session_recorded_index',
            );
            $table->foreign(['shop_id', 'pos_session_id'], 'pos_cash_movements_tenant_session_fk')
                ->references(['shop_id', 'id'])->on('pos_sessions')->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('pos_cash_movements');
    }
};
