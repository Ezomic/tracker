<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table): void {
            // The organization's own Anthropic API key, encrypted: its Claude calls are billed to it.
            $table->text('anthropic_api_key')->nullable()->after('ai_drafting_enabled');
        });
    }

    public function down(): void
    {
        Schema::table('organizations', function (Blueprint $table): void {
            $table->dropColumn('anthropic_api_key');
        });
    }
};
