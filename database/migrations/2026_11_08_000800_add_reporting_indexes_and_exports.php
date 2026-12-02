<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->index(['shop_id', 'status', 'placed_at'], 'orders_tenant_status_placed_index');
        });
        Schema::table('payments', function (Blueprint $table): void {
            $table->index(['shop_id', 'created_at'], 'payments_tenant_created_index');
        });
        Schema::table('order_items', function (Blueprint $table): void {
            $table->index(['shop_id', 'product_id', 'order_id'], 'order_items_tenant_product_order_index');
        });
        Schema::table('pos_sale_items', function (Blueprint $table): void {
            $table->index(['shop_id', 'product_id', 'pos_sale_id'], 'pos_sale_items_tenant_product_sale_index');
        });

        Schema::create('report_exports', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('shop_id');
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->string('report', 40);
            $table->string('format', 10);
            $table->string('status', 20)->default('queued');
            $table->json('filters');
            $table->foreignId('file_id')->nullable()->constrained('files')->nullOnDelete();
            $table->text('failure_reason')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->unique(['shop_id', 'id']);
            $table->index(['shop_id', 'status', 'created_at'], 'report_exports_tenant_status_index');
            $table->foreign('shop_id')->references('id')->on('shops')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('report_exports');
        Schema::table('pos_sale_items', function (Blueprint $table): void {
            $table->dropIndex('pos_sale_items_tenant_product_sale_index');
        });
        Schema::table('order_items', function (Blueprint $table): void {
            $table->dropIndex('order_items_tenant_product_order_index');
        });
        Schema::table('payments', function (Blueprint $table): void {
            $table->dropIndex('payments_tenant_created_index');
        });
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropIndex('orders_tenant_status_placed_index');
        });
    }
};
