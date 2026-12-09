<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Index issues by parent. Every page builds the sidebar counts with
 * whereDoesntHave('children'), and without this index SQLite scanned the whole
 * issues table once per issue it counted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('issues', function (Blueprint $table): void {
            $table->index('parent_id');
        });
    }

    public function down(): void
    {
        Schema::table('issues', function (Blueprint $table): void {
            $table->dropIndex(['parent_id']);
        });
    }
};
