<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'uuid')) {
            Schema::table('users', function (Blueprint $table) {
                $table->uuid('uuid')->nullable()->unique();
            });
        }

        if (! Schema::hasColumn('users', 'phone')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('phone')->nullable()->unique();
            });
        }

        if (Schema::hasColumn('users', 'email') || Schema::hasColumn('users', 'email_verified_at')) {
            try {
                Schema::table('users', function (Blueprint $table) {
                    $table->dropUnique(['email']);
                });
            } catch (Throwable) {
                // Index may not exist on older databases.
            }

            Schema::table('users', function (Blueprint $table) {
                if (Schema::hasColumn('users', 'email_verified_at')) {
                    $table->dropColumn('email_verified_at');
                }
                if (Schema::hasColumn('users', 'email')) {
                    $table->dropColumn('email');
                }
            });
        }

        if (Schema::hasTable('team_invitations')) {
            if (! Schema::hasColumn('team_invitations', 'phone')) {
                Schema::table('team_invitations', function (Blueprint $table) {
                    $table->string('phone')->nullable();
                });
            }

            if (Schema::hasColumn('team_invitations', 'email')) {
                try {
                    Schema::table('team_invitations', function (Blueprint $table) {
                        $table->dropColumn('email');
                    });
                } catch (Throwable) {
                    // Ignore legacy SQLite issues; app no longer uses email.
                }
            }
        }

        Schema::dropIfExists('password_reset_tokens');
    }

    public function down(): void
    {
        // This migration removes legacy email authentication fields.
    }
};
