#!/usr/bin/env bash
#
# Tests for scripts/check.sh: the deterministic checks the Hardy session runs
# around every Ralph subagent, so loop control never depends on LLM judgement.

setup() {
    source "$HARDY_DIR/scripts/lib.sh"
    WORK=$(mktemp -d)
    trap 'rm -rf "$WORK"' EXIT
    REPO="$WORK/repo"
    mkdir -p "$REPO/docs/anvil/plans"
    cp "$TESTS_DIR/fixtures/PLAN-001-sample.md" "$REPO/docs/anvil/plans/"
    PLAN="docs/anvil/plans/PLAN-001-sample.md"
    RUN_DIR="$REPO/docs/anvil/.private/runs/PLAN-001-sample"
    CHECK="$HARDY_DIR/scripts/check.sh"
    cd "$REPO"
    git init -q -b develop
    git config user.name "Test Author"
    git config user.email "test@example.invalid"
    git add . && git commit -q -m "Initial"
}

# Runs check.sh, capturing combined output in $OUT and the exit code in $CODE.
check() {
    set +e
    OUT=$("$CHECK" "$@" 2>&1)
    CODE=$?
    set -e
}

# Checks off the first open spec and commits, like a successful builder.
build_one_spec() {
    awk '/^## / { inside = ($0 ~ /^## Implementation Phases/) }
         inside && !done && /^[[:space:]]*- \[ \]/ { sub(/- \[ \]/, "- [x]"); done = 1 }
         { print }' "$PLAN" > "$PLAN.tmp" && mv "$PLAN.tmp" "$PLAN"
    git commit -q -am "Build spec"
}

test_preflight_accepts_an_approved_or_in_progress_plan_on_a_clean_tree() {
    check preflight "$PLAN"
    assert_eq "0" "$CODE" "In Progress on a clean tree is ready. Output: $OUT"
    sed -i 's/\*\*Status:\*\* In Progress/**Status:** Approved/' "$PLAN" && git commit -q -am "Approve"
    check preflight "$PLAN"
    assert_eq "0" "$CODE" "Approved on a clean tree is ready. Output: $OUT"
}

test_preflight_rejects_a_draft_plan() {
    sed -i 's/\*\*Status:\*\* In Progress/**Status:** Draft/' "$PLAN" && git commit -q -am "Draft"
    check preflight "$PLAN"
    assert_eq "2" "$CODE" "A Draft plan has not been approved and must not be built"
    assert_contains "$OUT" "Draft" "The message names the actual status"
}

test_preflight_rejects_a_dirty_tree() {
    echo "local change" > notes.txt
    check preflight "$PLAN"
    assert_eq "2" "$CODE" "Uncommitted work of the user must never end up in Hardy commits"
}

test_next_describes_the_first_open_spec_with_model_and_ralph_flag() {
    check next "$PLAN"
    assert_eq "0" "$CODE" "An open spec exists"
    assert_eq $'1\t2\thaiku\tyes\tSecond spec in phase one & friends' "$OUT" \
        "next prints phase, position, model, ralph flag and text"
}

test_next_exits_one_when_every_spec_is_done() {
    sed -i 's/- \[ \]/- [x]/' "$PLAN"
    check next "$PLAN"
    assert_eq "1" "$CODE" "Nothing open must exit 1 so the loop ends"
    assert_eq "" "$OUT" "Nothing open prints nothing"
}

test_verify_reports_done_when_a_commit_checks_off_a_spec() {
    local snapshot
    snapshot=$("$CHECK" snapshot "$PLAN")
    build_one_spec
    check verify "$PLAN" $snapshot
    assert_eq "0" "$CODE" "Committed and checked off is done. Output: $OUT"
    assert_eq "done" "$OUT" "verify prints done"
}

test_verify_reports_no_progress_when_nothing_was_committed() {
    local snapshot
    snapshot=$("$CHECK" snapshot "$PLAN")
    check verify "$PLAN" $snapshot
    assert_eq "1" "$CODE" "A builder that claims done without a commit has not finished"
    assert_eq "no-progress" "$OUT" "verify prints no-progress"
}

