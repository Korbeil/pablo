<?php

declare(strict_types=1);

namespace Pablo\Tests\Command\System;

use Pablo\Agents\AgentFilesGenerator;
use Pablo\Agents\AgentTemplates;
use Pablo\Command\System\GenerateAgentsCommand;
use Pablo\Config\Config;
use Pablo\Config\GlobalConfig;
use Pablo\Tests\Registries;
use Pablo\Tests\TempDir;
use Pablo\Tests\UsesGlobalConfig;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

final class GenerateAgentsCommandTest extends TestCase
{
    use UsesGlobalConfig;

    private const TEMPLATE_NAMES = [
        'task-analyst',
        'task-feedback',
        'ci-analyst',
        'pr-feedback',
        'rebase-conflict-resolver',
    ];

    private string $tmp;
    private string $agentsDir;
    private string $projectsDir;
    private string $generatedDir;

    protected function setUp(): void
    {
        $this->tmp = TempDir::create('gen-agents');
        $this->agentsDir = $this->tmp.'/agents';
        $this->projectsDir = $this->tmp.'/projects';
        mkdir($this->agentsDir, 0o777, true);
        mkdir($this->projectsDir, 0o777, true);
        $this->copyProviders();
        $this->copyForges();
        $this->copyShared();

        putenv('PABLO_PROJECTS_DIR='.$this->projectsDir);
        // Renders go to ~/.pablo/runtime: keep them in the scratch dir.
        putenv('PABLO_RUNTIME_DIR='.$this->tmp.'/runtime');
        $this->generatedDir = $this->tmp.'/runtime/opencode/agents';

        $this->writeGlobalConfig(<<<'YAML'
sync:
  strategy: rebase
  auto_apply: false
  interval_minutes: 30
state_polling:
  interval_minutes: 10
review:
  bot_whitelist: []
ci:
  ignore_checks: []
default_model: openrouter/test/model
pr_description_locale: en
YAML);
    }

    protected function tearDown(): void
    {
        putenv('PABLO_PROJECTS_DIR');
        putenv('PABLO_RUNTIME_DIR');
        $this->unsetGlobalConfig();
        $this->removeDir($this->tmp);
    }

    public function testGeneratesWithAllProvidersWhenNoProjectsDir(): void
    {
        $this->copyAllTemplates();

        $command = self::command();
        $tester = new CommandTester($command);

        putenv('PABLO_PROJECTS_DIR='.$this->tmp.'/nonexistent');
        $tester->execute(['--agents-dir' => $this->agentsDir]);

        $display = $tester->getDisplay();
        $this->assertStringContainsString('all providers enabled', $display);
        $this->assertStringContainsString('providers: github, jira, linear', $display);
        $this->assertStringContainsString('+ created  opencode/agents/task-analyst.md', $display);
        $this->assertStringContainsString('+ created  opencode/agents/task-feedback.md', $display);

        $this->assertSectionHas('task-analyst', ['GitHub', 'Jira', 'Linear', 'Confluence']);
        $this->assertSectionHas('task-feedback', ['GitHub', 'Jira', 'Linear', 'Confluence']);
    }

    public function testASecondRunReportsWhatChanged(): void
    {
        $this->copyAllTemplates();
        $tester = new CommandTester(self::command());
        $tester->execute(['--agents-dir' => $this->agentsDir, '--runtime' => 'opencode']);
        $this->assertStringContainsString('changed (', $tester->getDisplay());

        $tester->execute(['--agents-dir' => $this->agentsDir, '--runtime' => 'opencode']);
        $display = $tester->getDisplay();
        $this->assertStringNotContainsString('created', $display);
        $this->assertStringContainsString('= 5 agents unchanged', $display);
        $this->assertStringContainsString('Nothing changed: 5 files and links already up to date.', $display);

        file_put_contents($this->generatedDir.'/ci-analyst.md', "edited\n");
        $tester->execute(['--agents-dir' => $this->agentsDir, '--runtime' => 'opencode']);
        $display = $tester->getDisplay();
        $this->assertStringContainsString('~ updated  opencode/agents/ci-analyst.md', $display);
        $this->assertStringContainsString('= 4 agents unchanged', $display);
        $this->assertStringContainsString('1 changed (1 updated), 4 unchanged.', $display);

        $tester->execute(['--agents-dir' => $this->agentsDir, '--runtime' => 'opencode'], ['verbosity' => OutputInterface::VERBOSITY_VERBOSE]);
        $this->assertStringContainsString('= unchanged opencode/agents/ci-analyst.md', $tester->getDisplay(), '-v lists each unchanged file');
    }

