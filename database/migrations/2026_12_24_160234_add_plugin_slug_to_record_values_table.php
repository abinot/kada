<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('record_values', function (Blueprint $table) {
            $table->string('plugin_slug', 64)->nullable()->after('kind');
            $table->index(['record_id', 'plugin_slug'], 'rv_plugin_idx');
        });
    }

    public function down(): void
    {
        Schema::table('record_values', function (Blueprint $table) {
            $table->dropIndex('rv_plugin_idx');
            $table->dropColumn('plugin_slug');
        });
    }
};