test_verify_reports_no_progress_when_a_commit_does_not_check_off_the_spec() {
    local snapshot
    snapshot=$("$CHECK" snapshot "$PLAN")
    echo "code" > feature.php && git add feature.php && git commit -q -m "Code only"
    check verify "$PLAN" $snapshot
    assert_eq "1" "$CODE" "Code without checking off the spec is not a finished spec"
}

test_verify_reports_dirty_before_anything_else() {
    local snapshot
    snapshot=$("$CHECK" snapshot "$PLAN")
    build_one_spec
    echo "leftover" > leftover.txt
    check verify "$PLAN" $snapshot
    assert_eq "2" "$CODE" "Leftover changes must stop the loop even after a good commit"
    assert_eq "dirty" "$OUT" "verify prints dirty"
}

test_prompt_renders_the_builder_prompt_for_the_next_spec() {
    check prompt "$PLAN" "$RUN_DIR"
    assert_eq "0" "$CODE" "Prompt renders. Output: $OUT"
    assert_contains "$OUT" "Second spec in phase one & friends" "The spec text is carried verbatim"
    assert_contains "$OUT" "$PLAN" "The plan is named"
    assert_contains "$OUT" "$HARDY_DIR/templates" "The templates directory is named"
    assert_not_contains "$OUT" "{{" "No placeholders are left"
}

test_init_run_keeps_the_run_directory_out_of_git_status() {
    check init-run "$PLAN" "$RUN_DIR"
    assert_eq "0" "$CODE" "init-run succeeds. Output: $OUT"
    echo "log" > "$RUN_DIR/iteration-01.log"
    assert_eq "" "$(git status --porcelain)" "Run logs inside the repository must never make the tree dirty"
    assert_contains "$(cat "$RUN_DIR/summary.md")" "PLAN-001-sample" "The summary is started"
}

test_record_continues_after_done_and_logs_the_iteration() {
    "$CHECK" init-run "$PLAN" "$RUN_DIR"
    check record "$RUN_DIR" 1.2 "Second spec & friends" haiku done
    assert_eq "continue" "$OUT" "A finished spec moves on to the next"
    assert_contains "$(cat "$RUN_DIR/summary.md")" "| 1 | 1.2 | Second spec & friends | haiku | done |" \
        "Each iteration is a row in the summary"
}

test_record_retries_after_a_question_without_counting_a_failure() {
    "$CHECK" init-run "$PLAN" "$RUN_DIR"
    check record "$RUN_DIR" 1.2 "Spec" haiku question --max-failures 1
    assert_eq "retry" "$OUT" "After the Oracle answers, the same spec runs again"
    check record "$RUN_DIR" 1.2 "Spec" haiku failed --max-failures 2
    assert_eq "retry" "$OUT" "A question before must not count towards the failure limit"
}

test_record_hands_a_spec_to_the_session_after_repeated_failures() {
    "$CHECK" init-run "$PLAN" "$RUN_DIR"
    check record "$RUN_DIR" 1.2 "Spec" haiku failed --max-failures 2
    assert_eq "retry" "$OUT" "The first failure gets a fresh retry"
    check record "$RUN_DIR" 1.2 "Spec" haiku failed --max-failures 2
    assert_eq "takeover" "$OUT" "The second failure hands the spec to the main session"
}

test_record_resets_the_failure_count_on_another_spec() {
    "$CHECK" init-run "$PLAN" "$RUN_DIR"
    "$CHECK" record "$RUN_DIR" 1.2 "Spec" haiku failed --max-failures 2 >/dev/null
    check record "$RUN_DIR" 2.1 "Other" sonnet failed --max-failures 2
    assert_eq "retry" "$OUT" "Failures on one spec must not count against the next"
}

test_record_stops_at_the_iteration_limit() {
    "$CHECK" init-run "$PLAN" "$RUN_DIR"
    "$CHECK" record "$RUN_DIR" 1.2 "Spec" haiku done --max-iterations 2 >/dev/null
    check record "$RUN_DIR" 2.1 "Spec" sonnet done --max-iterations 2
    assert_eq "stop" "$OUT" "The run ends once the iteration budget is spent"
}