    public function testClaudeCodeRuntimeWritesAgentsJsonAndCommand(): void
    {
        $this->writeProject('gh-project', 'github');
        $this->copyAllTemplates();
        mkdir($this->tmp.'/commands');
        copy(\dirname(__DIR__, 4).'/opencode/commands/pablo-commit-and-pr.md', $this->tmp.'/commands/pablo-commit-and-pr.md');

        $command = self::command();
        $tester = new CommandTester($command);
        $tester->execute([
            '--agents-dir' => $this->agentsDir,
            '--runtime' => 'claude-code',
            '--runtime-dir' => $this->tmp.'/pablo-claude',
        ]);

        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        foreach (self::TEMPLATE_NAMES as $name) {
            $this->assertFileExists($this->tmp.'/pablo-claude/agents/pablo-'.$name.'.md');
        }
        $file = (string) file_get_contents($this->tmp.'/pablo-claude/agents/pablo-task-analyst.md');
        $this->assertStringStartsWith("---\nname: pablo-task-analyst\n", $file);
        $this->assertStringContainsString('GitHub', $file);
        $agents = json_decode((string) file_get_contents($this->tmp.'/pablo-claude/agents.json'), true);
        $this->assertIsArray($agents);
        $this->assertSame(self::TEMPLATE_NAMES, array_keys($agents));
        $this->assertStringContainsString('GitHub', $agents['task-analyst']['prompt']);
        $this->assertStringNotContainsString('Linear', $agents['task-analyst']['prompt']);
        $this->assertStringContainsString('allowed-tools:', (string) file_get_contents($this->tmp.'/pablo-claude/commands/pablo-commit-and-pr.md'));
        $this->assertStringContainsString("+ created  {$this->tmp}/pablo-claude/agents.json", $tester->getDisplay());
    }

    public function testCopilotRuntimeWritesAgentFilesAndSkill(): void
    {
        $this->writeProject('gh-project', 'github');
        $this->copyAllTemplates();
        mkdir($this->tmp.'/commands');
        copy(\dirname(__DIR__, 4).'/opencode/commands/pablo-commit-and-pr.md', $this->tmp.'/commands/pablo-commit-and-pr.md');

        $command = self::command();
        $tester = new CommandTester($command);
        $tester->execute(['--agents-dir' => $this->agentsDir, '--runtime' => 'copilot', '--runtime-dir' => $this->tmp.'/copilot']);

        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        foreach (self::TEMPLATE_NAMES as $name) {
            $this->assertFileExists($this->tmp.'/copilot/agents/pablo-'.$name.'.agent.md');
        }
        $analyst = (string) file_get_contents($this->tmp.'/copilot/agents/pablo-task-analyst.agent.md');
        $this->assertStringContainsString('GitHub', $analyst);
        $this->assertStringNotContainsString('Linear', $analyst);
        $this->assertStringContainsString('disable-model-invocation: true', (string) file_get_contents($this->tmp.'/copilot/skills/pablo-commit-and-pr/SKILL.md'));
        $this->assertStringContainsString('Copilot CLI · providers: github', $tester->getDisplay());
    }

    public function testOpenCodeRuntimeWritesNoClaudeFiles(): void
    {
        $this->copyAllTemplates();

        $command = self::command();
        $tester = new CommandTester($command);
        $tester->execute(['--agents-dir' => $this->agentsDir, '--runtime' => 'opencode', '--runtime-dir' => $this->tmp.'/pablo-claude']);

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertFileDoesNotExist($this->tmp.'/pablo-claude/agents.json');
    }

    public function testGeneratesWithJiraOnly(): void
    {
        $this->writeProject('jira-project', 'jira');
        $this->copyAllTemplates();

        $command = self::command();
        $tester = new CommandTester($command);
        $tester->execute(['--agents-dir' => $this->agentsDir]);

        $display = $tester->getDisplay();
        $this->assertStringContainsString('providers: jira', $display);

        $this->assertSectionHas('task-analyst', ['Jira', 'Confluence']);
        $this->assertSectionHas('task-feedback', ['Jira', 'Confluence']);

        $this->assertSectionNotHas('task-analyst', ['GitHub', 'Linear']);
        $this->assertSectionNotHas('task-feedback', ['GitHub', 'Linear']);
    }

