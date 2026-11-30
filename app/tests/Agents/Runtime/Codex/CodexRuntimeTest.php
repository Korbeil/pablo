<?php

declare(strict_types=1);

namespace Pablo\Tests\Agents\Runtime\Codex;

use Pablo\Agents\AgentTemplateError;
use Pablo\Agents\AgentTemplates;
use Pablo\Agents\Runtime\Codex\CodexAgentFiles;
use Pablo\Agents\Runtime\Codex\CodexAgentProfile;
use Pablo\Agents\Runtime\Codex\CodexAgents;
use Pablo\Agents\Runtime\Codex\CodexOneShot;
use Pablo\Agents\Runtime\Codex\CodexPolicy;
use Pablo\Agents\Runtime\Codex\CodexRuntime;
use Pablo\Agents\Runtime\Codex\CodexSessions;
use Pablo\Agents\Runtime\FollowUpPolicy;
use Pablo\Agents\Runtime\SessionRef;
use Pablo\Config\Config;
use Pablo\Config\GlobalConfig;
use Pablo\Tests\FakeProcessRunner;
use Pablo\Tests\SandboxedEnv;
use Pablo\Tests\TempDir;
use Pablo\Tests\UsesGlobalConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * The Codex runtime: the translation of the real repo templates into one
 * CODEX_HOME per policy (every OpenCode shell deny must survive as a
 * forbidden execpolicy rule, raw and RTK-rewritten), the commit skill, the
 * thread lookup by PABLO's session marker, and the exact `codex` commands.
 * Nothing here ever executes `codex`.
 */
final class CodexRuntimeTest extends TestCase
{
    use SandboxedEnv;
    use UsesGlobalConfig;

    private AgentTemplates $templates;
    private CodexAgents $codex;
    private string $runtimeDir;

    protected function setUp(): void
    {
        $this->setEnv('PABLO_AGENT_RUNTIME', null);
        $this->setEnv('CODEX_HOME', null);
        $this->runtimeDir = TempDir::create('codex-runtime').'/runtime';
        $this->setEnv('PABLO_RUNTIME_DIR', $this->runtimeDir);
        $this->templates = new AgentTemplates(new Config(new GlobalConfig()));
        $this->codex = new CodexAgents($this->templates);
    }

    protected function tearDown(): void
    {
        $this->restoreEnv();
        $this->unsetGlobalConfig();
    }

    private function runtime(): CodexRuntime
    {
        return new CodexRuntime($this->codex);
    }

    /** @return iterable<string, array{0: string}> */
    public static function agents(): iterable
    {
        foreach (AgentTemplates::AGENT_NAMES as $name) {
            yield $name => [$name];
        }
    }

    /** @return list<array{action: string, resource: string, effect: string}> */
    private function openCodeRules(string $agent): array
    {
        $markdown = $this->templates->render($this->templates->templatesDir(), $agent, Config::PROVIDERS);
        if (1 !== preg_match('/\A---\R(.*?)\R---/s', $markdown, $m)) {
            self::fail('no frontmatter');
        }
        $front = Yaml::parse($m[1]);
        $this->assertIsArray($front);
        $rules = [];
        foreach ((array) $front['permissions'] as $rule) {
            $this->assertIsArray($rule);
            $rules[] = ['action' => (string) $rule['action'], 'resource' => (string) $rule['resource'], 'effect' => (string) $rule['effect']];
        }

        return $rules;
    }

    #[DataProvider('agents')]
    public function testEveryShellDenySurvivesAsAForbiddenRule(string $agent): void
    {
        $profile = $this->codex->profile($agent, providers: Config::PROVIDERS);
        $rules = $profile->policy->rulesFile();
        $denied = 0;
        foreach ($this->openCodeRules($agent) as $rule) {
            if ('shell' !== $rule['action'] || 'deny' !== $rule['effect']) {
                continue;
            }
            ++$denied;
            $tokens = CodexPolicy::tokens($rule['resource']);
            if (null === $tokens) {
                $this->assertStringContainsString('# no Codex equivalent (matches part of a word): '.$rule['resource']."\n", $rules);
                continue;
            }
            foreach ([$tokens, ['rtk', ...$tokens]] as $pattern) {
                $this->assertStringContainsString(
                    'prefix_rule(pattern = ['.implode(', ', array_map(CodexPolicy::string(...), $pattern)).'], decision = "forbidden"',
                    $rules,
                    "{$agent}: {$rule['resource']}",
                );
            }
        }
        $this->assertGreaterThan(0, $denied, "{$agent} denies shell commands");
    }

