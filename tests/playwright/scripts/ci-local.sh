#!/bin/bash
# Run the Playwright jobs of the CI on your own machine, with the steps of the workflow itself.
#
#   tests/playwright/scripts/ci-local.sh [options] [job...]
#
# Jobs: the partitions of the "build" job (temp, rest-1, rest-2) and specialcases. Default: all, in parallel.
#
#   --php 8.3              PHP version (default: 8.3)
#   --db mariadb:10.11     image of the database server, mariadb:* or mysql:* (default: mariadb:10.11, like the CI)
#   --cpus 4 --memory 16g  limits per job, those of GitHub's runners (default: no limit)
#   --setup-only           install Chamilo and its fixtures, then stop
#   --keep                 keep the containers, to look into a failure
#
# It tests the last commit of the current checkout: changes that are not committed are not included.
# Each job has its own containers, and its database is in memory. Nothing is published on the network.
# The logs and results go to var/test-results/ci-local/<database>/<job>/.
#
# Needs Podman: the containers run systemd, because the setup configures the service of Apache.
# It does not reproduce the kernel, nor all the software that GitHub preinstalls.
set -euo pipefail

PHP=8.3 DB=mariadb:10.11 LIMITS=() KEEP='' SETUP_ONLY='' JOBS=()
while [ $# -gt 0 ]; do
    case $1 in
        --php) PHP=$2; shift 2 ;;
        --db) DB=$2; shift 2 ;;
        --cpus | --memory) LIMITS+=("$1=$2"); shift 2 ;;
        --keep) KEEP=1; shift ;;
        --setup-only) SETUP_ONLY=1; shift ;;
        -h | --help) sed -n '2,/^set -e/{/^set -e/d;s/^# \{0,1\}//;p}' "$0"; exit 0 ;;
        -*) echo "Unknown option: $1 (see --help)" >&2; exit 2 ;;
        *) JOBS+=("$1"); shift ;;
    esac
done
[ ${#JOBS[@]} -gt 0 ] || JOBS=(temp rest-1 rest-2 specialcases)

case $DB in
    mariadb:* | mysql:*) ;;
    *) echo "Unsupported database: $DB" >&2; exit 2 ;;
esac
command -v podman >/dev/null || { echo "Podman is required." >&2; exit 2; }

ROOT=$(git -C "$(dirname "$0")" rev-parse --show-toplevel)
OUT=$ROOT/var/test-results/ci-local/${DB/:/-}
IMAGE=localhost/chamilo-ci-local:php$PHP
RUN=chamilo-ci-$$
WORKSPACE=/home/runner/work/chamilo-lms/chamilo-lms
CONTEXT=$(mktemp -d)

# shellcheck disable=SC2329 # called by the trap
cleanup() {
    rm -rf "$CONTEXT"
    [ -n "$KEEP" ] || for job in "${JOBS[@]}"; do podman pod rm -f -t 5 "$RUN-$job" >/dev/null 2>&1 || true; done
}
trap cleanup EXIT
trap 'exit 130' INT TERM

mkdir -p "$OUT"
git clone -q --depth 1 "file://$ROOT" "$CONTEXT/repo"
cp -R "$ROOT"/tests/playwright/ci-local/. "$CONTEXT/"
echo "Commit $(git -C "$CONTEXT/repo" log -1 --format='%h %s')"
build() {
    podman build --shm-size 2g --ulimit nofile=65536:65536 "$@" >> "$OUT/build.log" 2>&1 \
        || { tail -40 "$OUT/build.log"; exit 1; }
}
echo "Preparing Chamilo on Ubuntu 26.04 (PHP $PHP): $OUT/build.log"
: > "$OUT/build.log"
build -t "$IMAGE" --build-arg PHP="$PHP" "$CONTEXT"

run_job() {
    local job=$1 pod=$RUN-$1 dir=$OUT/$1 code=0
    rm -rf "$dir" && mkdir -p "$dir"
    # One pod per job: the tests reach the database at 127.0.0.1, like a service container of GitHub.
    podman pod create --name "$pod" --shm-size 2g "${LIMITS[@]}" >/dev/null
    podman run -d --pod "$pod" --name "$pod-db" --tmpfs /var/lib/mysql \
        -e MYSQL_ROOT_PASSWORD=root "docker.io/library/$DB" >/dev/null
    podman run -d --pod "$pod" --name "$pod-app" --systemd=always --ulimit nofile=65536:65536 "$IMAGE" >/dev/null
    for _ in $(seq 120); do
        podman exec "$pod-db" sh -c 'mysqladmin ping -h 127.0.0.1 -uroot -proot || healthcheck.sh --connect --innodb_initialized' \
            >/dev/null 2>&1 && break
        sleep 1
    done
    podman exec "$pod-app" systemctl is-system-running --wait >/dev/null 2>&1 || true

    local steps=(/opt/ci/setup)
    [ -n "$SETUP_ONLY" ] || steps+=("/opt/ci/jobs/$job")
    podman exec -u runner -w "$WORKSPACE" "$pod-app" bash /opt/ci/run-steps.sh "${steps[@]}" > "$dir/run.log" 2>&1 || code=$?
    podman cp "$pod-app:/var/log/apache2/error.log" "$dir/apache-error.log" 2>/dev/null || true
    podman cp "$pod-app:$WORKSPACE/var/test-results/playwright" "$dir/playwright" 2>/dev/null || true
    [ -n "$KEEP" ] || podman pod rm -f -t 5 "$pod" >/dev/null 2>&1 || true
    if [ $code = 0 ]; then echo "PASSED  $job"; else echo "FAILED  $job: $dir/run.log"; fi
    return $code
}

echo "Running ${JOBS[*]} with $DB: $OUT/<job>/run.log"
pids=() failed=0
for job in "${JOBS[@]}"; do run_job "$job" & pids+=($!); done
for pid in "${pids[@]}"; do wait "$pid" || failed=1; done
[ -z "$KEEP" ] || echo "Containers kept. To remove them: podman pod rm -f $(printf "$RUN-%s " "${JOBS[@]}")"
exit $failed