    public function testGeneratesWithGithubAndLinear(): void
    {
        $this->writeProject('gh-project', 'github');
        $this->writeProject('lin-project', 'linear');
        $this->copyAllTemplates();

        $command = self::command();
        $tester = new CommandTester($command);
        $tester->execute(['--agents-dir' => $this->agentsDir]);

        $display = $tester->getDisplay();
        $this->assertStringContainsString('providers: github, linear', $display);

        $this->assertSectionHas('task-analyst', ['GitHub', 'Linear']);
        $this->assertSectionHas('task-feedback', ['GitHub', 'Linear']);

        $this->assertSectionNotHas('task-analyst', ['Jira', 'Confluence']);
        $this->assertSectionNotHas('task-feedback', ['Jira', 'Confluence']);
    }

    public function testFillsProviderNamesPlaceholder(): void
    {
        $this->writeProject('p1', 'github');
        $this->writeProject('p2', 'jira');
        $this->copyAllTemplates();

        $command = self::command();
        $tester = new CommandTester($command);
        $tester->execute(['--agents-dir' => $this->agentsDir]);

        $content = file_get_contents($this->generatedDir.'/task-analyst.md');
        \assert(false !== $content);
        $this->assertStringContainsString('GitHub Issues, or Jira', $content);
        $this->assertStringNotContainsString('{{ISSUE_TRACKER_NAMES}}', $content);
        $this->assertStringNotContainsString('{{ISSUE_TRACKER_SECTION}}', $content);
    }

    public function testInjectsSharedFrontmatterProfiles(): void
    {
        $this->writeProject('p1', 'github');
        $this->copyAllTemplates();

        $command = self::command();
        $tester = new CommandTester($command);
        $tester->execute(['--agents-dir' => $this->agentsDir]);

        $this->assertSame(0, $tester->getStatusCode());

        foreach (self::TEMPLATE_NAMES as $name) {
            $content = file_get_contents($this->generatedDir.'/'.$name.'.md');
            \assert(false !== $content);
            $this->assertStringNotContainsString('{{SHARED_FRONTMATTER:', $content, $name);
            $this->assertStringNotContainsString('{{SHARED_BODY:', $content, $name);
        }

        $analyst = file_get_contents($this->generatedDir.'/ci-analyst.md');
        \assert(false !== $analyst);
        $this->assertStringContainsString('action: webfetch', $analyst);
        $this->assertStringContainsString('resource: "git commit*"', $analyst);
        $this->assertStringNotContainsString('"gh run rerun*"', $analyst);
        $this->assertStringNotContainsString('{{TWG_DENY}}', $analyst);
        $this->assertStringContainsString("  - action: shell\n    resource: \"*twg jira workitem update*\"\n    effect: deny\n", $analyst);

        $resolver = file_get_contents($this->generatedDir.'/rebase-conflict-resolver.md');
        \assert(false !== $resolver);
        $this->assertStringContainsString('resource: "gh pr comment*"', $resolver);
        $this->assertStringContainsString('resource: "*twg confluence content update*"', $resolver);
        $this->assertStringContainsString(<<<'EOF'
  - action: edit
    resource: "*"
    effect: allow
EOF, $resolver);
    }

    public function testInjectsSharedBodyHousekeepingProfile(): void
    {
        $this->writeProject('p1', 'github');
        $this->copyAllTemplates();

        $command = self::command();
        $tester = new CommandTester($command);
        $tester->execute(['--agents-dir' => $this->agentsDir]);

        $this->assertSame(0, $tester->getStatusCode());

        foreach (self::TEMPLATE_NAMES as $name) {
            $content = file_get_contents($this->generatedDir.'/'.$name.'.md');
            \assert(false !== $content);
            $this->assertStringContainsString('## Language', $content, $name);
            $this->assertStringContainsString('written in', $content, $name);
            $this->assertStringContainsString('**English**', $content, $name);
            $this->assertStringContainsString('GitHub etiquette', $content, $name);
            $this->assertStringContainsString('Never post, reply, or edit anything on GitHub', $content, $name);
            $this->assertStringContainsString('draft in your output', $content, $name);
        }
    }

