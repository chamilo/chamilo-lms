#!/usr/bin/env bash
# Stop hook: fixes the coding style of the changed PHP files with ECS, then checks them with Psalm.
# Exit code 2 blocks the stop and sends stderr back to Claude.
#
# PHP runner: "php", or the command in CHAMILO_PHP (same variable as tests/scripts/git-hooks/pre-push).

set -uo pipefail

input=$(cat)
cd "${CLAUDE_PROJECT_DIR:-.}" || exit 0

# Modified, added and untracked PHP files that still exist. With -z, a rename gives "R  new\0old".
files=()
skip_next=0
while IFS= read -r -d '' entry; do
    if [ "$skip_next" = 1 ]; then
        skip_next=0
        continue
    fi
    status=${entry:0:2}
    path=${entry:3}
    [[ $status == R* || $status == C* ]] && skip_next=1
    [[ $path == *.php && -f $path ]] && files+=("$path")
done < <(git status --porcelain -z --untracked-files=all)

if [ ${#files[@]} -eq 0 ]; then
    exit 0
fi

read -ra php <<<"${CHAMILO_PHP:-php}"

# Without PHP, stop_hook_active cannot be read and a failing check would block every stop.
if ! "${php[@]}" -v >/dev/null 2>&1; then
    echo '{"systemMessage": "php-quality-stop.sh: PHP cannot run, ECS and Psalm were skipped. Install PHP or set CHAMILO_PHP (see CONTRIBUTING.md)."}'
    exit 0
fi

active=$("${php[@]}" -r 'echo (json_decode(stream_get_contents(STDIN), true)["stop_hook_active"] ?? false) ? 1 : 0;' <<<"$input")
if [ "$active" != 0 ]; then
    exit 0
fi

# ECS only on the paths of ecs.php: it would rewrite legacy files that are not in its scope.
# Keep the paths and the skipped files in sync with ecs.php, like the pre-push hook.
ecs_files=()
for file in "${files[@]}"; do
    case "$file" in
        src/CoreBundle/Component/HTMLPurifier/Filter/AllowIframes.php | \
            src/CoreBundle/Traits/Repository/* | \
            src/CourseBundle/Component/* | \
            src/CoreBundle/Entity/ResourceInterface.php)
            ;;
        src/* | tests/CoreBundle/* | tests/CourseBundle/*)
            ecs_files+=("$file")
            ;;
    esac
done

failed=0
if [ ${#ecs_files[@]} -gt 0 ]; then
    if ! ecs_report=$("${php[@]}" vendor/bin/ecs check --no-blink --fix --no-progress-bar --no-interaction --no-ansi -- "${ecs_files[@]}" 2>&1); then
        printf 'ECS could not fix every coding standard error:\n%s\n\n' "$ecs_report" >&2
        failed=1
    fi
fi

if ! psalm_report=$("${php[@]}" vendor/bin/psalm --show-info=false --no-progress --monochrome -- "${files[@]}" 2>&1); then
    printf 'Psalm found errors:\n%s\n' "$psalm_report" >&2
    failed=1
fi

[ "$failed" = 1 ] && exit 2
exit 0
