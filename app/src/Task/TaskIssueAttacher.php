<?php

declare(strict_types=1);

namespace Pablo\Task;

use Pablo\Config\ProjectConfig;
use Pablo\Domain\DisplayCache;
use Pablo\Domain\Issue;
use Pablo\Provider\Tracker\Provider;
use Pablo\Provider\Tracker\ProviderRegistryInterface;
use Pablo\StateMachine\TaskCtx;
use Pablo\Support\PabloError;

/**
 * The core of `pablo task:attach-issue`: link an issue of the project's
 * tracker to an existing task (a prompt task, an adopted worktree, or a task
 * whose issue was wrong).
 *
 * A pure record write, like TaskAttacher: the branch, the worktree, the
 * state and the prompt stay as they are, no agent is launched. The tracker
 * is only read (the issue's title and URL), never written.
 */
final class TaskIssueAttacher
{
    public function __construct(
        private readonly ProviderRegistryInterface $providers,
    ) {
    }

    /**
     * @param string $text    an issue URL, a Jira/Linear key (WK-45), or a
     *                        GitHub/GitLab/Gitea issue number (45 or #45)
     * @param bool   $replace allow replacing an issue the task already has
     */
    public function attach(TaskCtx $ctx, string $text, bool $replace = false): AttachIssueResult
    {
        $cfg = $ctx->cfg;
        if (null === $cfg->tracker) {
            throw new PabloError("project '{$cfg->name}' has no issue tracker (issue_tracker.provider: none): there is no issue to attach");
        }
        $provider = $this->providers->get($cfg->tracker->provider);
        $issue = $provider->getIssue($this->ref(trim($text), $cfg, $provider), $cfg);

        $store = $ctx->store;
        $lock = $store->taskLock($ctx->task->project, $ctx->task->branch);
        try {
            // Re-read under the lock: the poller may have saved it meanwhile.
            $task = $store->get($ctx->task->project, $ctx->task->branch) ?? $ctx->task;
            $previous = $task->issue;
            if (null !== $previous && $previous->key === $issue->key) {
                return new AttachIssueResult($task, $issue, $previous, unchanged: true);
            }
            if (null !== $previous && !$replace) {
                throw new PabloError("task {$task->project}/{$task->branch} already has issue {$previous->key} — pass --replace to swap it for {$issue->key}");
            }
            foreach ($store->allTasks($task->project) as $other) {
                if ($other->branch !== $task->branch && $other->issue?->key === $issue->key) {
                    throw new PabloError("issue {$issue->key} is already attached to task {$other->project}/{$other->branch}");
                }
            }

            $task->issue = $issue;
            // The cached tracker status was the previous issue's (or none):
            // drop it, the listing fetches it live until the next poll.
            $cache = $task->displayCache;
            $task->displayCache = new DisplayCache(
                trackerStatus: null,
                prState: $cache->prState,
                agentCount: $cache->agentCount,
                agentActivity: $cache->agentActivity,
                at: $cache->at,
            );
            $store->save($task);
        } finally {
            $lock->release();
        }

        $ghIssue = 'github' === $cfg->tracker->provider ? $issue->key : null;
        $ctx->agents->setWorktreeDisplayName($task->worktreePath, $issue->key, $ghIssue);

        return new AttachIssueResult($task, $issue, $previous);
    }

    /**
     * The provider-specific reference of $text, restricted to the task's own
     * project: a URL must match its tracker, a key its project key.
     */
    private function ref(string $text, ProjectConfig $cfg, Provider $provider): string
    {
        $tracker = $cfg->requireTracker();
        if (str_starts_with($text, 'http://') || str_starts_with($text, 'https://')) {
            return $provider->matchUrl($text, $cfg)
                ?? throw new PabloError("{$text} is not an issue of project '{$cfg->name}' ({$tracker->provider} tracker)");
        }

        if (\in_array($tracker->provider, ['github', 'gitlab', 'gitea'], true)) {
            if (1 === preg_match('/^#?(\d+)$/', $text, $m)) {
                return $m[1];
            }

            throw new PabloError("'{$text}' is not a {$tracker->provider} issue: give its URL or its number (e.g. 45 or #45)");
        }

        if (1 === preg_match('/^([A-Za-z][A-Za-z0-9]*)-(\d+)$/', $text, $m)
            && strtoupper($m[1]) === strtoupper($tracker->projectKey)) {
            return strtoupper($text);
        }

        throw new PabloError("'{$text}' is not a {$tracker->provider} issue of project '{$cfg->name}': give its URL or its key (e.g. {$tracker->projectKey}-45)");
    }
}
