<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Support\Cast;
use Illuminate\Foundation\Http\FormRequest;

class FoldReadinessAnswersRequest extends FormRequest
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            // The text in the editor, which can be ahead of the saved one.
            'description' => ['present', 'nullable', 'string', 'max:65535'],
            'answers' => ['required', 'array', 'min:1', 'max:20'],
            'answers.*' => ['array:question,answer'],
            'answers.*.question' => ['required', 'string', 'max:1000'],
            'answers.*.answer' => ['required', 'string', 'max:2000'],
        ];
    }

    public function description(): string
    {
        return Cast::string($this->validated('description') ?? '');
    }

    /**
     * @return list<array{question: string, answer: string}>
     */
    public function answers(): array
    {
        $validated = $this->validated('answers');
        $answers = [];

        foreach (is_array($validated) ? $validated : [] as $item) {
            if (is_array($item)) {
                $answers[] = ['question' => Cast::string($item['question'] ?? ''), 'answer' => Cast::string($item['answer'] ?? '')];
            }
        }

        return $answers;
    }
}
