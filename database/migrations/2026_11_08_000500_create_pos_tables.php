<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_sessions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('shop_id');
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('status', 10)->default('open');
            $table->decimal('opening_cash', 15, 2);
            $table->decimal('cash_sales', 15, 2)->default(0);
            $table->decimal('other_payments', 15, 2)->default(0);
            $table->decimal('refunds', 15, 2)->default(0);
            $table->decimal('expected_cash', 15, 2)->nullable();
            $table->decimal('actual_cash', 15, 2)->nullable();
            $table->decimal('difference', 15, 2)->nullable();
            $table->unsignedInteger('receipt_sequence')->default(0);
            $table->timestamp('opened_at');
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
            $table->unique(['shop_id', 'id']);
            $table->index(['shop_id', 'user_id', 'status'], 'pos_sessions_tenant_user_status_index');
            $table->foreign(['shop_id'])->references(['id'])->on('shops')->cascadeOnDelete();
        });

        Schema::create('pos_sales', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('shop_id');
            $table->unsignedBigInteger('pos_session_id');
            $table->foreignId('cashier_id')->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->unsignedBigInteger('shop_customer_id')->nullable();
            $table->string('receipt_number', 40);
            $table->string('status', 20)->default('completed');
            $table->string('idempotency_hash', 64);
            $table->string('request_hash', 64);
            $table->string('discount_code', 64)->nullable();
            $table->decimal('subtotal', 15, 2);
            $table->decimal('discount_total', 15, 2)->default(0);
            $table->decimal('total', 15, 2);
            $table->char('currency', 3);
            $table->string('customer_name', 180)->nullable();
            $table->string('customer_phone', 32)->nullable();
            $table->timestamp('sold_at');
            $table->timestamp('refunded_at')->nullable();
            $table->timestamps();
            $table->unique(['shop_id', 'id']);
            $table->unique(['shop_id', 'receipt_number'], 'pos_sales_tenant_receipt_unique');
            $table->unique(['shop_id', 'cashier_id', 'idempotency_hash'], 'pos_sales_tenant_idempotency_unique');
            $table->index(['shop_id', 'sold_at'], 'pos_sales_tenant_sold_index');
            $table->index(['shop_id', 'status', 'sold_at'], 'pos_sales_tenant_status_sold_index');
            $table->foreign(['shop_id', 'pos_session_id'], 'pos_sales_tenant_session_fk')
                ->references(['shop_id', 'id'])->on('pos_sessions')->restrictOnDelete();
            $table->foreign(['customer_id'])->references(['id'])->on('customers')->nullOnDelete();
            $table->foreign(['shop_id', 'shop_customer_id'], 'pos_sales_tenant_customer_fk')
                ->references(['shop_id', 'id'])->on('shop_customers')->restrictOnDelete();
        });

        Schema::create('pos_sale_items', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('shop_id');
            $table->unsignedBigInteger('pos_sale_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('product_variant_id')->nullable();
            $table->string('product_name', 180);
            $table->string('sku', 100);
            $table->json('variant_snapshot')->nullable();
            $table->decimal('quantity', 15, 3);
            $table->decimal('unit_price', 15, 2);
            $table->decimal('discount', 15, 2)->default(0);
            $table->decimal('subtotal', 15, 2);
            $table->timestamps();
            $table->index(['shop_id', 'pos_sale_id'], 'pos_sale_items_tenant_sale_index');
            $table->foreign(['shop_id', 'pos_sale_id'], 'pos_sale_items_tenant_sale_fk')
                ->references(['shop_id', 'id'])->on('pos_sales')->cascadeOnDelete();
            $table->foreign(['shop_id', 'product_id'], 'pos_sale_items_tenant_product_fk')
                ->references(['shop_id', 'id'])->on('products')->restrictOnDelete();
            $table->foreign(['shop_id', 'product_variant_id'], 'pos_sale_items_tenant_variant_fk')
                ->references(['shop_id', 'id'])->on('product_variants')->restrictOnDelete();
        });

        Schema::create('pos_payments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('shop_id');
            $table->unsignedBigInteger('pos_sale_id');
            $table->string('kind', 10)->default('payment');
            $table->string('method', 20);
            $table->decimal('amount', 15, 2);
            $table->string('reference', 150)->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('recorded_at');
            $table->timestamps();
            $table->index(['shop_id', 'pos_sale_id', 'kind'], 'pos_payments_tenant_sale_kind_index');
            $table->foreign(['shop_id', 'pos_sale_id'], 'pos_payments_tenant_sale_fk')
                ->references(['shop_id', 'id'])->on('pos_sales')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_payments');
        Schema::dropIfExists('pos_sale_items');
        Schema::dropIfExists('pos_sales');
        Schema::dropIfExists('pos_sessions');
    }
};
