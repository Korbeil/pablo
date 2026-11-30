<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="site/assets/logo-light.svg">
    <img src="site/assets/logo.svg" alt="PABLO" width="300">
  </picture>
</p>

<p align="center"><i>Personal Assistant for Boring Logic &amp; Operations</i></p>

<p align="center">
  PABLO watches your pull requests and launches the right AI agent, in the right worktree, when something needs doing.
</p>

<p align="center">
  <a href="https://getpablo.dev/"><b>Website</b></a> ·
  <a href="https://getpablo.dev/docs/"><b>Documentation</b></a> ·
  <a href="https://getpablo.dev/docs/quickstart/"><b>Quickstart</b></a>
</p>

<p align="center">
  <img src="site/assets/dashboard.png" alt="The PABLO dashboard: tasks with their state, pull request, CI and agent activity">
</p>

## Quickstart

```bash
curl -fsSL https://getpablo.dev/installer | bash   # interactive: pablo on your PATH, scheduler + dashboard running

cd ~/path/to/your/repository
pablo project:new                  # a short wizard
pablo task:start <issue-url>       # branch + worktree + an agent writing the plan
```

Then watch your tasks on http://127.0.0.1:8321 or with `pablo task:list`.

**You need:**

- Linux or macOS;
- git;
- the CLI of your forge, logged in: [`gh`](https://cli.github.com/) for GitHub (`gh auth login`), [`glab`](https://gitlab.com/gitlab-org/cli) for GitLab (`glab auth login`), [`gt`](https://gitea.com/gitea/cli) for Gitea (`gt auth login`);
- curl, and `sha256sum` or `shasum`, to download and verify PABLO;
- a runtime, the agent CLI: [OpenCode](https://opencode.ai) (default), [Claude Code](https://code.claude.com/docs), [GitHub Copilot CLI](https://docs.github.com/en/copilot/how-tos/copilot-cli) or [Codex CLI](https://developers.openai.com/codex/cli) (both experimental);
- an agent environment (ADE), where agents run: [Orca](https://www.onorca.dev/) (default), [OpenChamber](https://openchamber.dev/) (OpenCode only), or none (headless: agents run in the background).

PABLO itself is a single binary: no PHP needed.
Using Jira or Linear (experimental), or want the details, such as setting your model? Read the [Quickstart](https://getpablo.dev/docs/quickstart/) and the [installation guide](https://getpablo.dev/docs/installation/).

## What PABLO never does

Agents propose; you decide. PABLO writes no code of its own: only the rebase conflict resolver agent edits files, to replay your branch. It never touches your issue tracker (GitHub Issues, GitLab and Gitea issues, Jira, Linear stay read-only), never merges or closes a pull request (or GitLab merge request), and never comments or reviews. It never writes a commit of its own: commits happen only when you run `/pablo-commit-and-pr`, which also pushes. It pushes otherwise only with sync's `sync.auto_apply` (off by default), which rebases (or merges, per `sync.strategy`) a clean worktree onto its base branch and pushes with `--force-with-lease`, never plain `--force`, and when the conflict resolver pushes its replay of such a rebase the same way. The one opt-in exception is [YOLO mode](https://getpablo.dev/docs/yolo/) (off by default, per project or per task): after each plan, your runtime's build agent implements it and PABLO runs `/pablo-commit-and-pr` for you. The full list: [What PABLO may change](https://getpablo.dev/docs/safety/).

## Learn more

- [Documentation](https://getpablo.dev/docs/): configuration, states, agents, dashboard, troubleshooting;
- [Contributing](https://getpablo.dev/docs/development/): run it from a checkout, tests and QA;
- [Licence](LICENSE).
