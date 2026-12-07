<?php

declare(strict_types=1);

namespace Pablo\Tests\Provider\Tracker;

use Pablo\Config\ProjectConfig;
use Pablo\Config\RepoConfig;
use Pablo\Config\StatePollingConfig;
use Pablo\Config\SyncConfig;
use Pablo\Config\TestingConfig;
use Pablo\Config\TrackerConfig;
use Pablo\Domain\Issue;
use Pablo\Domain\State;
use Pablo\Domain\Task;
use Pablo\Domain\Time;
use Pablo\Provider\Tracker\Jira;
use Pablo\Support\PabloError;
use Pablo\Tests\FakeProcessRunner;
use Pablo\Tests\TempDir;
use PHPUnit\Framework\TestCase;

/**
 * The payloads below follow twg 1.5's real replies (envelope, `data` list of
 * work items with their fields inline, changelog `pageInfo`), with made-up
 * content.
 */
final class JiraTest extends TestCase
{
    private FakeProcessRunner $runner;

    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = TempDir::create('jira');
        $this->runner = new FakeProcessRunner();
    }

    /** @param array<string, mixed> $issue */
    private static function getReply(array $issue): string
    {
        return json_encode([
            'apiVersion' => 'v2',
            'command' => 'jira.workitem.get',
            'data' => [$issue + ['id' => '10001', 'url' => 'https://acme.atlassian.net/browse/XXX-123']],
            'meta' => ['resourceType' => 'jira.workitem'],
        ], \JSON_THROW_ON_ERROR);
    }

    private const ISSUE = [
        'key' => 'XXX-123',
        'summary' => 'Fix product import',
        'status' => ['name' => 'In Progress', 'statusCategory' => ['key' => 'indeterminate']],
    ];

    private const NOT_FOUND = '{"ok":false,"error":{"code":"TWG_TOOL_EXECUTION_FAILED","message":"Issue does not exist or you do not have permission to see it.","statusCode":404,"retry":{"recommended":false}}}';

    /**
     * @param list<array{0: string, 1: string, 2: string}> $statusChanges [created, from, to]
     */
    private static function changelogPage(array $statusChanges, ?string $nextCursor = null): string
    {
        $entries = [[
            'id' => '1',
            'created' => '2026-07-20T09:00:00.000+0200',
            'items' => [['field' => 'priority', 'fieldId' => 'priority', 'fromString' => 'Medium', 'toString' => 'Minor']],
        ]];
        foreach ($statusChanges as $i => [$created, $from, $to]) {
            $entries[] = [
                'id' => (string) (100 + $i),
                'author' => ['displayName' => 'QA'],
                'created' => $created,
                'items' => [['field' => 'status', 'fieldtype' => 'jira', 'fieldId' => 'status', 'fromString' => $from, 'toString' => $to]],
            ];
        }

        return json_encode([
            'apiVersion' => 'v2',
            'command' => 'jira.workitem.changelog.query',
            'data' => $entries,
            'pageInfo' => ['hasNextPage' => null !== $nextCursor, 'nextCursor' => $nextCursor],
        ], \JSON_THROW_ON_ERROR);
    }

    private function cfg(?string $site = 'acme.atlassian.net'): ProjectConfig
    {
        return new ProjectConfig(
            name: 'acme-pim',
            type: 'work',
            repo: new RepoConfig(
                path: $this->tmp,
                primaryBranch: 'main',
                worktreesRoot: $this->tmp.'/wt',
            ),
            tracker: new TrackerConfig(
                provider: 'jira',
                identity: 'acme@example.com',
                projectKey: 'XXX',
                site: $site,
            ),
            sync: new SyncConfig(
                strategy: 'rebase',
                autoApply: false,
                intervalMinutes: 30,
            ),
            statePolling: new StatePollingConfig(10),
            defaultModel: 'openrouter/test/model',
            prDescriptionLocale: 'en',
            testing: new TestingConfig(
                failureSignal: 'A FIX',
            ),
        );
    }

    private function task(): Task
    {
        $task = new Task('acme-pim', 'xxx-123', $this->tmp, State::NeedsTesting);
        $task->issue = new Issue('jira', 'XXX-123', 'https://acme.atlassian.net/browse/XXX-123', 'Fix product import', 'XXX');

        return $task;
    }

    private function svc(): Jira
    {
        return new Jira($this->runner, new Time());
    }

    public function testMatchUrl(): void
    {
        $provider = $this->svc();
        $c = $this->cfg();
        $this->assertSame('XXX-123', $provider->matchUrl('https://acme.atlassian.net/browse/XXX-123', $c));
        $this->assertNull($provider->matchUrl('https://acme.atlassian.net/browse/YYY-9', $c));
        $this->assertNull($provider->matchUrl('https://github.com/a/b/issues/1', $c));
    }

    public function testGetIssueParsesTheWorkItem(): void
    {
        $this->runner->onRun = static fn (): string => self::getReply(self::ISSUE);
        $issue = $this->svc()->getIssue('XXX-123', $this->cfg());
        $this->assertSame('XXX-123', $issue->key);
        $this->assertSame('Fix product import', $issue->title);
        $this->assertSame('In Progress', $issue->status);
        $this->assertSame('XXX', $issue->projectKey);
        $this->assertSame('https://acme.atlassian.net/browse/XXX-123', $issue->url);
    }

    public function testCallsTwgForPlainJsonOnTheProjectSite(): void
    {
        $this->runner->onRun = static fn (): string => self::getReply(self::ISSUE);
        $this->svc()->getIssue('XXX-123', $this->cfg());
        $this->assertSame(
            ['twg', 'jira', 'workitem', 'get', 'XXX-123', '--fields', 'summary,status', '-o', 'json', '--output-summary', 'none', '--site', 'acme.atlassian.net'],
            $this->runner->calls[0][0],
        );
    }

    public function testNoSiteFlagWithoutAConfiguredSite(): void
    {
        $this->runner->onRun = static fn (): string => self::getReply(self::ISSUE);
        $this->svc()->getIssue('XXX-123', $this->cfg(site: null));
        $this->assertNotContains('--site', $this->runner->calls[0][0]);
    }

    public function testGetIssueSurfacesTwgsOwnError(): void
    {
        $this->runner->onRun = static fn (): string => self::NOT_FOUND;

        $this->expectException(PabloError::class);
        $this->expectExceptionMessage('twg jira workitem get XXX-123 failed: Issue does not exist or you do not have permission to see it. (HTTP 404)');
        $this->svc()->getIssue('XXX-123', $this->cfg());
    }

    public function testGetIssueUnreadableReplyIsAClearPabloError(): void
    {
        $this->runner->onRun = static fn (): string => '';

        $this->expectException(PabloError::class);
        $this->expectExceptionMessage('cannot parse twg jira workitem get XXX-123 output: Syntax error, got: (empty output)');
        $this->svc()->getIssue('XXX-123', $this->cfg());
    }

    public function testIssueStatus(): void
    {
        $this->runner->onRun = static fn (): string => self::getReply(self::ISSUE);
        $this->assertSame('In Progress', $this->svc()->issueStatus('XXX-123', $this->cfg()));
        $this->assertContains('status', $this->runner->calls[0][0]);
    }

    public function testIssueStatusUnreadableReplyIsQuestionMark(): void
    {
        $this->runner->onRun = static fn (): string => '<html>';
        $this->assertSame('?', $this->svc()->issueStatus('XXX-123', $this->cfg()));
    }

    public function testIssueStatusTwgErrorIsQuestionMark(): void
    {
        $this->runner->onRun = static fn (): string => self::NOT_FOUND;
        $this->assertSame('?', $this->svc()->issueStatus('XXX-123', $this->cfg()));
    }

    public function testBatchIssueStatusMapsFailuresToQuestionMark(): void
    {
        $this->runner->onRun = static fn (array $argv): string => \in_array('XXX-1', $argv, true)
            ? self::getReply(['key' => 'XXX-1', 'status' => ['name' => 'Done']])
            : self::NOT_FOUND;
        $this->assertSame(
            ['XXX-1' => 'Done', 'XXX-2' => '?'],
            $this->svc()->batchIssueStatus(['XXX-1' => $this->cfg(), 'XXX-2' => $this->cfg()]),
        );
    }

    public function testFailureSignalEventsComeFromTheChangelog(): void
    {
        $this->runner->onRun = static fn (): string => self::changelogPage([
            ['2026-07-21T10:00:00.000+0200', 'To Do', 'In Progress'],
            ['2026-07-22T10:00:00.000+0200', 'In Progress', 'A FIX'],
            ['2026-07-23T10:00:00.000+0200', 'A FIX', 'In Progress'],
            ['2026-07-24T10:00:00.000+0200', 'In Progress', 'A FIX'],
        ]);

        $events = $this->svc()->failureSignalEvents($this->task(), $this->cfg());

        $this->assertSame(['2026-07-22T08:00:00+00:00', '2026-07-24T08:00:00+00:00'], array_map(
            static fn (\DateTimeImmutable $d): string => $d->setTimezone(new \DateTimeZone('UTC'))->format('c'),
            $events,
        ));
        $this->assertSame(
            ['twg', 'jira', 'workitem', 'changelog', 'query', '--issue-id', 'XXX-123', '--first', '100', '-o', 'json', '--output-summary', 'none', '--site', 'acme.atlassian.net'],
            $this->runner->calls[0][0],
        );
    }

    public function testFailureSignalEventsFollowThePages(): void
    {
        $this->runner->onRun = static fn (array $argv): string => \in_array('--after', $argv, true)
            ? self::changelogPage([['2026-07-24T10:00:00.000+0200', 'In Progress', 'A FIX']])
            : self::changelogPage([['2026-07-22T10:00:00.000+0200', 'In Progress', 'A FIX']], 'cursor-2');

        $events = $this->svc()->failureSignalEvents($this->task(), $this->cfg());

        $this->assertCount(2, $events);
        $this->assertCount(2, $this->runner->calls);
        $this->assertSame(['--after', 'cursor-2'], \array_slice($this->runner->calls[1][0], 9, 2));
    }

    public function testNoFailureSignalWhenTheIssueNeverEnteredIt(): void
    {
        $this->runner->onRun = static fn (): string => self::changelogPage([['2026-07-22T10:00:00.000+0200', 'A FIX', 'Done']]);
        $this->assertSame([], $this->svc()->failureSignalEvents($this->task(), $this->cfg()));
    }

    public function testNoChangelogCallWithoutAnIssue(): void
    {
        $task = $this->task();
        $task->issue = null;
        $this->assertSame([], $this->svc()->failureSignalEvents($task, $this->cfg()));
        $this->assertSame([], $this->runner->calls);
    }

    public function testChangelogErrorIsAPabloError(): void
    {
        $this->runner->onRun = static fn (): string => self::NOT_FOUND;

        $this->expectException(PabloError::class);
        $this->expectExceptionMessage('twg jira workitem changelog query XXX-123 failed');
        $this->svc()->failureSignalEvents($this->task(), $this->cfg());
    }
}
