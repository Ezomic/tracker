<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Comments a dev agent run left behind: its notes when it stopped without a
 * pull request, and the extra context someone gave a run. A clean run leaves
 * them out. Earlier ones are found by the texts the tracker wrote them with,
 * in English and Dutch.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('comments', function (Blueprint $table): void {
            $table->boolean('from_agent_run')->default(false);
        });

        DB::table('comments')
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $notes) => $notes
                    ->whereNull('user_id')
                    ->where(fn (Builder $text) => $text
                        ->where('body', 'like', 'Claude stopped without opening a pull request%')
                        ->orWhere('body', 'like', 'Claude is gestopt zonder pull request%')))
                ->orWhere('body', 'like', "**Context given to Claude's run:**%")
                ->orWhere('body', 'like', '**Context meegegeven aan de run van Claude:**%'))
            ->update(['from_agent_run' => true]);
    }

    public function down(): void
    {
        Schema::table('comments', function (Blueprint $table): void {
            $table->dropColumn('from_agent_run');
        });
    }
};
