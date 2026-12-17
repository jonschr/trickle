#!/usr/bin/env python3
"""Run isolated checks without WordPress bootstrapping, network calls or site writes.

Use --wordpress-core /path/to/wordpress for additional core API fixture checks.
Site integration scripts remain opt-in and require their named disposable peers.
"""
import argparse
import ast
from pathlib import Path
import subprocess
import sys

ROOT = Path(__file__).resolve().parents[1]
PHP_FIXTURES = """
activation-missing activation-redirect activation-verification ajax-diagnostics backup-cleanup change-backups
class-loading commit-authentication commit-maintenance comparison-cleanup connection-management component-comparison component-versions controller-session
database-exclusions database-failure-diagnostics database-prefix deferred-cleanup diagnostic-report directory-replacement force-retransfer
image-size-review file-digest framed-package host-auth http-auth http-auth-connections live-access live-checkpoints live-stream media-snapshots missing-transfer media-publication installed-verification loader-endpoint loader-maintenance loader-refresh
package-digest performance performance-timing post-cron prepare-policy preset-lock private-storage request-data request-pacing progress-activity progress-cancellation recent-records replacement-copy replacement-progress runtime-lock
setup-hash-reuse site-names source-budget source-symlinks startup-failures symlink-inventory
timeline-estimates transfer-history transfer-checkpoints transfer-fast-path transfer-settings
ui-presets update-access update-authentication update-failure update-package-safety verification-progress
""".split()


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--wordpress-core", type=Path)
    args = parser.parse_args()
    commands = [["node", str(p.relative_to(ROOT))] for p in sorted((ROOT / "tests").glob("*.js"))]
    commands += [["php", "tests/" + name + ".php"] for name in PHP_FIXTURES]
    commands.append(["php", "-d", "memory_limit=128M", "tests/checkpoint-memory.php", "large"])
    commands.append(["php", "-d", "opcache.enable_cli=1", "-d", "opcache.enable_file_override=1",
                     "-d", "opcache.file_update_protection=0", "tests/directory-replacement.php", "opcache"])
    commands.append(["php", "-d", "opcache.enable_cli=1", "-d", "opcache.enable_file_override=1",
                     "-d", "opcache.file_update_protection=0", "tests/loader-maintenance.php", "cached-missing"])
    commands.append(["php", "-d", "disable_functions=disk_free_space,set_time_limit", "tests/change-backups.php"])
    commands.append(["php", "-d", "disable_functions=disk_free_space,set_time_limit", "tests/host-functions.php"])
    commands.append(["php", "-d", "disable_functions=disk_free_space,set_time_limit", "tests/source-budget.php"])
    for mode in ["missing", "false", "throw"]:
        commands.append(["php", "-d", "disable_functions=openssl_digest", "tests/package-digest.php", mode])
        commands.append(["php", "-d", "disable_functions=openssl_digest", "tests/file-digest.php", mode])
    if args.wordpress_core:
        core = args.wordpress_core.resolve()
        if not (core / "wp-includes/pluggable.php").is_file():
            parser.error("--wordpress-core must contain WordPress core files; wp-config is never loaded")
        commands.append(["php", "tests/controller-cookies.php", str(core)])
        commands.append(["php", "tests/loader-maintenance.php", "all", str(core)])
        commands.append(["php", "tests/replacements.php", str(core)])
        commands += [["php", "tests/security-core.php", str(core), mode]
                     for mode in ["admin", "ajax", "anonymous", "invalid", "bad-nonce"]]
    commands.append(["php", "-d", "disable_functions=is_file", "tests/media-paths.php"])
    for policy in ["sensitive", "insensitive"]:
        commands.append(["php", "-d", "disable_functions=is_file", "tests/case-collisions.php", policy])
    commands.append(["php", "-d", "disable_functions=mysqli_thread_id", "tests/database-export-options.php"])
    commands.append([sys.executable, "tests/security.py"])
    failures = []
    for command in commands:
        label = " ".join(command)
        try:
            result = subprocess.run(command, cwd=ROOT, capture_output=True, text=True, timeout=60)
            passed = result.returncode == 0
            output = result.stdout + result.stderr
        except (OSError, subprocess.TimeoutExpired) as error:
            passed, output = False, str(error)
        print(("PASS " if passed else "FAIL ") + label, flush=True)
        if not passed:
            failures.append(label)
            print(output[-12000:], flush=True)
    for path in sorted((ROOT / "tests").glob("*.py")):
        ast.parse(path.read_text(), filename=str(path))
    print(f"{len(commands) - len(failures)}/{len(commands)} isolated checks passed; Python syntax checked.")
    return bool(failures)


if __name__ == "__main__":
    sys.exit(main())
