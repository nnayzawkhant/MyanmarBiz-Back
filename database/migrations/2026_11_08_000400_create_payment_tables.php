<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->unique(['shop_id', 'id', 'customer_id'], 'orders_tenant_order_customer_unique');
        });
        Schema::create('payments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('shop_id');
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('customer_id');
            $table->string('method', 40);
            $table->string('status', 20)->default('pending');
            $table->char('currency', 3);
            $table->decimal('amount', 15, 2);
            $table->string('transaction_reference', 150)->nullable();
            $table->text('customer_note')->nullable();
            $table->text('shop_note')->nullable();
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
            $table->unique(['shop_id', 'order_id'], 'payments_tenant_order_unique');
            $table->unique(['shop_id', 'id']);
            $table->index(['shop_id', 'status', 'created_at'], 'payments_tenant_status_created_index');
            $table->index(['customer_id', 'created_at'], 'payments_customer_created_index');
            $table->foreign(['shop_id', 'order_id', 'customer_id'], 'payments_tenant_order_customer_fk')
                ->references(['shop_id', 'id', 'customer_id'])->on('orders')->cascadeOnDelete();
        });

        Schema::create('payment_proofs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('shop_id');
            $table->unsignedBigInteger('payment_id');
            $table->unsignedBigInteger('file_id');
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('transaction_reference', 150)->nullable();
            $table->text('note')->nullable();
            $table->timestamps();
            $table->unique(['shop_id', 'file_id'], 'payment_proofs_tenant_file_unique');
            $table->index(['shop_id', 'payment_id', 'created_at'], 'payment_proofs_tenant_payment_index');
            $table->foreign(['shop_id', 'payment_id'], 'payment_proofs_tenant_payment_fk')
                ->references(['shop_id', 'id'])->on('payments')->cascadeOnDelete();
            $table->foreign(['shop_id', 'file_id'], 'payment_proofs_tenant_file_fk')
                ->references(['shop_id', 'id'])->on('files')->restrictOnDelete();
        });

        DB::table('payments')->insertUsing(
            [
                'shop_id',
                'order_id',
                'customer_id',
                'method',
                'status',
                'currency',
                'amount',
                'created_at',
                'updated_at',
            ],
            DB::table('orders')->select([
                'shop_id',
                'id',
                'customer_id',
                'payment_method',
                DB::raw("CASE WHEN payment_status IN ('pending', 'submitted', 'verified', 'rejected', 'paid', 'failed', 'refunded') THEN payment_status ELSE 'pending' END"),
                'currency',
                'total',
                'created_at',
                'updated_at',
            ]),
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_proofs');
        Schema::dropIfExists('payments');
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropUnique('orders_tenant_order_customer_unique');
        });
    }
};
