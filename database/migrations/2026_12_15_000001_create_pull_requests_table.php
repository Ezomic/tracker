<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pull_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('issue_id')->constrained()->cascadeOnDelete();
            // owner/name, lowercased, as GitHub's webhook names it.
            $table->string('repository');
            $table->unsignedInteger('number');
            $table->string('url');
            $table->string('title')->nullable();
            // Null when the backfill could not tell (an old one, never seen merged).
            $table->string('state')->nullable();
            $table->timestamps();

            $table->unique(['repository', 'number']);
            $table->index('issue_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pull_requests');
    }
};
