<?php

declare(strict_types=1);

namespace Tests\System\Release;

use Tests\ReleaseTestCase;

/**
 * 4.2 — `--agent` answers each AI agent in its own protocol and reads its
 * hook event from where that agent puts it.
 *
 * @group release
 */
class AgentOptionReleaseTest extends ReleaseTestCase
{
    /** @test */
    public function phar_answers_gemini_in_its_own_shape_and_reads_its_event(): void
    {
        $config = self::TESTS_PATH . '/alfil.php';
        $this->configurationFileBuilder->enableV3Mode();
        $this->configurationFileBuilder
            ->setV3Hooks([])
            ->setV3Flows(['qa' => ['jobs' => ['ko']]])
            ->setV3Jobs(['ko' => ['type' => 'custom', 'script' => 'echo boom; exit 1']]);
        file_put_contents($config, $this->configurationFileBuilder->buildV3Php());

        $output = (string) shell_exec(sprintf(
            'echo %s | %s flow qa --format=agent-hook --agent=gemini --hook-input --config=%s 2>/dev/null',
            escapeshellarg('{"hook_event_name":"AfterTool"}'),
            $this->alfil,
            escapeshellarg($config)
        ));

        // `AfterTool` is Gemini's name for the event after a tool: read as a stop,
        // the answer would be a `decision` instead.
        $this->assertSame(
            ['hookSpecificOutput' => ['additionalContext' => "## ko\nboom"]],
            json_decode($output, true),
            $output
        );
    }
}
