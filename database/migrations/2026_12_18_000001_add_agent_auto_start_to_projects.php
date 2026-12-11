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
            // Start Claude on tickets that can start, without anyone clicking.
            $table->boolean('agent_auto_start')->default(false);
            // Who switched it on: the runs start in their name, and stop when they may no longer start them.
            $table->foreignId('agent_auto_start_by')->nullable()->constrained('users')->nullOnDelete();
            // How many tickets Claude builds at once in the project.
            $table->unsignedTinyInteger('agent_max_running')->default(2);
        });
    }

    public function down(): void
    {
        Schema::table('projects', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('agent_auto_start_by');
            $table->dropColumn(['agent_auto_start', 'agent_max_running']);
        });
    }
};
