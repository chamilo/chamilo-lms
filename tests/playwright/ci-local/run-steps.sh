#!/bin/bash
# Run the scripts of the given directories in order, each like a step of GitHub Actions.
export GITHUB_OUTPUT=/dev/null
set -a
# shellcheck disable=SC1091
[ ! -f /etc/environment ] || . /etc/environment
set +a
for step in $(printf '%s/*.sh ' "$@"); do
    echo "=== $(date -u +%T) $(head -1 "$step" | cut -c3-)"
    bash "$step" || { echo "=== FAILED: $(head -1 "$step" | cut -c3-)"; exit 1; }
done
echo "=== $(date -u +%T) done"
