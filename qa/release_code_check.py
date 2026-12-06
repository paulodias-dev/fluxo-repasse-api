#!/usr/bin/env python3
"""Cross-repository code gates, not homologation. Optional locked install; no merge, deploy or live gateway calls."""
import argparse
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import sys
from release_environment import api_env, web_env, tool_env, preparation_issues, dependency_command

REPOS = ("api", "app", "flutter", "admin")
OWNER = "paulodias-dev"

def git(path, *args):
    return subprocess.run(["git", "-C", str(path), *args], check=True,
                          capture_output=True, text=True, timeout=15).stdout.strip()

def origin_matches(remote, name):
    allowed = (f"https://github.com/{OWNER}/{name}", f"git@github.com:{OWNER}/{name}",
               f"ssh://git@github.com/{OWNER}/{name}")
    return remote.removesuffix(".git") in allowed

NATIVE_PACKAGES = ("in_app_purchase", "in_app_purchase_android",
                   "in_app_purchase_platform_interface", "in_app_purchase_storekit")

def native_lock_ok(content):
    # Presence of names alone is not a resolved hosted lock. Pub verifies hashes
    # again via --enforce-lockfile; this check only fails fast on incomplete entries.
    for name in NATIVE_PACKAGES:
        match = re.search(r"^  " + name + r":\s*\n(.*?)(?=^  \S|^\S|\Z)",
                          content, re.M | re.S)
        if not match:
            return False
        block = match.group(1)
        if not (re.search(r"^    source: hosted\s*$", block, re.M)
                and re.search(r'^      sha256: ["\']?[0-9a-f]{64}["\']?\s*$', block, re.M)
                and re.search(r'^    version: ["\']?\d+\.\d+\.\d+[^\s"\']*["\']?\s*$', block, re.M)):
            return False
    return True

def isolated_api_env(env):
    return api_env(env)


def preflight(root, suffix, preparing=False):
    name = "fluxo-repasse-" + suffix
    path = root / name
    errors = []
    sha = None
    try:
        if not path.is_dir() or Path(git(path, "rev-parse", "--show-toplevel")).resolve() != path.resolve():
            errors.append("diretório não é a raiz do repositório esperado")
        elif not origin_matches(git(path, "remote", "get-url", "origin"), name):
            errors.append("origin incompatível")
        else:
            sha = git(path, "rev-parse", "HEAD")
            if git(path, "status", "--porcelain"):
                errors.append("árvore de trabalho não limpa")
    except (OSError, subprocess.SubprocessError):
        errors.append("não foi possível verificar repositório Git")
    errors.extend(preparation_issues(path, suffix))
    if suffix == "api":
        commands = ["php", "composer", "bash"]
        files = ["composer.lock", "composer.json", "phpunit.xml", "qa/run-local.sh"]
        if not preparing:
            files.append("vendor/autoload.php")
    elif suffix == "flutter":
        commands = ["flutter", "dart", "python3"]
        files = ["pubspec.yaml", "pubspec.lock", "tool/test_ios_target.py"]
        lock = path / "pubspec.lock"
        if lock.is_file() and not native_lock_ok(lock.read_text(encoding="utf-8")):
            errors.append("pubspec.lock ainda não resolve os pacotes de compra nativa")
    else:
        commands = ["node", "npm"]
        files = ["package-lock.json", "package.json"]
        if not preparing:
            files.append("node_modules/.bin/vite")
    for command in commands:
        if not shutil.which(command):
            errors.append("ferramenta ausente: " + command)
    for file in files:
        if not (path / file).exists():
            errors.append("pré-requisito ausente: " + file)
    return path, {"sha": sha, "preflight": "blocked" if errors else "ready", "issues": errors, "gates": []}

def run_gate(path, name, command, env):
    try:
        # Gate logs are separate from the final machine-readable JSON report.
        code = subprocess.run(command, cwd=path, env=env, timeout=1800, stdout=sys.stderr).returncode
        return {"gate": name, "status": "passed" if code == 0 else "failed", "exit_code": code}
    except (OSError, subprocess.TimeoutExpired):
        return {"gate": name, "status": "blocked"}

