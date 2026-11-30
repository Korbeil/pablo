<?php

declare(strict_types=1);

namespace Pablo\Agents\Runtime\Codex;

use Pablo\Agents\Runtime\AgentRuntimeInterface;
use Pablo\Agents\Runtime\RuntimeAgentFilesInterface;
use Pablo\Agents\Runtime\RuntimeOneShotInterface;
use Pablo\Agents\Runtime\RuntimeSessionsInterface;
use Pablo\Agents\Runtime\RuntimeSupport;
use Pablo\Analytics\UsageHarvesterInterface;
use Pablo\Doctor\CliProbe;
use Pablo\Support\PabloPaths;
use Pablo\Support\ProcessRunnerInterface;

/**
 * OpenAI Codex CLI: `codex exec` (the TUI, `codex`, in an Orca terminal).
 *
 * Codex reads its sandbox, approvals and execpolicy rules from CODEX_HOME,
 * with no per-run deny flag, so every PABLO run gets the home of its policy
 * (CodexPolicy) under ~/.pablo/runtime/codex/homes/: one per agent, one for
 * YOLO follow-ups, one for the user's resumes. They share the user's login
 * (auth.json linked from ~/.codex) and one sessions/ directory, so a
 * follow-up resumes the analyst's thread and analytics read every run.
 *
 * Codex has no `--agent` for a top-level session: the agent's instructions
 * go in the first message (CodexAgentProfile::inlinePrompt()), with the
 * session id PABLO assigned, which CodexSessions resolves to Codex's thread.
 */
final class CodexRuntime implements AgentRuntimeInterface
{
    public const NAME = 'codex';

    /** Flags of every `codex exec`: plain output; a task worktree is a git checkout anyway. */
    public const EXEC_FLAGS = ['--color', 'never', '--skip-git-repo-check'];

    /** Claude Code model aliases, which Codex does not know. */
    private const CLAUDE_ALIASES = ['sonnet', 'opus', 'haiku'];

    private ?CodexAgentFiles $agentFiles = null;

    public function __construct(private readonly CodexAgents $agents)
    {
    }

    /** The user's Codex directory (CODEX_HOME, else ~/.codex): login and custom agents. Resolved per call. */
    public static function userConfigDir(): string
    {
        $env = getenv('CODEX_HOME');
        if (false !== $env && '' !== $env) {
            return $env;
        }

        return PabloPaths::home().'/.codex';
    }

    /** ~/.agents/skills: the user skills directory Codex reads. */
    public static function userSkillsDir(): string
    {
        return PabloPaths::home().'/.agents/skills';
    }

    /** ~/.pablo/runtime/codex: agents/, skills/, homes/ and the shared sessions/. */
    public static function defaultDir(): string
    {
        return PabloPaths::runtimeDir().'/codex';
    }

    /** The CODEX_HOME of policy $name (pablo-<agent>, pablo-yolo, pablo-session). */
    public static function homeDir(string $name): string
    {
        return self::defaultDir().'/homes/'.$name;
    }

    /** Every PABLO home's sessions/ links here. */
    public static function sessionsDir(): string
    {
        return self::defaultDir().'/sessions';
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function label(): string
    {
        return 'Codex CLI';
    }

    public function binary(): string
    {
        return 'codex';
    }

    public function defaultModel(): string
    {
        return 'gpt-6.2-sol';
    }

    public function suggestedModels(): array
    {
        return [
            $this->defaultModel() => 'balanced, for everyday agents',
            'gpt-6.2-astra' => 'most capable, slower and uses more of your plan',
            'gpt-6-luna' => 'fastest and cheapest',
        ];
    }

    public function newSessionId(): string
    {
        return RuntimeSupport::uuid();
    }

    /** `codex exec` in the agent's home, on its instructions + $prompt. */
    public function launchCommand(string $agent, string $prompt, ?string $model, ?string $sessionId = null, ?string $detachedIn = null): string
    {
        $profile = $this->agents->profile($agent);

        return RuntimeSupport::commandLine([
            ...self::envArgs($profile->id),
            'codex', 'exec', ...self::EXEC_FLAGS, ...self::modelArgs($model),
            // The prompt goes last.
            $profile->inlinePrompt($prompt, $sessionId ?? $this->newSessionId()),
        ]);
    }

    /**
     * The Codex TUI in the agent's home, starting on its instructions +
     * $prompt: the agent's sandbox and denies hold until the user changes
     * them (`/permissions`) to carry on and implement in the same session.
     */
    public function interactiveCommand(string $agent, string $prompt, ?string $model): string
    {
        $profile = $this->agents->profile($agent);

        return RuntimeSupport::commandLine([
            ...self::envArgs($profile->id),
            'codex', ...self::modelArgs($model),
            $profile->inlinePrompt($prompt, $this->newSessionId()),
        ]);
    }

    /**
     * `codex exec resume <thread>` in the YOLO home: Codex's default agent
     * (the analyst's instructions were only its first message), full disk
     * access, no approvals, FollowUpPolicy as forbidden rules. When the
     * thread cannot be found, the worktree's latest session (`--last`, the
     * command runs from the worktree).
     */
    public function followUpCommand(string $sessionId, string $prompt, ?string $model): string
    {
        $thread = (new CodexSessions())->threadOf($sessionId);

        return RuntimeSupport::commandLine([
            ...self::envArgs(CodexAgents::YOLO_HOME),
            'codex', 'exec', ...self::EXEC_FLAGS, ...self::modelArgs($model),
            'resume', $thread ?? '--last',
            $prompt,
        ]);
    }

    /** @return list<string> `env CODEX_HOME=<home>` (env: an ADE may `exec` the command) */
    private static function envArgs(string $home): array
    {
        return ['env', 'CODEX_HOME='.self::homeDir($home)];
    }

    /** @return list<string> */
    private static function modelArgs(?string $model): array
    {
        return null !== $model ? ['-m', $model] : [];
    }

    public function modelError(string $model): ?string
    {
        if (str_contains($model, '/')) {
            return \sprintf(
                "'%s' looks like an OpenCode provider/model id; agent_runtime codex takes a Codex model id such as gpt-6.2-sol",
                $model,
            );
        }
        if (\in_array($model, self::CLAUDE_ALIASES, true) || str_starts_with($model, 'claude-')) {
            return \sprintf("'%s' is a Claude model; agent_runtime codex runs OpenAI models such as gpt-6.2-sol", $model);
        }

        return null;
    }

    public function sessions(): RuntimeSessionsInterface
    {
        return new CodexSessions();
    }

    public function agentFiles(): RuntimeAgentFilesInterface
    {
        return $this->agentFiles ??= new CodexAgentFiles($this->agents);
    }

    public function usage(ProcessRunnerInterface $runner): UsageHarvesterInterface
    {
        return new CodexUsage();
    }

    public function oneShot(): RuntimeOneShotInterface
    {
        return new CodexOneShot();
    }

    public function probe(): CliProbe
    {
        return new CliProbe(
            cli: 'codex',
            argv: ['codex', 'login', 'status'],
            hint: 'run: codex login',
            installCommands: [
                'Darwin' => 'npm install -g @openai/codex',
                'Linux' => 'npm install -g @openai/codex',
            ],
            docsUrl: 'https://developers.openai.com/codex/cli',
        );
    }
}
