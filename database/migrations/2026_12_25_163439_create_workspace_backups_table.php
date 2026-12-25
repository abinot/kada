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
        Schema::create('workspace_backups', function (Blueprint $table) {
            $table->uuid('uuid')->primary();
            $table->foreignId('team_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('restored_team_id')->nullable()->constrained('teams')->nullOnDelete();
            $table->string('operation', 10);
            $table->string('status', 12)->default('queued');
            $table->unsignedBigInteger('bytes')->nullable();
            $table->timestamp('expires_at')->index();
            $table->timestamps();
            $table->index(['team_id', 'user_id', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('workspace_backups');
    }
};
