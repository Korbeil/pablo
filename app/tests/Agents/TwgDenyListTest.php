<?php

declare(strict_types=1);

namespace Pablo\Tests\Agents;

use Pablo\Agents\AgentTemplates;
use Pablo\Agents\Runtime\Copilot\CopilotAgents;
use Pablo\Support\PabloPaths;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The generated list of twg commands PABLO's read-only agents may not run
 * (opencode/agents/shared/twg-deny.txt, `castor twg:deny-list`): it must
 * keep denying twg's writes and paid commands, and never the reads the
 * Jira/Confluence instructions tell agents to use.
 */
final class TwgDenyListTest extends TestCase
{
    /** @return list<string> */
    private static function prefixes(): array
    {
        return AgentTemplates::twgDeniedPrefixes(PabloPaths::resourcesDir().'/opencode/agents/shared/'.AgentTemplates::TWG_DENY_FILE);
    }

    private static function denied(string $command): bool
    {
        foreach (self::prefixes() as $prefix) {
            if (str_contains("twg {$command}", "twg {$prefix}")) {
                return true;
            }
        }

        return false;
    }

    /** @return iterable<string, array{string}> */
    public static function forbidden(): iterable
    {
        foreach ([
            'jira workitem update OMS-1 --summary x',
            'jira workitem transition OMS-1 --to Done',
            'jira workitem comment create --issue-id OMS-1 --body x',
            'jira workitem comment delete --issue-id OMS-1 --id 1',
            'jira workitem create --project OMS',
            'jira workitem delete OMS-1',
            'jira workitem link workitem OMS-1 OMS-2',
            'jira workitem watcher add OMS-1',
            'jira sprint create',
            'confluence content create --space X',
            'confluence content update 123',
            'confluence content comments create 123',
            'confluence space create',
            'jira workitem similar OMS-1',
            'rovo search x',
            'context jira workitem OMS-1',
            'subgraph get x',
            'bb prs create',
            'admin user list',
            'login --force',
            'logout',
            'auth refresh',
            'upgrade',
            'skills install',
            '-o json jira workitem update OMS-1',
            '--site acme jira workitem transition OMS-1',
        ] as $command) {
            yield $command => [$command];
        }
    }

    #[DataProvider('forbidden')]
    public function testDenies(string $command): void
    {
        $this->assertTrue(self::denied($command), "twg {$command} must be denied");
    }

    /** @return iterable<string, array{string}> */
    public static function allowed(): iterable
    {
        foreach ([
            'jira workitem get OMS-1 --fields summary --comments -o json --output-summary none',
            'jira workitem comment query --issue-id OMS-1 -o json',
            'jira workitem changelog query --issue-id OMS-1 -o json',
            'jira workitem query --jql "project = OMS" -n 20 -o json',
            'confluence content get 123 --detail full --format md --body-only',
            'whoami',
            'help describe "jira workitem get"',
        ] as $command) {
            yield $command => [$command];
        }
    }

    #[DataProvider('allowed')]
    public function testKeepsTheReadsAgentsAreToldToUse(string $command): void
    {
        $this->assertFalse(self::denied($command), "twg {$command} must stay allowed");
    }

    public function testEveryRuleTranslatesForCopilot(): void
    {
        foreach (self::prefixes() as $prefix) {
            $this->assertNotSame([], CopilotAgents::shellRules("*twg {$prefix}*"), $prefix);
        }
    }

    public function testTheProviderInstructionsOnlyUseAllowedCommands(): void
    {
        $dir = PabloPaths::resourcesDir().'/opencode/agents/providers';
        foreach (['jira-task-analyst', 'jira-task-feedback', 'confluence-task-analyst', 'confluence-task-feedback'] as $fragment) {
            $text = (string) file_get_contents("{$dir}/{$fragment}.md");
            // The commands to run carry flags; a bare `twg …` is a forbidden example.
            preg_match_all('/`twg ((?:jira|confluence) [^`]* -[^`]*)`/', $text, $m);
            $this->assertNotSame([], $m[1], $fragment);
            foreach ($m[1] as $command) {
                $this->assertFalse(self::denied($command), "{$fragment}: twg {$command}");
            }
        }
    }
}
