<?php

declare(strict_types=1);

namespace Pablo\Tests\Command\Task;

use Pablo\Command\Task\AttachIssueCommand;
use Pablo\Config\ProjectConfig;
use Pablo\Domain\DisplayCache;
use Pablo\Domain\Issue;
use Pablo\Domain\State;
use Pablo\Domain\Task;
use Pablo\Provider\Tracker\Provider;
use Pablo\Provider\Tracker\ProviderRegistryInterface;
use Pablo\Task\TaskIssueAttacher;
use Pablo\Tests\Command\CommandTestBed;

/** A GitHub-like provider for acme/wallet-kit, also its own registry. */
final class AttachIssueProvider implements Provider, ProviderRegistryInterface
{
    /** @var list<string> refs getIssue() was asked for */
    public array $fetched = [];

    public function get(string $name): Provider
    {
        return $this;
    }

    public function name(): string
    {
        return 'github';
    }

    public function matchUrl(string $url, ProjectConfig $cfg): ?string
    {
        return 1 === preg_match('#^https://github\.com/acme/wallet-kit/issues/(\d+)$#', $url, $m) ? $m[1] : null;
    }

    public function getIssue(string $ref, ProjectConfig $cfg): Issue
    {
        $this->fetched[] = $ref;

        return new Issue('github', $ref, "https://github.com/acme/wallet-kit/issues/{$ref}", "Issue {$ref}", 'WK', 'open');
    }

    public function issueStatus(string $key, ProjectConfig $cfg): string
    {
        return 'open';
    }

    public function batchIssueStatus(array $issues): array
    {
        return array_map(static fn (): string => 'open', $issues);
    }

    public function failureSignalEvents(Task $task, ProjectConfig $cfg): array
    {
        return [];
    }
}

final class AttachIssueCommandTest extends CommandTestBed
{
    private AttachIssueProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();
        $this->provider = new AttachIssueProvider();
        // A prompt task with no issue yet, beside the bed's wk-45 (issue 45).
        $task = new Task('wallet-kit', 'fix-login', $this->tmp.'/wt/fix-login', State::Draft, 'Fix login', 'fix the login');
        $task->displayCache = new DisplayCache(trackerStatus: 'stale', prState: 'draft', at: '2026-01-01T00:00:00Z');
        $this->store->save($task);
    }

    private function command(): AttachIssueCommand
    {
        return new AttachIssueCommand(new TaskIssueAttacher($this->provider), $this->store, $this->projectsLoader, $this->agents);
    }

    private function fixLogin(): Task
    {
        $task = $this->store->get('wallet-kit', 'fix-login');
        $this->assertNotNull($task);

        return $task;
    }

    public function testAttachesAnIssueByUrlAndKeepsTheRest(): void
    {
        $tester = $this->runCommand($this->command(), ['issue' => 'https://github.com/acme/wallet-kit/issues/12', 'branch' => 'fix-login']);

        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertSame("fix-login: attached issue 12 — Issue 12\n", $tester->getDisplay());
        $task = $this->fixLogin();
        $this->assertSame('12', $task->issue?->key);
        $this->assertSame(State::Draft, $task->state);
        $this->assertSame('fix the login', $task->prompt);
        $this->assertNull($task->displayCache->trackerStatus, 'the old cached status is dropped');
        $this->assertSame('draft', $task->displayCache->prState);
        $this->assertSame([], $this->agents->launch, 'no agent runs');
        $this->assertSame(['12'], $this->agents->displayNames);
    }

    public function testAcceptsABareOrHashedNumber(): void
    {
        $this->runCommand($this->command(), ['issue' => '#12', 'branch' => 'fix-login']);
        $this->assertSame(['12'], $this->provider->fetched);
        $this->assertSame('12', $this->fixLogin()->issue?->key);
    }

    public function testRefusesAnotherProjectsUrlOrAKey(): void
    {
        $tester = $this->runCommand($this->command(), ['issue' => 'https://github.com/other/repo/issues/12', 'branch' => 'fix-login']);
        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString("is not an issue of project 'wallet-kit'", $tester->getDisplay());

        $tester = $this->runCommand($this->command(), ['issue' => 'WK-12', 'branch' => 'fix-login']);
        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('give its URL or its number', $tester->getDisplay());
        $this->assertNull($this->fixLogin()->issue);
    }

    public function testReplacingNeedsTheFlag(): void
    {
        $tester = $this->runCommand($this->command(), ['issue' => '12', 'branch' => 'wk-45']);
        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('already has issue 45 — pass --replace', $tester->getDisplay());
        $this->assertSame('45', $this->getTask()->issue?->key);

        $tester = $this->runCommand($this->command(), ['issue' => '12', 'branch' => 'wk-45', '--replace' => true]);
        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertSame("wk-45: attached issue 12 — Issue 12 (replacing 45)\n", $tester->getDisplay());
        $this->assertSame('12', $this->getTask()->issue?->key);
    }

    public function testTheSameIssueAgainIsANoOp(): void
    {
        $tester = $this->runCommand($this->command(), ['issue' => '45', 'branch' => 'wk-45']);
        $this->assertSame(0, $tester->getStatusCode());
        $this->assertSame("wk-45: issue 45 is already attached\n", $tester->getDisplay());
    }

    public function testRefusesAnIssueAnotherTaskHas(): void
    {
        $tester = $this->runCommand($this->command(), ['issue' => '45', 'branch' => 'fix-login']);
        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('issue 45 is already attached to task wallet-kit/wk-45', $tester->getDisplay());
        $this->assertNull($this->fixLogin()->issue);
    }

    public function testRefusesAProjectWithoutTracker(): void
    {
        $yaml = (string) file_get_contents($this->projectsDir.'/wallet-kit.yaml');
        $yaml = (string) preg_replace('/issue_tracker:\n(  .*\n)+/', "issue_tracker:\n  provider: none\n", $yaml);
        file_put_contents($this->projectsDir.'/wallet-kit.yaml', $yaml);

        $tester = $this->runCommand($this->command(), ['issue' => '12', 'branch' => 'fix-login']);
        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('has no issue tracker', $tester->getDisplay());
    }
}
