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
            $table->boolean('push_status_only')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('azure_syncs', function (Blueprint $table): void {
            $table->dropColumn('push_status_only');
        });
    }
};
