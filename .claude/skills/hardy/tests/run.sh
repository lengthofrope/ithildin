#!/usr/bin/env bash
#
# Minimal, dependency-free test runner for the Hardy Ralph scripts.
#
# Sources every tests/*.test.sh file, runs each function whose name starts
# with "test_" in a fresh subshell, and reports failures with their messages.
# Usage: tests/run.sh [filter]   (filter matches test function names)

set -uo pipefail

TESTS_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
HARDY_DIR="$(dirname "$TESTS_DIR")"
export TESTS_DIR HARDY_DIR

FILTER="${1:-}"
PASSED=0
FAILED=0
FAILURES=()

# Fails the current test with a message unless both values are equal.
assert_eq() {
    local expected="$1" actual="$2" message="$3"
    if [[ "$expected" != "$actual" ]]; then
        printf '%s\n  expected: %q\n  actual:   %q\n' "$message" "$expected" "$actual" >&2
        exit 1
    fi
}

# Fails the current test with a message unless the haystack contains the needle.
assert_contains() {
    local haystack="$1" needle="$2" message="$3"
    if [[ "$haystack" != *"$needle"* ]]; then
        printf '%s\n  missing: %q\n  in:      %q\n' "$message" "$needle" "$haystack" >&2
        exit 1
    fi
}

# Fails the current test with a message when the haystack contains the needle.
assert_not_contains() {
    local haystack="$1" needle="$2" message="$3"
    if [[ "$haystack" == *"$needle"* ]]; then
        printf '%s\n  unexpected: %q\n  in:         %q\n' "$message" "$needle" "$haystack" >&2
        exit 1
    fi
}

export -f assert_eq assert_contains assert_not_contains

for test_file in "$TESTS_DIR"/*.test.sh; do
    tests=$(bash -c "source '$test_file'; declare -F" | awk '{print $3}' | grep '^test_' || true)
    for test_name in $tests; do
        if [[ -n "$FILTER" && "$test_name" != *"$FILTER"* ]]; then
            continue
        fi
        output=$( (
            set -e
            source "$test_file"
            if declare -F setup >/dev/null; then setup; fi
            "$test_name"
        ) 2>&1 )
        status=$?
        if [[ $status -eq 0 ]]; then
            PASSED=$((PASSED + 1))
            printf '.'
        else
            FAILED=$((FAILED + 1))
            FAILURES+=("$(basename "$test_file"): $test_name"$'\n'"$output")
            printf 'F'
        fi
    done
done

printf '\n\n'
for failure in "${FAILURES[@]}"; do
    printf 'FAIL %s\n\n' "$failure"
done
printf '%d passed, %d failed\n' "$PASSED" "$FAILED"
[[ $FAILED -eq 0 ]]
