<?php

declare(strict_types=1);

namespace Pablo\Task;

use Pablo\Domain\Issue;
use Pablo\Domain\Task;

/**
 * What TaskIssueAttacher did: the task, the issue now attached, the one it
 * replaced (if any), and whether the task already had that very issue.
 */
final readonly class AttachIssueResult
{
    public function __construct(
        public Task $task,
        public Issue $issue,
        public ?Issue $previous = null,
        public bool $unchanged = false,
    ) {
    }
}
