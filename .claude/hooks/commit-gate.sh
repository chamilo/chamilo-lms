#!/usr/bin/env bash
# PreToolUse hook (matcher: Bash). Before a `git commit`, makes Claude confirm the
# AGENTS.md Rule 13 (OWASP) and Rule 14 (docs and instructions for agents) checks for the code being committed.
#
# The first attempt for a given set of changes is denied with instructions; the retry
# of the same changes passes. If the changes differ (more edits after the review), it
# denies again. This guarantees the check was requested, not that it was done well.

input=$(cat)
command=$(jq -r '.tool_input.command // ""' <<<"$input")

# Only act on git commit (also behind rtk, env prefixes, `git -C dir commit`, chained commands).
grep -Eq '(^|[;&|[:space:]])(rtk[[:space:]]+)?git([[:space:]]+-[^[:space:]]+([[:space:]]+[^-[:space:]][^[:space:]]*)?)*[[:space:]]+commit([[:space:]]|$)' <<<"$command" || exit 0

# The repository the commit goes to: the session's current directory (a worktree has its own),
# then a `cd <dir>` before the commit and a `git -C <dir>`, each relative to the previous one.
cwd=$(jq -r '.cwd // empty' <<<"$input")
cd "${cwd:-$CLAUDE_PROJECT_DIR}" || exit 0
cd_dir=$(sed -nE 's/^(.*[;&|][[:space:]]*)?cd[[:space:]]+([^;&|[:space:]]+).*[[:space:]]commit([[:space:]].*)?$/\2/p' <<<"$command" | tr -d "\"'")
[ -n "$cd_dir" ] && { cd "${cd_dir/#\~/$HOME}" || exit 0; }
c_dir=$(sed -nE 's/.*git[[:space:]]+(-[^[:space:]]+[[:space:]]+)*-C[[:space:]]+([^[:space:]]+).*/\2/p' <<<"$command" | tr -d "\"'")
[ -n "$c_dir" ] && { cd "${c_dir/#\~/$HOME}" || exit 0; }
cd "$(git rev-parse --show-toplevel 2>/dev/null)" || exit 0

# This hook runs before the command does, so files staged by a `git add` in the same command are not
# staged yet and the checks below would see nothing. Make the staging a command of its own.
if grep -Eq '(^|[;&|[:space:]])(rtk[[:space:]]+)?git([[:space:]]+-[^[:space:]]+([[:space:]]+[^-[:space:]][^[:space:]]*)?)*[[:space:]]+add([[:space:]]|$)' <<<"$command"; then
    echo "Run git add and git commit as separate commands: this check reads the staged changes before the command runs." >&2
    exit 2
fi

# `git commit -a` commits tracked changes that are not staged yet.
if grep -Eq '[[:space:]](-[a-zA-Z]*a[a-zA-Z]*|--all)([[:space:]]|$)' <<<"$command"; then
    diff_args=(HEAD)
else
    diff_args=(--cached)
fi

scope='^(src/|assets/vue/|public/main/)'
files=$(git diff "${diff_args[@]}" --name-only | grep -E "$scope")
[ -z "$files" ] && exit 0

sid=$(jq -r '.session_id // "nosession"' <<<"$input")
state="/tmp/commit-gate-$sid"
hash=$(git diff "${diff_args[@]}" -- $files | sha1sum | cut -d' ' -f1)
[ "$(cat "$state" 2>/dev/null)" = "$hash" ] && exit 0
echo "$hash" > "$state"

cat >&2 <<EOF
Commit blocked once, per AGENTS.md. Before committing these changes, do these checks, then re-run the same commit:

- Rule 13 (OWASP): review every new/modified file in the commit (CSRF/GET, access control, SQLi, XSS, open redirects, mass parameter manipulation). Fix anything found. No per-item report needed; just make sure the review really happened. Before calling a finding a vulnerability, read SECURITY.md; report it only through a private GitHub security advisory, and keep exploit details out of the commit message.
- Rule 14 (docs): decide whether this is a new or substantially modified feature. If yes, document it in English in the docs repo (all branch, 3.x/en/) before committing. If not, say so in one line.
- Rule 14 (instructions for agents): search AGENTS.md, .agents/skills/ and .claude/commands/ for the names you change (classes, commands, scripts, settings, components). Correct what is no longer true in the same pull request.

Files in scope:
$files
EOF
exit 2
