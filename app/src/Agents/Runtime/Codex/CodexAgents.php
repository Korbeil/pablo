<?php

declare(strict_types=1);

namespace Pablo\Agents\Runtime\Codex;

use Pablo\Agents\AgentTemplateError;
use Pablo\Agents\AgentTemplates;
use Pablo\Agents\Runtime\AgentTranslation;
use Pablo\Agents\Runtime\FollowUpPolicy;
use Pablo\Agents\Runtime\PermissionRules;
use Pablo\Agents\Runtime\RuntimeSupport;

/**
 * Translates PABLO's agents and its commit command to Codex CLI.
 *
 * The single source of truth stays the OpenCode templates: each agent is
 * rendered exactly as for OpenCode, then its `permissions:` become the
 * policy of its own CODEX_HOME (CodexPolicy): no `edit` means a read-only
 * sandbox (with network), no `shell` turns the shell tool off, and every
 * shell deny becomes a `forbidden` execpolicy rule. Reads only — never writes.
 */
final class CodexAgents
{
    /** The OpenCode permission actions Codex can honour (read, search and fetch are always on). */
    public const ACTIONS = ['read', 'grep', 'glob', 'list', 'webfetch', 'shell', 'edit', 'write', 'skill'];

    /** Home of YOLO mode's follow-up runs. */
    public const YOLO_HOME = 'pablo-yolo';

    /** Home the user resumes PABLO sessions from: no PABLO policy. */
    public const SESSION_HOME = 'pablo-session';

    public function __construct(private readonly AgentTemplates $templates)
    {
    }

    /**
     * @param list<string> $providers
     *
     * @throws AgentTemplateError
     */
    public function profile(string $agent, ?string $agentsDir = null, array $providers = []): CodexAgentProfile
    {
        return self::profileFromMarkdown(AgentTranslation::renderAgent($this->templates, $agent, $agentsDir, $providers), $agent);
    }

    /**
     * @throws AgentTemplateError
     */
    public static function profileFromMarkdown(string $markdown, string $agent): CodexAgentProfile
    {
        [$front, $body] = RuntimeSupport::splitFrontmatter($markdown, $agent);
        $rules = PermissionRules::fromFrontmatter($front, $agent, self::ACTIONS, 'Codex');
        if ([] !== $rules->allowedShell) {
            throw new AgentTemplateError("{$agent}: shell allow patterns have no Codex translation yet ('{$rules->allowedShell[0]}')");
        }
        $offered = $rules->offeredActions();
        $id = AgentTranslation::agentId($agent);
        $policy = new CodexPolicy(
            id: $id,
            writes: [] !== array_intersect(['edit', 'write'], $offered),
            shell: \in_array('shell', $offered, true),
            denied: $rules->deniedShell,
        );
        // Fail on an untranslatable glob now rather than when writing the rules.
        $policy->rulesFile();
        $steps = RuntimeSupport::steps($front);

        return new CodexAgentProfile(
            id: $id,
            description: trim((string) ($front['description'] ?? '')),
            prompt: RuntimeSupport::withStepBudget(trim($body), $steps),
            policy: $policy,
            steps: $steps,
        );
    }

    /** YOLO follow-ups: everything but FollowUpPolicy, unattended. */
    public static function yoloPolicy(): CodexPolicy
    {
        return new CodexPolicy(self::YOLO_HOME, writes: true, denied: FollowUpPolicy::DENIED_SHELL);
    }

    /** The user's own resumes: Codex's defaults, nothing denied. */
    public static function sessionPolicy(): CodexPolicy
    {
        return new CodexPolicy(self::SESSION_HOME, writes: null);
    }

    /**
     * Every home's policy keyed by home name: one per agent, then YOLO
     * follow-ups and the user's resumes.
     *
     * @param list<string> $providers
     *
     * @return array<string, CodexPolicy>
     *
     * @throws AgentTemplateError
     */
    public function policies(?string $agentsDir = null, array $providers = []): array
    {
        $policies = [];
        foreach (AgentTemplates::AGENT_NAMES as $name) {
            $policies[AgentTranslation::agentId($name)] = $this->profile($name, $agentsDir, $providers)->policy;
        }
        $policies[self::YOLO_HOME] = self::yoloPolicy();
        $policies[self::SESSION_HOME] = self::sessionPolicy();

        return $policies;
    }

    /**
     * The `/pablo-commit-and-pr` command as a Codex skill (SKILL.md): Codex
     * has no `!` context injection, so those commands become a "run these
     * first" step, and "no edits" is restated in the hard rules. Its
     * agents/openai.yaml (openaiYaml()) keeps Codex from invoking it on its
     * own (git discipline); `$pablo-commit-and-pr` still runs it.
     *
     * @throws AgentTemplateError
     */
    public function renderSkill(string $commandPath): string
    {
        [$name, $front, $body] = AgentTranslation::readCommand($commandPath);
        $frontmatter = "---\n"
            .'name: '.$name."\n"
            .'description: '.CodexPolicy::string((string) ($front['description'] ?? ''))."\n"
            ."---\n";
        $body = AgentTranslation::withContextToGather($body, 'skill');
        $body = AgentTranslation::withNoEditsRule($body, 'skill');
        $body = str_replace(
            ['User request: $ARGUMENTS', '`$ARGUMENTS`'],
            ['User request: whatever follows `$'.$name.'` in the user\'s message.', 'the user\'s request'],
            $body,
        );

        return $frontmatter.$body;
    }

    /** A command skill's agents/openai.yaml: explicit invocation only. */
    public static function openaiYaml(): string
    {
        return "policy:\n  allow_implicit_invocation: false\n";
    }
}
