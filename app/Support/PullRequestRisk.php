<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Why a pull request needs the owner's eye before it merges. A pull request
 * with no reason is small and plain: it may merge by itself once its checks
 * pass, when the project allows that.
 */
final class PullRequestRisk
{
    /** Changed lines above which a pull request is too large to merge unseen. */
    public const int MAX_CHANGES = 400;

    /** @var array<string, string> what a changed path is about, by the pattern it matches */
    private const array PATHS = [
        'migrations' => '~(^|/)(database/migrations|migrations)/~',
        'sign_in' => '~(?i)(auth|login|password|session|permission|policy|policies|middleware|sanctum|fortify)~',
        'workflows' => '~^\.github/~',
        'dependencies' => '~(^|/)(composer\.(json|lock)|package(-lock)?\.json|pnpm-lock\.yaml|yarn\.lock)$~',
        'config' => '~^(config/|routes/|\.env|bootstrap/)~',
    ];

    /**
     * @param  list<array{filename: string, changes: int}>  $files
     * @return list<string>
     */
    public static function reasons(string $repository, array $files): array
    {
        $reasons = [];

        if (str_ends_with(strtolower($repository), '/infra')) {
            $reasons[] = 'infra';
        }

        foreach (self::PATHS as $reason => $pattern) {
            foreach ($files as $file) {
                if (preg_match($pattern, $file['filename']) === 1) {
                    $reasons[] = $reason;

                    break;
                }
            }
        }

        $changes = array_sum(array_map(fn (array $file): int => self::isTest($file['filename']) ? 0 : $file['changes'], $files));

        if ($changes > self::MAX_CHANGES) {
            $reasons[] = 'size';
        }

        return $reasons;
    }

    /** Tests and screenshots do not count towards the size. */
    private static function isTest(string $path): bool
    {
        return preg_match('~(^|/)tests?/~', $path) === 1;
    }
}
