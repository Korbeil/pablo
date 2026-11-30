<?php

declare(strict_types=1);

namespace Pablo\Tests\Agents\Runtime\Codex;

/**
 * Codex rollouts shaped like what codex-cli 0.172 writes under
 * sessions/YYYY/MM/DD/rollout-<time>-<thread>.jsonl: session_meta, the
 * environment context sent as a user message, then the first real user
 * message, turn contexts and cumulative token counts.
 */
final class CodexRollouts
{
    /**
     * @param list<array{int, int, int}> $tokenCounts cumulative [input, cached, output] per token_count event
     */
    public static function write(string $sessionsDir, string $thread, string $prompt, string $startedAt, string $cwd, array $tokenCounts = [[1500, 500, 80], [4000, 1000, 250]], string $model = 'gpt-6.2-sol'): string
    {
        $start = new \DateTimeImmutable($startedAt);
        $at = static fn (int $s): string => $start->modify("+{$s} seconds")->format('Y-m-d\TH:i:s.v\Z');
        $rows = [
            ['timestamp' => $at(0), 'type' => 'session_meta', 'payload' => ['session_id' => $thread, 'id' => $thread, 'timestamp' => $at(0), 'cwd' => $cwd]],
            ['timestamp' => $at(0), 'type' => 'event_msg', 'payload' => ['type' => 'task_started']],
            ['timestamp' => $at(0), 'type' => 'response_item', 'payload' => ['type' => 'message', 'role' => 'developer', 'content' => [['type' => 'input_text', 'text' => 'You are Codex.']]]],
            ['timestamp' => $at(0), 'type' => 'response_item', 'payload' => ['type' => 'message', 'role' => 'user', 'content' => [['type' => 'input_text', 'text' => "<environment_context>\n  <cwd>{$cwd}</cwd>\n</environment_context>"]]]],
            ['timestamp' => $at(0), 'type' => 'turn_context', 'payload' => ['cwd' => $cwd, 'model' => $model, 'approval_policy' => 'never']],
            ['timestamp' => $at(1), 'type' => 'response_item', 'payload' => ['type' => 'message', 'role' => 'user', 'content' => [['type' => 'input_text', 'text' => $prompt]]]],
            'not json',
        ];
        foreach ($tokenCounts as $i => [$input, $cached, $output]) {
            $rows[] = ['timestamp' => $at(10 * ($i + 1)), 'type' => 'event_msg', 'payload' => ['type' => 'token_count', 'info' => [
                'total_token_usage' => ['input_tokens' => $input, 'cached_input_tokens' => $cached, 'cache_write_input_tokens' => 0, 'output_tokens' => $output, 'reasoning_output_tokens' => 20, 'total_tokens' => $input + $output],
                'last_token_usage' => ['input_tokens' => 1, 'cached_input_tokens' => 0, 'output_tokens' => 1, 'reasoning_output_tokens' => 0, 'total_tokens' => 2],
            ]]];
        }
        $dir = $sessionsDir.'/'.$start->format('Y/m/d');
        if (!is_dir($dir)) {
            mkdir($dir, 0o777, true);
        }
        $path = $dir.'/rollout-'.$start->format('Y-m-d\TH-i-s').'-'.$thread.'.jsonl';
        file_put_contents($path, implode("\n", array_map(static fn (mixed $r): string => \is_string($r) ? $r : (string) json_encode($r), $rows))."\n");

        return $path;
    }
}
