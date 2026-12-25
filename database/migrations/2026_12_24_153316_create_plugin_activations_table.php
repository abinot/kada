<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plugin_activations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('plugin_id')->constrained('plugins')->cascadeOnDelete();
            $table->string('scope_type', 20);
            $table->unsignedBigInteger('scope_id')->nullable();
            $table->string('scope_key', 64);
            $table->boolean('enabled')->default(true);
            $table->json('settings')->nullable();
            $table->json('permissions')->nullable();
            $table->timestamps();

            $table->unique(['plugin_id', 'scope_key']);
            $table->index(['scope_type', 'scope_id', 'enabled']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plugin_activations');
    }
};
