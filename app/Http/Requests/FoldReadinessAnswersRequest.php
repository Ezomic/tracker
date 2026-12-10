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
            'answers' => ['required', 'array', 'min:1', 'max:20'],
            'answers.*' => ['array:question,answer'],
            'answers.*.question' => ['required', 'string', 'max:1000'],
            'answers.*.answer' => ['required', 'string', 'max:2000'],
        ];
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
                $answers[] = ['question' => trim(Cast::string($item['question'] ?? '')), 'answer' => trim(Cast::string($item['answer'] ?? ''))];
            }
        }

        return $answers;
    }
}
