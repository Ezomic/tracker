<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\AzureSync;
use App\Models\Issue;
use App\Services\AzureDevOps\AzureBoardsClient;
use App\Support\TicketImages;
use Illuminate\Http\Response;

class IssueAzureImageController extends Controller
{
    /**
     * An image in the ticket's description that lives in Azure DevOps, which
     * the browser cannot load without an Azure sign-in. Only attachments this
     * ticket's own description links to are served, so seeing one ticket never
     * opens the rest of the Azure organization.
     */
    public function show(Issue $issue, string $attachment): Response
    {
        $this->authorize('view', $issue);

        $sync = AzureSync::query()->where('project_id', $issue->project_id)->first();
        $id = strtolower($attachment);

        abort_if($sync === null || ! $this->linked($issue, $sync, $id), 404);

        $bytes = AzureBoardsClient::for($sync)->attachment($id, TicketImages::MAX_BYTES);
        $type = $bytes === null ? null : TicketImages::type($bytes);

        abort_if($bytes === null || $type === null, 404);

        return response($bytes, 200, [
            'Content-Type' => $type->value,
            'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => 'sandbox',
        ]);
    }

    private function linked(Issue $issue, AzureSync $sync, string $id): bool
    {
        foreach (TicketImages::urls($issue->description ?? '') as $url) {
            if (TicketImages::azureAttachmentId($url, $sync->organization) === $id) {
                return true;
            }
        }

        return false;
    }
}
