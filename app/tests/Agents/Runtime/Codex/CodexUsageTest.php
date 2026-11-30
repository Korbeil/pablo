<?php

declare(strict_types=1);

namespace Pablo\Tests\Agents\Runtime\Codex;

use Pablo\Agents\Runtime\Codex\CodexAgentProfile;
use Pablo\Agents\Runtime\Codex\CodexUsage;
use Pablo\Analytics\PromptFingerprint;
use Pablo\Tests\TempDir;
use PHPUnit\Framework\TestCase;

/**
 * Token harvesting from Codex rollouts in PABLO's shared sessions directory:
 * the latest cumulative `token_count`, matched to the run by the task of its
 * first user message, never across worktrees.
 */
final class CodexUsageTest extends TestCase
{
    private const WORKTREE = '/home/u/.pablo/worktrees/acme/wk-45';
    private const THREAD = '01a22c83-4510-7d93-8118-0302c1b78e22';

    private string $sessions;

    protected function setUp(): void
    {
        $this->sessions = TempDir::create('codex-usage').'/sessions';
        mkdir($this->sessions);
    }

    private function usage(): CodexUsage
    {
        return new CodexUsage(sessionsDir: $this->sessions);
    }

    private static function firstMessage(string $task): string
    {
        return "You are PABLO's pablo-task-analyst agent.\nFollow these instructions for this session.\n"
            .CodexAgentProfile::SESSION_MARKER."0a0b0c0d-0000-4000-8000-000000000001\n\nInstructions.\n\n"
            .CodexAgentProfile::TASK_HEADING.$task;
    }

    public function testExactMatchReadsTheLatestCumulativeTotals(): void
    {
        $now = gmdate('Y-m-d\TH:i:s\Z');
        CodexRollouts::write($this->sessions, self::THREAD, self::firstMessage('Analyze issue #45'), $now, self::WORKTREE);
        CodexRollouts::write($this->sessions, '01a22c83-0000-7000-8000-000000000002', self::firstMessage('something else'), $now, self::WORKTREE);

        $snapshot = $this->usage()->harvest(self::WORKTREE, $now, PromptFingerprint::of('Analyze issue #45'));

        $this->assertNotNull($snapshot);
        $this->assertSame('exact', $snapshot->quality);
        $this->assertSame(self::THREAD, $snapshot->sessionId);
        $this->assertSame(3000, $snapshot->input, 'input_tokens minus the cached ones');
        $this->assertSame(1000, $snapshot->cacheRead);
        $this->assertSame(250, $snapshot->output);
        $this->assertSame(0, $snapshot->reasoning, 'already part of output_tokens');
        $this->assertSame(4250, $snapshot->totalTokens);
        $this->assertSame(['gpt-6.2-sol'], $snapshot->models);
        $this->assertSame(0.0, $snapshot->cost);
        $this->assertSame(20_000, $snapshot->spanMs);
    }

    public function testWithoutAFingerprintEveryRunInTheWorktreeIsMerged(): void
    {
        $now = gmdate('Y-m-d\TH:i:s\Z');
        CodexRollouts::write($this->sessions, self::THREAD, self::firstMessage('a'), $now, self::WORKTREE, [[100, 0, 10]]);
        CodexRollouts::write($this->sessions, '01a22c83-0000-7000-8000-000000000003', self::firstMessage('b'), $now, self::WORKTREE.'/', [[200, 0, 20]], 'gpt-6-luna');
        CodexRollouts::write($this->sessions, '01a22c83-0000-7000-8000-000000000004', self::firstMessage('c'), $now, '/elsewhere', [[999, 0, 99]]);

        $snapshot = $this->usage()->harvest(self::WORKTREE, $now, null);

        $this->assertNotNull($snapshot);
        $this->assertSame('window', $snapshot->quality);
        $this->assertSame(300, $snapshot->input);
        $this->assertSame(30, $snapshot->output);
        $this->assertSame(['gpt-6-luna', 'gpt-6.2-sol'], $snapshot->models);
    }

    public function testNothingBeforeTheLaunchOrInAnotherWorktreeIsCounted(): void
    {
        $old = gmdate('Y-m-d\TH:i:s\Z', time() - 3600);
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $path = CodexRollouts::write($this->sessions, self::THREAD, self::firstMessage('Analyze issue #45'), $old, self::WORKTREE);
        touch($path, time() - 3600);
        CodexRollouts::write($this->sessions, '01a22c83-0000-7000-8000-000000000005', self::firstMessage('Analyze issue #45'), $now, '/elsewhere');

        $this->assertNull($this->usage()->harvest(self::WORKTREE, $now, PromptFingerprint::of('Analyze issue #45')));
        $this->assertNull((new CodexUsage(sessionsDir: $this->sessions.'/missing'))->harvest(self::WORKTREE, $now, null));
    }
}
