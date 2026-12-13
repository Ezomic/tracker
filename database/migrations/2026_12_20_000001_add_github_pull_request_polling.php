<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table): void {
            // A token that reads the project's repositories when the instance's agent token cannot: encrypted, never shown again.
            $table->text('github_token')->nullable();
        });

        // How far the poller has read each linked repository's pull requests, for repositories without the webhook.
        Schema::create('github_pull_request_polls', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->string('repository');
            // The newest pull request update seen; the next poll stops there.
            $table->timestamp('polled_until')->nullable();
            // Why the last poll could not read the repository, until one can.
            $table->string('error')->nullable();
            $table->timestamps();

            $table->unique(['project_id', 'repository']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('github_pull_request_polls');

        Schema::table('projects', function (Blueprint $table): void {
            $table->dropColumn('github_token');
        });
    }
};
