<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('discounts', function (Blueprint $table): void {
            $table->string('name', 160)->nullable()->after('shop_id');
            $table->decimal('minimum_order_amount', 15, 2)->nullable()->after('value');
            $table->decimal('maximum_discount_amount', 15, 2)->nullable()->after('minimum_order_amount');
            $table->timestamp('start_at')->nullable()->after('usage_count');
            $table->timestamp('end_at')->nullable()->after('start_at');
            $table->unsignedInteger('customer_limit')->nullable()->after('end_at');
            $table->timestamp('deleted_at')->nullable()->after('updated_at');
            $table->index(['shop_id', 'status', 'start_at', 'end_at'], 'discounts_tenant_period_index');
        });

        DB::table('discounts')->update([
            'name' => DB::raw('code'),
            'minimum_order_amount' => DB::raw('minimum_subtotal'),
            'maximum_discount_amount' => DB::raw('maximum_discount'),
            'start_at' => DB::raw('starts_at'),
            'end_at' => DB::raw('ends_at'),
            'customer_limit' => DB::raw('per_customer_limit'),
        ]);

        Schema::create('discount_products', function (Blueprint $table): void {
            $table->unsignedBigInteger('shop_id');
            $table->unsignedBigInteger('discount_id');
            $table->unsignedBigInteger('product_id');
            $table->primary(['shop_id', 'discount_id', 'product_id'], 'discount_products_pk');
            $table->foreign(['shop_id', 'discount_id'], 'discount_products_tenant_discount_fk')
                ->references(['shop_id', 'id'])->on('discounts')->cascadeOnDelete();
            $table->foreign(['shop_id', 'product_id'], 'discount_products_tenant_product_fk')
                ->references(['shop_id', 'id'])->on('products')->cascadeOnDelete();
        });

        Schema::create('discount_categories', function (Blueprint $table): void {
            $table->unsignedBigInteger('shop_id');
            $table->unsignedBigInteger('discount_id');
            $table->unsignedBigInteger('category_id');
            $table->primary(['shop_id', 'discount_id', 'category_id'], 'discount_categories_pk');
            $table->foreign(['shop_id', 'discount_id'], 'discount_categories_tenant_discount_fk')
                ->references(['shop_id', 'id'])->on('discounts')->cascadeOnDelete();
            $table->foreign(['shop_id', 'category_id'], 'discount_categories_tenant_category_fk')
                ->references(['shop_id', 'id'])->on('categories')->cascadeOnDelete();
        });

        Schema::create('discount_customers', function (Blueprint $table): void {
            $table->unsignedBigInteger('shop_id');
            $table->unsignedBigInteger('discount_id');
            $table->unsignedBigInteger('customer_id');
            $table->primary(['shop_id', 'discount_id', 'customer_id'], 'discount_customers_pk');
            $table->foreign(['shop_id', 'discount_id'], 'discount_customers_tenant_discount_fk')
                ->references(['shop_id', 'id'])->on('discounts')->cascadeOnDelete();
            $table->foreign(['customer_id'])->references(['id'])->on('customers')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('discount_customers');
        Schema::dropIfExists('discount_categories');
        Schema::dropIfExists('discount_products');
        Schema::table('discounts', function (Blueprint $table): void {
            $table->dropIndex('discounts_tenant_period_index');
            $table->dropColumn([
                'name',
                'minimum_order_amount',
                'maximum_discount_amount',
                'start_at',
                'end_at',
                'customer_limit',
                'deleted_at',
            ]);
        });
    }
};
