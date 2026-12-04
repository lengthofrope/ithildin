#!/usr/bin/env bash
#
# Tests for ralph/lib.sh: reading plan state the way ANVIL documents store it.

setup() {
    source "$HARDY_DIR/scripts/lib.sh"
    PLAN="$TESTS_DIR/fixtures/PLAN-001-sample.md"
}

test_open_specs_counts_only_unchecked_specs_inside_implementation_phases() {
    assert_eq "4" "$(hardy_open_specs "$PLAN")" \
        "Open specs must ignore checked specs and checkboxes in Acceptance Criteria or Open Questions"
}

test_open_specs_is_zero_when_every_spec_is_checked() {
    local plan
    plan=$(mktemp)
    sed 's/- \[ \]/- [x]/' "$PLAN" > "$plan"
    assert_eq "0" "$(hardy_open_specs "$plan")" "A fully checked plan must report zero open specs"
    rm -f "$plan"
}

test_next_spec_returns_phase_position_and_text_of_first_open_spec() {
    assert_eq $'1\t2\tSecond spec in phase one & friends' "$(hardy_next_spec "$PLAN")" \
        "Next spec must be phase 1, position 2 (position counts checked specs too)"
}

test_next_spec_is_empty_when_nothing_is_open() {
    local plan
    plan=$(mktemp)
    sed 's/- \[ \]/- [x]/' "$PLAN" > "$plan"
    assert_eq "" "$(hardy_next_spec "$plan")" "No open spec must give empty output"
    rm -f "$plan"
}

test_phase_model_reads_the_model_field_of_the_phase() {
    assert_eq "haiku" "$(hardy_phase_model "$PLAN" 1)" "Phase 1 declares haiku"
}

test_phase_model_falls_back_to_sonnet_for_placeholder_or_missing_model() {
    assert_eq "sonnet" "$(hardy_phase_model "$PLAN" 2)" "A template placeholder is not a valid model"
    assert_eq "sonnet" "$(hardy_phase_model "$PLAN" 9)" "A missing phase falls back to the default"
}

test_phase_model_downgrades_fable_to_opus_unless_explicitly_allowed() {
    assert_eq "opus" "$(HARDY_ALLOW_FABLE=0 hardy_phase_model "$PLAN" 3)" \
        "Fable is expensive and must never be used without explicit permission"
    assert_eq "fable" "$(HARDY_ALLOW_FABLE=1 hardy_phase_model "$PLAN" 3)" \
        "With HARDY_ALLOW_FABLE=1 the declared fable model is used"
}

test_plan_status_reads_bold_or_plain_status_case_insensitively() {
    local plan
    plan=$(mktemp)
    assert_eq "In Progress" "$(hardy_plan_status "$PLAN")" "Bold status field"
    printf '# PLAN-002: X\n\nstatus: Approved\n' > "$plan"
    assert_eq "Approved" "$(hardy_plan_status "$plan")" "Plain lowercase status field"
    rm -f "$plan"
}

test_parse_result_takes_the_last_result_line() {
    local log
    log=$(mktemp)
    printf 'HARDY_RESULT: failed; first try\nnoise\nHARDY_RESULT: done; spec built\n' > "$log"
    assert_eq "done" "$(hardy_parse_result "$log")" "The last HARDY_RESULT line wins"
    rm -f "$log"
}

test_parse_result_is_unknown_without_a_valid_result_line() {
    local log
    log=$(mktemp)
    printf 'the session crashed\nHARDY_RESULT: maybe\n' > "$log"
    assert_eq "unknown" "$(hardy_parse_result "$log")" "Missing or invalid result must be unknown, never done"
    rm -f "$log"
}

test_render_prompt_keeps_special_characters_in_spec_text_literal() {
    local template rendered
    template=$(mktemp)
    printf 'Plan {{PLAN}} phase {{PHASE}}.{{SPEC_INDEX}}: {{SPEC}} (runs in {{RUN_DIR}}, templates in {{TEMPLATES_DIR}})\n' > "$template"
    rendered=$(hardy_render_prompt "$template" "docs/p.md" "2" "3" 'a & b \1 / c' "/tmp/run" "/skills/hardy/templates")
    assert_eq 'Plan docs/p.md phase 2.3: a & b \1 / c (runs in /tmp/run, templates in /skills/hardy/templates)' "$rendered" \
        "Ampersands, backslashes and slashes in a spec must not be interpreted"
    rm -f "$template"
}

test_phase_ralph_reads_yes_or_no_case_insensitively() {
    assert_eq "yes" "$(hardy_phase_ralph "$PLAN" 1)" "Phase 1 is marked for Ralph"
    assert_eq "no" "$(hardy_phase_ralph "$PLAN" 3)" "Phase 3 is marked 'No' and must read as no"
}

test_phase_ralph_defaults_to_no_when_the_field_is_missing() {
    assert_eq "no" "$(hardy_phase_ralph "$PLAN" 2)" \
        "Without an explicit Ralph field a phase stays in-session; unattended work must be opted into"
}

test_parse_result_recognises_a_question_for_the_oracle() {
    local log
    log=$(mktemp)
    printf 'ORACLE_QUERY\nQuestion: which table?\nHARDY_RESULT: question; which table?\n' > "$log"
    assert_eq "question" "$(hardy_parse_result "$log")" "A builder question must be routed to the Oracle"
    rm -f "$log"
}

test_parse_result_no_longer_accepts_blocked() {
    local log
    log=$(mktemp)
    printf 'HARDY_RESULT: blocked; old style\n' > "$log"
    assert_eq "unknown" "$(hardy_parse_result "$log")" "Questions go to the Oracle; 'blocked' is not a builder result"
    rm -f "$log"
}

test_feature_branch_is_named_after_the_plan_file() {
    assert_eq "feature/PLAN-001-sample" "$(hardy_feature_branch "docs/anvil/plans/PLAN-001-sample.md")" \
        "A plan is built on feature/<plan file name without .md>"
}

test_commit_prefix_takes_the_plan_or_ticket_key_from_feature_and_bugfix_branches() {
    assert_eq "PLAN-001 |" "$(hardy_commit_prefix "feature/PLAN-001-foundation")" "Feature branch of a plan"
    assert_eq "PLAN-012 |" "$(hardy_commit_prefix "bugfix/PLAN-012-fix-undo")" "Bugfix branch of a plan"
    assert_eq "ICE-704 |" "$(hardy_commit_prefix "feature/ICE-704")" "Jira-style key without a description"
}

test_commit_prefix_names_release_hotfix_and_support_branches_by_version() {
    assert_eq "RELEASE 0.4.0 |" "$(hardy_commit_prefix "release/0.4.0")" "Release branch"
    assert_eq "HOTFIX 0.4.1 |" "$(hardy_commit_prefix "hotfix/0.4.1")" "Hotfix branch named by version"
    assert_eq "SD-923 |" "$(hardy_commit_prefix "hotfix/SD-923-login")" "Hotfix branch named by ticket"
    assert_eq "SUPPORT 0.3 |" "$(hardy_commit_prefix "support/0.3")" "Support branch"
}

test_commit_prefix_is_empty_on_branches_without_a_key() {
    assert_eq "" "$(hardy_commit_prefix "develop")" "develop has no prefix"
    assert_eq "" "$(hardy_commit_prefix "main")" "main has no prefix"
    assert_eq "" "$(hardy_commit_prefix "feature/hardy-git-flow-branches")" "A feature without a key has no prefix"
}
