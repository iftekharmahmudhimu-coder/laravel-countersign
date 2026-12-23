<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function getConnection(): ?string
    {
        return config('countersign.connection');
    }

    public function up(): void
    {
        $schema = Schema::connection($this->getConnection());

        $schema->create('countersign_requests', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('batch_id')->index();
            $table->string('source', 16);
            $table->string('tool');
            $table->string('tool_class')->nullable();
            $table->text('summary')->nullable();
            $table->text('reason')->nullable();
            $table->longText('arguments');
            $table->json('concealed');
            $table->string('fingerprint', 64)->index();
            $table->string('open_fingerprint', 64)->nullable()->unique();
            $table->string('agent')->nullable();
            $table->string('conversation_id')->nullable()->index();
            $table->string('tool_call_id')->nullable()->index();
            $table->string('requester_type')->nullable();
            $table->string('requester_id')->nullable();
            $table->string('status', 16);
            $table->json('stages');
            $table->unsignedSmallInteger('stage')->default(0);
            $table->string('escalate_to')->nullable();
            $table->dateTime('escalate_at')->nullable();
            $table->dateTime('escalated_at')->nullable();
            $table->dateTime('expires_at')->nullable();
            $table->dateTime('decided_at')->nullable();
            $table->dateTime('settled_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'expires_at']);
            $table->index(['status', 'created_at']);
        });

        $schema->create('countersign_ledger', function (Blueprint $table): void {
            $table->unsignedBigInteger('sequence')->primary();
            $table->uuid('request_id')->nullable()->index();
            $table->string('type', 32);
            $table->string('actor_type')->nullable();
            $table->string('actor_id')->nullable();
            // Text, not JSON: databases may reorder JSON keys, which would break the signature...
            $table->longText('data');
            $table->string('recorded_at', 32);
            $table->string('previous_hash', 64);
            $table->string('hash', 64);
        });

        $schema->create('countersign_ledger_head', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedBigInteger('sequence');
            $table->string('hash', 64);
        });

        Schema::connection($this->getConnection())->getConnection()->table('countersign_ledger_head')->insert([
            'id' => 1, 'sequence' => 0, 'hash' => str_repeat('0', 64),
        ]);
    }

    public function down(): void
    {
        $schema = Schema::connection($this->getConnection());

        $schema->dropIfExists('countersign_ledger_head');
        $schema->dropIfExists('countersign_ledger');
        $schema->dropIfExists('countersign_requests');
    }
};
