<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('azure_syncs', function (Blueprint $table): void {
            $table->boolean('push_enabled')->default(false)->after('enabled');
        });

        Schema::table('issues', function (Blueprint $table): void {
            $table->json('azure_synced')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('issues', function (Blueprint $table): void {
            $table->dropColumn('azure_synced');
        });

        Schema::table('azure_syncs', function (Blueprint $table): void {
            $table->dropColumn('push_enabled');
        });
    }
};
