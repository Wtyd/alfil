<?php

declare(strict_types=1);

namespace Wtyd\Alfil\Configuration;

/**
 * Finds the jobs whose command already starts with an executable prefix
 * they get, so the command would carry it twice. The prefix comes from the
 * job itself or, when the job declares none, from the global options and
 * from each flow that runs the job and declares its own.
 */
class RepeatedExecutablePrefix
{
    /**
     * @param array<string, string> $commands job name => its command, built without any prefix
     * @return string[] one warning per job and prefix
     */
    public function warnings(ConfigurationResult $config, array $commands): array
    {
        $warnings = [];
        foreach ($config->getJobs() as $name => $job) {
            $name = (string) $name;
            if (!isset($commands[$name])) {
                continue;
            }
            foreach ($this->prefixesOf($name, $job, $config) as $prefix => $sources) {
                $prefix = (string) $prefix;
                if (self::startsWith($commands[$name], $prefix)) {
                    $warnings[] = "Job '$name': its command already starts with '$prefix', the executable prefix of "
                        . implode(' and ', $sources) . ", which adds it again."
                        . " Remove it from the job, or set 'executable-prefix' => '' in it.";
                }
            }
        }
        return $warnings;
    }

    /**
     * @return array<string, string[]> each prefix the job can get => where it comes from
     */
    private function prefixesOf(string $name, JobConfiguration $job, ConfigurationResult $config): array
    {
        $raw = $job->getConfig();
        if (array_key_exists('executable-prefix', $raw)) {
            $own = $raw['executable-prefix'];
            return is_string($own) && $own !== '' ? [$own => ["its own 'executable-prefix'"]] : [];
        }

        $prefixes = [];
        $global = $config->getGlobalOptions()->getExecutablePrefix();
        if ($global !== '') {
            $prefixes[$global][] = "'flows.options'";
        }
        foreach ($config->getFlows() as $flowName => $flow) {
            $prefix = self::prefixOfFlow($flow, $name);
            if ($prefix !== '') {
                $prefixes[$prefix][] = "flow '$flowName'";
            }
        }
        return $prefixes;
    }

    /** The prefix a flow declares for the job, or '' when it does not run it or declares none. */
    private static function prefixOfFlow(FlowConfiguration $flow, string $job): string
    {
        $options = $flow->getOptions();
        if ($flow->isMetaFlow() || $options === null || !$options->hasKey('executable-prefix')) {
            return '';
        }
        foreach ($flow->getJobReferences() as $ref) {
            if ($ref->getTarget() === $job) {
                return $options->getExecutablePrefix();
            }
        }
        return '';
    }

    /** Word by word, with `./x` and `x` taken as the same word. */
    private static function startsWith(string $command, string $prefix): bool
    {
        $prefixWords = self::words($prefix);

        return array_slice(self::words($command), 0, count($prefixWords)) === $prefixWords;
    }

    /** @return string[] */
    private static function words(string $text): array
    {
        $words = preg_split('/\s+/', trim($text)) ?: [];

        return array_map(function (string $word): string {
            return strpos($word, './') === 0 ? substr($word, 2) : $word;
        }, $words);
    }
}
