<?php

declare(strict_types=1);

namespace App\Mail;

use App\Actions\BuildDailyOverviewAction;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * @phpstan-import-type Overview from BuildDailyOverviewAction
 */
class DailyOverviewMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    /**
     * @param  list<Overview>  $projects
     */
    public function __construct(public readonly array $projects) {}

    public function envelope(): Envelope
    {
        $waiting = array_sum(array_map(fn (array $project): int => count($project['questions']) + count($project['review']), $this->projects));

        return new Envelope(
            subject: $waiting > 0 ? "{$waiting} tickets wait on you today" : 'What Claude did since yesterday',
        );
    }

    public function content(): Content
    {
        return new Content(view: 'emails.daily-overview', with: ['projects' => $this->projects, 'listed' => 10]);
    }
}
