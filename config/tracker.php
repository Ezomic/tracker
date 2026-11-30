<?php

declare(strict_types=1);

return [
    /*
     * How long an open issue may sit without any recorded activity before the
     * dashboard calls it stale. Overridable per project; null on a project
     * falls back to this rather than meaning "never".
     */
    'stale_after_days' => (int) env('TRACKER_STALE_AFTER_DAYS', 30),

    /*
     * Where the output of a failed scheduled command is mailed. Blank means no
     * mail is sent.
     */
    'admin_email' => env('ADMIN_EMAIL') ?: null,
];
