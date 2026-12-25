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
        foreach (['team_members', 'team_invitations'] as $table) {
            Schema::table($table, function (Blueprint $table): void {
                $table->json('project_access')->nullable();
            });
        }

        Schema::table('projects', function (Blueprint $table): void {
            $table->boolean('protect_manager_records')->default(false);
        });

        Schema::table('project_record', function (Blueprint $table): void {
            $table->json('editor_memberships')->nullable();
            $table->index(['record_id', 'project_id'], 'pr_record_projects_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('project_record', function (Blueprint $table): void {
            $table->dropIndex('pr_record_projects_idx');
            $table->dropColumn('editor_memberships');
        });
        Schema::table('projects', fn (Blueprint $table) => $table->dropColumn('protect_manager_records'));
        foreach (['team_members', 'team_invitations'] as $table) {
            Schema::table($table, fn (Blueprint $table) => $table->dropColumn('project_access'));
        }
    }
};
