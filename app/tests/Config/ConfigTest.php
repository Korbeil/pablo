<?php

declare(strict_types=1);

namespace Pablo\Tests;

use Pablo\Config\Config;
use Pablo\Config\GlobalConfig;
use Pablo\Domain\State;
use Pablo\Support\PabloError;
use PHPUnit\Framework\TestCase;

final class ConfigTest extends TestCase
{
    use UsesGlobalConfig;

    private ?Config $config = null;

    private function loader(): Config
    {
        return $this->config ??= new Config(new GlobalConfig());
    }

    private function gconf(): GlobalConfig
    {
        return new GlobalConfig();
    }

    private const DEFAULTS = <<<'YAML'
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
default_model: opencode-go/glm-5.3-flash
pr_description_locale: en
YAML;

    private const FULL_PROJECT = <<<'YAML'
name: wallet-kit
type: open-source
repo:
  path: ~/dev/wallet-kit
  primary_branch: main
worktrees_root: ~/dev/wallet-kit-worktrees
issue_tracker:
  provider: github
  identity: bfontaine
  project_key: WK
sync:
  strategy: merge
  auto_apply: true
  interval_minutes: 5
state_polling:
  interval_minutes: 2
testing:
  failure_signal: qa-failed
review:
  bot_whitelist: ["copilot-pull-request-reviewer[bot]"]
ci:
  ignore_checks: ["approval"]
YAML;

    private const MINIMAL_PROJECT = <<<'YAML'
name: mini
type: personal
repo:
  path: ~/dev/mini
  primary_branch: master
issue_tracker:
  provider: github
  identity: octocat
  project_key: MI

YAML;

    private const NO_TRACKER_PROJECT = <<<'YAML'
name: mini
type: personal
repo:
  path: ~/dev/mini
  primary_branch: master
issue_tracker:
  provider: none

YAML;

    private string $projectsDir;

    protected function setUp(): void
    {
        $this->projectsDir = TempDir::create('config');
        $this->writeGlobalConfig(self::DEFAULTS);
    }

