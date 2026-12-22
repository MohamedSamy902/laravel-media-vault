<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('upload_sessions') || Schema::hasColumn('upload_sessions', 'session_token_hash')) {
            return;
        }

        Schema::table('upload_sessions', function (Blueprint $table) {
            $table->string('session_token_hash', 64)->nullable()->after('session_id');
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('upload_sessions') || !Schema::hasColumn('upload_sessions', 'session_token_hash')) {
            return;
        }

        Schema::table('upload_sessions', function (Blueprint $table) {
            $table->dropColumn('session_token_hash');
        });
    }
};
