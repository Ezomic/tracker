<?php

declare(strict_types=1);

use App\Support\PullRequestPart;

it('reads the part from the line the dev agent writes', function (string $text, int $number, int $total) {
    $part = PullRequestPart::from($text);

    expect($part?->number)->toBe($number)->and($part?->total)->toBe($total);
})->with([
    'own line' => ["Title\n\n## Not in this PR\n\nPart 2 of 5.\n\n- Part 3 of 5: create", 2, 5],
    'as a list item' => ["## Not in this PR\n\n- Part 1 of 3: list", 1, 3],
    'any case, indented' => ["### not in this pr\n   part 4 of 4", 4, 4],
    'in bold' => ["## Not in this PR\n\n**Part 1 of 3**", 1, 3],
    'after a sentence about parts elsewhere' => ["## Choices I made\n\nPart 2 of 3 comes later.\n\n## Not in this PR\n\nPart 1 of 3.", 1, 3],
    'the most parts' => ["## Not in this PR\nPart 20 of 20", 20, 20],
]);

it('reads nothing from text without a sensible part line', function (mixed $text) {
    expect(PullRequestPart::from($text))->toBeNull();
})->with([
    'no text' => [null],
    'not text' => [[1]],
    'no part line' => ["## Not in this PR\n\nAll of it."],
    'only outside the section' => ["Part 1 of 2.\n\n## Not in this PR\n\nNothing."],
    'no section' => ['Part 1 of 2.'],
    'in the middle of a sentence' => ["## Not in this PR\nThis is Part 1 of 2."],
    'part zero' => ["## Not in this PR\nPart 0 of 3"],
    'past the end' => ["## Not in this PR\nPart 4 of 3"],
    'too many' => ["## Not in this PR\nPart 1 of 21"],
]);

it('knows the last part', function () {
    expect(PullRequestPart::from("## Not in this PR\nPart 3 of 3")?->isLast())->toBeTrue()
        ->and(PullRequestPart::from("## Not in this PR\nPart 2 of 3")?->isLast())->toBeFalse();
});
