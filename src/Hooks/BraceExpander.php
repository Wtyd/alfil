<?php

declare(strict_types=1);

namespace Wtyd\Alfil\Hooks;

/**
 * Expands the `{a,b}` alternation of a glob into one pattern per alternative,
 * the way a shell does: groups can be nested or combined, and an alternative
 * can be empty. `{a}`, a `{` that never closes, an escaped `\{` and braces
 * inside a `[...]` class stay literal.
 */
class BraceExpander
{
    /**
     * @return string[] the patterns the alternation stands for; the pattern
     *                  itself when it has no group with two or more alternatives
     */
    public function expand(string $pattern): array
    {
        for ($open = 0, $length = strlen($pattern); $open < $length; $open++) {
            $char = $pattern[$open];
            if ($char === '\\' || $char === '[') {
                $open = $char === '[' ? $this->classEnd($pattern, $open) : $open + 1;
                continue;
            }
            $group = $char === '{' ? $this->scanGroup($pattern, $open) : null;
            if ($group === null || count($group[1]) < 2) {
                continue;
            }

            $expanded = [];
            foreach ($group[1] as $alternative) {
                $candidate = substr($pattern, 0, $open) . $alternative . substr($pattern, $group[0] + 1);
                $expanded = array_merge($expanded, $this->expand($candidate));
            }

            return array_values(array_unique($expanded));
        }

        return [$pattern];
    }

    /**
     * The group that opens at $open: the position of its closing brace and its
     * top-level alternatives. Null when it never closes.
     *
     * @return array{0: int, 1: string[]}|null
     */
    private function scanGroup(string $pattern, int $open): ?array
    {
        $start = $open + 1;
        $alternatives = [];
        for ($pos = $start, $length = strlen($pattern); $pos < $length; $pos++) {
            $tokenEnd = $this->tokenEnd($pattern, $pos);
            if ($tokenEnd !== $pos) {
                $pos = $tokenEnd;
                continue;
            }
            $char = $pattern[$pos];
            if ($char === ',' || $char === '}') {
                $alternatives[] = substr($pattern, $start, $pos - $start);
                $start = $pos + 1;
            }
            if ($char === '}') {
                return [$pos, $alternatives];
            }
        }

        return null;
    }

    /**
     * Where the token starting at $pos ends, for the tokens whose commas and
     * braces are not the group's: an escape, a character class or a nested group.
     * $pos itself for any other character, or when the token never closes.
     */
    private function tokenEnd(string $pattern, int $pos): int
    {
        switch ($pattern[$pos]) {
            case '\\':
                return min($pos + 1, strlen($pattern) - 1);
            case '[':
                return $this->classEnd($pattern, $pos);
            case '{':
                $nested = $this->scanGroup($pattern, $pos);
                return $nested === null ? $pos : $nested[0];
            default:
                return $pos;
        }
    }

    /**
     * Position of the `]` that closes the character class opening at $open, or
     * $open itself when the class never closes (the `[` is then a literal).
     * A `]` right after `[` or `[!` belongs to the class.
     */
    private function classEnd(string $pattern, int $open): int
    {
        $pos = $open + 1;
        if (isset($pattern[$pos]) && ($pattern[$pos] === '!' || $pattern[$pos] === '^')) {
            $pos++;
        }
        $close = $pos + 1 < strlen($pattern) ? strpos($pattern, ']', $pos + 1) : false;

        return $close === false ? $open : $close;
    }
}
