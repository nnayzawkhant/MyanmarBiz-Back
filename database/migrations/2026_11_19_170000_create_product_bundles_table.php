<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_bundles', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('shop_id');
            $table->string('name', 180);
            $table->string('slug', 190);
            $table->text('description')->nullable();
            $table->string('sku', 100)->nullable();
            $table->string('status', 20)->default('draft');
            $table->string('pricing_mode', 20)->default('fixed');
            $table->decimal('selling_price', 15, 2);
            $table->decimal('discount_value', 15, 2)->default(0);
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->boolean('featured')->default(false);
            $table->unsignedBigInteger('image_file_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['shop_id', 'slug']);
            $table->unique(['shop_id', 'sku']);
            $table->foreign('shop_id')->references('id')->on('shops')->cascadeOnDelete();
            $table->foreign('image_file_id')->references('id')->on('files')->nullOnDelete();
            $table->unique(['shop_id', 'id'], 'product_bundles_tenant_id_unique');
        });

        Schema::create('product_bundle_items', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('shop_id');
            $table->unsignedBigInteger('bundle_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('product_variant_id')->nullable();
            $table->decimal('quantity', 15, 3)->default(1);
            $table->timestamps();
            $table->unique(['bundle_id', 'product_id', 'product_variant_id'], 'bundle_item_unique');
            $table->foreign(['shop_id', 'bundle_id'])->references(['shop_id', 'id'])->on('product_bundles')->cascadeOnDelete();
            $table->foreign(['shop_id', 'product_id'])->references(['shop_id', 'id'])->on('products')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_bundle_items');
        Schema::dropIfExists('product_bundles');
    }
};
