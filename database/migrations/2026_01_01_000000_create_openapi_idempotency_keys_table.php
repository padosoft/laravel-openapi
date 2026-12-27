<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection($this->getConnection())->create(Config::string('openapi.idempotency.table'), function (Blueprint $table): void {
            $table->id();
            $table->char('scope_hash', 64)->unique();
            $table->string('tenant');
            $table->string('actor', 600);
            $table->string('api');
            $table->string('endpoint');
            $table->string('idempotency_key', 255);
            $table->char('fingerprint', 64);
            $table->unsignedSmallInteger('status')->nullable();
            $table->text('headers')->nullable();
            $table->longText('body')->nullable();
            $table->unsignedBigInteger('created_at');
            $table->unsignedBigInteger('expires_at')->index();
        });
    }

    public function down(): void
    {
        Schema::connection($this->getConnection())->dropIfExists(Config::string('openapi.idempotency.table'));
    }

    public function getConnection(): ?string
    {
        $connection = Config::get('openapi.idempotency.connection');

        return is_string($connection) ? $connection : null;
    }
};
