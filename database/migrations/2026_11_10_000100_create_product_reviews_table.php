<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_reviews', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('shop_id');
            $table->unsignedBigInteger('shop_customer_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedTinyInteger('rating');
            $table->text('content');
            $table->string('status', 20)->default('pending');
            $table->timestamps();
            $table->unique(
                ['shop_id', 'shop_customer_id', 'product_id'],
                'product_reviews_tenant_customer_product_unique',
            );
            $table->index(
                ['shop_id', 'product_id', 'status', 'created_at'],
                'product_reviews_tenant_product_status_created_index',
            );
            $table->foreign(['shop_id'])->references(['id'])->on('shops')->cascadeOnDelete();
            $table->foreign(['shop_id', 'shop_customer_id'], 'product_reviews_tenant_customer_fk')
                ->references(['shop_id', 'id'])->on('shop_customers')->cascadeOnDelete();
            $table->foreign(['shop_id', 'product_id'], 'product_reviews_tenant_product_fk')
                ->references(['shop_id', 'id'])->on('products')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_reviews');
    }
};