    public function testFailsOnMissingSharedBodyProfile(): void
    {
        $this->copyAllTemplates();
        unlink($this->agentsDir.'/shared/housekeeping.body.md');

        $command = self::command();
        $tester = new CommandTester($command);
        $tester->execute(['--agents-dir' => $this->agentsDir]);

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('Shared body profile not found', $tester->getDisplay());
    }

    public function testFailsOnMissingSharedFrontmatterProfile(): void
    {
        $this->copyAllTemplates();
        unlink($this->agentsDir.'/shared/analysts.frontmatter.md');

        $command = self::command();
        $tester = new CommandTester($command);
        $tester->execute(['--agents-dir' => $this->agentsDir]);

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('Shared frontmatter profile not found', $tester->getDisplay());
    }

    public function testReturnsFailureOnMissingTemplate(): void
    {
        $command = self::command();
        $tester = new CommandTester($command);
        $tester->execute(['--agents-dir' => $this->agentsDir]);

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('Template not found', $tester->getDisplay());
    }

    public function testProviderEnumerationFromProjects(): void
    {
        $this->writeProject('a', 'github');
        $this->writeProject('b', 'jira');
        $this->writeProject('c', 'linear');
        $this->copyAllTemplates();

        $command = self::command();
        $tester = new CommandTester($command);
        $tester->execute(['--agents-dir' => $this->agentsDir]);

        $this->assertStringContainsString('providers: github, jira, linear', $tester->getDisplay());
    }

    private static function command(): GenerateAgentsCommand
    {
        $config = new Config(new GlobalConfig());

        return new GenerateAgentsCommand(new AgentFilesGenerator(new AgentTemplates($config), $config), Registries::runtimes());
    }

    /** @param list<string> $expectedSections */
    private function assertSectionHas(string $name, array $expectedSections): void
    {
        $section = $this->extractSection($name);
        foreach ($expectedSections as $sectionName) {
            $label = match ($sectionName) {
                'Confluence' => 'Confluence documentation',
                default => $sectionName,
            };
            $this->assertStringContainsString("**{$label}**", $section);
        }
    }

    /** @param list<string> $unexpectedSections */
    private function assertSectionNotHas(string $name, array $unexpectedSections): void
    {
        $section = $this->extractSection($name);
        foreach ($unexpectedSections as $sectionName) {
            $label = match ($sectionName) {
                'Confluence' => 'Confluence',
                default => $sectionName,
            };
            $this->assertStringNotContainsString("**{$label}", $section);
        }
    }

    private function extractSection(string $name): string
    {
        $path = $this->generatedDir.'/'.$name.'.md';
        $this->assertFileExists($path);
        $content = file_get_contents($path);
        \assert(false !== $content);

        $startStr = str_contains($name, 'feedback')
            ? '## Retrieving the ticket and QA comments'
            : '## Retrieving the ticket';

        $start = strpos($content, $startStr);
        if (false === $start) {
            return '';
        }

        $rest = substr($content, $start + \strlen($startStr));
        $end = strpos($rest, "\n## ");
        if (false === $end) {
            return $rest;
        }

        return substr($rest, 0, $end);
    }

    public function testForgeSectionsFollowTheProjectsForges(): void
    {
        $this->copyAllTemplates();
        $templates = new AgentTemplates(new Config(new GlobalConfig()));

        $github = $templates->render($this->agentsDir, 'pr-feedback', ['github'], ['github']);
        $gitlab = $templates->render($this->agentsDir, 'pr-feedback', ['gitlab'], ['gitlab']);
        $both = $templates->render($this->agentsDir, 'ci-analyst', ['jira'], ['github', 'gitlab']);

        $this->assertStringContainsString('gh api graphql', $github);
        $this->assertStringNotContainsString('merge_requests/NUMBER/discussions', $github);
        $this->assertStringContainsString('merge_requests/NUMBER/discussions', $gitlab);
        $this->assertStringNotContainsString('gh api graphql', $gitlab);
        $this->assertLessThan(strpos($both, '**GitLab**'), strpos($both, '**GitHub**'), 'GitHub first');
        $this->assertStringNotContainsString('{{FORGE:', $both);
    }

