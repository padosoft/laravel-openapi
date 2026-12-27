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
        Schema::connection($this->getConnection())->create('openapi_inbox', function (Blueprint $table): void {
            $table->char('event_key', 64)->primary();
            $table->string('profile');
            $table->text('source');
            $table->text('event_id');
            $table->unsignedBigInteger('received_at')->index();
        });
    }

    public function down(): void
    {
        Schema::connection($this->getConnection())->dropIfExists('openapi_inbox');
    }
};
