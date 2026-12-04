# Dispatch: Herdr

Used when the session runs inside Herdr: `$HC_TERMINAL_ID` is set and `hc get "$HC_TERMINAL_ID"` succeeds. Every builder and Oracle then runs as a Claude Code session in its own herdr-core terminal beside yours, instead of an Agent-tool subagent. Only the transport changes: prompts, models, checks, the Oracle flow and the decisions table stay the same. Read this file once per session before the first dispatch.

## Files

Each dispatch gets `{documents}/dispatch/{name}/`:
- `packet.md`: the rendered prompt (`check.sh prompt` or `check.sh oracle-prompt`) plus this line: `When you are done, write your complete final output to {report path} and stop. Do not start agents or terminals. Never use AskUserQuestion.`
- `report.md`: written by the agent; its complete final output. This is the only result channel.

## Start

1. **Name:** `hardy-b-{phase}-{position}` for a builder, `hardy-oracle-{n}` for an Oracle; lowercase, at most 32 characters, unique among live terminals (`hc ls`).
2. **Launch** from the project root, which the person already trusts:

   ```sh
   hc run --bg --json --name {name} --cwd {project root} -- claude --model {model} --permission-mode {mode} -n {name} "Read {packet path} and carry it out."
   ```

   `{mode}` is `dispatch.permission_mode` from `.anvil.local.json`, default `auto`. Builders use the phase model, the Oracle `opus`. Check that the launch returned an address.

## Wait

One `hc wait {name}` per tool call; never sleep, poll or loop.

- `reason: timeout`: a check-in, not a failure; wait again.
- Agent `blocked`: it needs the person, usually a permission prompt. Say one line: "{name} is waiting for you in its Herdr pane." Then wait again. Never answer a prompt for the person with `hc keys` or `send --force`.
- Agent `error`, or stopped without `report.md`: `hc read {name} --lines 60`, then record the iteration as `failed`.
- Stopped with `report.md`: `check.sh result {report}` gives the builder result; an Oracle report holds the `ORACLE_DECISION` block.

## Clean up

As soon as the report is read: `hc kill {name}; hc rm {name}`, then delete its dispatch directory.
