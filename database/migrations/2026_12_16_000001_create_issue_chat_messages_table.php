<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('issue_chat_messages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('issue_id')->constrained()->cascadeOnDelete();
            // Who wrote it; null for Claude's replies and for a person who left.
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('role');
            $table->text('body');
            // What a reply of Claude's changed in the ticket, per field: the text before and after.
            $table->json('change')->nullable();
            $table->timestamp('undone_at')->nullable();
            $table->timestamps();

            $table->index(['issue_id', 'id']);
        });

        Schema::table('issues', function (Blueprint $table): void {
            // How to build it, for the developer; the description says what and why, for everyone.
            $table->text('technical')->nullable()->after('description');
        });
    }

    public function down(): void
    {
        Schema::table('issues', function (Blueprint $table): void {
            $table->dropColumn('technical');
        });

        Schema::dropIfExists('issue_chat_messages');
    }
};
