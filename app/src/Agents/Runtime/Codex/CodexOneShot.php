<?php

declare(strict_types=1);

namespace Pablo\Agents\Runtime\Codex;

use Pablo\Agents\Runtime\RuntimeOneShotInterface;
use Pablo\Support\ProcessRunnerInterface;

/**
 * One `codex exec` on gpt-6-luna with the user's own login and config:
 * read-only sandbox, no approvals, nothing saved (`--ephemeral`). Only the
 * final message goes to stdout.
 */
final class CodexOneShot implements RuntimeOneShotInterface
{
    public const MODEL = 'gpt-6-luna';

    /** @return list<string> */
    public static function argv(string $instruction): array
    {
        return [
            'codex', 'exec', ...CodexRuntime::EXEC_FLAGS, '--ephemeral',
            '-m', self::MODEL, '--sandbox', 'read-only', '-c', 'approval_policy="never"',
            $instruction,
        ];
    }

    public function ask(ProcessRunnerInterface $runner, string $cwd, string $instruction, float $timeout): ?string
    {
        try {
            return $runner->run(self::argv($instruction), check: false, timeout: $timeout, cwd: $cwd);
        } catch (\Throwable) {
            // The summary is optional by contract: any runner failure means "no summary".
            return null;
        }
    }
}
