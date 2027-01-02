#!/usr/bin/env python3
"""Turn the Playwright workflow into shell scripts, so that ci-local.sh runs the steps of the CI itself.

Usage: extract-steps.py <repository> <output directory> <PHP version>

Writes build/NN.sh (setup steps that need no running service), setup/NN.sh (the others) and
jobs/<job>/NN.sh (the steps of each job; one directory per partition). Steps with `uses:` (checkout,
caches, uploads) only make sense on GitHub and are skipped.
"""

import re
import sys
from pathlib import Path

import yaml

repo, out, php = Path(sys.argv[1]), Path(sys.argv[2]), sys.argv[3]
workspace = "/home/runner/work/chamilo-lms/chamilo-lms"


def write(path, step, values):
    def expand(text):
        text = re.sub(r"\$\{\{\s*(.+?)\s*\}\}", lambda m: str(values[m[1]]), str(text))
        return text

    # The token only raises GitHub's download limits, and there is none here.
    env = {k: expand(v) for k, v in (step.get("env") or {}).items() if "github.token" not in str(v)}
    exports = "".join(f"export {k}='{v}'\n" for k, v in env.items())
    path.parent.mkdir(parents=True, exist_ok=True)
    path.write_text(f"# {step['name']}\nset -eo pipefail\n{exports}{expand(step['run'])}")


common = {"github.workspace": workspace, "inputs.php-version": php, "matrix.php-versions": php}

action = yaml.safe_load((repo / ".github/actions/setup-chamilo-playwright/action.yml").read_text())
phase = "build"
for number, step in enumerate(action["runs"]["steps"], 1):
    if "run" not in step:
        if "setup-php" in step.get("uses", ""):
            sys.exit("This version of the CI installs PHP with setup-php, which only works on GitHub.")
        continue
    if "systemctl" in step["run"]:
        phase = "setup"
    write(out / phase / f"{number:02}.sh", step, common)

workflow = yaml.safe_load((repo / ".github/workflows/playwright.yml").read_text())
for name, job in workflow["jobs"].items():
    matrix = job["strategy"]["matrix"]
    for entry in matrix.get("include") or [{}]:
        values = common | {f"matrix.{key}": value for key, value in entry.items()}
        for number, step in enumerate(job["steps"], 1):
            if "run" in step:
                write(out / "jobs" / entry.get("partition", name) / f"{number:02}.sh", step, values)
