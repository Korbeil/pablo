---
name: pablo-task-state
description: Use when the user wants to change the status/state of a Pablo task - force a state, pause or resume it, skip a red CI, or move it back to review.
---

# Changing a Pablo task's state

Only change a state when the user asks for it. PABLO's poller already moves
tasks on its own from CI, reviews, QA signals and merges.

## Which task

Every command below acts on the task of the current worktree. To name another
one, add its branch as the **last** argument (plus `--project <name>` if several
projects have that branch), or use `--worktree <path>` instead.

```
pablo task:list    # active tasks and their states
pablo task:info    # the current task's record, as JSON
```

## Force a state

```
pablo task:state <state> [<branch>] [--no-trigger]
```

By default this runs the state's usual actions. `--no-trigger` only records the
state (no agent launched, pull request untouched).

| State | What forcing it does |
|---|---|
| `in-progress` | launches task-analyst and the startup script, each only if it never ran for this task |
| `waiting` | pauses, remembering the current state (even with `--no-trigger`); refused from `request-changes` and `testing-failed` |
| `draft` | records the state and stops ignoring CI; the pull request is not touched |
| `ci-red` | launches ci-analyst |
| `ready-to-review` | marks the pull request ready, then settles in `waiting-review` |
| `waiting-review` | records the state only; the pull request stays as it is |
| `approved` | moves on to `needs-testing`, unless the project has no QA step |
| `needs-testing` | starts the QA wait; refused when `testing.enabled: false` |
| `request-changes` | puts the pull request back in draft, launches pr-feedback |
| `testing-failed` | puts the pull request back in draft, launches task-feedback |
| `closed` | records the state only; nothing is deleted |

To send a task to review, use `ready-to-review`, not `waiting-review`: only the
former marks the pull request ready.

The poller keeps running afterwards and may move the task again from what it
reads on the forge.

## Pause and resume

```
pablo task:waiting [<branch>]    # run once to pause, again to resume
```

Resuming restores the previous state and runs its usual actions.

## Skip a red CI

```
pablo task:skip-ci [<branch>]
```

From `ci-red` only: moves the task to review and ignores CI until the task is
back in `draft`. To re-run the checks instead: `pablo task:retrigger-ci`.

## Shipping work is not a forced state

Once work is ready to commit, the normal way back to `draft` is the
`/pablo-commit-and-pr` command, which the user runs. Do not use
`pablo task:state draft` as a substitute: it commits and pushes nothing.

## Closing

`closed` is not how a task is removed. `pablo task:close [<branch>]` deletes the
worktree, the local branch and the task record (the pull request is untouched),
so run it only on an explicit request. Never add `--yes` or `--discard-changes`
unless the user asked for what they do: closing despite active agents, or
deleting uncommitted files.

Full reference: https://getpablo.dev/docs/tasks/ and https://getpablo.dev/docs/states/.
