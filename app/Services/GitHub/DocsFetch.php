<?php

declare(strict_types=1);

namespace App\Services\GitHub;

use App\Enums\DocsSkipReason;
use App\Support\MarkdownFile;

/**
 * Everything one run read from the repository, ready to be applied at once.
 */
final readonly class DocsFetch
{
    /**
     * @param  array<string, array{sha: string, file: MarkdownFile}>  $imports  path => new content
     * @param  list<string>  $archives  paths whose note no longer has a usable file
     * @param  array<string, DocsSkipReason>  $skipped
     * @param  list<string>|null  $changed  the paths looked at, null after a full import
     * @param  bool|null  $folderMissing  null when the folder was not looked at
     */
    public function __construct(
        public string $head,
        public array $imports = [],
        public array $archives = [],
        public array $skipped = [],
        public ?array $changed = null,
        public ?bool $folderMissing = null,
    ) {}
}
