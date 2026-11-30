<?php

declare(strict_types=1);

namespace Pablo\Agents\Runtime\Codex;

/**
 * One PABLO agent translated to Codex CLI: the policy of its own CODEX_HOME,
 * the first message PABLO's launches send, and its custom agent file
 * (`pablo-<agent>.toml`, linked into ~/.codex/agents so the user can also
 * spawn it as a subagent in their own sessions).
 *
 * Codex cannot start a session as a custom agent (they are subagents only),
 * so PABLO's launches send the agent's instructions in the first message, as
 * for Copilot, with a marker carrying the session id PABLO assigned: Codex
 * picks its own thread ids, and CodexSessions finds the thread back by it.
 */
final readonly class CodexAgentProfile
{
    /** Separates the agent's instructions from the task in inlinePrompt(). */
    public const TASK_HEADING = "# Your task (PABLO)\n\n";

    /** Prefix of the line carrying the PABLO session id in the first message. */
    public const SESSION_MARKER = 'PABLO session: ';

    public function __construct(
        public string $id,
        public string $description,
        public string $prompt,
        public CodexPolicy $policy,
        public ?int $steps,
    ) {
    }

    /**
     * The custom agent file. Codex runs a subagent under its parent's
     * sandbox and approvals: the policy below only holds for PABLO's own
     * launches, so the instructions say what the agent may not do.
     */
    public function definition(): string
    {
        $toml = CodexPolicy::HEADER."\n"
            .'name = '.CodexPolicy::string($this->id)."\n"
            .'description = '.CodexPolicy::string($this->description)."\n"
            .'developer_instructions = '.CodexPolicy::string($this->prompt)."\n";
        if (!$this->policy->shell) {
            $toml .= "\n[features]\nshell_tool = false\n";
        }

        return $toml;
    }

    /**
     * The first message of a PABLO launch: the agent's instructions and the
     * session marker, then $task under TASK_HEADING (what usage fingerprints).
     */
    public function inlinePrompt(string $task, string $sessionId): string
    {
        return "You are PABLO's {$this->id} agent".('' !== $this->description ? ': '.$this->description : '.')."\n"
            ."Follow these instructions for this session.\n"
            .self::SESSION_MARKER.$sessionId."\n\n"
            .$this->prompt."\n\n"
            .self::TASK_HEADING.$task;
    }

    /**
     * The task inside a first message built by inlinePrompt(), or the whole
     * message when it is not one.
     */
    public static function taskOf(string $message): string
    {
        $at = strpos($message, "\n\n".self::TASK_HEADING);

        return false === $at ? $message : substr($message, $at + \strlen("\n\n".self::TASK_HEADING));
    }

    /** The PABLO session id a first message carries, or null. */
    public static function sessionIdOf(string $message): ?string
    {
        // Only the instructions' head: never a marker quoted in the task.
        $end = strpos($message, "\n\n".self::TASK_HEADING);
        $head = substr($message, 0, min(4096, false === $end ? \strlen($message) : $end));

        return 1 === preg_match('/^'.preg_quote(self::SESSION_MARKER, '/').'(\S+)$/m', $head, $m) ? $m[1] : null;
    }
}
