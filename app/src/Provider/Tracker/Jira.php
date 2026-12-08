<?php

declare(strict_types=1);

namespace Pablo\Provider\Tracker;

use Pablo\Config\ProjectConfig;
use Pablo\Domain\Issue;
use Pablo\Domain\Task;
use Pablo\Domain\Time;
use Pablo\Support\ProcessRunnerInterface;

/**
 * Jira provider, backed by twg (Atlassian's Teamwork Graph CLI; OAuth owned
 * and refreshed by twg itself, see Twg).
 *
 * Failure signals come from the work item's changelog: every time the issue
 * entered the project's `testing.failure_signal` status is one event, the
 * same way Linear reads its issue history.
 */
final class Jira implements Provider
{
    private const FIELDS = 'summary,status';

    /** Changelog entries per page (Jira's own maximum is 100). */
    private const CHANGELOG_PAGE = 100;

    /** Pages read at most: 2,000 entries is far beyond any real work item. */
    private const CHANGELOG_MAX_PAGES = 20;

    public function __construct(
        private readonly ProcessRunnerInterface $runner,
        private readonly Time $time,
    ) {
    }

    public function name(): string
    {
        return 'jira';
    }

    /**
     * @param array<mixed> $data one work item of a `twg jira workitem get` reply
     */
    private function issueFromRecord(array $data, ProjectConfig $cfg): Issue
    {
        $key = self::str($data['key'] ?? null);
        $site = $cfg->requireTracker()->site ?? 'jira';
        $status = \is_array($data['status'] ?? null) ? ($data['status']['name'] ?? null) : null;

        return new Issue(
            provider: $this->name(),
            key: $key,
            url: "https://{$site}/browse/{$key}",
            title: self::str($data['summary'] ?? null),
            projectKey: $cfg->requireTracker()->projectKey,
            status: \is_string($status) ? $status : null,
        );
    }

    public function matchUrl(string $url, ProjectConfig $cfg): ?string
    {
        if (1 !== preg_match('#https?://[^/]+/browse/([A-Z][A-Z0-9]*-\d+)#', $url, $m)) {
            return null;
        }
        $key = $m[1];
        if (explode('-', $key)[0] !== $cfg->requireTracker()->projectKey) {
            return null;
        }

        return $key;
    }

    public function getIssue(string $ref, ProjectConfig $cfg): Issue
    {
        $what = "twg jira workitem get {$ref}";
        $out = $this->runner->run(self::getCommand($ref, self::FIELDS, $cfg), check: false, timeout: Twg::TIMEOUT_S);

        return $this->issueFromRecord(Twg::first(Twg::decode($out, $what), $what), $cfg);
    }

    public function issueStatus(string $key, ProjectConfig $cfg): string
    {
        $out = $this->runner->run(self::getCommand($key, 'status', $cfg), check: false, timeout: Twg::TIMEOUT_S);
        try {
            return self::statusOf(Twg::decode($out, "twg jira workitem get {$key}"));
        } catch (\Throwable) {
            return '?';
        }
    }

    public function batchIssueStatus(array $issues): array
    {
        return IssueStatuses::fetch(
            $this->runner,
            $issues,
            static fn (string $key, ProjectConfig $cfg): array => self::getCommand($key, 'status', $cfg),
            self::statusOf(...),
            Twg::TIMEOUT_S,
        );
    }

    public function failureSignalEvents(Task $task, ProjectConfig $cfg): array
    {
        $signal = $cfg->testing->failureSignal;
        if (null === $task->issue || null === $signal) {
            return [];
        }
        $key = $task->issue->key;
        $what = "twg jira workitem changelog query {$key}";
        $stamps = [];
        $after = null;
        for ($page = 0; $page < self::CHANGELOG_MAX_PAGES; ++$page) {
            $command = ['jira', 'workitem', 'changelog', 'query', '--issue-id', $key, '--first', (string) self::CHANGELOG_PAGE];
            if (null !== $after) {
                array_push($command, '--after', $after);
            }
            $out = $this->runner->run(Twg::argv($command, $cfg->requireTracker()->site), check: false, timeout: Twg::TIMEOUT_S);
            $envelope = Twg::decode($out, $what);
            foreach (\is_array($envelope['data'] ?? null) ? $envelope['data'] : [] as $entry) {
                if (\is_array($entry) && self::entersStatus($entry, $signal) && \is_string($entry['created'] ?? null)) {
                    $stamps[] = $this->time->parseTs($entry['created']);
                }
            }
            $pageInfo = \is_array($envelope['pageInfo'] ?? null) ? $envelope['pageInfo'] : [];
            $after = $pageInfo['nextCursor'] ?? null;
            if (true !== ($pageInfo['hasNextPage'] ?? false) || !\is_string($after) || '' === $after) {
                break;
            }
        }
        sort($stamps);

        return $stamps;
    }

    /**
     * Whether one changelog entry moved the issue into $status.
     *
     * @param array<mixed> $entry
     */
    private static function entersStatus(array $entry, string $status): bool
    {
        foreach (\is_array($entry['items'] ?? null) ? $entry['items'] : [] as $item) {
            if (\is_array($item) && 'status' === ($item['field'] ?? null) && $status === ($item['toString'] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private static function getCommand(string $key, string $fields, ProjectConfig $cfg): array
    {
        return Twg::argv(['jira', 'workitem', 'get', $key, '--fields', $fields], $cfg->requireTracker()->site);
    }

    /** @param array<mixed> $envelope */
    private static function statusOf(array $envelope): string
    {
        $record = Twg::first($envelope, 'twg jira workitem get');
        $status = \is_array($record['status'] ?? null) ? ($record['status']['name'] ?? null) : null;

        return \is_string($status) && '' !== $status ? $status : '?';
    }

    private static function str(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }
}
