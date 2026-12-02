<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventories', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('shop_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('product_variant_id')->nullable();
            $table->unsignedBigInteger('variant_key')->virtualAs('ifnull(product_variant_id, 0)');
            $table->decimal('quantity', 15, 3)->default(0);
            $table->decimal('reserved_quantity', 15, 3)->default(0);
            $table->decimal('reorder_level', 15, 3)->default(0);
            $table->timestamps();
            $table->unique(['shop_id', 'product_id', 'variant_key'], 'inventories_tenant_item_unique');
            $table->unique(['shop_id', 'id']);
            $table->index(['shop_id', 'quantity', 'reserved_quantity'], 'inventories_tenant_availability_index');
            $table->index(['shop_id', 'product_id'], 'inventories_tenant_product_index');
            $table->foreign(['shop_id', 'product_id'], 'inventories_shop_product_fk')
                ->references(['shop_id', 'id'])->on('products')->cascadeOnDelete();
            $table->foreign(['shop_id', 'product_variant_id'], 'inventories_shop_variant_fk')
                ->references(['shop_id', 'id'])->on('product_variants')->cascadeOnDelete();
        });

        Schema::create('inventory_transactions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('shop_id');
            $table->unsignedBigInteger('inventory_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('product_variant_id')->nullable();
            $table->string('type', 30);
            $table->string('reference_type', 100)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->decimal('quantity_before', 15, 3);
            $table->decimal('quantity_change', 15, 3);
            $table->decimal('quantity_after', 15, 3);
            $table->decimal('reserved_quantity_before', 15, 3)->default(0);
            $table->decimal('reserved_quantity_change', 15, 3)->default(0);
            $table->decimal('reserved_quantity_after', 15, 3)->default(0);
            $table->string('reason', 500);
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->index(['shop_id', 'created_at'], 'inventory_tx_tenant_created_index');
            $table->index(['shop_id', 'type', 'created_at'], 'inventory_tx_tenant_type_created_index');
            $table->index(['shop_id', 'product_id', 'created_at'], 'inventory_tx_tenant_product_created_index');
            $table->index(['reference_type', 'reference_id'], 'inventory_tx_reference_index');
            $table->foreign(['shop_id', 'inventory_id'], 'inventory_tx_shop_inventory_fk')
                ->references(['shop_id', 'id'])->on('inventories')->restrictOnDelete();
            $table->foreign(['shop_id', 'product_id'], 'inventory_tx_shop_product_fk')
                ->references(['shop_id', 'id'])->on('products')->restrictOnDelete();
            $table->foreign(['shop_id', 'product_variant_id'], 'inventory_tx_shop_variant_fk')
                ->references(['shop_id', 'id'])->on('product_variants')->restrictOnDelete();
        });

        DB::table('product_variants')
            ->where('track_inventory', true)
            ->orderBy('id')
            ->each(function (object $variant): void {
                $inventoryId = DB::table('inventories')->insertGetId([
                    'shop_id' => $variant->shop_id,
                    'product_id' => $variant->product_id,
                    'product_variant_id' => $variant->id,
                    'quantity' => $variant->stock_quantity,
                    'reserved_quantity' => 0,
                    'reorder_level' => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $quantity = $variant->stock_quantity.'.000';

                DB::table('inventory_transactions')->insert([
                    'shop_id' => $variant->shop_id,
                    'inventory_id' => $inventoryId,
                    'product_id' => $variant->product_id,
                    'product_variant_id' => $variant->id,
                    'type' => 'opening_stock',
                    'quantity_before' => '0.000',
                    'quantity_change' => $quantity,
                    'quantity_after' => $quantity,
                    'reserved_quantity_before' => '0.000',
                    'reserved_quantity_change' => '0.000',
                    'reserved_quantity_after' => '0.000',
                    'reason' => 'Migrated existing variant stock to centralized inventory.',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            });

        Schema::table('product_variants', function (Blueprint $table): void {
            $table->dropColumn('stock_quantity');
        });
    }

    public function down(): void
    {
        Schema::table('product_variants', function (Blueprint $table): void {
            $table->unsignedInteger('stock_quantity')->default(0);
        });

        DB::table('product_variants')->orderBy('id')->each(function (object $variant): void {
            $quantity = DB::table('inventories')
                ->where('shop_id', $variant->shop_id)
                ->where('product_id', $variant->product_id)
                ->where('product_variant_id', $variant->id)
                ->value('quantity');

            DB::table('product_variants')
                ->where('id', $variant->id)
                ->update(['stock_quantity' => $quantity ?? 0]);
        });

        Schema::dropIfExists('inventory_transactions');
        Schema::dropIfExists('inventories');
    }
};
