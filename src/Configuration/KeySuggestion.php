<?php

declare(strict_types=1);

namespace Wtyd\Alfil\Configuration;

/**
 * Suggest the closest known key when the user types a typo. Uses Levenshtein
 * distance with a max threshold of 2 — beyond that the candidate is unrelated
 * and a guess would mislead more than help.
 *
 * Returns " Did you mean '<canonical>'?" with leading space when a suggestion
 * applies, or '' when no key is close enough. Callers append the result to the
 * "Unknown ..." sentence so messages read naturally either way.
 */
final class KeySuggestion
{
    private const MAX_DISTANCE = 2;

    /** Longest string levenshtein() accepts before PHP 8.0; beyond it, a warning. */
    private const MAX_LENGTH = 255;

    /**
     * @param string[] $known canonical keys to compare against
     */
    public static function suggestionFor(string $unknown, array $known): string
    {
        // A name longer than the limit is no typo of a known key, and asking
        // would raise a warning that fails the whole configuration on PHP 7.4.
        if ($unknown === '' || $known === [] || strlen($unknown) > self::MAX_LENGTH) {
            return '';
        }

        $best = null;
        $bestDistance = self::MAX_DISTANCE + 1;
        foreach ($known as $candidate) {
            $distance = levenshtein($unknown, $candidate);
            if ($distance < $bestDistance) {
                $bestDistance = $distance;
                $best = $candidate;
            }
        }

        // A candidate was kept only if it beat MAX_DISTANCE + 1, so $best is
        // null exactly when nothing is close enough.
        if ($best === null || $bestDistance === 0) {
            return '';
        }

        return " Did you mean '$best'?";
    }
}
