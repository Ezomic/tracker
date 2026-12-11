<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pull_requests', function (Blueprint $table): void {
            $table->string('head_sha')->nullable();
            $table->text('body')->nullable();
            // pending, success or failure: the workflows that ran on its last commit, as one.
            $table->string('checks')->nullable();
            // Why it needs the owner's eye (migrations, sign-in, dependencies, size); empty when it is small and plain.
            $table->json('risk')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('summarized_at')->nullable();
            $table->timestamp('screenshots_at')->nullable();
            // Set once merging was tried and refused, so it is not tried again every few minutes.
            $table->string('merge_error')->nullable();
        });

        Schema::table('issue_chat_messages', function (Blueprint $table): void {
            $table->foreignId('pull_request_id')->nullable()->constrained()->nullOnDelete();
        });

        Schema::table('projects', function (Blueprint $table): void {
            // Merge a pull request without the owner's approval when it is small and plain and its checks pass.
            $table->boolean('auto_merge_low_risk')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('projects', function (Blueprint $table): void {
            $table->dropColumn('auto_merge_low_risk');
        });

        Schema::table('issue_chat_messages', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('pull_request_id');
        });

        Schema::table('pull_requests', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('approved_by');
            $table->dropColumn(['head_sha', 'body', 'checks', 'risk', 'approved_at', 'summarized_at', 'screenshots_at', 'merge_error']);
        });
    }
};
