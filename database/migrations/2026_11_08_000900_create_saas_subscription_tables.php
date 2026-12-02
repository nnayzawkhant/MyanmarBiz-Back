<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const PLANS = [
        [
            'name' => 'Free',
            'slug' => 'free',
            'description' => 'Core tools to start selling online.',
            'price' => '0.00',
            'trial_days' => 0,
            'sort_order' => 0,
            'features' => [
                'products_limit' => 50,
                'users_limit' => 2,
                'storage_limit' => 104857600,
                'orders_limit' => 100,
                'pos' => false,
                'crm' => false,
                'reports' => false,
                'custom_domain' => false,
                'advanced_reports' => false,
            ],
        ],
        [
            'name' => 'Starter',
            'slug' => 'starter',
            'description' => 'Essential tools for growing shops.',
            'price' => '25000.00',
            'trial_days' => 14,
            'sort_order' => 1,
            'features' => [
                'products_limit' => 500,
                'users_limit' => 5,
                'storage_limit' => 2147483648,
                'orders_limit' => 1000,
                'pos' => true,
                'crm' => true,
                'reports' => true,
                'custom_domain' => false,
                'advanced_reports' => false,
            ],
        ],
        [
            'name' => 'Business',
            'slug' => 'business',
            'description' => 'Advanced operations for established shops.',
            'price' => '75000.00',
            'trial_days' => 14,
            'sort_order' => 2,
            'features' => [
                'products_limit' => 5000,
                'users_limit' => 20,
                'storage_limit' => 21474836480,
                'orders_limit' => 10000,
                'pos' => true,
                'crm' => true,
                'reports' => true,
                'custom_domain' => true,
                'advanced_reports' => true,
            ],
        ],
        [
            'name' => 'Premium',
            'slug' => 'premium',
            'description' => 'Unlimited scale and complete feature access.',
            'price' => '150000.00',
            'trial_days' => 14,
            'sort_order' => 3,
            'features' => [
                'products_limit' => -1,
                'users_limit' => -1,
                'storage_limit' => -1,
                'orders_limit' => -1,
                'pos' => true,
                'crm' => true,
                'reports' => true,
                'custom_domain' => true,
                'advanced_reports' => true,
            ],
        ],
    ];

    public function up(): void
    {
        Schema::create('subscription_plans', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 100);
            $table->string('slug', 120)->unique();
            $table->text('description')->nullable();
            $table->decimal('price', 15, 2)->default(0);
            $table->char('currency', 3)->default('MMK');
            $table->string('billing_interval', 20)->default('monthly');
            $table->unsignedSmallInteger('trial_days')->default(0);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->softDeletes();
            $table->index(['is_active', 'sort_order']);
        });

        Schema::create('subscription_plan_features', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('subscription_plan_id')->constrained('subscription_plans')->cascadeOnDelete();
            $table->string('feature_key', 80);
            $table->json('value');
            $table->timestamps();
            $table->unique(['subscription_plan_id', 'feature_key'], 'plan_features_plan_key_unique');
        });

        Schema::create('subscriptions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('shop_id');
            $table->foreignId('subscription_plan_id')->constrained('subscription_plans')->restrictOnDelete();
            $table->string('status', 20)->default('trial');
            $table->timestamp('trial_ends_at')->nullable();
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->timestamp('next_billing_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
            $table->unique(['shop_id', 'id'], 'subscriptions_shop_id_unique');
            $table->index(['shop_id', 'status', 'ends_at'], 'subscriptions_shop_status_end_index');
            $table->foreign('shop_id')->references('id')->on('shops')->cascadeOnDelete();
        });

        Schema::create('subscription_payments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('shop_id');
            $table->unsignedBigInteger('subscription_id');
            $table->decimal('amount', 15, 2);
            $table->char('currency', 3);
            $table->string('status', 20)->default('pending');
            $table->string('method', 40)->nullable();
            $table->string('reference', 150)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
            $table->unique(['shop_id', 'id'], 'subscription_payments_shop_id_unique');
            $table->index(['shop_id', 'status', 'created_at'], 'subscription_payments_shop_status_created_index');
            $table->index(['subscription_id', 'status'], 'subscription_payments_subscription_status_index');
            $table->foreign(['shop_id', 'subscription_id'], 'subscription_payments_shop_subscription_fk')
                ->references(['shop_id', 'id'])->on('subscriptions')->cascadeOnDelete();
        });

        $now = now();
        foreach (self::PLANS as $plan) {
            $features = $plan['features'];
            unset($plan['features']);
            $planId = DB::table('subscription_plans')->insertGetId([
                ...$plan,
                'currency' => 'MMK',
                'billing_interval' => 'monthly',
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $rows = [];
            foreach ($features as $key => $value) {
                $rows[] = [
                    'subscription_plan_id' => $planId,
                    'feature_key' => $key,
                    'value' => json_encode($value, JSON_THROW_ON_ERROR),
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            DB::table('subscription_plan_features')->insert($rows);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_payments');
        Schema::dropIfExists('subscriptions');
        Schema::dropIfExists('subscription_plan_features');
        Schema::dropIfExists('subscription_plans');
    }
};
