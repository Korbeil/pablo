<?php

declare(strict_types=1);

namespace Pablo\Command\Task;

use Pablo\Agents\AgentLauncherInterface;
use Pablo\Command\Command;
use Pablo\Config\Config;
use Pablo\Store\Store;
use Pablo\Task\TaskIssueAttacher;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Link an issue of the project's tracker to an existing task. Only the task
 * record changes: branch, worktree, state and prompt stay, no agent runs.
 */
#[AsCommand(name: 'task:attach-issue', description: 'attach an issue to a task (by default the cwd\'s)')]
final class AttachIssueCommand extends Command
{
    use TargetsTask;

    public function __construct(
        private readonly TaskIssueAttacher $attacher,
        protected readonly Store $store,
        protected readonly Config $projectsLoader,
        protected readonly AgentLauncherInterface $agents,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('issue', InputArgument::REQUIRED, 'issue URL, Jira/Linear key (WK-45), or GitHub/GitLab/Gitea number (45)')
            ->addOption('replace', null, InputOption::VALUE_NONE, 'replace the issue the task already has');
        $this->addTaskTarget();
    }

    protected function doExecute(InputInterface $input, OutputInterface $output): int
    {
        $ctx = $this->resolveTargetCtx($input);
        $result = $this->attacher->attach($ctx, (string) $input->getArgument('issue'), (bool) $input->getOption('replace'));

        $task = $result->task;
        $issue = $result->issue;
        if ($result->unchanged) {
            $output->writeln("{$task->branch}: issue {$issue->key} is already attached");

            return self::SUCCESS;
        }
        $replaced = null !== $result->previous ? " (replacing {$result->previous->key})" : '';
        $output->writeln("{$task->branch}: attached issue {$issue->key} — {$issue->title}{$replaced}");

        return self::SUCCESS;
    }
}
