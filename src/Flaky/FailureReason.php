<?php

declare(strict_types=1);

namespace Wtyd\Alfil\Flaky;

/**
 * Why a test failed in one pass of `flow --repeat`: the `type` of its
 * `<failure>` or `<error>` and one line of message. Immutable.
 *
 * The type is the datum to rely on — `PDOException` against an assertion tells
 * a broken environment from an unstable test. The message is read as the
 * tools write it (tests/Unit/Flaky/factors.md, table E): none of PHPUnit,
 * ParaTest or Pest writes a `message` attribute, and the text begins with the
 * test itself — on a line of its own in PHPUnit, glued to the message in Pest.
 */
final class FailureReason
{
    /** Longest message kept, in characters, the ellipsis included. */
    public const MAX_LENGTH = 200;

    private string $type;

    private string $message;

    private function __construct(string $type, string $message)
    {
        $this->type = $type;
        $this->message = $message;
    }

    /**
     * @param string $type             the element's `type` attribute, '' when absent
     * @param string $messageAttribute the element's `message` attribute, '' when absent
     * @param string $text             the element's text
     * @param string $name             the `name` attribute of the testcase
     */
    public static function fromJunit(string $type, string $messageAttribute, string $text, string $name): self
    {
        $type = trim($type);
        $source = trim($messageAttribute) !== ''
            ? ltrim($messageAttribute)
            : self::withoutTestIdentity(ltrim($text), $name);

        return new self($type, self::oneLine(self::withoutType($source, $type)));
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getMessage(): string
    {
        return $this->message;
    }

    /**
     * Two failures with the same key are the same failure seen in two passes.
     * What changes from one run to the next without the failure being another
     * one is masked: uuids, hexadecimal ids, numbers. Only for grouping — the
     * report shows the message as it was.
     */
    public function groupKey(): string
    {
        $masked = preg_replace(
            [
                '/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i',
                '/\b(?=[0-9a-f]*\d)[0-9a-f]{7,}\b/i',
                '/\d+(?:[.,:]\d+)*/',
            ],
            '#',
            $this->message
        );

        return $this->type . "\n" . ($masked ?? $this->message);
    }

    /**
     * PHPUnit and ParaTest open the text with `Class::test` on a line of its
     * own (9.6 appends the arguments of a data set); Pest with the name of the
     * test and the message right after it, on the same line.
     */
    private static function withoutTestIdentity(string $text, string $name): string
    {
        if ($name === '') {
            return $text;
        }

        [$firstLine, $rest] = self::lines($text);
        $position = strpos($firstLine, '::' . $name);
        if ($position !== false && $position > 0 && preg_match('/\s/', substr($firstLine, 0, $position)) !== 1) {
            $after = substr($firstLine, $position + strlen('::' . $name));
            if ($after === '' || strpos($after, ' (') === 0) {
                return $rest;
            }
        }

        return strpos($text, $name) === 0 ? substr($text, strlen($name)) : $text;
    }

    /**
     * An `<error>` repeats its class in front of the message: `Type: message`,
     * `Type: ` when there is none (PHPUnit) or the bare type (Pest).
     */
    private static function withoutType(string $source, string $type): string
    {
        if ($type === '') {
            return $source;
        }
        if (strpos($source, $type . ': ') === 0) {
            return substr($source, strlen($type) + 2);
        }

        return in_array(rtrim(self::lines($source)[0]), [$type, $type . ':'], true) ? '' : $source;
    }

    /**
     * @return array{string, string} the first line and what follows it
     */
    private static function lines(string $text): array
    {
        $parts = preg_split('/\r?\n/', $text, 2) ?: [''];

        return [$parts[0], $parts[1] ?? ''];
    }

    /**
     * The first line, even when it is empty: with an empty message, the first
     * line that is not empty is the stack trace.
     */
    private static function oneLine(string $source): string
    {
        $line = self::lines($source)[0];
        $line = trim(preg_replace('/\s+/u', ' ', $line) ?? $line);

        if (mb_strlen($line, 'UTF-8') <= self::MAX_LENGTH) {
            return $line;
        }

        return mb_substr($line, 0, self::MAX_LENGTH - 1, 'UTF-8') . '…';
    }
}
