<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('files', function (Blueprint $table): void {
            $table->foreignId('shop_id')->nullable()->after('id')->constrained()->nullOnDelete();
            $table->string('filename', 255)->default('')->after('original_name');
            $table->string('extension', 16)->nullable()->after('mime_type');
            $table->enum('visibility', ['private', 'public'])->default('private')->after('size');
            $table->string('category', 50)->default('customer_document')->after('visibility');
            $table->json('metadata')->nullable()->after('category');
            $table->index(['shop_id', 'category', 'created_at'], 'files_tenant_category_created_index');
            $table->index(['shop_id', 'visibility', 'created_at'], 'files_tenant_visibility_created_index');
        });

        DB::table('files')->orderBy('id')->chunkById(500, function ($files): void {
            foreach ($files as $file) {
                $filename = basename($file->path);
                DB::table('files')->where('id', $file->id)->update([
                    'filename' => $filename,
                    'extension' => pathinfo($filename, PATHINFO_EXTENSION) ?: null,
                ]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('files', function (Blueprint $table): void {
            $table->dropIndex('files_tenant_category_created_index');
            $table->dropIndex('files_tenant_visibility_created_index');
            $table->dropConstrainedForeignId('shop_id');
            $table->dropColumn(['filename', 'extension', 'visibility', 'category', 'metadata']);
        });
    }
};
