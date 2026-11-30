# AGENTS.md

Guidance for agents working in this repository.

## What this is

PABLO is an AI task orchestrator: a small PHP engine (a standalone Symfony
Console application, Composer package `pablo`) plus OpenCode agents/commands,
and a background scheduler (systemd on Linux, launchd on macOS). Not a
standalone product. Users install it as a **single static binary** (Box phar +
static-php-cli `micro.sfx`, no PHP needed — see "Standalone binary" below);
contributors run `php app/bin/pablo` from the checkout.

**The documentation website is the source of truth for behavior** — its
pages live in `site/content/*.html` (published at
https://getpablo.dev/docs/); read the relevant page before
non-trivial changes, and update it in the same change when behaviour
moves. There is no other documentation in the repo: `README.md` is a
short pointer for GitHub visitors (install one-liner, first commands,
requirements, the "never does" safety summary, links to the website) —
keep it consistent with the website, never let it grow into docs — and
there is no `docs/` folder.

**Philosophy:** PABLO agents are read-only and analysis-first. PABLO never
writes/modifies application code, never resolves merge conflicts
deterministically — sync aborts cleanly and hands off to the auto-launched
`rebase-conflict-resolver` agent, the single deliberate exception to the
read-only rule — and never mutates issue trackers (Jira/GitHub Issues/
Linear stay read-only). It does
perform git/PR-metadata ops (branches, worktrees, rebase,
force-with-lease push, draft PR toggling, worktree deletion, checkout +
`reset --hard` of a *clean, not-ahead* primary checkout onto its remote
primary branch), but only per the explicit rules in `site/content/safety.html`
("What PABLO may change"). **YOLO mode** (`yolo.enabled` per project, or
`Task::$yolo` per task; off by default — `site/content/yolo.html`) is the
user's opt-in to let PABLO act in their place: after a state analyst's plan,
`src/Yolo/YoloPipeline` continues the analyst's session with the runtime's
own build agent (`yolo-implement`, `AgentRuntimeInterface::followUpCommand()`,
`FollowUpPolicy` denies), then with `/pablo-commit-and-pr`'s own body
(`yolo-commit`), each step started by the previous run's watcher (or the
poller's sweep). The PABLO agents themselves stay read-only and gain no
YOLO variant: don't add one.

**Git discipline:** agents never `git commit` or `git push` on their own
initiative — not even when executing a plan that was decided, and not
even as the final step of requested work. The only legitimate triggers
are an explicit user demand made in the session for that specific
commit/push, or the deliberate invocation of `/pablo-commit-and-pr`
(the sole sanctioned path for task commits). Deliver work as an
uncommitted working tree, say so, and let the user commit/push. The
`rebase-conflict-resolver` is the single deliberate exception: it may
only perform the git writes its own task mandates (replay + push per its
Push rule), never new commits of its own. A task in YOLO mode counts as the
user's deliberate invocation of `/pablo-commit-and-pr` after each plan
(the `yolo-commit` run); its `yolo-implement` run still never commits.

## Commands

The application lives in `app/` (Composer package `pablo`). Tooling runs from
the repo root via the global **Castor** binary + remote `castor-php/php-qa`.

```bash
castor qa:test                              # PHPUnit suite (app/), in parallel (paratest)
castor qa:test --serial                     # same, in one process (plain phpunit)
castor qa:phpstan                           # static analysis, level 8 (app/src)
castor qa:phpstan --generate-baseline       # writes app/phpstan-baseline.neon: never commit one (see below)
castor qa:cs-fixer                          # php-cs-fixer (@Symfony + @Symfony:risky)
castor qa:cs:check                          # same as cs-fixer but --dry-run (CI)
castor qa:twig-cs-fixer                     # twig-cs-fixer (app/templates)
castor site:build                           # build the website into _site/ (fails on a broken page: link)
castor site:serve                           # build + preview it on http://127.0.0.1:8000
(cd app && composer test)                   # same as castor qa:test (composer test:serial = --serial)
(cd app && vendor/bin/phpunit tests/StateMachine/StateMachineTest.php)  # one file, plain phpunit
castor build:binary [--micro=<micro.sfx> --spc=<spc>]  # dist/pablo.phar (+ dist/pablo, the static binary)
castor release:create [--no-latest]         # release main's last commit (named YYYYMMDD, then YYYYMMDD.1, .2… same day)
                                            # via binary.yml (workflow_dispatch release=true)
castor release:list [--limit=10]            # last releases + binary downloads per OS (minus CI's own)
php app/bin/pablo --help                    # engine subcommands, from the checkout
php app/bin/pablo web                       # dashboard on 127.0.0.1:8321 (php -S, see Pablo\Web\PhpServer)
php app/bin/console cache:clear             # framework CLI: cache:clear, lint:twig, debug:router,
                                            # importmap:*, ux:icons:import
php app/bin/pablo system:install            # install/update for this user (shim from a checkout,
                                            # the binary itself when run from it); takes
                                            # --runtime/--backend/--without-web
php app/bin/pablo system:uninstall          # remove services, links, command, PATH block
pablo update [<release>] [--check] [--rollback]  # binary only (a named release may be older): system:update (src/Update/) — latest release via
                                            # curl, sha256-checked, run once (must report `pablo <release>`),
                                            # renamed over the binary under the dispatch lock, then the new
                                            # binary runs system:install (--without-web kept); the replaced
                                            # binary stays as `<binary>.previous` (put back automatically if
                                            # that install fails; --rollback swaps it back by hand)
# site/installer = the interactive `curl -fsSL https://getpablo.dev/installer | bash`
# script (detect runtimes + ADEs, download pablo-<os>-<arch> from the latest
# GitHub Release, verify sha256sums.txt, install ~/.local/bin/pablo, then hand
# over to `pablo system:install`; migrates a clone install's php shim);
# tests: app/tests/Install/ (castor qa:test)
journalctl --user -u pablo-dispatch.service -f  # dispatcher logs (Linux)
```

Code style is enforced by php-cs-fixer (`app/.php-cs-fixer.php`) and PHPStan
at **level 8** (`app/phpstan.neon`), both over `src`, `tests`, `config` and
`public` — raise it further by fixing reported errors, never by ignoring or
baseline-suppressing them. Run both via `castor qa:*` before non-trivial
changes. `qa:cs-fixer` / `qa:cs:check` pass no paths: the Finder in
`app/.php-cs-fixer.php` is the only list of covered paths, so a new top-level
directory is added there (and nowhere in `castor.php`).

## Architecture

The application lives under `app/`; namespaces mirror folders
(`Pablo\ => src/`, i.e. `app/src`). Paths below are relative to `app/`
unless noted.

**One kernel, three entry points.** `src/App/Kernel.php` is a
FrameworkBundle `MicroKernelTrait` kernel (project dir = `app/`) serving
`bin/pablo` (the user-facing CLI), `bin/console` (framework maintenance) and
the dashboard (`pablo web`: `php -S` on `public/index.php`, see
`src/Web/PhpServer.php`). From a
checkout the container is cached in `var/cache/<env>` and `PABLO_ENV`
defaults to `dev` — **not** `prod`, where the container cache is never
checked for freshness and a `git pull` would leave a stale container forever.
From the binary (`PabloPaths::isPhar()`), the phar is read-only: the
container goes to `~/.pablo/cache/container/<version>/<env>-<hash of the
binary path+mtime>`, logs to `~/.pablo/logs`, and `PABLO_ENV` defaults to
`prod` (safe: the dir is versioned). HOME is read at runtime and only
through `PabloPaths::home()` (a `PabloError` when unset, never a guess), and
`PabloPaths::expandTilde()` is the one `~`/`~/` expansion (config paths
included); the Kernel's `getCacheDir()`/`getLogDir()` go through `PabloPaths`
too. `MicroKernelTrait`'s default
`configureContainer`/`configureRoutes` are used as-is; config lives in
`config/{bundles,services,routes}.php` + `config/packages/`.

⚠️ **Never resolve a `PABLO_*` env var (or `HOME`) at container compile
time** — the container is cached, so a compile-time value freezes on
whichever process warmed the cache. `Store` (in its constructor),
`GlobalConfig`, `Config`, `AgentTemplates` and the rest resolve their paths
at runtime through `PabloPaths` for exactly this reason; don't turn them into
container parameters.

`src/App/ConsoleApplication.php` consumes the **`pablo.command`** tag (not
`console.command`, which every bundle now contributes to) so `pablo --help`
lists PABLO subcommands only, and loads them **lazily**:
`src/App/PabloCommandLoaderPass.php` (registered in `Kernel::build()`) turns
the tag into a `ContainerCommandLoader` of `LazyCommand`s whose name,
aliases, hidden flag and description come from each command's
`#[AsCommand]` (required, the pass refuses a command without one), so a run
builds only the command it executes — `list`, `--help` and completion of
command names build none (`ConsoleTest::testRunningOneCommandInstantiatesNoOther`)
· `src/Command/*.php` (one Symfony Console
command per subcommand, grouped by topic under `Task/` `Sync/` `Report/`
`System/` `Internal/`; the base `Command` takes no service — each command
injects exactly what it uses, and the project helpers `projects()`/
`selectedProjects()`/`addProjectArgument()`/`warnProjectErrors()`/
`suggestions()` come from the `Command/UsesProjects` trait; every `task:*` command acting on an existing task
picks it through the `Command/Task/TargetsTask` trait: optional last
`[<branch>]` + `--project`, or `--worktree`, else the cwd's task) · `src/Task/` (task operations shared by the CLI
and the dashboard: `TaskStarter`, `TaskAttacher`, `TaskStateChanger`,
`TaskCloser`) · `src/Config/` (`Config`: project YAML loading +
`ProjectConfig` — a broken project file is skipped and reported through
`projectErrors()`, never fatal for the others; `GlobalConfig`:
`~/.pablo/config.yaml`, whose errors stay fatal) · `src/Domain/`
(`Task`/`Issue` records, the `State` and `Agent` enums, `Time`) ·
`src/StateMachine/` (the data-driven state machine) · `src/Store/` (state
store + per-task flock) · `src/Poller/` (state polling) ·
`src/Provider/` (all external integrations): `Forge/` (pull requests
and CI: `ForgeInterface`, implemented by `Github/GithubForge` over `gh`,
`Gitlab/GitlabForge` over `glab api` and `Gitea/GiteaForge` over
`gt api` (the Gitea CLI, tea's successor; REST only, every call with
`--host <host> --no-input`, draft toggling through `gt pr ready`);
`ForgeRegistry::for($cfg)` is
the one place picking a project's forge — `repo.forge`, else the origin
remote's host through `Support\RepoSlug::ref()` and its `RepoRef` — so
engine code never names a forge; the engine says "PR" for a GitLab merge
request too, its number being the IID),
`Git/` (worktrees, lease-safe sync; every git call gets an explicit
timeout by kind, `GitRepo::TIMEOUT_*`, and a timeout surfaces as a
`PabloError`; `Sync` isolates each worktree — a failure is reported as that
branch's `error` action, never aborting the others — skips `closed` tasks as
`skipped`; `sync:run --dry-run` reports only even with `sync.auto_apply`,
`sync:main --dry-run` runs the primary-checkout checks without touching it),
`Tracker/` (the `Provider` interface + `Github`/`Gitlab`/`Gitea`/`Jira`/`Linear`, sharing
`IssueStatuses`) ·
`src/Agents/` (`AgentLauncherInterface` + the `AgentLauncherFactory`;
`Ade/` holds the ADEs — Orca, OpenChamber, headless — and `Runtime/` the
agent runtimes, one folder each, plus the shared `PermissionRules` — see
"Agent execution") · `src/Listing/` (terminal tables) · `src/Backup/`
(`archive:backup`/`archive:restore`) · `src/Update/` (`system:update`) ·
`src/Install/` (see "Install") ·
`src/Analytics/` (append-only JSONL analytics under `~/.pablo/analytics/`:
task lifetimes, state transitions, agent runs with token/cost usage
harvested from the selected runtime's own storage; best-effort, never throws into task
flows, never persists prompt content — see `site/content/analytics.html`) ·
`src/Doctor/` (preflight checks) · `src/Hooks/` (the user's own `hooks.command`,
run detached after a saved transition or a finished agent through
`HookRunnerInterface` — `tests/FakeHookRunner.php` in tests; PABLO itself
sends nothing, see `site/content/states.html#get-notified`) ·
`src/Dispatch/` (cron entry point, its stamps/health and the poll `WorkerPool`) ·
`src/Yolo/` (YOLO mode: `YoloPipeline` picks the next follow-up run when an
agent finishes, `YoloPrompts` its prompts) ·
`src/Support/` (`PabloError`, `PabloPaths` — every `~/.pablo` path and the
phar/resources helpers —, `ProcessRunner`, `Files` — phar-safe
`list()`/`copy()`/`remove()`, and the checked file operations: a required
one goes through a throwing helper (`ensureDir()`, `read()`, `write()`, a
`PabloError` naming the path), a deliberate best-effort one (logs, pidfiles,
caches, analytics) through `tryEnsureDir()`/`tryRead()`/`tryRemove()`, which
never throw; no bare `@` on a required file operation, and a remaining `@`
is either checked on the next line or commented as best-effort —, `Json` — decode
JSON through it, never a bare `json_decode`: `decodeArray()`/`decodeList()`
throw a `PabloError` naming what was read, `tryDecodeArray()` returns null
for best-effort readers (only `Store`'s validation and `ClaudeCodeTrust`'s
object round-trip call `json_decode` themselves) —, `Naming`, `Numbers`, `Pid` — process liveness with or without ext-posix, never a bare `posix_kill()` —, `RepoSlug`, `TaskSummarizer`).

**Dashboard** (`pablo web`, see `site/content/dashboard.html`): `src/Dashboard/`
(`Dashboard` — the cache-only data service, `TaskView`, `PollSchedule`,
`RebaseLogView`, `AnalyticsCharts`) · `src/Controller/` (`GET /`, the task
board, `GET /analytics` and `GET /analytics/task/{project}/{branch}`, which
read only the JSONL analytics and local config/state; their numbers come from
the same `AnalyticsAggregator` methods as `pablo stats`/`task:history`) ·
`src/Twig/Components/` (UX Twig/Live components) · `templates/` ·
`assets/`. Hard rules: rendering or refreshing a page never changes anything
and never calls `gh`/`glab`/`orca`/a tracker CLI — it reads the poller's
`DisplayCache`. The only writes are LiveComponent actions behind an explicit
click: `NewTaskModal::start()` (= `task:start`) and
`TaskActionsModal::confirm()` (force state, skip CI, close a task =
`task:state`/`task:skip-ci`/`task:close`), through the same `src/Task/`
services as the CLI. Those forms and the Slack modal are the only live
fetches; never add a write or a live call without the same confirmation step.
`Domain/PrBadge` and `Domain/AgentActivity` are the shared value objects
`Listing` renders terminal cells over, so the two surfaces cannot drift;
`tests/Listing/ListingTest.php` is what proves terminal output unchanged.

**New state**: add a case to `State` in `src/Domain/State.php` (with its
`emoji()`) + its arm in `StateMachine::onEnter()` (and in `AGENTS_BY_STATE`
if it launches agents, in `Poller::checksFor()` if it is polled). Always transition
via `StateMachine::enterState()`, never mutate `task.state` directly.

**New provider**: implement `Provider\Tracker\Provider`, register in
`ProviderRegistry`.

**New forge**: implement `Provider\Forge\ForgeInterface` in
`src/Provider/Forge/<Forge>/`, add it to `Config::FORGES`, `RepoRef`
(`forgeOfHost()`, `prUrl()`) and `ForgeRegistry`, its CLI probe to
`Doctor`, and its `opencode/agents/forges/<forge>-<slot>.md` fragments for
every `{{FORGE:<slot>}}` of the agent templates (`AgentTemplates` fails on
a slot without any fragment).

**Two layers**: interactive (OpenCode agents/commands the user invokes
directly — commands wrap `pablo` CLI calls; agents are read-only,
auto-launched on certain state transitions) and background
(`pablo system:dispatch`, run every `dispatch.tick_minutes` — default 1, written
into the timer/plist by `system:install` — by systemd/launchd; global flock, per
project × {sync, poll, main} checks a stamp in `~/.pablo/stamps/` against that
project's own interval; one project's failure never blocks others; the
due jobs are worked out first and the CLI preflight — `Doctor::checkAll()`,
one subprocess per CLI — only runs when one is due, for the due jobs'
projects: an idle tick spawns nothing, only `Doctor::configErrors()` (a config
read) and the health record). Due syncs
run first, one at a time, then the due polls — up to `dispatch.poll_concurrency`
projects at once (default 2, 1 = in-process and sequential), each in a child
`pablo internal:dispatch-job` started by `Dispatch/WorkerPool` through
`JobWorkerSpawnerInterface` (`tests/FakeJobWorkers.php` in tests; never
`pcntl_fork()`), never two on one repository, output printed whole per child,
a timed-out child killed, the rest of the tick back to one at a time on a
rate-limit-looking failure — then the due main updates, one at a time; the
parent alone writes stamps and health. Never make sync or main concurrent:
they write to shared repositories. Plus the
daily housekeeping (`pablo system:prune`, `src/Housekeeping/`, its own
`pablo-prune.timer` / `com.pablo.prune` at 03:00; only content older than
`prune.keep_days` (default 10) is ever removed, service logs are copy-truncated in place). `DispatchHealth`
records each job's last attempt/success/error and failure streak next to the
stamps (`<project>.<job>.health`, `dispatch.health`), backs off a failing job,
and feeds `system:doctor`'s scheduler section and the dashboard banner;
recording health never throws into a run.

**State machine**: one task = one worktree (`pablo task:start`). Rough flow:
`in-progress` → `waiting` (pausable, forbidden from
`request-changes`/`testing-failed`) → `draft` → `ci-red` /
`ready-to-review` → `waiting-review` → `approved` → `needs-testing` /
`request-changes` → maybe `testing-failed`. A merge closes the task (record +
worktree removed) from any state; a PR closed unmerged parks it in `closed`
(worktree kept until `task:close` or the dashboard; a reopen goes back to
`draft`). Otherwise `/pablo-commit-and-pr` is the only way back into `draft`
(see `COMMIT_ALLOWED_FROM`). Full transition
rules (review precedence, failure-signal baselines) live in
`site/content/states.html` — several encode deliberately non-obvious edge
cases, read before touching transition logic.

**Task storage**: always under `~/.pablo/` (`PabloPaths::pabloPath()`, each
path with its `PABLO_*` override), never in a project repo/worktree —
`config.yaml`, `projects/`, `state/<project>/<branch>.json` (+ `.lock`),
`stamps/<project>.{sync,poll,main}` (+ `.health`, `dispatch.health`), `agents/` (pidfiles+logs),
`worktrees/`, `analytics/`, `logs/`, plus generated `runtime/` (rendered agents/commands/skills) and
`cache/container/<version>/` (the binary's compiled container). Atomic,
checked writes (`Store::save()`: unique temp file + rename; a short write or
failed rename throws a `PabloError` and leaves the previous record intact);
`allTasks()` skips a record it cannot decode, with a warning, and
`unreadableRecords()` lists them. UTC ISO-8601 timestamps. The `Task` record
also holds a poller-written **display cache** (`DisplayCache` value object
in `src/Domain/`) so `pablo task:list` renders instantly;
`null` means never-polled and `Listing` falls back to a live fetch.
`--live` forces a live fetch, `--refresh` forces the poller first.

**Bundled resources are read-only.** `PabloPaths::resourcesDir()` is the
repo root, or the inside of the phar (same layout). Never write next to
templates; never `glob()` a bundled dir (it returns nothing on `phar://`) —
use `Support\Files::list()`/`copy()`. Everything rendered goes under
`~/.pablo/runtime/` (`PABLO_RUNTIME_DIR`): `opencode/{agents,commands,skills}`
(commands/skills are extracted: a symlink cannot point into the binary),
`claude/{agents,commands}` + `agents.json`, `copilot/{agents,skills}`,
`codex/{agents,skills,homes}` (+ `codex/sessions/`, where Codex itself writes
PABLO's rollouts). The links in `~/.config/opencode`, `~/.claude`,
`~/.copilot`, `~/.codex/agents`, `~/.agents/skills` point there; the links
inside `~/.pablo/runtime` (a Codex home's `auth.json`, `sessions`) are PABLO's
whatever they point to.

**Dashboard server** (`src/Web/PhpServer.php`): PHP's built-in server
(`php -S`, `PHP_CLI_SERVER_WORKERS=4`), 127.0.0.1 only (not configurable).
Against DNS rebinding, `Web/TrustedHosts` + `TrustedHostsSubscriber` answer
400 to any Host but `127.0.0.1`/`localhost` and the global
`dashboard_trusted_hosts` (exact names, read per request; `pablo web`
refuses to start on an invalid value).
From a checkout: `PHP_BINARY -S … app/public/index.php`. From the binary: the
`micro` SAPI has no `php -S`, so the binary carries a static PHP CLI
(`bin/php` in the phar, added at build time by `castor build:binary
--php-cli` / the workflow); `pablo web` extracts it, a plain copy of the phar
(the bytes after `micro_get_sfxsize()`: a regular PHP cannot read the phar
inside the binary) and a router into
`~/.pablo/cache/container/<version>/web-<hash>/`, and `public/index.php`
serves the compiled assets from inside the phar. Never `pcntl_fork()` a
process that has the phar open: the children share its file handle and
concurrent reads corrupt each other (crc32 mismatch) — `php -S` forks its
workers before opening it.

**Install** (`src/Install/`, `system:install` / `system:uninstall`):
idempotent; renames a renamed `config.yaml` key in place
(`ConfigSeeder::RENAMED_KEYS`, before the config is first read — a key
rename gets an entry there, and the old name an error in `ConfigSchema`); never touches a pre-existing non-PABLO file in
`~/.config/opencode`, `~/.claude`, `~/.copilot`, `~/.codex`, `~/.agents` (a link
is PABLO's when it lives in or points into `~/.pablo/runtime` or into a PABLO checkout — the clone install's
links, taken over on migration); systemd units / launchd plists are bundled
and **written** (marker line, never symlinked), pointing at
`~/.local/bin/pablo`; the shell completion (`ShellCompletion`, `$SHELL`'s
only, opted out by `shell_completion: false`) is written the same way, with
a marker line; its values come from `Completion\Suggestions` (local files
only, errors swallowed, never `gh`/`git`); the dashboard's port is `dashboard_port` in
`~/.pablo/config.yaml` (default 8321, read by `pablo web`, so never baked into
a unit; `system:install --port` writes it, and `site/installer` picks a free
one when another program holds 8321). `SystemdScheduler` is the one file `PortabilityTest`
lets name `systemctl` (built only on Linux by `SchedulerFactory`).

**Agent execution**: *where* an agent runs is the **ADE** (agent
development environment: `agent_backend` / `PABLO_AGENT_BACKEND`, resolved
per call by `AdeRegistry` — the one place listing them): Orca (default: the
Orca CLI, `orca terminal create` / `orca terminal wait` / `orca worktree ps`,
same path as the user's other Orca agents), OpenChamber (the
directory-based `openchamber` CLI — no repo registration, adoption wait, or
display-name step; OpenCode only) or headless (`agent_backend: headless`:
every run detached in the background, tracked by pidfiles). Detached runs
get a session of their own through `Agents/Ade/Detached`: `setsid`, else
perl's `POSIX::setsid()` (stock macOS has no `setsid`), else none (the doctor
warns). `internal:run-startup-script` spawns `internal:watch-agent` on the
script's handle so its launch is stamped finished when it exits (no usage
harvested; the headless runner `cd`s into the worktree first). Headless is also
every other ADE's fallback (`HeadlessRunner`, owned by
`AbstractAgentLauncher`) for
repos not registered in Orca, and what Sync launches the conflict resolver
with. *What* runs is the agent **runtime**
(`agent_runtime` / `PABLO_AGENT_RUNTIME`, resolved per call by
`AgentRuntimeRegistry` — the one place listing them): `opencode run`
(default), `claude -p` (Claude Code: agents passed with `--agents
~/.pablo/runtime/claude/agents.json`, and also rendered as `pablo-<agent>.md`
into `~/.pablo/runtime/claude/agents/`, linked into `~/.claude/agents` for
`/agents` and the `@` picker — tool-level limits only; every shell deny
doubled in its `rtk`-prefixed form; a run with no terminal — `launchCommand()`'s
`$detachedIn`, passed by `HeadlessRunner` — is instead an interactive
`claude --remote-control` session inside `script`, ended by a Stop hook, its
worktree trusted in `~/.claude.json` first; `claude_code.remote_control: false`
keeps `-p`) or `copilot -p` (GitHub Copilot CLI:
`pablo-<agent>.agent.md` files rendered into `~/.pablo/runtime/copilot/` and
linked into `~/.copilot/agents`, policy repeated as
`--available-tools`/`--allow-tool`/`--deny-tool` flags, session handles
recorded as `copilot:<uuid>`) or `codex exec` (Codex CLI: no per-run deny
flags, so every launch runs `env CODEX_HOME=~/.pablo/runtime/codex/homes/<policy>`
— one home per agent, plus `pablo-yolo` and `pablo-session` — whose
PABLO-written `config.toml` (permission profile, approvals `never`) and
`rules/pablo.rules` (`forbidden` prefix rules, raw and `rtk`) carry the policy;
every home links the user's `auth.json` and the shared `sessions/`, never
their `config.toml`; Codex picks thread ids itself, so the PABLO UUID goes
into the first message as `PABLO session: <uuid>` and `CodexSessions::threadOf()`
finds the thread back; handles recorded as `codex:<uuid>`).

⚠️ **Runtime-specific code is confined to `src/Agents/Runtime/<Runtime>/`**
(`OpenCode/`, `ClaudeCode/`, `Copilot/`, `Codex/`). Shared code only goes through
`AgentRuntimeInterface` and the role interfaces it hands out:
`sessions()` (`RuntimeSessionsInterface`: handle, resume command
— every runtime's id is chosen up front by `newSessionId()` (Codex resolves it to its own thread id); `SessionRef` dispatches a recorded handle across all runtimes),
`agentFiles()` (`RuntimeAgentFilesInterface`: generate, install links,
uninstall paths, doctor staleness, legacy cleanup), `usage()` (the
`UsageHarvesterInterface` reading token/cost back), `oneShot()`
(`RuntimeOneShotInterface`: the task summarizer's throwaway call), `probe()`
(`Doctor\CliProbe`: doctor check/install/docs), plus `defaultModel()` and
`modelError()`. Every runtime starts from the shared
render in `AgentTemplates::renderedDir()` (`~/.pablo/runtime/opencode`, name
kept so existing links stay valid). `tests/Agents/Runtime/RuntimeConfinementTest.php`
fails on a concrete runtime class or a runtime/CLI name string anywhere else
in `src/`; `RuntimeContractTest` runs every registered runtime through the
interfaces. New runtime: a folder implementing the interfaces, listed in
`AgentRuntimeRegistry` (`NAMES`, `build()`, `sessionStrategies()`).

⚠️ **ADE-specific code is likewise confined to `src/Agents/Ade/<Ade>/`**
(`Orca/`, `OpenChamber/`, `Headless/`), reached only through `AdeInterface`:
`launcher()` (its `AbstractAgentLauncher`), `runtimeError()` (OpenChamber
refuses anything but OpenCode — the one ADE allowed to name a concrete
runtime, see `RuntimeConfinementTest::EXEMPT`; refused by factory, doctor,
dispatch and `system:install`), `probe()` (a soft `Doctor\CliProbe`, null for
headless), `takesLaunchContext()`, `usage()` (OpenChamber's own session
totals, asked before the runtime's), `backup()`/`restore()` (Orca's
repository list) and `followHint()`. `tests/Agents/Ade/AdeConfinementTest.php`
and `AdeContractTest` mirror the runtime ones. New ADE: a folder
implementing `AdeInterface` + an `AbstractAgentLauncher`, listed in
`AdeRegistry` (`NAMES`, `build()`).

## Testing

Tests live under `app/tests/` mirroring `app/src/` (e.g. `app/src/Store/Store.php`
is covered by `app/tests/Store/StoreTest.php`) so a test is found next to its
subject. `tests/FakeAgents.php` is injected through `AgentLauncherInterface`
wherever a test could otherwise reach a real launcher (`OrcaLauncher`, …) —
this stops a forgotten real one from starting a real `opencode run` (a real LLM call) during
PHPUnit. Never remove it or widen the exemption. The engine is DI-based: every
former static class (`GithubForge`, `GitRepo`, `ProcessRunner`, `Config`, `StateMachine`, …) is
a constructor-injected service behind an interface where tests need fakes
(`ForgeRegistryInterface`/`ForgeInterface`, `GitRepoInterface`, `ProcessRunnerInterface`,
`ProviderRegistryInterface`, `AnalyticsInterface`). Test doubles live beside
`tests/FakeAgents.php` (`FakeGit`, `FakeForge` — a forge that is also
its own registry —, `FakeProcessRunner`,
`StubProviders`, `FakeAnalytics`, `FakeHookRunner`). `tests/EngineGraph.php` is the one place
that fake service graph is wired (store in a temp dir, launchers over the
fake runner, hooks over the fake hook runner); a test building one service
by hand gets the ADE/runtime registries, the launcher factory and `Hooks`
from `tests/Registries.php`; `tests/Command/CommandTestBed.php`, the abstract bed for
command tests, builds one in `setUp` (plus a `wallet-kit` project and task,
its own cwd and env) and exposes its services as protected fields; the
tests needing the services without that bed (`StatsCommandTest`,
`TaskHistoryCommandTest`) build an `EngineGraph` directly. Environment
changes (`HOME`, `PABLO_*`, `PATH`…) go through the `tests/SandboxedEnv.php`
trait — `setEnv()`, then `restoreEnv()` in `tearDown` — never a hand-written
`getenv`/`putenv` save-restore. Temp dirs and files come from
`tests/TempDir.php` (`TempDir::create($prefix)` / `TempDir::file()`: 64
random bits, created atomically with a retry), never `uniqid()`, which
collides between suites running in parallel on a loaded machine, nor a
bare `sys_get_temp_dir()`/`tempnam()` path. They live under one root per
process (`<tmp>/pablo-tests-<random>/`), which a shutdown function removes
when that process exits — pass, failure or error alike; read-only entries
are made writable, symlinks are unlinked and never followed, and a forked
child only ever removes its own root. So a test needs no tearDown cleanup
of its own; `PABLO_KEEP_TEST_TMP=1` keeps the files and prints the root
on stderr, for debugging.
Real git repositories are built once per process and copied per test:
`RepoHelper::makeRepos()` (bare origin + two clones) /
`makeReposThen($key, …)` (the same plus a class's own setup, e.g. a task
worktree), or `tests/Git/GitFixtures.php` (`GitFixtures::get($key, $dest,
$build)`) for any other layout; the copy re-points every absolute path, so
remotes and worktrees stay inside it. Don't `git init`/`clone` in a
`setUp()`. `CommandTestBed`'s `$this->wt` is a plain directory; a test that
resolves its task from the cwd calls `initGitWorktree()` first.
`tests/PortabilityTest.php` is a tripwire scanning `src/**/*.php` for
`systemctl`/`journalctl`/`/etc/`/`/proc/`/`/opt/` to keep the engine
Linux+macOS portable. `tests/RequiredCollaboratorsTest.php` fails when an
outside-world collaborator (`ProcessRunnerInterface`,
`UsageHarvesterInterface`, `AgentLauncherInterface`, `HookRunnerInterface`,
`JobWorkerSpawnerInterface`) gets a default instead
of being a required constructor argument — so a forgotten fake can never
silently become a real CLI. `tests/GitConfigTripwireTest.php` forbids
setting a git identity anywhere.

CI (`.github/workflows/ci.yml`, every job set up through the local
`.github/actions/setup` composite action): cs + twig-cs checks,
`composer validate --strict` + `composer audit` (app and `site/build`),
PHPStan, and the tests on PHP 8.4 (the lowest `app/composer.json` allows)
and 8.5. `app/composer.json` declares the extensions the code needs
(`ext-ctype`, `ext-filter`, `ext-iconv`, `ext-mbstring`, `ext-phar`,
`ext-zlib`; `pcntl`/`posix` only suggested, with fallbacks): keep it, the
micro extension list below and the installation page in step.

Any test that **boots the kernel** must `use Pablo\Tests\RestoresErrorHandlers`
and bracket the boot with `snapshotErrorHandlers()`/`restoreErrorHandlers()`:
`FrameworkBundle::boot()` installs Symfony's `ErrorHandler` globally and
nothing removes it, which PHPUnit reports as a risky test. It registers with
`$replace=false`, so an unconditional `restore_error_handler()` would pop
PHPUnit's own handlers on the second boot — hence snapshot-then-compare.

The suite runs **in parallel** by default (`brianium/paratest`, one worker
per CPU core, split by test class; `composer test` / `castor qa:test`),
`composer test:serial` / plain `vendor/bin/phpunit` stay for one process or
one file. Every test must therefore be parallel-safe: no fixed path under
`sys_get_temp_dir()` (use `TempDir`), no fixed port (bind
`tcp://127.0.0.1:0` and read the one the OS gave), nothing written into the
checkout, no dependency on another test class having run first, and no
tight wall-clock threshold (a parallel run loads the machine: wait on a
file or a signal, or keep a wide margin). The test
kernel's container is the one shared file: under paratest each worker (and
every `bin/pablo` it spawns with `PABLO_ENV=test`, which inherits the
variable) uses `app/var/cache/test-<TEST_TOKEN>`
(`Kernel::testWorkerSuffix()`), so workers never race over one cache.

Every test kernel boots with **debug on** (`new Kernel('test', true)`;
`KernelTestCase`/`WebTestCase` get it from the forced `APP_DEBUG=1` env in
`app/phpunit.xml`): only a debug kernel checks its cached container in
`app/var/cache/test` (`test-<n>` under paratest) for freshness. A non-debug one keeps a stale container
after a rebase/checkout that changes a service's constructor and fails with
TypeErrors from `var/cache/test` until the cache is deleted — CI, starting
from an empty cache, never sees it. `tests/App/TestKernelDebugTripwireTest.php`
fails on a non-debug test kernel.

## Config (`~/.pablo/config.yaml` + `~/.pablo/projects/*.yaml`)

`GlobalConfig` reads the PABLO-wide `~/.pablo/config.yaml` (`PABLO_CONFIG`,
seeded from `examples/config.yaml`); `Config` loads every
`~/.pablo/projects/*.yaml` (`PABLO_PROJECTS_DIR`, see `examples/acme-pim.yaml`)
and merges per key: the project value wins, else the global one, else an
error naming the key. Overridable keys: `sync.strategy` (`rebase`/`merge`),
`sync.auto_apply`, `sync.interval_minutes`, `state_polling.interval_minutes`,
`main_update.enabled`, `main_update.interval_minutes`,
`review.bot_whitelist`, `ci.ignore_checks`, `testing.enabled`,
`default_model` (project `models.<agent>` > project `default_model` >
global-only `models.<type>.<agent>` > `models.<type>` — a model, or a
mapping of agent label and `default` to model — > global; a project's
`default_model` drops its type's per-agent models; `ProjectConfig::modelFor($agent)` resolves it
at launch; validated by the runtime's `modelError()`), `pr_description_locale`,
`branch_prefix`. Global-only: `agent_backend`, `agent_runtime`,
`claude_code.*`, `dashboard_port`, `dashboard_trusted_hosts`,
`dispatch.poll_concurrency`, `dispatch.tick_minutes`. Required per project: `name` (unique),
`type` (`work`/`open-source`/`personal`), `repo.path`, `repo.primary_branch`,
`issue_tracker.{provider,identity,project_key}` (providers:
`github`/`gitlab`/`gitea`/`jira`/`linear`); optional: `repo.primary_remote` (`origin`),
`repo.forge` (`github`/`gitlab`/`gitea`, else detected from the origin remote),
`worktrees_root`, `issue_tracker.{repo,site}`, `confluence.space`,
`testing.failure_signal`, `startup_script`, `models` (agent label => model).

Every key, with its type and range, is listed once in
`src/Config/ConfigSchema.php`, which both loaders and `ConfigValidator`
(`system:config:validate`, the doctor's config lines) check against: **a new
key goes there too**, else it is reported as unknown. Unknown keys are
warnings (validate/doctor only, never at load: no journal spam, forward
compatible); an invalid value fails the project file (skipped), or, in
`config.yaml`, every command for an inherited key and only its reader for a
`deferred` global-only one; paths are checked by validate/doctor only.
`ConfigSchemaTest` checks the `examples/` files have no issue.

## Naming note

The command is `/pablo-commit-and-pr`, not `/commit-and-pr` — the spec's
name — because the user's own pre-existing `/commit-and-pr` command must
keep working untouched. Don't rename it to match the spec.

## Website & documentation

`site/` is the GitHub Pages website (deployed by `.github/workflows/pages.yml`,
which also builds it on pull requests). `site/index.html` + `style.css` +
`assets/` are the hand-written home page; each documentation page is an HTML
fragment `site/content/<slug>.html` (an `<h1>`, then a first `<p>` used as
its summary) listed in `site/content/nav.yaml`. `site/build/` (its own
Composer project, PHP 8.4 `Dom\HTMLDocument`) wraps pages in the layout,
adds heading anchors + the "On this page" column, highlights code, resolves
`page:<slug>#<id>` / `repo:<path>` / `asset:<path>` links — a broken one
fails the build — and writes `search-index.json` for the local search
(`site/search.js`). Example configs live in `examples/`
(`examples/config.yaml` is bundled in the binary and seeds
`~/.pablo/config.yaml` on `system:install`).

## Standalone binary

`app/box.json` (base-path = repo root, so the phar mirrors the repo layout)
packs `app/{src,config,templates,assets,public,vendor}` + `opencode/`,
`systemd/`, `launchd/`, `examples/config.yaml`; `@package_version@` (a Box
`replacements` entry set by castor and the workflow: the release name on a
release, else the commit SHA's first 7 characters — never
`git describe`/`git-version`, which yields `<last release>-N-g<hash>` once a
release tag exists) feeds
`ConsoleApplication::version()` (`dev` in a checkout).
`castor build:binary` builds from a staged copy in `dist/stage/` (no-dev
vendor, `asset-map:compile`) so the checkout's vendor and
`app/public/assets/` stay untouched, then `spc micro:combine`s it when given
`--micro` (and embeds `--php-cli` as `bin/php`). `.github/workflows/binary.yml` does the same per OS/arch
(linux-x86_64/aarch64, macos-arm64/x86_64) and smoke-tests (Linux: in a
`debian:stable-slim` container without PHP) on PRs and on demand. Releases
come from `castor release:create`, which dispatches it on `main` with
`release=true`: its `version` job names the release `YYYYMMDD` (UTC
date; the same day's next releases `YYYYMMDD.1`, `.2`…, read from the
repository's tags; a
commit that already has a release is refused), and only after the four
builds pass does its release job create the GitHub Release — tag and title =
that name (exactly what the binaries report; the job checks
`pablo --version`), binaries + `sha256sums.txt`, flagged latest unless
`--no-latest` — so `releases/latest` never lacks binaries. Releases made
before this scheme are named after the SHA's first 7 characters.
`pablo update` installs the latest-flagged release whenever its name differs
from the running version (names are never compared for order, so moving the
latest flag back rolls everyone back). micro extensions:
`phar,ctype,iconv,mbstring,tokenizer,filter,posix,pcntl,dom,xml,zlib,openssl`
(keep `castor.php` and the workflow in step). No `opcache.enable_cli=1`: it
segfaults PHP 8.5 micro at startup.
