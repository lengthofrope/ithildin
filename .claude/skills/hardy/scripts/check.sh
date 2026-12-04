#!/usr/bin/env bash
#
# Deterministic checks around Hardy's build loop.
#
# The Hardy session runs these between subagents, so starting, verifying and
# stopping the loop never depends on LLM judgement.
#
# Usage:
#   check.sh preflight <plan>                  plan approved/in progress, tree clean (exit 2 if not)
#   check.sh branch <plan>                     switch to feature/<plan>, created from develop if new
#   check.sh commit-prefix                     commit subject prefix for the current branch (may be empty)
#   check.sh finish <plan>                     merge a Complete plan's feature branch into develop (--no-ff), delete it
#   check.sh next <plan>                       phase, position, model, ralph flag, text (exit 1 if none)
#   check.sh snapshot <plan>                   "<open specs> <HEAD>" before a builder starts
#   check.sh verify <plan> <open> <head>       done (0), no-progress (1) or dirty (2)
#   check.sh prompt <plan> <run-dir>           builder prompt for the next spec
#   check.sh oracle-prompt <plan> <query-file> Oracle prompt for a builder's ORACLE_QUERY
#   check.sh result <file>                     done, question, failed or unknown from a report
#   check.sh init-run <plan> <run-dir>         start a run: directory, git exclude, summary, counters
#   check.sh record <run-dir> <key> <text> <model> <result> [--max-iterations 20] [--max-failures 2]
#                                              log an iteration; prints continue, retry, takeover or stop

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
HARDY_DIR="$(dirname "$SCRIPT_DIR")"
source "$SCRIPT_DIR/lib.sh"

# Prints the usage to stderr and exits 2.
usage() {
    sed -n '/^# Usage:/,/^$/p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//' >&2
    exit 2
}

# Prints a message to stderr and exits 2.
fail() {
    echo "hardy check: $1" >&2
    exit 2
}

# Fails unless the plan is approved or in progress and the working tree is clean.
cmd_preflight() {
    local plan="$1" status
    [[ -f "$plan" ]] || fail "plan not found: $plan"
    status=$(hardy_plan_status "$plan")
    case "${status,,}" in
        approved|"in progress") ;;
        *) fail "plan status is '$status'; only Approved or In Progress plans are built" ;;
    esac
    [[ -z "$(git status --porcelain)" ]] || fail "working tree is not clean; commit or stash first"
}

# Switches to the plan's feature branch, creating it from the git flow develop
# branch when it does not exist yet, and prints its name.
cmd_branch() {
    local plan="$1" branch develop
    branch=$(hardy_feature_branch "$plan")
    develop=$(git config --get gitflow.branch.develop || echo develop)
    if [[ "$(git branch --show-current)" == "$branch" ]]; then
        echo "$branch"; return 0
    fi
    if git show-ref --verify --quiet "refs/heads/$branch"; then
        git checkout -q "$branch"
    else
        git show-ref --verify --quiet "refs/heads/$develop" || fail "no '$develop' branch to start $branch from"
        git checkout -q -b "$branch" "$develop"
    fi
    echo "$branch"
}

# Merges the plan's feature branch into the git flow develop branch with a
# merge commit and deletes it. Refuses unless the plan is Complete, the tree
# is clean and the plan's branch is checked out; a conflict is aborted and
# leaves develop untouched. Never pushes.
cmd_finish() {
    local plan="$1" branch develop status prefix
    branch=$(hardy_feature_branch "$plan")
    [[ "$(git branch --show-current)" == "$branch" ]] || fail "not on $branch; finish merges only from the plan's own branch"
    [[ -f "$plan" ]] || fail "plan not found: $plan"
    status=$(hardy_plan_status "$plan")
    [[ "${status,,}" == "complete" ]] || fail "plan status is '$status'; only Complete plans are merged"
    [[ -z "$(git status --porcelain)" ]] || fail "working tree is not clean; commit or stash first"
    develop=$(git config --get gitflow.branch.develop || echo develop)
    git show-ref --verify --quiet "refs/heads/$develop" || fail "no '$develop' branch to merge $branch into"
    prefix=$(hardy_commit_prefix "$branch")
    git checkout -q "$develop"
    if ! git merge -q --no-ff -m "${prefix:+$prefix }Merge $branch into $develop" "$branch" > /dev/null 2>&1; then
        git merge --abort 2>/dev/null || true
        git checkout -q "$branch"
        fail "merge conflict between $branch and $develop; resolve it by hand"
    fi
    git branch -q -d "$branch"
    echo "$develop"
}

# Prints the next open spec with its model and Ralph flag, or exits 1.
cmd_next() {
    local plan="$1" next phase position text
    next=$(hardy_next_spec "$plan")
    [[ -n "$next" ]] || exit 1
    IFS=$'\t' read -r phase position text <<< "$next"
    printf '%s\t%s\t%s\t%s\t%s\n' "$phase" "$position" \
        "$(hardy_phase_model "$plan" "$phase")" "$(hardy_phase_ralph "$plan" "$phase")" "$text"
}

# Prints the open spec count and HEAD, the baseline for verify.
cmd_snapshot() {
    printf '%s %s\n' "$(hardy_open_specs "$1")" "$(git rev-parse HEAD)"
}

