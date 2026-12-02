<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('categories', function (Blueprint $table): void {
            $table->unique(['shop_id', 'id'], 'categories_tenant_id_unique');
        });
        Schema::table('files', function (Blueprint $table): void {
            $table->unique(['shop_id', 'id'], 'files_tenant_id_unique');
        });

        Schema::create('products', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('category_id')->nullable();
            $table->string('name', 180);
            $table->string('slug', 200);
            $table->string('sku', 100);
            $table->string('barcode', 100)->nullable();
            $table->text('description')->nullable();
            $table->string('short_description', 500)->nullable();
            $table->decimal('cost_price', 15, 2)->default(0);
            $table->decimal('selling_price', 15, 2);
            $table->decimal('compare_price', 15, 2)->nullable();
            $table->string('status', 20)->default('draft');
            $table->boolean('is_featured')->default(false);
            $table->boolean('track_inventory')->default(true);
            $table->boolean('allow_backorder')->default(false);
            $table->decimal('weight', 10, 3)->nullable();
            $table->string('unit', 40)->default('piece');
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['shop_id', 'id']);
            $table->unique(['shop_id', 'slug']);
            $table->unique(['shop_id', 'sku']);
            $table->unique(['shop_id', 'barcode']);
            $table->index(['shop_id', 'status', 'created_at'], 'products_tenant_status_created_index');
            $table->index(['shop_id', 'category_id', 'status'], 'products_tenant_category_status_index');
            $table->index(['shop_id', 'selling_price', 'status'], 'products_tenant_price_status_index');
            $table->index(['shop_id', 'is_featured', 'status'], 'products_tenant_featured_status_index');
            $table->foreign(['shop_id', 'category_id'], 'products_shop_category_fk')
                ->references(['shop_id', 'id'])->on('categories')->restrictOnDelete();
        });

        Schema::create('product_images', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('shop_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('file_id');
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->unique(['product_id', 'file_id']);
            $table->index(['shop_id', 'product_id', 'sort_order'], 'product_images_tenant_sort_index');
            $table->foreign(['shop_id', 'product_id'], 'product_images_shop_product_fk')
                ->references(['shop_id', 'id'])->on('products')->cascadeOnDelete();
            $table->foreign(['shop_id', 'file_id'], 'product_images_shop_file_fk')
                ->references(['shop_id', 'id'])->on('files')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_images');
        Schema::dropIfExists('products');
        Schema::table('files', function (Blueprint $table): void {
            $table->dropUnique('files_tenant_id_unique');
        });
        Schema::table('categories', function (Blueprint $table): void {
            $table->dropUnique('categories_tenant_id_unique');
        });
    }
};
