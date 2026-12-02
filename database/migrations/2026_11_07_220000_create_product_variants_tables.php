<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_variants', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('shop_id');
            $table->unsignedBigInteger('product_id');
            $table->string('sku', 100);
            $table->string('barcode', 100)->nullable();
            $table->decimal('price', 15, 2);
            $table->decimal('cost_price', 15, 2)->default(0);
            $table->decimal('compare_price', 15, 2)->nullable();
            $table->boolean('track_inventory')->default(true);
            $table->boolean('allow_backorder')->default(false);
            $table->unsignedInteger('stock_quantity')->default(0);
            $table->decimal('weight', 10, 3)->nullable();
            $table->json('attributes')->nullable();
            $table->string('status', 20)->default('active');
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['shop_id', 'sku']);
            $table->unique(['shop_id', 'barcode']);
            $table->unique(['shop_id', 'id']);
            $table->index(['shop_id', 'product_id', 'status'], 'variants_tenant_product_status_index');
            $table->foreign(['shop_id', 'product_id'], 'variants_shop_product_fk')
                ->references(['shop_id', 'id'])->on('products')->cascadeOnDelete();
        });

        Schema::create('product_variant_options', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('shop_id');
            $table->unsignedBigInteger('product_id');
            $table->string('name', 100);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->unique(['shop_id', 'product_id', 'name'], 'variant_options_product_name_unique');
            $table->unique(['shop_id', 'product_id', 'id']);
            $table->foreign(['shop_id', 'product_id'], 'variant_options_shop_product_fk')
                ->references(['shop_id', 'id'])->on('products')->cascadeOnDelete();
        });

        Schema::create('product_variant_option_values', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('shop_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->unsignedBigInteger('product_variant_option_id');
            $table->string('value', 150);
            $table->timestamps();
            $table->unique(
                ['product_variant_id', 'product_variant_option_id'],
                'variant_option_values_variant_option_unique',
            );
            $table->index(['shop_id', 'product_id', 'product_variant_id'], 'variant_option_values_tenant_product_index');
            $table->foreign(['shop_id', 'product_variant_id'], 'variant_values_shop_variant_fk')
                ->references(['shop_id', 'id'])->on('product_variants')->cascadeOnDelete();
            $table->foreign(['shop_id', 'product_id', 'product_variant_option_id'], 'variant_values_shop_product_option_fk')
                ->references(['shop_id', 'product_id', 'id'])->on('product_variant_options')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_variant_option_values');
        Schema::dropIfExists('product_variant_options');
        Schema::dropIfExists('product_variants');
    }
};