def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--root", type=Path, default=Path(__file__).resolve().parents[2])
    parser.add_argument("--execute", action="store_true", help="Executa testes e builds locais, sem instalar dependências de aplicativo.")
    parser.add_argument("--prepare", action="store_true", help="Instala dependências pelos locks versionados em clones QA limpos; requer rede e --execute.")
    parser.add_argument("--native-builds", action="store_true", help="Autoriza builds debug Android e iOS sem assinatura; exige SDKs nativos e caches.")
    args = parser.parse_args()
    if (args.native_builds or args.prepare) and not args.execute:
        parser.error("--native-builds e --prepare exigem --execute")
    root = args.root.resolve()
    env = os.environ.copy()
    # API tests must never use a live MySQL database, mailer, queue or remote media.
    qa_env = isolated_api_env(env)
    browser_env = web_env(env)
    native_env = tool_env(env)
    steps = {
        "api": [("composer", ["composer", "validate", "--strict", "--no-interaction"]),
                ("qa_shell", ["bash", "qa/selftest.sh"]),
                ("ops_shell", ["bash", "ops/selftest.sh"]),
                ("production_guards", ["bash", "ops/preflight-selftest.sh"]),
                ("mysql_guards", ["php", "qa/mysql-local-safety.test.php"]),
                ("native_states", ["php", "qa/native-store-state.test.php"]),
                ("pint", ["php", "vendor/bin/pint", "--test"]),
                ("phpunit", ["php", "artisan", "test"])],
        "app": [("regression", ["npm", "run", "qa:release"]), ("lint", ["npm", "run", "lint"]), ("build", ["npm", "run", "build"])],
        "flutter": [("native_scaffold", ["python3", "tool/test_ios_target.py"]),
                    ("locked_dependencies", ["flutter", "pub", "get", "--offline", "--enforce-lockfile"]),
                    ("analyze", ["flutter", "analyze", "--no-pub"]), ("test", ["flutter", "test", "--no-pub"])],
        "admin": [("test", ["npm", "test"]), ("build", ["npm", "run", "build"])]
    }
    # Native compile evidence is required to claim a full code gate, even on Linux.
    native_steps = [
        ("android_compile", ["flutter", "build", "apk", "--debug", "--no-pub",
                             "--dart-define=API_BASE_URL=https://example.invalid"]),
        ("ios_compile", ["flutter", "build", "ios", "--debug", "--no-codesign", "--no-pub",
                         "--dart-define=API_BASE_URL=https://example.invalid"]),
    ]
    steps["flutter"] += native_steps
    report = {"schema": "fluxo-repasse-release-code-v3", "homologation": False,
              "executed": args.execute, "prepare_requested": args.prepare,
              "native_builds_requested": args.native_builds, "repositories": {}}
    for suffix in REPOS:
        channel_env = qa_env if suffix == "api" else (native_env if suffix == "flutter" else browser_env)
        preparation = None
        if args.prepare:
            path, initial = preflight(root, suffix, preparing=True)
            if initial["preflight"] == "ready":
                preparation = run_gate(path, "install_locked", dependency_command(suffix), channel_env)
            else:
                preparation = {"gate": "install_locked", "status": "blocked", "issues": initial["issues"]}
        path, result = preflight(root, suffix)
        if args.prepare and initial["sha"] != result["sha"]:
            preparation = {"gate": "install_locked", "status": "failed", "reason": "HEAD alterado na preparação"}
        result["preparation"] = preparation
        report["repositories"][suffix] = result
        if args.execute and result["preflight"] == "ready" and (preparation is None or preparation["status"] == "passed"):
            for name, command in steps[suffix]:
                if name in ("android_compile", "ios_compile") and not args.native_builds:
                    gate = {"gate": name, "status": "blocked", "reason": "build nativo não autorizado"}
                elif name == "ios_compile" and sys.platform != "darwin":
                    gate = {"gate": name, "status": "blocked", "reason": "macOS/Xcode necessários"}
                else:
                    gate = run_gate(path, name, command, channel_env)
                result["gates"].append(gate)
                if suffix == "flutter" and name == "locked_dependencies" and gate["status"] != "passed":
                    break
            try:
                if git(path, "rev-parse", "HEAD") != result["sha"] or git(path, "status", "--porcelain"):
                    result["gates"].append({"gate": "revision_unchanged", "status": "failed"})
                else:
                    result["gates"].append({"gate": "revision_unchanged", "status": "passed"})
            except (OSError, subprocess.SubprocessError):
                result["gates"].append({"gate": "revision_unchanged", "status": "blocked"})
    passed = args.execute and all(
        r["preflight"] == "ready" and (r["preparation"] is None or r["preparation"]["status"] == "passed") and len(r["gates"]) == len(steps[s]) + 1 and
        all(g["status"] == "passed" for g in r["gates"])
        for s, r in report["repositories"].items())
    report["status"] = "passed" if passed else ("preflight_only" if not args.execute else "blocked_or_failed")
    print(json.dumps(report, ensure_ascii=False, indent=2))
    return 0 if passed or (not args.execute and all(r["preflight"]=="ready" for r in report["repositories"].values())) else 1

if __name__ == "__main__":
    sys.exit(main())
