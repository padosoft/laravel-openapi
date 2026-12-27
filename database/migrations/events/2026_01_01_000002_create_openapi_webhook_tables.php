<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function getConnection(): ?string
    {
        $connection = config('openapi-events.database.connection');

        return is_string($connection) ? $connection : null;
    }

    public function up(): void
    {
        $schema = Schema::connection($this->getConnection());

        $schema->create('openapi_webhook_endpoints', function (Blueprint $table): void {
            $table->id();
            $table->char('scope', 64)->index();
            $table->text('url');
            $table->text('event_types');
            $table->string('key_id')->nullable();
            $table->text('secret')->nullable();
            $table->boolean('active')->default(true);
            $table->unsignedBigInteger('disabled_at')->nullable();
            $table->string('disabled_reason')->nullable();
            $table->unsignedBigInteger('created_at');
        });

        $schema->create('openapi_webhook_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('endpoint_id')->constrained('openapi_webhook_endpoints')->cascadeOnDelete();
            $table->text('event_source');
            $table->text('event_id');
            $table->string('type');
            $table->longText('payload');
            $table->string('status', 16);
            $table->unsignedInteger('attempts')->default(0);
            $table->unsignedInteger('client_errors')->default(0);
            $table->unsignedInteger('unfinished_claims')->default(0);
            $table->unsignedBigInteger('first_unauthorized_at')->nullable();
            $table->unsignedBigInteger('next_attempt_at');
            $table->unsignedBigInteger('first_attempt_at')->nullable();
            $table->unsignedBigInteger('locked_until')->nullable();
            $table->string('lock_token', 32)->nullable();
            $table->unsignedBigInteger('finished_at')->nullable();
            $table->unsignedBigInteger('created_at');
            $table->index(['status', 'next_attempt_at', 'id']);
            $table->index(['endpoint_id', 'status', 'next_attempt_at', 'id']);
        });

        $schema->create('openapi_webhook_attempts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('delivery_id')->index()->constrained('openapi_webhook_deliveries')->cascadeOnDelete();
            $table->unsignedInteger('number');
            $table->unsignedBigInteger('attempted_at');
            $table->string('outcome', 32);
            $table->unsignedSmallInteger('status_code')->nullable();
            $table->string('error', 191)->nullable();
            $table->unsignedInteger('duration_ms');
            $table->text('response_extract')->nullable();
        });
    }

    public function down(): void
    {
        $schema = Schema::connection($this->getConnection());

        $schema->dropIfExists('openapi_webhook_attempts');
        $schema->dropIfExists('openapi_webhook_deliveries');
        $schema->dropIfExists('openapi_webhook_endpoints');
    }
};
