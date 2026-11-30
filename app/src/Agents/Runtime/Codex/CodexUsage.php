<?php

declare(strict_types=1);

namespace Pablo\Agents\Runtime\Codex;

use Pablo\Agents\Runtime\UsageWindow;
use Pablo\Analytics\PromptFingerprint;
use Pablo\Analytics\UsageHarvesterInterface;
use Pablo\Analytics\UsageSnapshot;
use Pablo\Domain\Time;
use Pablo\Support\Json;
use Pablo\Support\Numbers;

/**
 * Harvests token usage for one Codex CLI run from its rollout.
 *
 * Every PABLO home writes its threads to the shared
 * ~/.pablo/runtime/codex/sessions/YYYY/MM/DD/rollout-<time>-<thread>.jsonl.
 * Candidates are the rollouts touched since the launch (minus a small grace)
 * whose `session_meta` is not older than that and whose working directory is
 * the worktree. With a prompt fingerprint, the one whose first user message
 * hashes to it is the run ("exact"); without one, every candidate is merged
 * ("window"). Nothing matched means nothing is recorded, never a guess.
 *
 * Tokens come from the latest `token_count` event's
 * `info.total_token_usage`, which is cumulative over the thread: a YOLO
 * follow-up resuming it is counted with it. The rollout format is not a
 * documented interface, so every field is read defensively. Cost is recorded
 * as 0: a ChatGPT plan bills usage limits, not a per-run price.
 */
final class CodexUsage implements UsageHarvesterInterface
{
    private const MAX_SESSIONS = 8;

    public function __construct(
        private readonly Time $time = new Time(),
        private readonly ?string $sessionsDir = null,
    ) {
    }

    public function harvest(string $worktree, string $launchedAt, ?string $fingerprint): ?UsageSnapshot
    {
        try {
            $worktree = rtrim($worktree, '/');
            $candidates = UsageWindow::candidates(
                glob(($this->sessionsDir ?? CodexRuntime::sessionsDir()).'/*/*/*/rollout-*.jsonl') ?: [],
                UsageWindow::startS($this->time, $launchedAt),
                fn (string $path): ?array => null !== ($session = $this->read($path))
                    && rtrim($session['cwd'], '/') === $worktree ? $session : null,
            );
            if ([] === $candidates) {
                return null;
            }
            $exact = UsageWindow::exact($candidates, $fingerprint);
            if (null !== $exact) {
                return self::snapshot([$exact], 'exact');
            }

            return self::snapshot(\array_slice($candidates, 0, self::MAX_SESSIONS), 'window');
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return array{session: string, startedS: int, cwd: string, fingerprint: string, usage: array<string, mixed>, models: list<string>, firstMs: int, lastMs: int}|null
     */
    private function read(string $path): ?array
    {
        $head = CodexSessions::head($path);
        if (null === $head || null === $head['cwd']) {
            return null;
        }
        $handle = @fopen($path, 'r'); // best-effort: a vanished rollout is skipped
        if (false === $handle) {
            return null;
        }
        $usage = [];
        $models = [];
        $firstMs = 0;
        $lastMs = 0;
        try {
            while (false !== ($line = fgets($handle))) {
                $item = Json::tryDecodeArray($line);
                if (null === $item) {
                    continue;
                }
                $tsMs = UsageWindow::timestampMs($this->time, $item['timestamp'] ?? null);
                if ($tsMs > 0) {
                    $firstMs = 0 === $firstMs ? $tsMs : min($firstMs, $tsMs);
                    $lastMs = max($lastMs, $tsMs);
                }
                $payload = \is_array($item['payload'] ?? null) ? $item['payload'] : [];
                $type = $item['type'] ?? null;
                if ('turn_context' === $type && \is_string($payload['model'] ?? null) && '' !== $payload['model']) {
                    $models[$payload['model']] = true;
                }
                if ('event_msg' === $type && 'token_count' === ($payload['type'] ?? null)
                    && \is_array($payload['info']['total_token_usage'] ?? null)) {
                    $usage = $payload['info']['total_token_usage'];
                }
            }
        } finally {
            fclose($handle);
        }
        $startMs = null !== $head['timestamp'] ? UsageWindow::timestampMs($this->time, $head['timestamp']) : $firstMs;
        if (0 === $startMs) {
            return null;
        }
        ksort($models);

        return [
            'session' => $head['thread'],
            'startedS' => intdiv($startMs, 1000),
            'cwd' => $head['cwd'],
            // PABLO's launches put the agent's instructions first.
            'fingerprint' => '' !== $head['message'] ? PromptFingerprint::of(CodexAgentProfile::taskOf($head['message'])) : '',
            'usage' => $usage,
            'models' => array_map(strval(...), array_keys($models)),
            'firstMs' => $firstMs,
            'lastMs' => $lastMs,
        ];
    }

    /**
     * @param list<array{session: string, startedS: int, cwd: string, fingerprint: string, usage: array<string, mixed>, models: list<string>, firstMs: int, lastMs: int}> $sessions
     */
    private static function snapshot(array $sessions, string $quality): UsageSnapshot
    {
        $input = $output = $cacheRead = $cacheWrite = 0;
        $models = [];
        $ids = [];
        $firstMs = 0;
        $lastMs = 0;
        foreach ($sessions as $session) {
            $ids[] = $session['session'];
            $usage = $session['usage'];
            $read = Numbers::int($usage['cached_input_tokens'] ?? null);
            $write = Numbers::int($usage['cache_write_input_tokens'] ?? null);
            // input_tokens includes the cached ones.
            $input += max(0, Numbers::int($usage['input_tokens'] ?? null) - $read - $write);
            $output += Numbers::int($usage['output_tokens'] ?? null);
            $cacheRead += $read;
            $cacheWrite += $write;
            foreach ($session['models'] as $model) {
                $models[$model] = true;
            }
            if ($session['firstMs'] > 0) {
                $firstMs = 0 === $firstMs ? $session['firstMs'] : min($firstMs, $session['firstMs']);
            }
            $lastMs = max($lastMs, $session['lastMs']);
        }
        ksort($models);

        return new UsageSnapshot(
            input: $input,
            output: $output,
            // Reasoning tokens are already part of output_tokens.
            reasoning: 0,
            cacheRead: $cacheRead,
            cacheWrite: $cacheWrite,
            totalTokens: $input + $output + $cacheRead + $cacheWrite,
            cost: 0.0,
            models: array_map(strval(...), array_keys($models)),
            sessionId: implode(',', $ids),
            spanMs: $firstMs > 0 && $lastMs > $firstMs ? $lastMs - $firstMs : null,
            quality: $quality,
        );
    }
}
