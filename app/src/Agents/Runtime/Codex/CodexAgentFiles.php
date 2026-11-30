<?php

declare(strict_types=1);

namespace Pablo\Agents\Runtime\Codex;

use Pablo\Agents\AgentTemplateError;
use Pablo\Agents\AgentTemplates;
use Pablo\Agents\Runtime\AgentTranslation;
use Pablo\Agents\Runtime\RenderedFileCheck;
use Pablo\Agents\Runtime\RuntimeAgentFilesInterface;
use Pablo\Doctor\AgentFileState;
use Pablo\Doctor\AgentFileStatus;
use Pablo\Doctor\LinkedFileCheck;
use Pablo\Support\Files;

/**
 * Codex's generated files, under ~/.pablo/runtime/codex:
 *  - agents/pablo-<agent>.toml, linked into ~/.codex/agents (custom agents
 *    the user can spawn as subagents in their own sessions);
 *  - skills/<command>/ (SKILL.md + agents/openai.yaml), linked into
 *    ~/.agents/skills next to the shared skills;
 *  - homes/<policy>/{config.toml, rules/pablo.rules}: the CODEX_HOME of each
 *    PABLO run (see CodexPolicy), whose auth.json links to the user's and
 *    whose sessions/ links to the shared sessions/.
 */
final class CodexAgentFiles implements RuntimeAgentFilesInterface
{
    /**
     * @param string|null $dir       override of ~/.pablo/runtime/codex (tests)
     * @param string|null $userDir   override of ~/.codex (tests)
     * @param string|null $skillsDir override of ~/.agents/skills (tests)
     */
    public function __construct(
        private readonly CodexAgents $agents,
        private readonly ?string $dir = null,
        private readonly ?string $userDir = null,
        private readonly ?string $skillsDir = null,
    ) {
    }

    public function generatedDir(): string
    {
        return $this->dir ?? CodexRuntime::defaultDir();
    }

    public function userConfigDir(): string
    {
        return $this->userDir ?? CodexRuntime::userConfigDir();
    }

    private function userSkillsDir(): string
    {
        return $this->skillsDir ?? CodexRuntime::userSkillsDir();
    }

    public function generate(string $agentsDir, array $providers, ?string $outputDir = null): array
    {
        $outputDir ??= $this->generatedDir();
        $files = [];
        foreach (AgentTemplates::AGENT_NAMES as $name) {
            $profile = $this->agents->profile($name, $agentsDir, $providers);
            $files[$outputDir.'/agents/'.$profile->id.'.toml'] = $profile->definition();
        }
        foreach (Files::list(AgentTemplates::commandsDirFor($agentsDir), '*.md') as $source) {
            $skill = $outputDir.'/skills/'.basename($source, '.md');
            $files[$skill.'/SKILL.md'] = $this->agents->renderSkill($source);
            $files[$skill.'/agents/openai.yaml'] = CodexAgents::openaiYaml();
        }
        foreach ($this->agents->policies($agentsDir, $providers) as $home => $policy) {
            $files[$outputDir.'/homes/'.$home.'/config.toml'] = $policy->configToml();
            $files[$outputDir.'/homes/'.$home.'/rules/pablo.rules'] = $policy->rulesFile();
        }
        // The homes' sessions/ links need a real directory to point to.
        $files[$outputDir.'/sessions/README.md'] = self::sessionsReadme();

        return $files;
    }

    public function links(string $renderedDir): array
    {
        $dir = $this->generatedDir();
        $user = $this->userConfigDir();
        $links = [];
        foreach (AgentTemplates::AGENT_NAMES as $name) {
            $file = AgentTranslation::agentId($name).'.toml';
            $links[$user.'/agents/'.$file] = $dir.'/agents/'.$file;
        }
        foreach ([...Files::list($dir.'/skills', '*', dirsOnly: true), ...Files::list($renderedDir.'/skills', '*', dirsOnly: true)] as $skill) {
            $links[$this->userSkillsDir().'/'.basename($skill)] = $skill;
        }
        foreach ($this->homes() as $home) {
            $links[$dir.'/homes/'.$home.'/auth.json'] = $user.'/auth.json';
            $links[$dir.'/homes/'.$home.'/sessions'] = $dir.'/sessions';
        }

        return $links;
    }