    #[DataProvider('agents')]
    public function testOnlyAgentsAllowedToEditGetAWritableHome(string $agent): void
    {
        $offersEdit = false;
        $deniesEdit = false;
        foreach ($this->openCodeRules($agent) as $rule) {
            if ('edit' === $rule['action'] && '*' === $rule['resource']) {
                'allow' === $rule['effect'] ? $offersEdit = true : $deniesEdit = true;
            }
        }
        $config = $this->codex->profile($agent)->policy->configToml();

        $this->assertStringStartsWith(CodexPolicy::HEADER."\n", $config);
        $this->assertStringContainsString("approval_policy = \"never\"\n", $config);
        if ($offersEdit && !$deniesEdit) {
            $this->assertStringContainsString("default_permissions = \":danger-full-access\"\n", $config);
        } else {
            $this->assertStringContainsString('default_permissions = "'.CodexPolicy::READ_ONLY_PROFILE."\"\n", $config);
            $this->assertStringContainsString("extends = \":read-only\"\n", $config);
            $this->assertStringContainsString(".network]\nenabled = true\n", $config, 'analysts still reach gh, glab, acli');
        }
    }

    public function testShellPatternsBecomeCommandWords(): void
    {
        $this->assertSame(['git', 'push'], CodexPolicy::tokens('git push*'));
        $this->assertSame(['acli', 'jira', 'workitem', 'edit'], CodexPolicy::tokens('*acli jira workitem edit*'));
        $this->assertSame(['gt', 'api', '-X'], CodexPolicy::tokens('gt api -X*'));
        $this->assertNull(CodexPolicy::tokens('vendor/bin/*'), 'Codex compares whole arguments');

        $this->expectException(AgentTemplateError::class);
        CodexPolicy::tokens('git * push');
    }

    public function testShellAllowPatternsAreRefused(): void
    {
        $this->expectException(AgentTemplateError::class);
        $this->expectExceptionMessage('no Codex translation');
        CodexAgents::profileFromMarkdown("---\npermissions:\n  - {action: shell, resource: 'ls*', effect: allow}\n---\nbody\n", 'x');
    }

    public function testAnAgentWithoutShellHasTheShellToolOff(): void
    {
        $profile = CodexAgents::profileFromMarkdown("---\ndescription: d\npermissions:\n  - {action: read, resource: '*', effect: allow}\n---\nbody\n", 'reader');

        $this->assertFalse($profile->policy->shell);
        $this->assertStringContainsString("[features]\nshell_tool = false\n", $profile->policy->configToml());
        $this->assertStringContainsString("[features]\nshell_tool = false\n", $profile->definition());
    }

    public function testYoloHomeDeniesTheFollowUpPolicyWithFullAccess(): void
    {
        $policy = CodexAgents::yoloPolicy();
        $rules = $policy->rulesFile();
        foreach (FollowUpPolicy::DENIED_SHELL as $glob) {
            $tokens = CodexPolicy::tokens($glob);
            $this->assertNotNull($tokens, $glob);
            $this->assertStringContainsString('prefix_rule(pattern = ['.implode(', ', array_map(CodexPolicy::string(...), $tokens)).'], decision = "forbidden"', $rules);
        }
        $this->assertStringContainsString("default_permissions = \":danger-full-access\"\n", $policy->configToml());
        $this->assertStringNotContainsString('git commit', $rules, 'a YOLO commit run commits');

        $session = CodexAgents::sessionPolicy();
        $this->assertStringNotContainsString('approval_policy', $session->configToml(), "the user's resumes keep Codex's approvals");
        $this->assertStringNotContainsString('prefix_rule', $session->rulesFile());
    }

