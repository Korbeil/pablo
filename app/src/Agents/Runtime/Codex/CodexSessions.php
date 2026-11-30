<?php

declare(strict_types=1);

namespace Pablo\Agents\Runtime\Codex;

use Pablo\Agents\Runtime\RuntimeSessionsInterface;
use Pablo\Agents\Runtime\RuntimeSupport;
use Pablo\Support\Json;

/**
 * Codex picks its own thread ids, so PABLO records the UUID it assigned
 * (`codex:<uuid>`), which its launches write into the first message
 * (CodexAgentProfile::SESSION_MARKER), and finds the thread back from the
 * rollouts in the shared sessions directory (threadOf()) when it needs one:
 * to resume it, or to continue it in a YOLO follow-up.
 */
final class CodexSessions implements RuntimeSessionsInterface
{
    public const PREFIX = 'codex:';

    /** Newest rollouts searched for a marker. */
    private const MAX_ROLLOUTS = 400;

    /** Lines read per rollout before giving up on finding its first user message. */
    private const MAX_LINES = 200;

    /** @param string|null $sessionsDir override of CodexRuntime::sessionsDir() (tests) */
    public function __construct(private readonly ?string $sessionsDir = null)
    {
    }

    public function handle(string $sessionId): string
    {
        return self::PREFIX.$sessionId;
    }

    public function owns(string $handle): bool
    {
        return str_starts_with($handle, self::PREFIX);
    }

    /**
     * `codex resume <thread>` from the user's resume home (their login, no
     * PABLO policy); the session picker when the thread is not found.
     */
    public function resumeCommand(string $handle): string
    {
        $id = $this->owns($handle) ? substr($handle, \strlen(self::PREFIX)) : $handle;
        $thread = $this->threadOf($id);
        $argv = ['env', 'CODEX_HOME='.CodexRuntime::homeDir(CodexAgents::SESSION_HOME), 'codex', 'resume'];

        return RuntimeSupport::commandLine([...$argv, ...(null !== $thread ? [$thread] : ['--all'])]);
    }

    /**
     * The Codex thread whose first message carries PABLO session $sessionId,
     * newest rollouts first; null when none does (yet). Never throws.
     */
    public function threadOf(string $sessionId): ?string
    {
        $dir = $this->sessionsDir ?? CodexRuntime::sessionsDir();
        $paths = glob($dir.'/*/*/*/rollout-*.jsonl') ?: [];
        if ([] === $paths) {
            return null;
        }
        // Rollout names start with their creation time: newest first.
        usort($paths, static fn (string $a, string $b): int => strcmp(basename($b), basename($a)));
        foreach (\array_slice($paths, 0, self::MAX_ROLLOUTS) as $path) {
            $head = self::head($path);
            if (null !== $head && $head['sessionId'] === $sessionId) {
                return $head['thread'];
            }
        }

        return null;
    }

    /**
     * A rollout's thread id, working directory, start time and first user
     * message (with the PABLO session id it carries), or null when it has
     * none of them.
     *
     * @return array{thread: string, cwd: ?string, timestamp: ?string, message: string, sessionId: ?string}|null
     */
    public static function head(string $path): ?array
    {
        $handle = @fopen($path, 'r'); // best-effort: a vanished rollout is skipped
        if (false === $handle) {
            return null;
        }
        $thread = null;
        $cwd = null;
        $timestamp = null;
        $message = null;
        try {
            for ($i = 0; $i < self::MAX_LINES && null === $message && false !== ($line = fgets($handle)); ++$i) {
                $item = Json::tryDecodeArray($line);
                if (null === $item) {
                    continue;
                }
                $payload = \is_array($item['payload'] ?? null) ? $item['payload'] : [];
                $type = $item['type'] ?? null;
                if ('session_meta' === $type) {
                    $thread ??= \is_string($payload['id'] ?? null) ? $payload['id'] : null;
                    $cwd ??= \is_string($payload['cwd'] ?? null) ? $payload['cwd'] : null;
                    $timestamp ??= \is_string($payload['timestamp'] ?? null) ? $payload['timestamp'] : ($item['timestamp'] ?? null);
                    continue;
                }
                $message = self::userText($type, $payload);
            }
        } finally {
            fclose($handle);
        }
        if (null === $thread) {
            return null;
        }
        $message ??= '';

        return [
            'thread' => $thread,
            'cwd' => $cwd,
            'timestamp' => \is_string($timestamp) ? $timestamp : null,
            'message' => $message,
            'sessionId' => CodexAgentProfile::sessionIdOf($message),
        ];
    }

    /**
     * The text of a user message record — not the environment context Codex
     * sends as one — or null.
     *
     * @param array<mixed> $payload
     */
    private static function userText(mixed $type, array $payload): ?string
    {
        if ('event_msg' === $type && 'user_message' === ($payload['type'] ?? null) && \is_string($payload['message'] ?? null)) {
            return $payload['message'];
        }
        if ('response_item' !== $type || 'message' !== ($payload['type'] ?? null) || 'user' !== ($payload['role'] ?? null)) {
            return null;
        }
        $text = '';
        foreach (\is_array($payload['content'] ?? null) ? $payload['content'] : [] as $part) {
            if (\is_array($part) && \is_string($part['text'] ?? null)) {
                $text .= $part['text'];
            }
        }
        $trimmed = ltrim($text);

        return '' === $trimmed || str_starts_with($trimmed, '<environment_context>') ? null : $text;
    }
}
