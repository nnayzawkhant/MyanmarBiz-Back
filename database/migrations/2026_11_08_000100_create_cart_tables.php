<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shop_customers', function (Blueprint $table): void {
            $table->unique(
                ['shop_id', 'customer_id', 'id'],
                'shop_customers_tenant_identity_id_unique',
            );
        });

        Schema::table('product_variants', function (Blueprint $table): void {
            $table->unique(
                ['shop_id', 'product_id', 'id'],
                'product_variants_tenant_product_id_unique',
            );
        });

        Schema::create('carts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('shop_id');
            $table->unsignedBigInteger('customer_id');
            $table->unsignedBigInteger('shop_customer_id');
            $table->string('currency', 3);
            $table->timestamps();
            $table->unique(['shop_id', 'id']);
            $table->unique(['shop_id', 'customer_id'], 'carts_tenant_customer_unique');
            $table->index(['shop_id', 'updated_at'], 'carts_tenant_updated_index');
            $table->foreign(['shop_id'])->references(['id'])->on('shops')->cascadeOnDelete();
            $table->foreign(['customer_id'])->references(['id'])->on('customers')->cascadeOnDelete();
            $table->foreign(['shop_id', 'customer_id', 'shop_customer_id'], 'carts_tenant_customer_profile_fk')
                ->references(['shop_id', 'customer_id', 'id'])->on('shop_customers')->cascadeOnDelete();
        });

        Schema::create('cart_items', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('shop_id');
            $table->unsignedBigInteger('cart_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('product_variant_id')->nullable();
            $table->unsignedBigInteger('variant_key')->virtualAs('ifnull(product_variant_id, 0)');
            $table->decimal('quantity', 15, 3);
            $table->decimal('unit_price', 15, 2);
            $table->timestamps();
            $table->unique(['cart_id', 'product_id', 'variant_key'], 'cart_items_cart_product_variant_unique');
            $table->index(['shop_id', 'cart_id'], 'cart_items_tenant_cart_index');
            $table->foreign(['shop_id', 'cart_id'], 'cart_items_tenant_cart_fk')
                ->references(['shop_id', 'id'])->on('carts')->cascadeOnDelete();
            $table->foreign(['shop_id', 'product_id'], 'cart_items_tenant_product_fk')
                ->references(['shop_id', 'id'])->on('products')->restrictOnDelete();
            $table->foreign(['shop_id', 'product_id', 'product_variant_id'], 'cart_items_tenant_variant_product_fk')
                ->references(['shop_id', 'product_id', 'id'])->on('product_variants')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cart_items');
        Schema::dropIfExists('carts');
        Schema::table('product_variants', function (Blueprint $table): void {
            $table->dropUnique('product_variants_tenant_product_id_unique');
        });
        Schema::table('shop_customers', function (Blueprint $table): void {
            $table->dropUnique('shop_customers_tenant_identity_id_unique');
        });
    }
};
