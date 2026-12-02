<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table): void {
            $table->string('method_label', 100)->nullable()->after('method');
            $table->text('instructions')->nullable()->after('method_label');
            $table->boolean('requires_proof')->nullable()->after('method');
            $table->decimal('cod_collected_amount', 15, 2)->default(0)->after('amount');
            $table->timestamp('cod_collected_at')->nullable()->after('paid_at');
            $table->foreignId('cod_collected_by')->nullable()->after('cod_collected_at')
                ->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table): void {
            $table->dropForeign(['cod_collected_by']);
            $table->dropColumn([
                'requires_proof',
                'method_label',
                'instructions',
                'cod_collected_amount',
                'cod_collected_at',
                'cod_collected_by',
            ]);
        });
    }
};
