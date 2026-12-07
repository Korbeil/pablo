<?php

declare(strict_types=1);

namespace Pablo\Provider\Tracker;

use Pablo\Config\ProjectConfig;
use Pablo\Domain\Issue;
use Pablo\Domain\Task;

/**
 * Issue-tracker provider, CLI-first.
 *
 * Every provider talks to its service exclusively through that service's own
 * CLI (gh, glab, gt, twg, linear) — no MCP servers, no raw API calls, no stored tokens.
 * When a CLI fails, its own error and instructions are surfaced verbatim.
 */
interface Provider
{
    public function name(): string;

    public function matchUrl(string $url, ProjectConfig $cfg): ?string;

    public function getIssue(string $ref, ProjectConfig $cfg): Issue;

    public function issueStatus(string $key, ProjectConfig $cfg): string;

    /**
     * Issue status for multiple keys, run in parallel.
     *
     * @param array<array-key, ProjectConfig> $issues issue key => project config (PHP makes a GitHub/GitLab issue number an int key)
     *
     * @return array<string, string> key => status; failed keys mapped to '?'
     */
    public function batchIssueStatus(array $issues): array;

    /**
     * When the issue entered the project's `testing.failure_signal` (a label
     * or a status, read from the tracker's own history).
     *
     * @return array<int, \DateTimeImmutable>
     */
    public function failureSignalEvents(Task $task, ProjectConfig $cfg): array;
}
