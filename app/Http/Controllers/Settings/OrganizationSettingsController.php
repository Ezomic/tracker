<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\UpdateOrganizationSettingsRequest;
use App\Services\CurrentOrganization;
use App\Support\ClaudeKey;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class OrganizationSettingsController extends Controller
{
    public function __construct(private readonly CurrentOrganization $current) {}

    public function edit(Request $request): Response
    {
        $organization = $this->current->require($this->currentUser($request));
        $this->authorize('update', $organization);
        $key = $organization->anthropic_api_key;

        return Inertia::render('settings/Organization', [
            'organization' => [
                'name' => $organization->name,
                'aiDraftingEnabled' => $organization->ai_drafting_enabled,
                // Never the key itself: only enough to recognise it.
                'anthropicKeyEnding' => is_string($key) && $key !== '' ? substr($key, -4) : null,
                'usesServerKey' => ClaudeKey::usesServerKey($organization),
            ],
        ]);
    }

    public function update(UpdateOrganizationSettingsRequest $request): RedirectResponse
    {
        $organization = $this->current->require($this->currentUser($request));
        $this->authorize('update', $organization);

        if ($request->has('anthropic_api_key')) {
            $key = $request->validated('anthropic_api_key');
            $organization->anthropic_api_key = is_string($key) ? trim($key) : null;
        }

        if ($request->has('ai_drafting_enabled')) {
            $organization->ai_drafting_enabled = $request->boolean('ai_drafting_enabled');
        }

        // Saved first so the key check below reads the key just added.
        $organization->save();

        if (ClaudeKey::for($organization->id) === null && $organization->ai_drafting_enabled) {
            if ($request->boolean('ai_drafting_enabled')) {
                $organization->forceFill(['ai_drafting_enabled' => false])->save();

                throw ValidationException::withMessages(['ai_drafting_enabled' => __('Add your Anthropic API key first: Claude runs on your own key.')]);
            }

            // The key it ran on was removed: nothing pays for Claude any more.
            $organization->forceFill(['ai_drafting_enabled' => false])->save();
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Organization settings saved.')]);

        return to_route('organization.edit');
    }
}
