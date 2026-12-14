<?php

declare(strict_types=1);

namespace Wtyd\Alfil\Execution\Exception;

use RuntimeException;
use Wtyd\Alfil\Exception\AlfilExceptionInterface;

/**
 * Thrown by InputFilesResolver when the user-provided file list cannot be resolved.
 * Each factory carries the exact message the spec mandates for its failure
 * family (see §9.5 of spec-design-files-flag.md).
 */
class InputFilesException extends RuntimeException implements AlfilExceptionInterface
{
    public static function mutuallyExclusive(): self
    {
        return new self('--files and --files-from are mutually exclusive');
    }

    public static function filesFromMissing(string $path): self
    {
        return new self("--files-from: file '$path' does not exist");
    }

    public static function emptyInput(): self
    {
        return new self('no input files provided');
    }

    public static function allInvalid(): self
    {
        return new self('all input files are invalid');
    }

    public static function excludePatternRequiresInput(): self
    {
        return new self('--exclude-pattern requires --files or --files-from');
    }
}