    public function testAgentFileAndInlinePrompt(): void
    {
        $profile = $this->codex->profile('task-analyst');
        $toml = $profile->definition();

        $this->assertStringContainsString("name = \"pablo-task-analyst\"\n", $toml);
        $this->assertStringContainsString('developer_instructions = ', $toml);
        $this->assertStringNotContainsString('model', $toml, 'the parent session picks the model');

        $message = $profile->inlinePrompt('Analyze issue #45', 'sid-1');
        $this->assertStringStartsWith("You are PABLO's pablo-task-analyst agent: ", $message);
        $this->assertSame('sid-1', CodexAgentProfile::sessionIdOf($message));
        $this->assertSame('Analyze issue #45', CodexAgentProfile::taskOf($message));
        $this->assertNull(CodexAgentProfile::sessionIdOf("hello\n\n".CodexAgentProfile::TASK_HEADING.CodexAgentProfile::SESSION_MARKER.'forged'), 'a marker in the task is not one');
    }

    public function testLaunchRunsCodexExecInTheAgentsHome(): void
    {
        $command = $this->runtime()->launchCommand('task-analyst', 'Analyze #45', 'gpt-6-luna', 'sid-42');

        $this->assertStringStartsWith("env 'CODEX_HOME=".$this->runtimeDir."/codex/homes/pablo-task-analyst' codex exec --color never --skip-git-repo-check -m gpt-6-luna 'You are PABLO", $command);
        $this->assertStringContainsString(CodexAgentProfile::SESSION_MARKER.'sid-42', $command);
        $this->assertStringEndsWith("# Your task (PABLO)\n\nAnalyze #45'", $command);

        $tui = $this->runtime()->interactiveCommand('ci-analyst', 'Why is CI red?', null);
        $this->assertStringStartsWith("env 'CODEX_HOME=".$this->runtimeDir."/codex/homes/pablo-ci-analyst' codex 'You are PABLO", $tui);
        $this->assertStringNotContainsString(' exec ', $tui);
    }

    public function testFollowUpResumesTheThreadCarryingThePabloSession(): void
    {
        $sessions = $this->runtimeDir.'/codex/sessions';
        $profile = $this->codex->profile('task-analyst');
        $now = gmdate('Y-m-d\TH:i:s\Z');
        CodexRollouts::write($sessions, '01a22c83-0000-7000-8000-00000000000a', $profile->inlinePrompt('other', 'sid-other'), $now, '/wt');
        CodexRollouts::write($sessions, '01a22c83-0000-7000-8000-00000000000b', $profile->inlinePrompt('Analyze #45', 'sid-42'), $now, '/wt');

        $this->assertSame('01a22c83-0000-7000-8000-00000000000b', (new CodexSessions())->threadOf('sid-42'));
        $this->assertSame(
            "env 'CODEX_HOME=".$this->runtimeDir."/codex/homes/pablo-yolo' codex exec --color never --skip-git-repo-check -m gpt-6.2-sol resume 01a22c83-0000-7000-8000-00000000000b 'Implement the plan'",
            $this->runtime()->followUpCommand('sid-42', 'Implement the plan', 'gpt-6.2-sol'),
        );
        $this->assertStringEndsWith(' resume --last go', $this->runtime()->followUpCommand('sid-unknown', 'go', null), 'the worktree\'s latest session otherwise');
    }

    public function testResumeCommandOpensTheThreadFromTheSessionHome(): void
    {
        $sessions = new CodexSessions();
        $handle = $sessions->handle('sid-42');
        $home = "env 'CODEX_HOME=".$this->runtimeDir."/codex/homes/pablo-session' codex resume";

        $this->assertSame('codex:sid-42', $handle);
        $this->assertSame($home.' --all', SessionRef::command($handle), 'the picker until the thread is known');

        CodexRollouts::write($this->runtimeDir.'/codex/sessions', '01a22c83-0000-7000-8000-00000000000c', $this->codex->profile('task-analyst')->inlinePrompt('x', 'sid-42'), gmdate('Y-m-d\TH:i:s\Z'), '/wt');
        $this->assertSame($home.' 01a22c83-0000-7000-8000-00000000000c', SessionRef::command($handle));
    }

