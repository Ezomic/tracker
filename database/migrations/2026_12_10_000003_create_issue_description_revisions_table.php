<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('issue_description_revisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('issue_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->text('description')->nullable();
            $table->string('reason')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['issue_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('issue_description_revisions');
    }
};
