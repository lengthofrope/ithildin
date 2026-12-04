#!/usr/bin/env bash
#
# Plan readers for Hardy's build loop.
#
# Reads ANVIL-format plans: specs are checkbox items under "## Implementation
# Phases", grouped by "### Phase N:" headings, each phase with a "**Model:**"
# field and an optional "**Ralph:**" field. Sourced by check.sh and the
# tests; defines functions only.

HARDY_DEFAULT_MODEL="sonnet"

# Prints the number of unchecked specs in the plan's Implementation Phases.
hardy_open_specs() {
    local plan="$1"
    awk '
        /^## / { inside = ($0 ~ /^## Implementation Phases/) }
        inside && /^[[:space:]]*- \[ \]/ { open++ }
        END { print open + 0 }
    ' "$plan"
}

# Prints "phase<TAB>position<TAB>text" of the first unchecked spec, or nothing.
# The position counts every spec in the phase, checked or not.
hardy_next_spec() {
    local plan="$1"
    awk '
        /^## / { inside = ($0 ~ /^## Implementation Phases/) }
        !inside { next }
        /^### Phase [0-9]+/ { match($0, /[0-9]+/); phase = substr($0, RSTART, RLENGTH); position = 0; next }
        /^[[:space:]]*- \[[ xX]\]/ {
            position++
            if ($0 ~ /^[[:space:]]*- \[ \]/) {
                text = $0
                sub(/^[[:space:]]*- \[ \][[:space:]]*/, "", text)
                printf "%s\t%s\t%s\n", phase, position, text
                exit
            }
        }
    ' "$plan"
}

# Prints the model for a phase: haiku, sonnet or opus; fable only when
# HARDY_ALLOW_FABLE=1 (otherwise opus). Anything else falls back to sonnet.
hardy_phase_model() {
    local plan="$1" phase="$2" model
    model=$(awk -v target="$phase" '
        /^## / { inside = ($0 ~ /^## Implementation Phases/) }
        !inside { next }
        /^### Phase [0-9]+/ { match($0, /[0-9]+/); current = substr($0, RSTART, RLENGTH); next }
        current == target && /\*\*Model:\*\*/ {
            value = $0
            sub(/.*\*\*Model:\*\*[[:space:]]*/, "", value)
            sub(/[[:space:]]+$/, "", value)
            print tolower(value)
            exit
        }
    ' "$plan")
    case "$model" in
        haiku|sonnet|opus) echo "$model" ;;
        fable) [[ "${HARDY_ALLOW_FABLE:-0}" == "1" ]] && echo "fable" || echo "opus" ;;
        *) echo "$HARDY_DEFAULT_MODEL" ;;
    esac
}

# Prints yes when a phase's "**Ralph:**" field says yes (any case), else no.
hardy_phase_ralph() {
    local plan="$1" phase="$2" value
    value=$(awk -v target="$phase" '
        /^## / { inside = ($0 ~ /^## Implementation Phases/) }
        !inside { next }
        /^### Phase [0-9]+/ { match($0, /[0-9]+/); current = substr($0, RSTART, RLENGTH); next }
        current == target && /\*\*Ralph:\*\*/ {
            value = $0
            sub(/.*\*\*Ralph:\*\*[[:space:]]*/, "", value)
            print tolower(value)
            exit
        }
    ' "$plan")
    [[ "$value" == yes* ]] && echo "yes" || echo "no"
}

# Prints the value of the plan's Status field (bold optional, any case).
hardy_plan_status() {
    local plan="$1"
    grep -i -m1 -E '^\*{0,2}status:\*{0,2}' "$plan" \
        | sed -E 's/^\*{0,2}[Ss][Tt][Aa][Tt][Uu][Ss]:\*{0,2}[[:space:]]*//; s/[[:space:]]+$//'
}

# Prints done, question or failed from the last HARDY_RESULT line, else unknown.
hardy_parse_result() {
    local log="$1" result
    result=$(grep -E '^HARDY_RESULT:' "$log" | tail -n1 | sed -E 's/^HARDY_RESULT:[[:space:]]*([a-z]+).*/\1/')
    case "$result" in
        done|question|failed) echo "$result" ;;
        *) echo "unknown" ;;
    esac
}

# Prints the prompt template with its placeholders replaced literally. The
# commit prefix is optional; without one, commits get no prefix.
hardy_render_prompt() {
    local template="$1" plan="$2" phase="$3" position="$4" spec="$5" run_dir="$6" templates_dir="$7" prefix="${8:-}" content
    shopt -u patsub_replacement 2>/dev/null || true
    content=$(<"$template")
    content=${content//\{\{PLAN\}\}/$plan}
    content=${content//\{\{PHASE\}\}/$phase}
    content=${content//\{\{SPEC_INDEX\}\}/$position}
    content=${content//\{\{SPEC\}\}/$spec}
    content=${content//\{\{RUN_DIR\}\}/$run_dir}
    content=${content//\{\{TEMPLATES_DIR\}\}/$templates_dir}
    content=${content//\{\{COMMIT_PREFIX\}\}/${prefix:-none}}
    printf '%s\n' "$content"
}

# Prints the feature branch a plan is built on: feature/<plan file name>.
hardy_feature_branch() {
    local plan="$1"
    printf 'feature/%s\n' "$(basename "$plan" .md)"
}

# Prints the commit subject prefix for a branch, or nothing when it has none.
# feature/, bugfix/ and hotfix/ branches starting with a key (PLAN-001, ICE-704)
# give "KEY |"; release/, hotfix/ and support/ branches give "TYPE NAME |".
hardy_commit_prefix() {
    local branch="$1" type name
    [[ "$branch" == */* ]] || return 0
    type="${branch%%/*}"
    name="${branch#*/}"
    if [[ "$type" =~ ^(feature|bugfix|hotfix)$ && "$name" =~ ^([A-Z][A-Z0-9]*-[0-9]+) ]]; then
        printf '%s |\n' "${BASH_REMATCH[1]}"
        return 0
    fi
    case "$type" in
        release|hotfix|support) printf '%s %s |\n' "${type^^}" "$name" ;;
    esac
}
