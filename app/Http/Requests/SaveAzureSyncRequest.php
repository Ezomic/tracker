<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\AzureSyncError;
use App\Models\Project;
use App\Services\AzureDevOps\AzureBoardsClient;
use App\Services\AzureDevOps\AzureSyncFailed;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class SaveAzureSyncRequest extends FormRequest
{
    /** @var list<array{team: string, area: string}> */
    private array $chosenBoards = [];

    public function authorize(): bool
    {
        return $this->user()?->can('manageAzureSync', $this->route('project')) ?? false;
    }

    /**
     * @return array<string, array<mixed>|ValidationRule|string>
     */
    public function rules(): array
    {
        if (! $this->boolean('enabled')) {
            return ['enabled' => ['required', 'boolean']];
        }

        return [
            'enabled' => ['required', 'boolean'],
            'push_enabled' => ['sometimes', 'boolean'],
            'push_status_only' => ['sometimes', 'boolean'],
            'organization' => ['required', 'string', 'regex:'.AzureBoardsClient::NAME_PATTERN],
            'azure_project' => ['required', 'string', 'regex:'.AzureBoardsClient::NAME_PATTERN],
            'token' => [$this->storedToken() === null ? 'required' : 'nullable', 'string', 'max:512'],
            'boards' => ['present', 'array'],
            'boards.*' => ['string', 'distinct'],
            'default_board' => ['nullable', 'string', Rule::in($this->boardNames())],
        ];
    }

    /**
     * The token and the chosen boards are checked against Azure itself, once
     * everything else is valid.
     *
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if (! $this->boolean('enabled') || $validator->errors()->isNotEmpty()) {
                return;
            }

            try {
                $client = new AzureBoardsClient($this->organization(), $this->azureProject(), $this->token() ?? (string) $this->storedToken());
                $client->verify();
                $available = $client->boards();
            } catch (AzureSyncFailed $failed) {
                $field = $failed->error === AzureSyncError::ProjectNotFound ? 'azure_project' : 'token';
                $validator->errors()->add($field, __($failed->error->description()));

                return;
            }

            $byTeam = array_column($available, null, 'team');

            foreach ($this->boardNames() as $name) {
                if (! isset($byTeam[$name])) {
                    $validator->errors()->add('boards', __('The board :board does not exist, or shows items of several boards.', ['board' => $name]));

                    return;
                }

                $this->chosenBoards[] = $byTeam[$name];
            }

            $areas = array_column($this->chosenBoards, 'area');

            if (count($areas) !== count(array_unique($areas))) {
                $validator->errors()->add('boards', __('Two of the chosen boards show the same items. Choose one of them.'));
            }
        }];
    }

    public function organization(): string
    {
        return $this->string('organization')->trim()->toString();
    }

    public function azureProject(): string
    {
        return $this->string('azure_project')->trim()->toString();
    }

    /** Null keeps the stored token. */
    public function token(): ?string
    {
        $token = $this->string('token')->trim()->toString();

        return $token === '' ? null : $token;
    }

    /**
     * @return list<array{team: string, area: string}>
     */
    public function boards(): array
    {
        return $this->chosenBoards;
    }

    public function defaultBoard(): ?string
    {
        $board = $this->string('default_board')->toString();

        return $board === '' ? ($this->chosenBoards[0]['team'] ?? null) : $board;
    }

    /**
     * @return list<string>
     */
    private function boardNames(): array
    {
        $boards = $this->input('boards');

        return is_array($boards) ? array_values(array_filter($boards, is_string(...))) : [];
    }

    private function storedToken(): ?string
    {
        /** @var Project $project */
        $project = $this->route('project');

        return $project->azureSync()->first()?->token;
    }
}
