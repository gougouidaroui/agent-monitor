<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('alert_rules', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->foreignId('agent_id')->nullable()->constrained()->cascadeOnDelete(); // null = all agents
            $table->string('metric', 64);                                                // cpu, mem, disk.*, offline, ...
            $table->enum('operator', ['>', '>=', '<', '<='])->default('>');
            $table->double('threshold')->nullable();
            $table->double('recover_threshold')->nullable();                             // optional hysteresis
            $table->unsignedInteger('for_seconds')->default(0);                          // sustained breach duration
            $table->unsignedInteger('cooldown_seconds')->default(300);                   // min seconds between notifications
            $table->unsignedInteger('repeat_seconds')->nullable();                       // optional reminder while still firing
            $table->enum('severity', ['info', 'warning', 'critical'])->default('warning');
            $table->boolean('notify_on_resolve')->default(true);
            $table->boolean('enabled')->default(true);
            $table->timestamps();
            $table->index(['enabled', 'agent_id']);
        });

        Schema::create('alert_states', function (Blueprint $table) {
            $table->id();
            $table->foreignId('alert_rule_id')->constrained()->cascadeOnDelete();
            $table->foreignId('agent_id')->constrained()->cascadeOnDelete();
            $table->string('target', 128)->default('');                                  // e.g. 'disk./' for disk.*
            $table->enum('state', ['ok', 'firing'])->default('ok');
            $table->double('last_value')->nullable();
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('last_notified_at')->nullable();
            $table->timestamp('acknowledged_at')->nullable();
            $table->string('acknowledged_by')->nullable();
            $table->timestamps();
            $table->unique(['alert_rule_id', 'agent_id', 'target']);
            $table->index(['state', 'agent_id']);
        });

        Schema::create('alerts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('alert_rule_id')->constrained()->cascadeOnDelete();
            $table->foreignId('agent_id')->constrained()->cascadeOnDelete();
            $table->string('target', 128)->default('');
            $table->enum('severity', ['info', 'warning', 'critical']);
            $table->enum('status', ['firing', 'resolved'])->default('firing');
            $table->double('trigger_value')->nullable();
            $table->double('peak_value')->nullable();
            $table->string('summary');
            $table->timestamp('fired_at');
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('last_notified_at')->nullable();
            $table->timestamp('acknowledged_at')->nullable();
            $table->string('acknowledged_by')->nullable();
            $table->timestamps();
            $table->index(['status', 'fired_at']);
            $table->index(['agent_id', 'fired_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('alerts');
        Schema::dropIfExists('alert_states');
        Schema::dropIfExists('alert_rules');
    }
};
