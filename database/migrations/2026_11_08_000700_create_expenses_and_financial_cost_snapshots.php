<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const DEFAULT_CATEGORIES = [
        ['Rent', 'rent'],
        ['Salary', 'salary'],
        ['Electricity', 'electricity'],
        ['Internet', 'internet'],
        ['Transport', 'transport'],
        ['Marketing', 'marketing'],
        ['Supplies', 'supplies'],
        ['Maintenance', 'maintenance'],
        ['Other', 'other'],
    ];

    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table): void {
            $table->decimal('cost_price', 15, 2)->nullable()->after('unit_price');
        });

        Schema::table('pos_sale_items', function (Blueprint $table): void {
            $table->decimal('cost_price', 15, 2)->nullable()->after('unit_price');
        });

        Schema::create('expense_categories', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('shop_id');
            $table->string('name', 80);
            $table->string('slug', 40);
            $table->timestamps();
            $table->unique(['shop_id', 'id']);
            $table->unique(['shop_id', 'slug']);
            $table->foreign('shop_id')->references('id')->on('shops')->cascadeOnDelete();
        });

        Schema::create('expenses', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('shop_id');
            $table->unsignedBigInteger('category_id');
            $table->string('title', 180);
            $table->decimal('amount', 15, 2);
            $table->date('expense_date');
            $table->string('payment_method', 32);
            $table->text('description')->nullable();
            $table->unsignedBigInteger('attachment_file_id')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['shop_id', 'id']);
            $table->index(['shop_id', 'expense_date'], 'expenses_tenant_date_index');
            $table->index(['shop_id', 'category_id', 'expense_date'], 'expenses_tenant_category_date_index');
            $table->foreign('shop_id')->references('id')->on('shops')->cascadeOnDelete();
            $table->foreign(['shop_id', 'category_id'], 'expenses_tenant_category_fk')
                ->references(['shop_id', 'id'])->on('expense_categories')->restrictOnDelete();
            $table->foreign(['shop_id', 'attachment_file_id'], 'expenses_tenant_attachment_fk')
                ->references(['shop_id', 'id'])->on('files')->restrictOnDelete();
            $table->foreign('created_by')->references('id')->on('users')->nullOnDelete();
        });

        $now = now();
        foreach (DB::table('shops')->select('id')->orderBy('id')->cursor() as $shop) {
            $rows = array_map(
                static fn (array $category): array => [
                    'shop_id' => $shop->id,
                    'name' => $category[0],
                    'slug' => $category[1],
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                self::DEFAULT_CATEGORIES,
            );
            DB::table('expense_categories')->insertOrIgnore($rows);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('expenses');
        Schema::dropIfExists('expense_categories');
        Schema::table('pos_sale_items', function (Blueprint $table): void {
            $table->dropColumn('cost_price');
        });
        Schema::table('order_items', function (Blueprint $table): void {
            $table->dropColumn('cost_price');
        });
    }
};