    protected function tearDown(): void
    {
        $this->unsetGlobalConfig();
        $this->removeDir($this->projectsDir);
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir);
        foreach ($items ?: [] as $item) {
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

    private function write(string $name, string $content): void
    {
        file_put_contents($this->projectsDir.'/'.$name, $content);
    }

    /** The single project file is invalid: nothing loads, its error is kept. */
    private function onlyProjectError(): string
    {
        $loader = new Config(new GlobalConfig());
        $this->assertSame([], $loader->loadProjects($this->projectsDir));
        $errors = $loader->projectErrors($this->projectsDir);
        $this->assertCount(1, $errors);

        return (string) reset($errors);
    }

    public function testBrokenFileDoesNotHideTheOthers(): void
    {
        $this->write('mini.yaml', self::MINIMAL_PROJECT);
        $this->write('broken.yaml', "name: broken\ntype: work\n");
        $this->write('garbage.yaml', "name: [unclosed\n");
        $loader = $this->loader();

        $this->assertSame(['mini'], array_keys($loader->loadProjects($this->projectsDir)));
        $errors = $loader->projectErrors($this->projectsDir);
        $this->assertSame([$this->projectsDir.'/broken.yaml', $this->projectsDir.'/garbage.yaml'], array_keys($errors));
        $this->assertStringContainsString("broken.yaml: missing required key 'repo.path'", $errors[$this->projectsDir.'/broken.yaml']);
        $this->assertStringContainsString('garbage.yaml: invalid YAML', $errors[$this->projectsDir.'/garbage.yaml']);
    }

    public function testDuplicateNameDropsBothFiles(): void
    {
        $this->write('a.yaml', self::MINIMAL_PROJECT);
        $this->write('b.yaml', self::MINIMAL_PROJECT);
        $this->write('wallet-kit.yaml', self::FULL_PROJECT);
        $loader = $this->loader();

        $this->assertSame(['wallet-kit'], array_keys($loader->loadProjects($this->projectsDir)));
        $errors = $loader->projectErrors($this->projectsDir);
        $this->assertCount(2, $errors);
        $this->assertStringContainsString("b.yaml: duplicate project name 'mini' (also in a.yaml)", $errors[$this->projectsDir.'/b.yaml']);
        $this->assertStringContainsString("a.yaml: duplicate project name 'mini' (also in b.yaml)", $errors[$this->projectsDir.'/a.yaml']);
    }

    public function testTargetingABrokenProjectReportsItsError(): void
    {
        putenv('PABLO_PROJECTS_DIR='.$this->projectsDir);
        try {
            $this->write('mini.yaml', self::MINIMAL_PROJECT);
            // Named after its "name" key, not its file name.
            $this->write('other-file.yaml', "name: broken\ntype: work\n");
            $this->write('garbage.yaml', "name: [unclosed\n");
            $loader = $this->loader();

            $this->assertStringContainsString("project 'broken' has an invalid config: other-file.yaml: missing required key 'repo.path'", $loader->unknownProject('broken')->getMessage());
            $this->assertStringContainsString("project 'garbage' has an invalid config: garbage.yaml: invalid YAML", $loader->unknownProject('garbage')->getMessage());
            $this->assertSame("unknown project 'nope'; configured projects: mini", $loader->unknownProject('nope')->getMessage());
            $this->assertStringContainsString("task feat/x belongs to project 'broken', whose config is invalid: other-file.yaml", $loader->missingTaskProject('broken', 'feat/x')->getMessage());
            $this->assertStringContainsString('no config under projects/ anymore', $loader->missingTaskProject('nope', 'feat/x')->getMessage());
        } finally {
            putenv('PABLO_PROJECTS_DIR');
        }
    }

    public function testGlobalConfigErrorsStayFatal(): void
    {
        $this->writeGlobalConfig("sync: [unclosed\n");
        $this->write('mini.yaml', self::MINIMAL_PROJECT);
        $this->expectException(PabloError::class);
        $this->expectExceptionMessage('invalid YAML');
        $this->loader()->loadProjects($this->projectsDir);
    }

    public function testLoadProjectFileThrowsItsError(): void
    {
        $this->write('broken.yaml', "name: broken\ntype: work\n");
        $this->expectException(PabloError::class);
        $this->expectExceptionMessage("broken.yaml: missing required key 'repo.path'");
        $this->loader()->loadProjectFile($this->projectsDir.'/broken.yaml');
    }

    public function testLoadsOnlyProjectYamls(): void
    {
        $this->write('mini.yaml', self::MINIMAL_PROJECT);
        $projects = $this->loader()->loadProjects($this->projectsDir);
        $this->assertSame(['mini'], array_keys($projects));
    }

    public function testPerKeyMerge(): void
    {
        $this->write('mini.yaml', self::MINIMAL_PROJECT."sync:\n  interval_minutes: 5\n");
        $cfg = $this->loader()->loadProjects($this->projectsDir)['mini'];
        $this->assertSame(5, $cfg->sync->intervalMinutes);
        $this->assertSame('rebase', $cfg->sync->strategy);
        $this->assertFalse($cfg->sync->autoApply);
        $this->assertSame(10, $cfg->statePolling->intervalMinutes);
        $this->assertSame([], $cfg->review->botWhitelist);
        $this->assertSame([], $cfg->ci->ignoreChecks);
        $this->assertSame('opencode-go/glm-5.3-flash', $cfg->defaultModel);
        $this->assertSame('en', $cfg->prDescriptionLocale);
    }

    public function testProjectValueWins(): void
    {
        $this->write('wallet-kit.yaml', self::FULL_PROJECT);
        $cfg = $this->loader()->loadProjects($this->projectsDir)['wallet-kit'];
        $this->assertSame('merge', $cfg->sync->strategy);
        $this->assertTrue($cfg->sync->autoApply);
        $this->assertSame(5, $cfg->sync->intervalMinutes);
        $this->assertSame(2, $cfg->statePolling->intervalMinutes);
        $this->assertSame(['copilot-pull-request-reviewer[bot]'], $cfg->review->botWhitelist);
        $this->assertSame(['approval'], $cfg->ci->ignoreChecks);
        $this->assertSame('qa-failed', $cfg->testing->failureSignal);
        $this->assertSame(getenv('HOME').'/dev/wallet-kit-worktrees', $cfg->repo->worktreesRoot);
        $this->assertSame(getenv('HOME').'/dev/wallet-kit', $cfg->repo->path);
    }

    public function testHooksOffByDefault(): void
    {
        $this->write('mini.yaml', self::MINIMAL_PROJECT);
        $cfg = $this->loader()->loadProjects($this->projectsDir)['mini'];
        $this->assertNull($cfg->hooks->command);
        $this->assertNull($cfg->hooks->states);
        $this->assertTrue($cfg->hooks->agentFinished);
    }

    public function testHooksComeFromGlobalConfigPerKey(): void
    {
        $this->writeGlobalConfig(self::DEFAULTS."\nhooks:\n  command: notify-send PABLO\n  states: [ci-red, approved]\n  agent_finished: false\n");
        $this->write('mini.yaml', self::MINIMAL_PROJECT."hooks:\n  states: [closed]\n");
        $this->write('other.yaml', str_replace(['name: mini', 'MI'], ['name: other', 'OT'], self::MINIMAL_PROJECT)."hooks:\n  command: ~\n");
        $projects = $this->loader()->loadProjects($this->projectsDir);

        $mini = $projects['mini'];
        $this->assertSame('notify-send PABLO', $mini->hooks->command);
        $this->assertSame([State::Closed], $mini->hooks->states);
        $this->assertFalse($mini->hooks->agentFinished);

        // A project setting command to null turns the hook off for itself.
        $this->assertNull($projects['other']->hooks->command);
    }

    public function testAnInvalidIntervalSkipsTheProject(): void
    {
        $this->write('mini.yaml', self::MINIMAL_PROJECT."sync:\n  interval_minutes: 0\n");
        $this->assertSame('mini.yaml: sync.interval_minutes must be a whole number of minutes, at least 1, got 0', $this->onlyProjectError());
    }

    public function testANonListOfChecksSkipsTheProject(): void
    {
        $this->write('mini.yaml', self::MINIMAL_PROJECT."ci:\n  ignore_checks: approval\n");
        $this->assertStringContainsString('mini.yaml: ci.ignore_checks must be a list of check names', $this->onlyProjectError());
    }

    public function testATypoNeverStopsTheProjectFromLoading(): void
    {
        // Ignored (validate and the doctor report it): the global value applies.
        $this->write('mini.yaml', self::MINIMAL_PROJECT."sync:\n  intervall_minutes: 5\nfuture_key: true\n");
        $loader = $this->loader();
        $this->assertSame(30, $loader->loadProjects($this->projectsDir)['mini']->sync->intervalMinutes);
        $this->assertSame([], $loader->projectErrors($this->projectsDir));
    }

    public function testAnInvalidInheritedGlobalValueIsFatal(): void
    {
        $this->write('mini.yaml', self::MINIMAL_PROJECT);
        $this->writeGlobalConfig(str_replace('interval_minutes: 30', 'interval_minutes: abc', self::DEFAULTS));

        $this->expectException(PabloError::class);
        $this->expectExceptionMessage("config.yaml: sync.interval_minutes must be a whole number of minutes, at least 1, got 'abc'");
        $this->loader()->loadProjects($this->projectsDir);
    }

    public function testHooksRejectAnUnknownState(): void
    {
        $this->write('mini.yaml', self::MINIMAL_PROJECT."hooks:\n  command: notify\n  states: [red]\n");
        $this->assertStringContainsString("mini.yaml: hooks.states has unknown state 'red'", $this->onlyProjectError());
    }

    public function testHooksRejectANonStringCommand(): void
    {
        $this->write('mini.yaml', self::MINIMAL_PROJECT."hooks:\n  command: [notify]\n");
        $this->assertStringContainsString('mini.yaml: hooks.command must be a shell command string', $this->onlyProjectError());
    }

    /** An invalid global hooks block would break every project: fatal, like the other global errors. */
    public function testInvalidGlobalHooksAreFatal(): void
    {
        $this->write('mini.yaml', self::MINIMAL_PROJECT);
        $this->writeGlobalConfig(self::DEFAULTS."\nhooks:\n  states: [red]\n");
        $this->expectException(PabloError::class);
        $this->expectExceptionMessage("config.yaml: hooks.states has unknown state 'red'");
        $this->loader()->loadProjects($this->projectsDir);
    }

    public function testWorktreesRootDefault(): void
    {
        $this->write('mini.yaml', self::MINIMAL_PROJECT);
        $cfg = $this->loader()->loadProjects($this->projectsDir)['mini'];
        $this->assertSame(getenv('HOME').'/.pablo/worktrees/mini', $cfg->repo->worktreesRoot);
    }

    public function testBranchPrefixOptional(): void
    {
        $this->write('mini.yaml', self::MINIMAL_PROJECT);
        $this->assertNull($this->loader()->loadProjects($this->projectsDir)['mini']->branchPrefix);
    }

    public function testBranchPrefixComesFromGlobalConfig(): void
    {
        $this->write('mini.yaml', self::MINIMAL_PROJECT);
        $this->writeGlobalConfig(self::DEFAULTS."\nbranch_prefix: pablo/\n");
        $this->assertSame('pablo/', $this->loader()->loadProjects($this->projectsDir)['mini']->branchPrefix);
    }

    public function testBranchPrefixProjectValueWins(): void
    {
        $this->write('mini.yaml', self::MINIMAL_PROJECT."branch_prefix: wk/\n");
        $this->writeGlobalConfig(self::DEFAULTS."\nbranch_prefix: pablo/\n");
        $this->assertSame('wk/', $this->loader()->loadProjects($this->projectsDir)['mini']->branchPrefix);
    }

    public function testBranchPrefixEmptyStringMeansNoPrefix(): void
    {
        $this->write('mini.yaml', self::MINIMAL_PROJECT);
        $this->writeGlobalConfig(self::DEFAULTS."\nbranch_prefix: ''\n");
        $this->assertNull($this->loader()->loadProjects($this->projectsDir)['mini']->branchPrefix);
    }

    public function testSiteOptional(): void
    {
        $this->write('mini.yaml', self::MINIMAL_PROJECT);
        $this->assertNull($this->loader()->loadProjects($this->projectsDir)['mini']->requireTracker()->site);
        $this->write('mini.yaml', str_replace(
            '  project_key: MI'."\n",
            "  project_key: MI\n  site: acme.atlassian.net\n",
            self::MINIMAL_PROJECT,
        ));
        $this->assertSame('acme.atlassian.net', $this->loader()->loadProjects($this->projectsDir)['mini']->requireTracker()->site);
    }

    public function testConfluenceSpaceOptional(): void
    {
        $this->write('mini.yaml', self::MINIMAL_PROJECT);
        $this->assertNull($this->loader()->loadProjects($this->projectsDir)['mini']->confluenceSpace);
        $this->write('mini.yaml', self::MINIMAL_PROJECT."confluence:\n  space: PIM\n");
        $this->assertSame('PIM', $this->loader()->loadProjects($this->projectsDir)['mini']->confluenceSpace);
    }

    public function testUpstreamOptional(): void
    {
        $this->write('mini.yaml', self::MINIMAL_PROJECT);
        $this->assertNull($this->loader()->loadProjects($this->projectsDir)['mini']->repo->upstream);
        $this->write('mini.yaml', str_replace(
            "  primary_branch: master\n",
            "  primary_branch: master\n  upstream: acme/upstream\n",
            self::MINIMAL_PROJECT,
        ));
        $this->assertSame('acme/upstream', $this->loader()->loadProjects($this->projectsDir)['mini']->repo->upstream);
    }

    public function testDeprecatedIssueRepoIsTheUpstreamFallback(): void
    {
        $withIssueRepo = str_replace(
            '  project_key: MI'."\n",
            "  project_key: MI\n  repo: acme/old\n",
            self::MINIMAL_PROJECT,
        );
        $this->write('mini.yaml', $withIssueRepo);
        $this->assertSame('acme/old', $this->loader()->loadProjects($this->projectsDir)['mini']->repo->upstream);
        $this->write('mini.yaml', str_replace("  primary_branch: master\n", "  primary_branch: master\n  upstream: acme/new\n", $withIssueRepo));
        $this->assertSame('acme/new', $this->loader()->loadProjects($this->projectsDir)['mini']->repo->upstream, 'repo.upstream wins');
    }

    public function testProviderNoneLoadsWithoutTracker(): void
    {
        $this->write('mini.yaml', self::NO_TRACKER_PROJECT);
        $cfg = $this->loader()->loadProjects($this->projectsDir)['mini'];
        $this->assertNull($cfg->tracker);
        $this->expectException(PabloError::class);
        $this->expectExceptionMessage("project 'mini' has no issue tracker");
        $cfg->requireTracker();
    }

    public function testProviderNoneRefusesAFailureSignal(): void
    {
        $this->write('mini.yaml', self::NO_TRACKER_PROJECT."testing:\n  failure_signal: qa-failed\n");
        $loader = $this->loader();
        $this->assertArrayNotHasKey('mini', $loader->loadProjects($this->projectsDir));
        $this->assertStringContainsString("testing.failure_signal needs an issue tracker (issue_tracker.provider is 'none')", implode("\n", $loader->projectErrors($this->projectsDir)));
    }

    public function testStartupScriptOptional(): void
    {
        $this->write('mini.yaml', self::MINIMAL_PROJECT);
        $this->assertNull($this->loader()->loadProjects($this->projectsDir)['mini']->repo->startupScript);
    }

    public function testStartupScriptParsed(): void
    {
        $this->write('mini.yaml', self::MINIMAL_PROJECT."startup_script: ~/scripts/pablo-setup.sh\n");
        $cfg = $this->loader()->loadProjects($this->projectsDir)['mini'];
        $this->assertSame(getenv('HOME').'/scripts/pablo-setup.sh', $cfg->repo->startupScript);
    }

    public function testTestingModuleEnabledDefault(): void
    {
        $this->write('mini.yaml', self::MINIMAL_PROJECT);
        $this->assertTrue($this->loader()->loadProjects($this->projectsDir)['mini']->testing->enabled);
    }

    public function testTestingModuleDisabled(): void
    {
        $this->write('mini.yaml', self::MINIMAL_PROJECT."testing:\n  enabled: false\n");
        $this->assertFalse($this->loader()->loadProjects($this->projectsDir)['mini']->testing->enabled);
    }

    public function testTestingModuleDisabledFallsBackToGlobalDefault(): void
    {
        $this->write('mini.yaml', self::MINIMAL_PROJECT);
        $this->writeGlobalConfig(self::DEFAULTS."\ntesting:\n  enabled: false\n");
        $this->assertFalse($this->loader()->loadProjects($this->projectsDir)['mini']->testing->enabled);
    }

    public function testMainUpdateDefaults(): void
    {
        $this->write('mini.yaml', self::MINIMAL_PROJECT);
        $cfg = $this->loader()->loadProjects($this->projectsDir)['mini'];
        $this->assertTrue($cfg->mainUpdate->enabled);
        $this->assertSame(60, $cfg->mainUpdate->intervalMinutes);
    }

    public function testMainUpdateFallsBackToGlobalThenProjectWins(): void
    {
        $this->write('mini.yaml', self::MINIMAL_PROJECT."main_update:\n  interval_minutes: 15\n");
        $this->writeGlobalConfig(self::DEFAULTS."\nmain_update:\n  enabled: false\n  interval_minutes: 120\n");
        $cfg = $this->loader()->loadProjects($this->projectsDir)['mini'];
        $this->assertFalse($cfg->mainUpdate->enabled);
        $this->assertSame(15, $cfg->mainUpdate->intervalMinutes);
    }

    public function testDisabledTestingWithFailureSignalParsesFine(): void
    {
        // The signal is simply unreachable; no config error — forces nothing.
        $this->write('mini.yaml', self::MINIMAL_PROJECT."testing:\n  enabled: false\n  failure_signal: qa-failed\n");
        $cfg = $this->loader()->loadProjects($this->projectsDir)['mini'];
        $this->assertFalse($cfg->testing->enabled);
        $this->assertSame('qa-failed', $cfg->testing->failureSignal);
    }

    public function testMissingRequiredKeyNamesFileAndKey(): void
    {
        $this->write('broken.yaml', "name: broken\ntype: work\n");
        $message = $this->onlyProjectError();
        $this->assertStringContainsString('broken.yaml', $message);
        $this->assertStringContainsString('repo.path', $message);
    }

    public function testUnknownTypeRejected(): void
    {
        $this->write('bad.yaml', str_replace('type: personal', 'type: hobby', self::MINIMAL_PROJECT));
        $message = $this->onlyProjectError();
        $this->assertStringContainsString('hobby', $message);
    }

    public function testUnknownProviderRejected(): void
    {
        $this->write('bad.yaml', str_replace('provider: github', 'provider: bitbucket', self::MINIMAL_PROJECT));
        $message = $this->onlyProjectError();
        $this->assertStringContainsString('bitbucket', $message);
    }

    public function testANullTypeOrProviderIsMissing(): void
    {
        $this->write('bad.yaml', str_replace('type: personal', 'type: ~', self::MINIMAL_PROJECT));
        $this->assertStringContainsString("bad.yaml: missing required key 'type'", $this->onlyProjectError());

        $this->write('bad.yaml', str_replace('provider: github', 'provider: ~', self::MINIMAL_PROJECT));
        $this->assertStringContainsString("bad.yaml: missing required key 'issue_tracker.provider'", $this->onlyProjectError());
    }

    public function testGithubRequiresProjectKey(): void
    {
        $this->write('bad.yaml', str_replace("  project_key: MI\n", '', self::MINIMAL_PROJECT));
        $message = $this->onlyProjectError();
        $this->assertStringContainsString('project_key', $message);
    }

    public function testDefaultsComeFromGlobalConfig(): void
    {
        $this->write('mini.yaml', self::MINIMAL_PROJECT);
        $cfg = $this->loader()->loadProjects($this->projectsDir)['mini'];
        $this->assertSame('rebase', $cfg->sync->strategy);
        $this->assertSame(30, $cfg->sync->intervalMinutes);
        $this->assertSame(10, $cfg->statePolling->intervalMinutes);
        $this->assertSame([], $cfg->review->botWhitelist);
        $this->assertSame([], $cfg->ci->ignoreChecks);
        $this->assertSame('opencode-go/glm-5.3-flash', $cfg->defaultModel);
        $this->assertSame('en', $cfg->prDescriptionLocale);
    }

    public function testProjectValueWinsOverGlobalDefaults(): void
    {
        $this->write('mini.yaml', self::MINIMAL_PROJECT."sync:\n  strategy: merge\n  interval_minutes: 5\n");
        $cfg = $this->loader()->loadProjects($this->projectsDir)['mini'];
        $this->assertSame('merge', $cfg->sync->strategy);
        $this->assertSame(5, $cfg->sync->intervalMinutes);
        $this->assertSame(10, $cfg->statePolling->intervalMinutes);
    }

    public function testProjectDefaultModelLocaleWinsOverGlobal(): void
    {
        $this->write('mini.yaml', self::MINIMAL_PROJECT."default_model: openrouter/custom/model\npr_description_locale: fr\n");
        $cfg = $this->loader()->loadProjects($this->projectsDir)['mini'];
        $this->assertSame('openrouter/custom/model', $cfg->defaultModel);
        $this->assertSame('fr', $cfg->prDescriptionLocale);
    }

    public function testDefaultModelByTypeAppliesPerProjectType(): void
    {
        $this->writeGlobalConfig(self::DEFAULTS."\nmodels:\n  work: litellm/anthropic/claude-opus\n  open-source: litellm/glm-5.3-flash\n");
        $this->write('wallet-kit.yaml', self::FULL_PROJECT);
        $this->write('corp.yaml', <<<'YAML'
name: corp
type: work
repo:
  path: ~/dev/corp
  primary_branch: main
issue_tracker:
  provider: github
  identity: octocat
  project_key: CO

YAML);
        $projects = $this->loader()->loadProjects($this->projectsDir);
        $this->assertSame('litellm/glm-5.3-flash', $projects['wallet-kit']->defaultModel);
        $this->assertSame('litellm/anthropic/claude-opus', $projects['corp']->defaultModel);
    }

    public function testProjectDefaultModelBeatsTypeMap(): void
    {
        $this->writeGlobalConfig(self::DEFAULTS."\nmodels:\n  open-source: litellm/glm-5.3-flash\n");
        $this->write('wallet-kit.yaml', self::FULL_PROJECT."\ndefault_model: openrouter/custom/model\n");
        $cfg = $this->loader()->loadProjects($this->projectsDir)['wallet-kit'];
        $this->assertSame('openrouter/custom/model', $cfg->defaultModel);
    }

    public function testTypeMapBeatsGlobalScalar(): void
    {
        $this->writeGlobalConfig(self::DEFAULTS."\nmodels:\n  open-source: litellm/glm-5.3-flash\n");
        $this->write('wallet-kit.yaml', self::FULL_PROJECT);
        $cfg = $this->loader()->loadProjects($this->projectsDir)['wallet-kit'];
        $this->assertSame('litellm/glm-5.3-flash', $cfg->defaultModel);
    }

    public function testTypeMapWithoutMatchingTypeFallsBackToGlobalScalar(): void
    {
        $this->writeGlobalConfig(self::DEFAULTS."\nmodels:\n  work: litellm/anthropic/claude-opus\n");
        $this->write('wallet-kit.yaml', self::FULL_PROJECT);
        $cfg = $this->loader()->loadProjects($this->projectsDir)['wallet-kit'];
        $this->assertSame('opencode-go/glm-5.3-flash', $cfg->defaultModel);
    }

    public function testTypeMapUnknownTypeRejected(): void
    {
        $this->writeGlobalConfig(self::DEFAULTS."\nmodels:\n  wrok: litellm/anthropic/claude-opus\n");
        $this->write('mini.yaml', self::MINIMAL_PROJECT);
        try {
            $this->loader()->loadProjects($this->projectsDir);
            $this->fail('expected PabloError');
        } catch (PabloError $e) {
            $this->assertStringContainsString('models has unknown type', $e->getMessage());
        }
    }

    public function testTypeMapMustBeAMapping(): void
    {
        $this->writeGlobalConfig(self::DEFAULTS."\nmodels: litellm/glm-5.3-flash\n");
        $this->write('mini.yaml', self::MINIMAL_PROJECT);
        try {
            $this->loader()->loadProjects($this->projectsDir);
            $this->fail('expected PabloError');
        } catch (PabloError $e) {
            $this->assertStringContainsString('models must be a mapping', $e->getMessage());
        }
    }

    public function testTypeMapEmptyValueIgnored(): void
    {
        $this->writeGlobalConfig(self::DEFAULTS."\nmodels:\n  open-source: \"\"\n");
        $this->write('wallet-kit.yaml', self::FULL_PROJECT);
        $cfg = $this->loader()->loadProjects($this->projectsDir)['wallet-kit'];
        $this->assertSame('opencode-go/glm-5.3-flash', $cfg->defaultModel);
    }

    public function testFormerTypeMapKeyRejectedWithItsNewName(): void
    {
        $this->writeGlobalConfig(self::DEFAULTS."\ndefault_model_by_type:\n  personal: litellm/claude-opus\n");
        $this->write('mini.yaml', self::MINIMAL_PROJECT);
        try {
            $this->loader()->loadProjects($this->projectsDir);
            $this->fail('expected PabloError');
        } catch (PabloError $e) {
            $this->assertSame('config.yaml: default_model_by_type was renamed to `models`: rename the key, or run `pablo system:install`', $e->getMessage());
        }
    }

    public function testTypeMapPerAgentModels(): void
    {
        $this->writeGlobalConfig(self::DEFAULTS."\nmodels:\n  open-source:\n    rebase-conflict-resolver: litellm/claude-sonnet\n    default: litellm/claude-opus\n");
        $this->write('wallet-kit.yaml', self::FULL_PROJECT);
        $cfg = $this->loader()->loadProjects($this->projectsDir)['wallet-kit'];
        $this->assertSame('litellm/claude-opus', $cfg->defaultModel);
        $this->assertSame(['rebase-conflict-resolver' => 'litellm/claude-sonnet'], $cfg->agentModels);
        $this->assertSame('litellm/claude-sonnet', $cfg->modelFor('rebase-conflict-resolver'));
        $this->assertSame('litellm/claude-opus', $cfg->modelFor('task-analyst'));
    }

    public function testTypeMapPerAgentWithoutDefaultFallsBackToGlobalScalar(): void
    {
        $this->writeGlobalConfig(self::DEFAULTS."\nmodels:\n  open-source:\n    ci-analyst: litellm/claude-sonnet\n    pr-feedback: \"\"\n");
        $this->write('wallet-kit.yaml', self::FULL_PROJECT);
        $cfg = $this->loader()->loadProjects($this->projectsDir)['wallet-kit'];
        $this->assertSame('opencode-go/glm-5.3-flash', $cfg->defaultModel);
        $this->assertSame('litellm/claude-sonnet', $cfg->modelFor('ci-analyst'));
        $this->assertSame('opencode-go/glm-5.3-flash', $cfg->modelFor('pr-feedback'));
    }

    public function testProjectDefaultModelBeatsPerAgentTypeModels(): void
    {
        $this->writeGlobalConfig(self::DEFAULTS."\nmodels:\n  open-source:\n    ci-analyst: litellm/claude-sonnet\n");
        $this->write('wallet-kit.yaml', self::FULL_PROJECT."\ndefault_model: openrouter/custom/model\n");
        $cfg = $this->loader()->loadProjects($this->projectsDir)['wallet-kit'];
        $this->assertSame([], $cfg->agentModels);
        $this->assertSame('openrouter/custom/model', $cfg->modelFor('ci-analyst'));
    }

    public function testProjectPerAgentModelsBeatEverything(): void
    {
        $this->writeGlobalConfig(self::DEFAULTS."\nmodels:\n  open-source:\n    ci-analyst: litellm/type-ci\n    pr-feedback: litellm/type-pr\n    default: litellm/type-default\n");
        $this->write('wallet-kit.yaml', self::FULL_PROJECT."\nmodels:\n  ci-analyst: litellm/project-ci\n");
        $cfg = $this->loader()->loadProjects($this->projectsDir)['wallet-kit'];
        $this->assertSame('litellm/project-ci', $cfg->modelFor('ci-analyst'));
        $this->assertSame('litellm/type-pr', $cfg->modelFor('pr-feedback'));
        $this->assertSame('litellm/type-default', $cfg->modelFor('task-analyst'));

        // With its own default_model, the type's entries no longer apply; its own per-agent ones still do.
        $this->write('wallet-kit.yaml', self::FULL_PROJECT."\ndefault_model: litellm/project-default\nmodels:\n  ci-analyst: litellm/project-ci\n");
        $cfg = $this->loader()->loadProjects($this->projectsDir)['wallet-kit'];
        $this->assertSame('litellm/project-ci', $cfg->modelFor('ci-analyst'));
        $this->assertSame('litellm/project-default', $cfg->modelFor('pr-feedback'));
    }

    public function testProjectModelsAcceptAgentsOnly(): void
    {
        $this->write('mini.yaml', self::MINIMAL_PROJECT."models:\n  work: litellm/claude-opus\n");
        $message = $this->onlyProjectError();
        $this->assertStringContainsString("models has unknown agent 'work' (expected one of: task-analyst,", $message);
    }

    public function testClaudeCodeRuntimeChecksProjectPerAgentModels(): void
    {
        $this->writeGlobalConfig(str_replace('default_model: opencode-go/glm-5.3-flash', "agent_runtime: claude-code\ndefault_model: sonnet", self::DEFAULTS));
        $this->write('mini.yaml', self::MINIMAL_PROJECT."models:\n  ci-analyst: litellm/claude-opus\n");
        $message = $this->onlyProjectError();
        $this->assertStringContainsString("mini.yaml: models.ci-analyst 'litellm/claude-opus' looks like an OpenCode provider/model id", $message);
    }

    public function testTypeMapUnknownAgentRejected(): void
    {
        $this->writeGlobalConfig(self::DEFAULTS."\nmodels:\n  work:\n    startup-script: litellm/claude-sonnet\n");
        $this->write('mini.yaml', self::MINIMAL_PROJECT);
        try {
            $this->loader()->loadProjects($this->projectsDir);
            $this->fail('expected PabloError');
        } catch (PabloError $e) {
            $this->assertStringContainsString("models.work has unknown agent 'startup-script' (expected one of: default, task-analyst,", $e->getMessage());
        }
    }

    public function testClaudeCodeRuntimeChecksPerAgentModels(): void
    {
        $this->writeGlobalConfig(str_replace('default_model: opencode-go/glm-5.3-flash', "agent_runtime: claude-code\ndefault_model: sonnet", self::DEFAULTS)."\nmodels:\n  open-source:\n    task-analyst: litellm/claude-opus\n");
        $this->write('wallet-kit.yaml', self::FULL_PROJECT);
        $message = $this->onlyProjectError();
        $this->assertStringContainsString("models.open-source.task-analyst 'litellm/claude-opus' looks like an OpenCode provider/model id", $message);
    }

    public function testMissingDefaultModelAndLocaleThrows(): void
    {
        $this->write('mini.yaml', self::MINIMAL_PROJECT);
        $this->writeGlobalConfig("sync:\n  strategy: rebase\n  auto_apply: false\n  interval_minutes: 30\nstate_polling:\n  interval_minutes: 10\nreview:\n  bot_whitelist: []\nci:\n  ignore_checks: []\n");
        $message = $this->onlyProjectError();
        $this->assertStringContainsString('default_model', $message);
    }

    public function testNoGlobalConfigMeansNoDefaults(): void
    {
        putenv('PABLO_CONFIG='.$this->projectsDir.'/missing.yaml');
        $this->write('mini.yaml', self::MINIMAL_PROJECT);
        $message = $this->onlyProjectError();
        $this->assertStringContainsString('sync.interval_minutes', $message);
    }

    public function testGlobalConfigPathHonorsOverride(): void
    {
        $this->assertSame($this->configPath, $this->gconf()->configPath());
        $this->assertSame('/tmp/custom-config.yaml', $this->gconf()->configPath('/tmp/custom-config.yaml'));
        putenv('PABLO_CONFIG');
        $this->assertSame(getenv('HOME').'/.pablo/config.yaml', $this->gconf()->configPath());
    }

    public function testClaudeCodeRuntimeRefusesAnOpenCodeModelId(): void
    {
        $this->write('mini.yaml', self::MINIMAL_PROJECT);
        putenv('PABLO_AGENT_RUNTIME=claude-code');
        try {
            $message = $this->onlyProjectError();
            $this->assertStringContainsString("default_model 'opencode-go/glm-5.3-flash' looks like an OpenCode provider/model id", $message);
        } finally {
            putenv('PABLO_AGENT_RUNTIME');
        }
    }

    public function testClaudeCodeRuntimeAcceptsAliasesAndModelIds(): void
    {
        $this->writeGlobalConfig(str_replace('default_model: opencode-go/glm-5.3-flash', "agent_runtime: claude-code\ndefault_model: sonnet", self::DEFAULTS));
        $this->write('mini.yaml', self::MINIMAL_PROJECT);
        $this->assertSame('sonnet', $this->loader()->loadProjects($this->projectsDir)['mini']->defaultModel);

        $this->write('mini.yaml', self::MINIMAL_PROJECT."default_model: claude-opus-5-5\n");
        $this->assertSame('claude-opus-5-5', $this->loader()->loadProjects($this->projectsDir)['mini']->defaultModel);
    }

    public function testCopilotRuntimeChecksTheModelId(): void
    {
        $this->write('mini.yaml', self::MINIMAL_PROJECT);
        putenv('PABLO_AGENT_RUNTIME=copilot');
        try {
            $message = $this->onlyProjectError();
            $this->assertStringContainsString("default_model 'opencode-go/glm-5.3-flash' looks like an OpenCode provider/model id; agent_runtime copilot", $message);

            $this->write('mini.yaml', self::MINIMAL_PROJECT."default_model: claude-sonnet-5.5\n");
            $this->assertSame('claude-sonnet-5.5', $this->loader()->loadProjects($this->projectsDir)['mini']->defaultModel);
        } finally {
            putenv('PABLO_AGENT_RUNTIME');
        }
    }

    public function testProjectsDirDefaultsToUserConfig(): void
    {
        putenv('PABLO_PROJECTS_DIR');
        $this->assertSame(getenv('HOME').'/.pablo/projects', $this->loader()->projectsDir());
        $this->assertSame('/tmp/custom-projects', $this->loader()->projectsDir('/tmp/custom-projects'));
    }
}
