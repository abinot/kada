<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('record_values', function (Blueprint $table): void {
            $table->uuid('attachment_token')->nullable();
            $table->index(['record_id', 'plugin_slug', 'parent_id', 'key', 'sort_order', 'id'], 'rv_table_roots_idx');
        });

        Schema::table('record_histories', function (Blueprint $table): void {
            $table->json('snapshot')->nullable();
        });

        Schema::table('import_batches', function (Blueprint $table): void {
            $table->string('operation', 10)->default('import');
            $table->index(['project_id', 'operation', 'user_id', 'id'], 'record_transfers_idx');
        });

        Schema::create('record_views', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->boolean('shared')->default(false);
            $table->json('settings');
            $table->timestamps();
            $table->unique(['project_id', 'user_id', 'shared', 'name']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('record_views');
        Schema::table('import_batches', function (Blueprint $table): void {
            $table->dropIndex('record_transfers_idx');
            $table->dropColumn('operation');
        });
        Schema::table('record_histories', function (Blueprint $table): void {
            $table->dropColumn('snapshot');
        });
        Schema::table('record_values', function (Blueprint $table): void {
            $table->dropIndex('rv_table_roots_idx');
            $table->dropColumn('attachment_token');
        });
    }
};
