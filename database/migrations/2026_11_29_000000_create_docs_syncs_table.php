<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('docs_syncs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('project_id')->unique()->constrained()->cascadeOnDelete();
            $table->boolean('enabled')->default(true);
            $table->string('repository');
            $table->string('folder');
            $table->string('head_sha', 64)->nullable();
            $table->string('status')->nullable();
            $table->string('error')->nullable();
            $table->json('skipped')->nullable();
            $table->boolean('folder_missing')->default(false);
            $table->unsignedInteger('imported_count')->default(0);
            $table->unsignedInteger('updated_count')->default(0);
            $table->unsignedInteger('archived_count')->default(0);
            $table->timestamp('requested_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamp('succeeded_at')->nullable();
            $table->timestamps();
        });

        Schema::table('notes', function (Blueprint $table): void {
            $table->string('source_repository')->nullable();
            $table->text('source_path')->nullable();
            $table->string('source_sha', 64)->nullable();

            $table->unique(['project_id', 'source_repository', 'source_path']);
        });
    }

    public function down(): void
    {
        Schema::table('notes', function (Blueprint $table): void {
            $table->dropUnique(['project_id', 'source_repository', 'source_path']);
            $table->dropColumn(['source_repository', 'source_path', 'source_sha']);
        });

        Schema::dropIfExists('docs_syncs');
    }
};
