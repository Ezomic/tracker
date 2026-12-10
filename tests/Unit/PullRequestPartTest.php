<?php

declare(strict_types=1);

use App\Support\PullRequestPart;

it('reads the part from the line the dev agent writes', function (string $text, int $number, int $total) {
    $part = PullRequestPart::from($text);

    expect($part?->number)->toBe($number)->and($part?->total)->toBe($total);
})->with([
    'own line' => ["Title\n\n## Not in this PR\n\nPart 2 of 5.\n\n- Part 3 of 5: create", 2, 5],
    'as a list item' => ['- Part 1 of 3: list', 1, 3],
    'any case, indented' => ['   part 4 of 4', 4, 4],
    'the most parts' => ['Part 20 of 20', 20, 20],
]);

it('reads nothing from text without a sensible part line', function (mixed $text) {
    expect(PullRequestPart::from($text))->toBeNull();
})->with([
    'no text' => [null],
    'not text' => [[1]],
    'no part line' => ['All of it.'],
    'in the middle of a sentence' => ['This is Part 1 of 2.'],
    'part zero' => ['Part 0 of 3'],
    'past the end' => ['Part 4 of 3'],
    'too many' => ['Part 1 of 21'],
]);

it('knows the last part', function () {
    expect(PullRequestPart::from('Part 3 of 3')?->isLast())->toBeTrue()
        ->and(PullRequestPart::from('Part 2 of 3')?->isLast())->toBeFalse();
});

it('names the next branch after the ticket branch', function () {
    expect(PullRequestPart::from('Part 1 of 3')?->nextBranch('feature/AB34-PB31-companies'))->toBe('feature/AB34-PB31-companies-part2')
        ->and(PullRequestPart::from('Part 2 of 3')?->nextBranch('feature/AB34-PB31-companies-part2'))->toBe('feature/AB34-PB31-companies-part3')
        ->and(PullRequestPart::from('Part 2 of 3')?->nextBranch('feature/AB34-part2-companies'))->toBe('feature/AB34-part2-companies-part3');
});
