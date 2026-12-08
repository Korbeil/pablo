<?php

declare(strict_types=1);

namespace Pablo\Command\Report;

use Pablo\Command\Command;
use Pablo\Command\FormatsOutput;
use Pablo\Command\UsesProjects;
use Pablo\Config\Config;
use Pablo\Store\Store;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'project:list', description: 'list configured projects')]
final class ProjectsCommand extends Command
{
    use FormatsOutput;
    use UsesProjects;

    public function __construct(
        protected readonly Store $store,
        protected readonly Config $projectsLoader,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addFormatOption();
    }

    protected function doExecute(InputInterface $input, OutputInterface $output): int
    {
        $json = $this->wantsJson($input);
        $projects = $this->projects();
        $this->warnProjectErrors($output);
        ksort($projects);
        if ($json) {
            $list = [];
            foreach ($projects as $name => $cfg) {
                $list[] = [
                    'name' => $name,
                    'type' => $cfg->type,
                    'provider' => $cfg->tracker->provider ?? Config::NO_TRACKER,
                    'project_key' => $cfg->tracker?->projectKey,
                    'repo_path' => $cfg->repo->path,
                    'primary_branch' => $cfg->repo->primaryBranch,
                    'worktrees_root' => $cfg->repo->worktreesRoot,
                ];
            }
            $this->writeJson($output, ['projects' => $list]);

            return self::SUCCESS;
        }
        foreach ($projects as $name => $cfg) {
            $output->writeln("{$name}\t{$cfg->type}\t".($cfg->tracker->provider ?? Config::NO_TRACKER)."\t{$cfg->repo->path}");
        }

        return self::SUCCESS;
    }
}