# Prints done, no-progress or dirty for a builder that started at the baseline.
cmd_verify() {
    local plan="$1" open_before="$2" head_before="$3"
    if [[ -n "$(git status --porcelain)" ]]; then
        echo "dirty"; exit 2
    fi
    if [[ "$(hardy_open_specs "$plan")" -lt "$open_before" && "$(git rev-parse HEAD)" != "$head_before" ]]; then
        echo "done"; exit 0
    fi
    echo "no-progress"; exit 1
}

# Prints the builder prompt for the next open spec.
cmd_prompt() {
    local plan="$1" run_dir="$2" next phase position text
    next=$(hardy_next_spec "$plan")
    [[ -n "$next" ]] || fail "no open spec in $plan"
    IFS=$'\t' read -r phase position text <<< "$next"
    hardy_render_prompt "$HARDY_DIR/prompts/builder.md" "$plan" "$phase" "$position" "$text" "$run_dir" "$HARDY_DIR/templates" \
        "$(hardy_commit_prefix "$(git branch --show-current)")"
}

# Prints the Oracle prompt with the builder's query inserted literally.
cmd_oracle_prompt() {
    local plan="$1" query content
    query=$(<"$2")
    shopt -u patsub_replacement 2>/dev/null || true
    content=$(<"$HARDY_DIR/prompts/oracle.md")
    content=${content//\{\{PLAN\}\}/$plan}
    content=${content//\{\{QUERY\}\}/$query}
    printf '%s\n' "$content"
}

# Creates the run directory, hides it from git status and resets the counters.
cmd_init_run() {
    local plan="$1" run_dir="$2" top relative exclude
    mkdir -p "$run_dir"
    run_dir="$(cd "$run_dir" && pwd)"
    top=$(git rev-parse --show-toplevel)
    if [[ "$run_dir" == "$top"/* ]]; then
        relative="${run_dir#"$top"/}"
        exclude="$(git rev-parse --git-path info/exclude)"
        mkdir -p "$(dirname "$exclude")"
        grep -qxF "/$relative/" "$exclude" 2>/dev/null || echo "/$relative/" >> "$exclude"
    fi
    printf 'iterations=0\nfailed_key=\nfailures=0\n' > "$run_dir/state"
    {
        printf '# Run: %s\n\n**Started:** %s\n**Branch:** %s\n\n' \
            "$(basename "$plan" .md)" "$(date '+%Y-%m-%d %H:%M')" "$(git branch --show-current)"
        printf '| # | Spec | Text | Model | Result |\n|---|------|------|-------|--------|\n'
    } > "$run_dir/summary.md"
}

# Logs one iteration and prints what the loop does next.
cmd_record() {
    local run_dir="$1" key="$2" text="$3" model="$4" result="$5"
    shift 5
    local max_iterations=20 max_failures=2
    while [[ $# -gt 0 ]]; do
        case "$1" in
            --max-iterations) max_iterations="$2"; shift 2 ;;
            --max-failures) max_failures="$2"; shift 2 ;;
            *) usage ;;
        esac
    done
    [[ -f "$run_dir/state" ]] || fail "no run started in $run_dir; run init-run first"

    local iterations failed_key failures
    source "$run_dir/state"
    iterations=$((iterations + 1))
    printf '| %s | %s | %s | %s | %s |\n' "$iterations" "$key" "$text" "$model" "$result" >> "$run_dir/summary.md"

    local next
    case "$result" in
        done) failed_key=""; failures=0; next="continue" ;;
        question) next="retry" ;;
        *)
            if [[ "$key" == "$failed_key" ]]; then failures=$((failures + 1)); else failed_key="$key"; failures=1; fi
            if (( failures >= max_failures )); then next="takeover"; failed_key=""; failures=0; else next="retry"; fi
            ;;
    esac
    if (( iterations >= max_iterations )) && [[ "$next" != "takeover" ]]; then
        next="stop"
    fi
    printf 'iterations=%s\nfailed_key=%q\nfailures=%s\n' "$iterations" "$failed_key" "$failures" > "$run_dir/state"
    echo "$next"
}

command="${1:-}"
[[ $# -gt 0 ]] && shift
case "$command" in
    preflight) [[ $# -eq 1 ]] || usage; cmd_preflight "$@" ;;
    branch) [[ $# -eq 1 ]] || usage; cmd_branch "$@" ;;
    commit-prefix) [[ $# -eq 0 ]] || usage; hardy_commit_prefix "$(git branch --show-current)" ;;
    finish) [[ $# -eq 1 ]] || usage; cmd_finish "$@" ;;
    next) [[ $# -eq 1 ]] || usage; cmd_next "$@" ;;
    snapshot) [[ $# -eq 1 ]] || usage; cmd_snapshot "$@" ;;
    verify) [[ $# -eq 3 ]] || usage; cmd_verify "$@" ;;
    prompt) [[ $# -eq 2 ]] || usage; cmd_prompt "$@" ;;
    oracle-prompt) [[ $# -eq 2 ]] || usage; cmd_oracle_prompt "$@" ;;
    result) [[ $# -eq 1 ]] || usage; hardy_parse_result "$1" ;;
    init-run) [[ $# -eq 2 ]] || usage; cmd_init_run "$@" ;;
    record) [[ $# -ge 5 ]] || usage; cmd_record "$@" ;;
    *) usage ;;
esac
