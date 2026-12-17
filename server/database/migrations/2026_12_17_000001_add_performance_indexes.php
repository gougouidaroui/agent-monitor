<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_commands', function (Blueprint $table) {
            $table->index(['status', 'expires_at']);
            $table->index('created_at');
        });

        Schema::table('alerts', function (Blueprint $table) {
            $table->index('resolved_at');
        });
    }

    public function down(): void
    {
        Schema::table('agent_commands', function (Blueprint $table) {
            $table->dropIndex(['status', 'expires_at']);
            $table->dropIndex(['created_at']);
        });

        Schema::table('alerts', function (Blueprint $table) {
            $table->dropIndex(['resolved_at']);
        });
    }
};
