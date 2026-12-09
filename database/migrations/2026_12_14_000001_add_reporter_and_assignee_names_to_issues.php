<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * People on a ticket who have no account here, such as the client who
 * reported it or the contractor doing the work. A name only: it is shown, never
 * resolved against users. The assignee name and assignee_id are never both set.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('issues', function (Blueprint $table): void {
            $table->string('reporter_name')->nullable();
            $table->string('assignee_name')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('issues', function (Blueprint $table): void {
            $table->dropColumn(['reporter_name', 'assignee_name']);
        });
    }
};
