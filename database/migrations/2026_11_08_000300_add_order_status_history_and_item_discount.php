<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table): void {
            $table->decimal('discount', 15, 2)->default(0)->after('unit_price');
        });

        Schema::create('order_status_histories', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('shop_id');
            $table->unsignedBigInteger('order_id');
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20);
            $table->string('source', 20);
            $table->text('note')->nullable();
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['shop_id', 'order_id', 'id'], 'order_status_history_tenant_order_index');
            $table->foreign(['shop_id', 'order_id'], 'order_status_history_tenant_order_fk')
                ->references(['shop_id', 'id'])->on('orders')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_status_histories');
        Schema::table('order_items', function (Blueprint $table): void {
            $table->dropColumn('discount');
        });
    }
};