    public function installedPaths(string $agentsDir): array
    {
        $user = $this->userConfigDir();
        $paths = [];
        foreach (AgentTemplates::AGENT_NAMES as $name) {
            $paths[] = $user.'/agents/'.AgentTranslation::agentId($name).'.toml';
        }
        foreach ([...AgentTemplates::commandNames($agentsDir), ...AgentTemplates::skillNames($agentsDir)] as $skill) {
            $paths[] = $this->userSkillsDir().'/'.$skill;
        }

        // The homes live in the runtime dir, removed whole on uninstall.
        return $paths;
    }

    /**
     * Each linked pablo-<agent>.toml, the SKILL.md each command skill link
     * leads to, the linked shared skills, and one line per home: its
     * config and rules against a fresh render, its login and sessions links.
     */
    public function staleness(string $agentsDir, array $providers): array
    {
        $user = $this->userConfigDir();
        $results = [];
        foreach (AgentTemplates::AGENT_NAMES as $name) {
            $id = AgentTranslation::agentId($name);
            $results[] = RenderedFileCheck::linked($id, $user.'/agents/'.$id.'.toml', fn (): string => $this->agents->profile($name, $agentsDir, $providers)->definition());
        }
        foreach (Files::list(AgentTemplates::commandsDirFor($agentsDir), '*.md') as $source) {
            $name = basename($source, '.md');
            $results[] = RenderedFileCheck::linked('skill '.$name, $this->userSkillsDir().'/'.$name, fn (): string => $this->agents->renderSkill($source), 'SKILL.md');
        }
        foreach (AgentTemplates::skillNames($agentsDir) as $name) {
            $results[] = LinkedFileCheck::check('skill '.$name, $this->userSkillsDir().'/'.$name, null);
        }
        try {
            $policies = $this->agents->policies($agentsDir, $providers);
        } catch (AgentTemplateError $e) {
            $results[] = new AgentFileStatus('Codex homes', AgentFileState::Unverifiable, 'cannot verify freshness: '.$e->getMessage());

            return $results;
        }
        foreach ($policies as $home => $policy) {
            $results[] = $this->homeStatus($home, $policy);
        }

        return $results;
    }

    /** The first problem of one home, or ok. */
    private function homeStatus(string $home, CodexPolicy $policy): AgentFileStatus
    {
        $dir = $this->generatedDir().'/homes/'.$home;
        $label = 'home '.$home;
        $config = Files::tryRead($dir.'/config.toml');
        if (null === $config) {
            return new AgentFileStatus($label, AgentFileState::Missing, 'missing ('.$dir.'/config.toml)', 'run: '.LinkedFileCheck::INSTALL);
        }
        // Codex may append its own tables (project trust, notices) after PABLO's.
        if (!str_starts_with($config, $policy->configToml())) {
            return new AgentFileStatus($label, AgentFileState::Stale, 'config.toml differs from freshly rendered', 'run: pablo system:generate-agents');
        }
        $checks = [
            LinkedFileCheck::generated($label, $dir.'/rules/pablo.rules', $policy->rulesFile()),
            LinkedFileCheck::check($label, $dir.'/sessions', null),
        ];
        foreach ($checks as $status) {
            if (!$status->ok()) {
                return $status;
            }
        }
        $auth = $dir.'/auth.json';
        if (!is_link($auth)) {
            return LinkedFileCheck::check($label, $auth, null);
        }
        if (false === realpath($auth)) {
            return new AgentFileStatus($label, AgentFileState::Missing, 'no Codex login to share ('.readlink($auth).')', "run: codex login (file credential storage), then 'pablo system:install'");
        }

        return new AgentFileStatus($label, AgentFileState::Ok, 'ok');
    }

    /** @return list<string> every home name, one per agent then pablo-yolo and pablo-session */
    private function homes(): array
    {
        return [
            ...array_map(AgentTranslation::agentId(...), AgentTemplates::AGENT_NAMES),
            CodexAgents::YOLO_HOME,
            CodexAgents::SESSION_HOME,
        ];
    }

    public function installNotes(): array
    {
        return [
            "Codex: log in once with 'codex login' if you have not already; PABLO's runs share that login (it must be stored in ~/.codex/auth.json, not the OS keyring)",
        ];
    }

    public function cleanupLegacy(): array
    {
        return [];
    }

    private static function sessionsReadme(): string
    {
        return "# PABLO's Codex sessions\n\n"
            ."Every Codex run PABLO starts writes its rollout here (each\n"
            ."homes/<policy>/sessions links to this directory). Resume one with the\n"
            ."command `pablo task:history` shows, or:\n\n"
            ."    CODEX_HOME=~/.pablo/runtime/codex/homes/pablo-session codex resume\n";
    }
}
