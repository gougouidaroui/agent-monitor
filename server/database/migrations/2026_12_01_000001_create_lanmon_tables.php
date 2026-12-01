<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('enrollment_tokens', function (Blueprint $table) {
            $table->id();
            $table->char('token_hash', 64)->unique();
            $table->string('label')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->unsignedInteger('max_uses')->nullable();
            $table->unsignedInteger('uses')->default(0);
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });

        Schema::create('agents', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();                       // public agent_id
            $table->char('token_hash', 64)->unique();             // sha256 of the bearer token
            $table->foreignId('enrollment_token_id')->nullable()->constrained()->nullOnDelete();
            $table->string('hostname');
            $table->string('machine_id', 128)->index();
            $table->string('os', 64)->nullable();
            $table->string('os_version', 191)->nullable();
            $table->string('arch', 32)->nullable();
            $table->string('agent_version', 32)->nullable();
            $table->string('ip', 45)->nullable();
            $table->uuid('boot_id')->nullable();
            $table->enum('status', ['online', 'offline'])->default('online')->index();
            $table->unsignedSmallInteger('base_interval')->nullable();      // per-agent override
            $table->unsignedSmallInteger('current_interval')->default(30);
            $table->unsignedInteger('config_version')->default(1);
            $table->json('config')->nullable();                              // e.g. {"sample_interval": 10}
            $table->unsignedInteger('backlog')->default(0);
            $table->integer('clock_skew_s')->nullable();
            $table->json('last_metrics')->nullable();                        // latest raw sample, for dashboards
            $table->timestamp('last_metrics_at')->nullable();
            $table->timestamp('last_seen_at')->nullable()->index();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });

        // Raw samples. Clustered by (agent_id, seq): retries are deduplicated by the primary key.
        Schema::create('metric_samples', function (Blueprint $table) {
            $table->foreignId('agent_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('seq');
            $table->dateTime('ts');
            $table->json('metrics');
            $table->primary(['agent_id', 'seq']);
            $table->index(['agent_id', 'ts']);
            $table->index('ts');                                             // retention pruning
        });

        // Hourly min/avg/max per metric. Comes from agents (after outages) or from the server rollup.
        Schema::create('metric_hourly', function (Blueprint $table) {
            $table->foreignId('agent_id')->constrained()->cascadeOnDelete();
            $table->dateTime('hour');
            $table->json('metrics');                                         // {"cpu": [min, avg, max], ...}
            $table->unsignedInteger('samples')->default(0);
            $table->enum('source', ['agent', 'server']);
            $table->primary(['agent_id', 'hour']);
            $table->index('hour');
        });

        Schema::create('agent_commands', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agent_id')->constrained()->cascadeOnDelete();
            $table->string('type', 64);
            $table->json('args')->nullable();
            $table->enum('status', ['queued', 'delivered', 'ok', 'error', 'timeout', 'expired', 'unknown'])
                ->default('queued');
            $table->unsignedSmallInteger('timeout_s')->default(30);
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->json('result')->nullable();
            $table->text('error')->nullable();
            $table->string('requested_by')->nullable();
            $table->timestamps();
            $table->index(['agent_id', 'status']);
        });

        Schema::create('agent_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agent_id')->constrained()->cascadeOnDelete();
            $table->string('type', 32);                                      // enrolled, online, offline, restarted, revoked
            $table->json('details')->nullable();
            $table->timestamp('created_at')->useCurrent()->index();
            $table->index(['agent_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_events');
        Schema::dropIfExists('agent_commands');
        Schema::dropIfExists('metric_hourly');
        Schema::dropIfExists('metric_samples');
        Schema::dropIfExists('agents');
        Schema::dropIfExists('enrollment_tokens');
    }
};
