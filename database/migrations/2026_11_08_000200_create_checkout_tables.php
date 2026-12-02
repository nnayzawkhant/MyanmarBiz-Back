<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('discounts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('shop_id');
            $table->string('code', 64);
            $table->string('type', 20);
            $table->decimal('value', 15, 2);
            $table->decimal('minimum_subtotal', 15, 2)->default(0);
            $table->decimal('maximum_discount', 15, 2)->nullable();
            $table->unsignedInteger('usage_limit')->nullable();
            $table->unsignedInteger('per_customer_limit')->nullable();
            $table->unsignedInteger('usage_count')->default(0);
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->string('status', 20)->default('active');
            $table->timestamps();
            $table->unique(['shop_id', 'code'], 'discounts_tenant_code_unique');
            $table->unique(['shop_id', 'id']);
            $table->index(['shop_id', 'status', 'starts_at', 'ends_at'], 'discounts_tenant_active_index');
            $table->foreign(['shop_id'])->references(['id'])->on('shops')->cascadeOnDelete();
        });

        Schema::create('orders', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('shop_id');
            $table->unsignedBigInteger('customer_id');
            $table->unsignedBigInteger('shop_customer_id');
            $table->unsignedBigInteger('discount_id')->nullable();
            $table->string('order_number', 40);
            $table->string('status', 20)->default('pending');
            $table->string('payment_status', 20)->default('pending');
            $table->string('payment_method', 40);
            $table->string('currency', 3);
            $table->decimal('subtotal', 15, 2);
            $table->decimal('discount_total', 15, 2)->default(0);
            $table->decimal('shipping_fee', 15, 2)->default(0);
            $table->decimal('tax_total', 15, 2)->default(0);
            $table->decimal('total', 15, 2);
            $table->string('discount_code', 64)->nullable();
            $table->json('shipping_address');
            $table->string('customer_name', 180);
            $table->string('customer_phone', 32)->nullable();
            $table->string('customer_email', 254)->nullable();
            $table->text('customer_note')->nullable();
            $table->timestamp('placed_at');
            $table->timestamps();
            $table->unique(['shop_id', 'id']);
            $table->unique(['shop_id', 'order_number'], 'orders_tenant_number_unique');
            $table->index(['shop_id', 'customer_id', 'created_at'], 'orders_tenant_customer_created_index');
            $table->index(['shop_id', 'status', 'created_at'], 'orders_tenant_status_created_index');
            $table->foreign(['shop_id'])->references(['id'])->on('shops')->cascadeOnDelete();
            $table->foreign(['shop_id', 'customer_id', 'shop_customer_id'], 'orders_tenant_customer_fk')
                ->references(['shop_id', 'customer_id', 'id'])->on('shop_customers')->restrictOnDelete();
            $table->foreign(['shop_id', 'discount_id'], 'orders_tenant_discount_fk')
                ->references(['shop_id', 'id'])->on('discounts')->restrictOnDelete();
        });

        Schema::create('order_items', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('shop_id');
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('product_variant_id')->nullable();
            $table->string('product_name', 180);
            $table->string('sku', 100);
            $table->json('variant_options')->nullable();
            $table->decimal('quantity', 15, 3);
            $table->decimal('unit_price', 15, 2);
            $table->decimal('subtotal', 15, 2);
            $table->timestamps();
            $table->index(['shop_id', 'order_id'], 'order_items_tenant_order_index');
            $table->foreign(['shop_id', 'order_id'], 'order_items_tenant_order_fk')
                ->references(['shop_id', 'id'])->on('orders')->cascadeOnDelete();
            $table->foreign(['shop_id', 'product_id'], 'order_items_tenant_product_fk')
                ->references(['shop_id', 'id'])->on('products')->restrictOnDelete();
            $table->foreign(['shop_id', 'product_id', 'product_variant_id'], 'order_items_tenant_variant_product_fk')
                ->references(['shop_id', 'product_id', 'id'])->on('product_variants')->restrictOnDelete();
        });

        Schema::create('checkout_idempotencies', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('shop_id');
            $table->unsignedBigInteger('customer_id');
            $table->unsignedBigInteger('order_id')->nullable();
            $table->string('key_hash', 64);
            $table->string('request_hash', 64);
            $table->timestamps();
            $table->unique(['shop_id', 'customer_id', 'key_hash'], 'checkout_idempotency_tenant_key_unique');
            $table->foreign(['shop_id'])->references(['id'])->on('shops')->cascadeOnDelete();
            $table->foreign(['customer_id'])->references(['id'])->on('customers')->cascadeOnDelete();
            $table->foreign(['shop_id', 'order_id'], 'checkout_idempotency_tenant_order_fk')
                ->references(['shop_id', 'id'])->on('orders')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('checkout_idempotencies');
        Schema::dropIfExists('order_items');
        Schema::dropIfExists('orders');
        Schema::dropIfExists('discounts');
    }
};
