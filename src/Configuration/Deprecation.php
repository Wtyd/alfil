<?php

declare(strict_types=1);

namespace Wtyd\Alfil\Configuration;

/**
 * Structured record of a single deprecated key detected during config parsing.
 *
 * Emitted in parallel to the legacy string warning so that machine consumers
 * (JSON v2, SARIF) can categorize and act on deprecations without parsing text.
 * Humans keep reading the string warning produced via ValidationResult::addWarning().
 */
final class Deprecation
{
    public const KIND_CONFIG_KEY_RENAME = 'config-key-rename';

    /** The configuration file was found under its pre-4.0 name (githooks.php). */
    public const KIND_CONFIG_FILE_RENAME = 'config-file-rename';

    /** An environment variable was read under its pre-4.0 name (GITHOOKS_*). */
    public const KIND_ENV_VAR_RENAME = 'env-var-rename';

    /** The hooks are installed in the pre-4.1 directory (.githooks). */
    public const KIND_HOOKS_DIRECTORY_RENAME = 'hooks-directory-rename';

    /** An installed tool package is abandoned in favour of another; Alfil keeps running both. */
    public const KIND_PACKAGE_REPLACED = 'package-replaced';

    /** The hooks are still in .githooks instead of .alfil/hooks. */
    public static function forLegacyHooksDirectory(): self
    {
        return new self('', '.githooks', '.alfil/hooks', '5.0', self::KIND_HOOKS_DIRECTORY_RENAME);
    }

    /** The branch came from GITHOOKS_BRANCH instead of ALFIL_BRANCH. */
    public static function forLegacyBranchEnvVar(): self
    {
        return new self('', 'GITHOOKS_BRANCH', 'ALFIL_BRANCH', '5.0', self::KIND_ENV_VAR_RENAME);
    }

    /** sebastian/phpcpd is installed: phpcpd-next replaces it with the same binary. */
    public static function forAbandonedPhpcpd(): self
    {
        return new self('', AbandonedPhpcpd::PACKAGE, AbandonedPhpcpd::SUCCESSOR, '', self::KIND_PACKAGE_REPLACED);
    }

    private string $job;

    private string $oldKey;

    private string $newKey;

    private string $removalVersion;

    private string $kind;

    public function __construct(
        string $job,
        string $oldKey,
        string $newKey,
        string $removalVersion = '4.0',
        string $kind = self::KIND_CONFIG_KEY_RENAME
    ) {
        $this->job = $job;
        $this->oldKey = $oldKey;
        $this->newKey = $newKey;
        $this->removalVersion = $removalVersion;
        $this->kind = $kind;
    }

    /**
     * Canonical user-facing warning text emitted alongside the structured record.
     * Stable: any change here is a contract break for consumers parsing warnings.
     */
    public function getWarningMessage(): string
    {
        if ($this->kind === self::KIND_PACKAGE_REPLACED) {
            return "Deprecated: '{$this->oldKey}' is abandoned. Its maintained successor '{$this->newKey}' "
                . 'installs the same binary, so the jobs keep working after the swap.';
        }

        return "Deprecated: '{$this->oldKey}' is renamed to '{$this->newKey}'. Will be removed in v{$this->removalVersion}.";
    }

    /**
     * @return array{job: string, oldKey: string, newKey: string, removalVersion: string, kind: string}
     */
    public function toArray(): array
    {
        return [
            'job'            => $this->job,
            'oldKey'         => $this->oldKey,
            'newKey'         => $this->newKey,
            'removalVersion' => $this->removalVersion,
            'kind'           => $this->kind,
        ];
    }
}