test_init_run_resets_counters_for_a_new_run() {
    "$CHECK" init-run "$PLAN" "$RUN_DIR"
    "$CHECK" record "$RUN_DIR" 1.2 "Spec" haiku done --max-iterations 2 >/dev/null
    "$CHECK" init-run "$PLAN" "$RUN_DIR"
    check record "$RUN_DIR" 2.1 "Spec" sonnet done --max-iterations 2
    assert_eq "continue" "$OUT" "A new run starts with a fresh iteration budget"
}

test_unknown_command_fails_with_usage() {
    check frobnicate
    assert_eq "2" "$CODE" "Unknown commands are rejected"
    assert_contains "$OUT" "Usage:" "The usage is shown"
}

test_result_parses_the_result_line_of_a_report_file() {
    printf 'work log\nHARDY_RESULT: question; which column?\n' > "$WORK/report.md"
    check result "$WORK/report.md"
    assert_eq "question" "$OUT" "Herdr reports are files; result reads their HARDY_RESULT line"
}

test_record_questions_between_failures_neither_count_nor_reset() {
    "$CHECK" init-run "$PLAN" "$RUN_DIR"
    "$CHECK" record "$RUN_DIR" 1.2 "Spec" haiku failed --max-failures 3 >/dev/null
    "$CHECK" record "$RUN_DIR" 1.2 "Spec" haiku question --max-failures 3 >/dev/null
    check record "$RUN_DIR" 1.2 "Spec" haiku failed --max-failures 3
    assert_eq "retry" "$OUT" "Two failures with a question in between are two failures, not three"
    check record "$RUN_DIR" 1.2 "Spec" haiku failed --max-failures 3
    assert_eq "takeover" "$OUT" "The third real failure hands over, so a question did not reset the count"
}

test_oracle_prompt_carries_the_query_verbatim() {
    printf 'ORACLE_QUERY\nQuestion: use & or \\1 in the column name?\n' > "$WORK/query.md"
    check oracle-prompt "$PLAN" "$WORK/query.md"
    assert_eq "0" "$CODE" "Oracle prompt renders. Output: $OUT"
    assert_contains "$OUT" 'Question: use & or \1 in the column name?' "The builder's query is carried literally"
    assert_contains "$OUT" "$PLAN" "The plan is named"
    assert_not_contains "$OUT" "{{" "No placeholders are left"
}

test_branch_creates_the_plan_feature_branch_from_develop() {
    git checkout -q -b elsewhere
    echo "unrelated" > other.txt && git add other.txt && git commit -q -m "Elsewhere"
    check branch "$PLAN"
    assert_eq "0" "$CODE" "branch succeeds. Output: $OUT"
    assert_eq "feature/PLAN-001-sample" "$(git branch --show-current)" "The run moves to the plan's feature branch"
    assert_eq "$(git rev-parse develop)" "$(git rev-parse HEAD)" "A new feature branch starts on develop, not on the current branch"
}

test_branch_reuses_an_existing_feature_branch() {
    git checkout -q -b feature/PLAN-001-sample
    echo "work" > work.txt && git add work.txt && git commit -q -m "Earlier work"
    local head
    head=$(git rev-parse HEAD)
    git checkout -q develop
    check branch "$PLAN"
    assert_eq "0" "$CODE" "branch succeeds. Output: $OUT"
    assert_eq "feature/PLAN-001-sample" "$(git branch --show-current)" "A resumed run continues on its branch"
    assert_eq "$head" "$(git rev-parse HEAD)" "Earlier work on the branch is kept"
}

test_branch_uses_the_git_flow_develop_branch() {
    git branch -m develop dev
    git config gitflow.branch.develop dev
    check branch "$PLAN"
    assert_eq "0" "$CODE" "branch succeeds with a renamed develop. Output: $OUT"
    assert_eq "$(git rev-parse dev)" "$(git rev-parse HEAD)" "The git flow develop branch is the base"
}

