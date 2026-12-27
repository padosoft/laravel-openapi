<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('books', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('tenant');
            $table->string('title');
            $table->string('subtitle')->nullable();
            $table->string('isbn');
            $table->json('authors');
            $table->json('tags');
            $table->string('status');
            $table->string('published_on')->nullable();
            $table->json('labels');
            $table->unsignedInteger('revision');
        });

        Schema::create('loans', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('book_id');
            $table->string('member_id');
            $table->string('due_on');
            $table->string('note')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('loans');
        Schema::dropIfExists('books');
    }
};
