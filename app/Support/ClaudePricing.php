<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\Log;

/**
 * Anthropic's list prices, in billionths of a dollar per token (dollars per
 * million tokens times 1000). Update this when the prices change; calls made
 * earlier keep the cost they were stored with (temporary CI check).
 */
final class ClaudePricing
{
    /** @var array<string, array{0: int, 1: int}> input, output */
    private const array PRICES = [
        'claude-opus-5-5' => [4000, 20000],
        'claude-sonnet-5-5' => [2000, 10000],
        'claude-haiku-5-5' => [100, 500],
    ];

    public static function costNanos(string $model, int $inputTokens, int $outputTokens): int
    {
        [$input, $output] = self::prices($model);

        return $inputTokens * $input + $outputTokens * $output;
    }

    /**
     * @return array{0: int, 1: int}
     */
    private static function prices(string $model): array
    {
        foreach (self::PRICES as $known => $prices) {
            if (str_starts_with($model, $known)) {
                return $prices;
            }
        }

        // Counting an unknown model at the dearest known price rather than as free.
        Log::warning("No price for Claude model {$model}; counted at the Opus price.");

        return self::PRICES['claude-opus-5-5'];
    }
}
