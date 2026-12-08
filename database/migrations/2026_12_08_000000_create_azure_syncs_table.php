<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('azure_syncs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('project_id')->unique()->constrained()->cascadeOnDelete();
            $table->boolean('enabled')->default(true);
            $table->string('organization');
            $table->string('azure_project');
            $table->text('token');
            $table->json('boards')->nullable();
            $table->string('default_board')->nullable();
            $table->timestamp('watermark')->nullable();
            $table->string('status')->nullable();
            $table->string('error')->nullable();
            $table->unsignedInteger('imported_count')->default(0);
            $table->unsignedInteger('updated_count')->default(0);
            $table->unsignedInteger('archived_count')->default(0);
            $table->timestamp('requested_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamp('succeeded_at')->nullable();
            $table->timestamps();
        });

        Schema::table('issues', function (Blueprint $table): void {
            $table->string('azure_board')->nullable();
            $table->unsignedInteger('azure_rev')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('issues', function (Blueprint $table): void {
            $table->dropColumn(['azure_board', 'azure_rev']);
        });

        Schema::dropIfExists('azure_syncs');
    }
};