test_branch_fails_without_a_develop_branch() {
    git branch -m develop trunk
    check branch "$PLAN"
    assert_eq "2" "$CODE" "Without develop there is no base for a feature branch"
    assert_contains "$OUT" "develop" "The message names the missing branch"
}

test_commit_prefix_reads_the_current_branch() {
    git checkout -q -b release/0.4.0
    check commit-prefix
    assert_eq "0" "$CODE" "commit-prefix succeeds"
    assert_eq "RELEASE 0.4.0 |" "$OUT" "The prefix follows the current branch"
}

test_prompt_carries_the_commit_prefix_of_the_current_branch() {
    git checkout -q -b feature/PLAN-001-sample
    check prompt "$PLAN" "$RUN_DIR"
    assert_contains "$OUT" "PLAN-001 |" "Builders prefix their commits with the plan key"
}


# Puts the sample plan on its feature branch with one commit and status Complete.
complete_plan_on_feature_branch() {
    "$CHECK" branch "$PLAN" > /dev/null
    echo "feature work" > feature.txt
    sed -i 's/\*\*Status:\*\* In Progress/**Status:** Complete/' "$PLAN"
    git add feature.txt "$PLAN" && git commit -q -m "PLAN-001 | Complete plan"
}

test_finish_merges_a_complete_plan_into_develop_and_removes_the_branch() {
    complete_plan_on_feature_branch
    local feature_head
    feature_head=$(git rev-parse HEAD)
    check finish "$PLAN"
    assert_eq "0" "$CODE" "finish succeeds. Output: $OUT"
    assert_eq "develop" "$(git branch --show-current)" "The session ends on develop"
    assert_eq "2" "$(git log -1 --format=%p | wc -w | tr -d ' ')" "The merge keeps the feature history with a merge commit"
    assert_eq "$feature_head" "$(git log -1 --format=%P | awk '{print $2}')" "The feature branch is merged"
    assert_eq "PLAN-001 | Merge feature/PLAN-001-sample into develop" "$(git log -1 --format=%s)" "The merge commit carries the plan prefix"
    assert_eq "" "$(git branch --list feature/PLAN-001-sample)" "The finished feature branch is removed"
}

test_finish_refuses_a_plan_that_is_not_complete() {
    "$CHECK" branch "$PLAN" > /dev/null
    echo "feature work" > feature.txt && git add feature.txt && git commit -q -m "PLAN-001 | Work"
    check finish "$PLAN"
    assert_eq "2" "$CODE" "Only a completed and approved run is merged"
    assert_contains "$OUT" "In Progress" "The message names the actual status"
    assert_eq "feature/PLAN-001-sample" "$(git branch --show-current)" "Nothing moves"
}

test_finish_refuses_a_dirty_tree() {
    complete_plan_on_feature_branch
    echo "local" > notes.txt
    check finish "$PLAN"
    assert_eq "2" "$CODE" "Uncommitted work must never be carried into develop"
    assert_eq "feature/PLAN-001-sample" "$(git branch --show-current)" "Nothing moves"
}

test_finish_refuses_when_not_on_the_plan_feature_branch() {
    complete_plan_on_feature_branch
    git checkout -q develop
    check finish "$PLAN"
    assert_eq "2" "$CODE" "finish only merges from the plan's own branch"
    assert_contains "$OUT" "feature/PLAN-001-sample" "The message names the expected branch"
}

test_finish_aborts_a_conflicting_merge_and_leaves_develop_untouched() {
    complete_plan_on_feature_branch
    git checkout -q develop
    echo "develop work" > feature.txt && git add feature.txt && git commit -q -m "Conflicting work"
    local develop_head
    develop_head=$(git rev-parse HEAD)
    git checkout -q feature/PLAN-001-sample
    check finish "$PLAN"
    assert_eq "2" "$CODE" "A conflict needs the user"
    assert_contains "$OUT" "conflict" "The message says why"
    assert_eq "feature/PLAN-001-sample" "$(git branch --show-current)" "The session is back on the feature branch"
    assert_eq "$develop_head" "$(git rev-parse develop)" "develop is unchanged"
    assert_eq "" "$(git status --porcelain)" "No half-finished merge is left behind"
}
