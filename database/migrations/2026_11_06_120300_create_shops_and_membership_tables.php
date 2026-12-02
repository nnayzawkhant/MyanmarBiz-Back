<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shops', function (Blueprint $table) {
            $table->id();
            $table->string('name', 180);
            $table->string('slug', 180)->unique();
            $table->string('code', 40)->unique();
            $table->foreignId('owner_id')->constrained('users')->restrictOnDelete();
            $table->enum('status', ['pending', 'active', 'suspended', 'rejected', 'closed'])->default('pending')->index();
            $table->foreignId('logo_file_id')->nullable()->constrained('files')->nullOnDelete();
            $table->text('description')->nullable();
            $table->string('phone', 32)->nullable();
            $table->string('email', 254)->nullable();
            $table->text('address')->nullable();
            $table->string('city', 100)->nullable();
            $table->string('township', 100)->nullable();
            $table->string('state', 100)->nullable();
            $table->string('country', 100)->default('Myanmar');
            $table->string('timezone', 64)->default('Asia/Yangon');
            $table->char('currency', 3)->default('MMK');
            $table->timestamps();
            $table->softDeletes();
            $table->index(['owner_id', 'status']);
            $table->index(['status', 'created_at']);
        });

        Schema::create('shop_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->enum('status', ['invited', 'active', 'suspended', 'removed'])->default('invited');
            $table->timestamp('joined_at')->nullable();
            $table->timestamps();
            $table->unique(['shop_id', 'user_id']);
            $table->index(['shop_id', 'status', 'user_id'], 'shop_members_tenant_status_user_index');
            $table->index(['user_id', 'status', 'shop_id'], 'shop_members_user_status_tenant_index');
        });

        Schema::create('user_roles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('role_id')->constrained()->cascadeOnDelete();
            $table->foreignId('shop_id')->nullable()->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->index(['shop_id', 'role_id', 'user_id'], 'user_roles_shop_role_user_index');
            $table->index(['user_id', 'role_id', 'shop_id'], 'user_roles_user_role_shop_index');

            if (DB::connection()->getDriverName() === 'sqlite') {
                $table->unsignedBigInteger('shop_scope_key')->storedAs('ifnull(shop_id, 0)');
                $table->unique(['user_id', 'role_id', 'shop_scope_key'], 'user_roles_user_role_shop_unique');
            } elseif (DB::connection()->getDriverName() !== 'mysql') {
                $table->unique(['user_id', 'role_id', 'shop_id'], 'user_roles_user_role_shop_unique');
            }
        });

        if (DB::connection()->getDriverName() === 'mysql') {
            DB::statement(
                'CREATE UNIQUE INDEX user_roles_user_role_shop_unique '
                .'ON user_roles (user_id, role_id, (COALESCE(shop_id, 0)))',
            );
        }

        Schema::create('shop_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('key', 150);
            $table->longText('value')->nullable();
            $table->enum('type', ['string', 'integer', 'decimal', 'boolean', 'json'])->default('string');
            $table->timestamps();
            $table->unique(['shop_id', 'key']);
            $table->index(['shop_id', 'type']);
        });

        Schema::create('shop_domains', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('domain', 253)->unique();
            $table->enum('type', ['subdomain', 'custom']);
            $table->boolean('is_primary')->default(false);
            $table->enum('status', ['pending', 'active', 'suspended', 'expired'])->default('pending');
            $table->string('verification_token', 128)->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->timestamps();
            $table->index(['shop_id', 'status', 'is_primary'], 'shop_domains_tenant_status_primary_index');
            $table->index(['type', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_domains');
        Schema::dropIfExists('shop_settings');
        Schema::dropIfExists('user_roles');
        Schema::dropIfExists('shop_members');
        Schema::dropIfExists('shops');
    }
};