    public function testEnabledForgesComeFromTheProjects(): void
    {
        $repo = $this->tmp.'/gl-repo';
        mkdir($repo.'/.git', 0o777, true);
        file_put_contents($repo.'/.git/config', "[core]\n\tbare = false\n[remote \"origin\"]\n\turl = git@gitlab.com:acme/app.git\n\tfetch = +refs/heads/*:refs/remotes/origin/*\n");
        file_put_contents($this->projectsDir.'/gl.yaml', "name: gl\ntype: work\nrepo:\n  path: {$repo}\n  primary_branch: main\nissue_tracker:\n  provider: jira\n  identity: u@e.com\n  project_key: XX\n");
        $templates = new AgentTemplates(new Config(new GlobalConfig()));

        $this->assertSame(['gitlab'], $templates->enabledForges($this->projectsDir));

        $this->writeProject('gh', 'github');
        $this->assertSame(['github', 'gitlab'], $templates->enabledForges($this->projectsDir), 'no readable origin: GitHub');

        file_put_contents($this->projectsDir.'/self.yaml', "name: self\ntype: work\nrepo:\n  path: /nowhere\n  primary_branch: main\n  forge: gitlab\nissue_tracker:\n  provider: jira\n  identity: u@e.com\n  project_key: XX\n");
        unlink($this->projectsDir.'/gh.yaml');
        unlink($this->projectsDir.'/gl.yaml');
        $this->assertSame(['gitlab'], $templates->enabledForges($this->projectsDir), 'repo.forge');
        $this->assertSame(['github', 'gitlab', 'gitea'], $templates->enabledForges($this->tmp.'/no-projects'));

        file_put_contents($this->projectsDir.'/gt.yaml', "name: gt\ntype: work\nrepo:\n  path: /nowhere\n  primary_branch: main\n  forge: gitea\nissue_tracker:\n  provider: jira\n  identity: u@e.com\n  project_key: XX\n");
        $this->assertSame(['gitlab', 'gitea'], $templates->enabledForges($this->projectsDir), 'repo.forge: gitea');
    }

    private function writeProject(string $name, string $provider): void
    {
        file_put_contents($this->projectsDir.'/'.$name.'.yaml', <<<YAML
name: {$name}
type: work
repo:
  path: /tmp/{$name}
  primary_branch: main
issue_tracker:
  provider: {$provider}
  identity: u@e.com
  project_key: XX
YAML);
    }

    private function copyTemplate(string $name): void
    {
        $repoTemplate = \dirname(__DIR__, 4).'/opencode/agents/'.$name.'.md.template';
        copy($repoTemplate, $this->agentsDir.'/'.$name.'.md.template');
    }

    private function copyShared(): void
    {
        $repoShared = \dirname(__DIR__, 4).'/opencode/agents/shared';
        $dest = $this->agentsDir.'/shared';
        if (!is_dir($dest)) {
            mkdir($dest, 0o777, true);
        }
        foreach ([...glob($repoShared.'/*.md') ?: [], ...glob($repoShared.'/*.txt') ?: []] as $file) {
            copy($file, $dest.'/'.basename($file));
        }
    }

    private function copyAllTemplates(): void
    {
        foreach (self::TEMPLATE_NAMES as $name) {
            $this->copyTemplate($name);
        }
    }

    private function copyForges(): void
    {
        $repoForges = \dirname(__DIR__, 4).'/opencode/agents/forges';
        $dest = $this->agentsDir.'/forges';
        if (!is_dir($dest)) {
            mkdir($dest, 0o777, true);
        }
        foreach (glob($repoForges.'/*.md') ?: [] as $file) {
            copy($file, $dest.'/'.basename($file));
        }
    }

    private function copyProviders(): void
    {
        $repoProviders = \dirname(__DIR__, 4).'/opencode/agents/providers';
        $dest = $this->agentsDir.'/providers';
        if (!is_dir($dest)) {
            mkdir($dest, 0o777, true);
        }
        foreach (glob($repoProviders.'/*.md') ?: [] as $file) {
            copy($file, $dest.'/'.basename($file));
        }
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $item) {
            if ('.' === $item || '..' === $item) {
                continue;
            }
            $path = $dir.'/'.$item;
            if (is_dir($path)) {
                $this->removeDir($path);
            } else {
                unlink($path);
            }
        }
        rmdir($dir);
    }
}