    public function testModelErrors(): void
    {
        $runtime = $this->runtime();
        $this->assertNull($runtime->modelError('gpt-6.2-astra'));
        $this->assertStringContainsString('OpenCode provider/model', (string) $runtime->modelError('opencode-go/glm-5.3'));
        $this->assertStringContainsString('Claude model', (string) $runtime->modelError('sonnet'));
        $this->assertStringContainsString('Claude model', (string) $runtime->modelError('claude-sonnet-5.5'));
    }

    public function testCommitSkillIsExplicitOnly(): void
    {
        $source = AgentTemplates::commandsDirFor($this->templates->templatesDir()).'/pablo-commit-and-pr.md';
        $skill = $this->codex->renderSkill($source);

        $this->assertStringStartsWith("---\nname: pablo-commit-and-pr\ndescription: ", $skill);
        $this->assertStringNotContainsString('$ARGUMENTS', $skill);
        $this->assertStringNotContainsString('!`', $skill, 'Codex has no context injection');
        $this->assertStringContainsString('**No code edits.**', $skill);
        $this->assertSame("policy:\n  allow_implicit_invocation: false\n", CodexAgents::openaiYaml());
    }

    public function testGeneratedFilesAndLinks(): void
    {
        $user = TempDir::create('codex-user');
        $files = new CodexAgentFiles($this->codex, userDir: $user.'/.codex', skillsDir: $user.'/.agents/skills');
        $generated = $files->generate($this->templates->templatesDir(), Config::PROVIDERS);
        $dir = $this->runtimeDir.'/codex';

        $this->assertArrayHasKey($dir.'/agents/pablo-task-analyst.toml', $generated);
        $this->assertArrayHasKey($dir.'/skills/pablo-commit-and-pr/SKILL.md', $generated);
        $this->assertArrayHasKey($dir.'/skills/pablo-commit-and-pr/agents/openai.yaml', $generated);
        foreach ([...array_map(static fn (string $a): string => 'pablo-'.$a, AgentTemplates::AGENT_NAMES), 'pablo-yolo', 'pablo-session'] as $home) {
            $this->assertArrayHasKey($dir.'/homes/'.$home.'/config.toml', $generated);
            $this->assertArrayHasKey($dir.'/homes/'.$home.'/rules/pablo.rules', $generated);
        }

        $links = $files->links($this->runtimeDir.'/opencode');
        $this->assertSame($dir.'/agents/pablo-task-analyst.toml', $links[$user.'/.codex/agents/pablo-task-analyst.toml']);
        $this->assertSame($user.'/.codex/auth.json', $links[$dir.'/homes/pablo-yolo/auth.json'], 'every home shares the user\'s login');
        $this->assertSame($dir.'/sessions', $links[$dir.'/homes/pablo-task-analyst/sessions']);
        $this->assertArrayNotHasKey($dir.'/homes/pablo-yolo/config.toml', $links, "never the user's config: its sandbox_mode would win");
    }

    public function testOneShotIsEphemeralAndReadOnly(): void
    {
        $runner = new FakeProcessRunner();
        $runner->outputs = ['A summary'];

        $this->assertSame('A summary', (new CodexOneShot())->ask($runner, '/wt', 'Summarize', 5.0));
        $this->assertSame('/wt', $runner->calls[0][3]);
        $argv = CodexOneShot::argv('Summarize');
        $this->assertSame(['codex', 'exec'], \array_slice($argv, 0, 2));
        $this->assertContains('--ephemeral', $argv);
        $this->assertSame('read-only', $argv[array_search('--sandbox', $argv, true) + 1]);
        $this->assertSame('Summarize', $argv[\count($argv) - 1]);
    }
}
