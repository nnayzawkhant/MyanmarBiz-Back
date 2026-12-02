<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('shop_customers', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('shop_id');
            $table->unsignedBigInteger('customer_id');
            $table->string('customer_code', 32);
            $table->string('name', 180);
            $table->string('phone', 32)->nullable();
            $table->string('email', 254)->nullable();
            $table->string('address', 500)->nullable();
            $table->string('status', 20)->default('active');
            $table->unsignedInteger('total_orders')->default(0);
            $table->decimal('total_spending', 15, 2)->default(0);
            $table->timestamp('last_order_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['shop_id', 'customer_id'], 'shop_customers_tenant_customer_unique');
            $table->unique(['shop_id', 'customer_code'], 'shop_customers_tenant_code_unique');
            $table->unique(['shop_id', 'id']);
            $table->index(['shop_id', 'status', 'created_at'], 'shop_customers_tenant_status_created_index');
            $table->index(['shop_id', 'phone'], 'shop_customers_tenant_phone_index');
            $table->index(['shop_id', 'email'], 'shop_customers_tenant_email_index');
            $table->index(['shop_id', 'total_orders', 'total_spending'], 'shop_customers_tenant_segment_index');
            $table->index(['shop_id', 'last_order_at'], 'shop_customers_tenant_last_order_index');
            $table->foreign(['shop_id'])->references(['id'])->on('shops')->cascadeOnDelete();
            $table->foreign(['customer_id'])->references(['id'])->on('customers')->cascadeOnDelete();
        });

        Schema::create('customer_addresses', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('shop_id');
            $table->unsignedBigInteger('shop_customer_id');
            $table->string('label', 80)->default('home');
            $table->string('recipient_name', 180);
            $table->string('phone', 32)->nullable();
            $table->string('address_line_1', 255);
            $table->string('address_line_2', 255)->nullable();
            $table->string('city', 100)->nullable();
            $table->string('township', 100)->nullable();
            $table->string('state', 100)->nullable();
            $table->string('postal_code', 20)->nullable();
            $table->string('country', 2)->default('MM');
            $table->boolean('is_default')->default(false);
            $table->timestamps();
            $table->unique(['shop_id', 'id']);
            $table->index(['shop_id', 'shop_customer_id', 'is_default'], 'customer_addresses_tenant_default_index');
            $table->foreign(['shop_id', 'shop_customer_id'], 'customer_addresses_tenant_customer_fk')
                ->references(['shop_id', 'id'])->on('shop_customers')->cascadeOnDelete();
        });

        Schema::create('customer_tags', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('shop_id');
            $table->unsignedBigInteger('shop_customer_id');
            $table->string('name', 60);
            $table->string('color', 7)->nullable();
            $table->timestamps();
            $table->unique(['shop_id', 'shop_customer_id', 'name'], 'customer_tags_customer_name_unique');
            $table->index(['shop_id', 'name'], 'customer_tags_tenant_name_index');
            $table->foreign(['shop_id', 'shop_customer_id'], 'customer_tags_tenant_customer_fk')
                ->references(['shop_id', 'id'])->on('shop_customers')->cascadeOnDelete();
        });

        Schema::create('customer_notes', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('shop_id');
            $table->unsignedBigInteger('shop_customer_id');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('note');
            $table->timestamps();
            $table->softDeletes();
            $table->index(['shop_id', 'shop_customer_id', 'created_at'], 'customer_notes_tenant_customer_created_index');
            $table->foreign(['shop_id', 'shop_customer_id'], 'customer_notes_tenant_customer_fk')
                ->references(['shop_id', 'id'])->on('shop_customers')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_notes');
        Schema::dropIfExists('customer_tags');
        Schema::dropIfExists('customer_addresses');
        Schema::dropIfExists('shop_customers');
        Schema::dropIfExists('customers');
    }
};
