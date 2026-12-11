<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Support\Cast;
use Illuminate\Foundation\Http\FormRequest;

class SendChatMessageRequest extends FormRequest
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'message' => ['required', 'string', 'max:4000'],
        ];
    }

    public function message(): string
    {
        return trim(Cast::string($this->validated('message')));
    }
}
