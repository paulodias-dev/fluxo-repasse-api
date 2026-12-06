#!/usr/bin/env python3
"""Cross-repository code gates, not homologation. No install, merge, deploy or live gateway calls."""
import argparse
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import sys

REPOS = ("api", "app", "flutter", "admin")
OWNER = "paulodias-dev"

def git(path, *args):
    return subprocess.run(["git", "-C", str(path), *args], check=True,
                          capture_output=True, text=True, timeout=15).stdout.strip()

def origin_matches(remote, name):
    allowed = (f"https://github.com/{OWNER}/{name}", f"git@github.com:{OWNER}/{name}",
               f"ssh://git@github.com/{OWNER}/{name}")
    return remote.removesuffix(".git") in allowed

def native_lock_ok(content):
    return all(re.search(r"^  " + name + r":\s*$", content, re.M)
               for name in ("in_app_purchase", "in_app_purchase_android"))

def preflight(root, suffix):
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
    if suffix == "api":
        commands = ["php", "composer", "bash"]
        files = ["composer.lock", "vendor/autoload.php", "phpunit.xml", "qa/run-local.sh"]
        if (path / "bootstrap/cache/config.php").exists():
            errors.append("cache Laravel presente")
        if not (path / ".env.testing").is_file() and not os.environ.get("APP_KEY"):
            errors.append("configure .env.testing exclusivo ou APP_KEY local de QA")
    elif suffix == "flutter":
        commands = ["flutter", "dart"]
        files = ["pubspec.yaml", "pubspec.lock"]
        lock = path / "pubspec.lock"
        if lock.is_file() and not native_lock_ok(lock.read_text(encoding="utf-8")):
            errors.append("pubspec.lock ainda não resolve os pacotes de compra nativa")
    else:
        commands = ["node", "npm"]
        files = ["package-lock.json", "node_modules/.bin/vite", "package.json"]
    for command in commands:
        if not shutil.which(command):
            errors.append("ferramenta ausente: " + command)
    for file in files:
        if not (path / file).exists():
            errors.append("pré-requisito ausente: " + file)
    return path, {"sha": sha, "preflight": "blocked" if errors else "ready", "issues": errors, "gates": []}

def run_gate(path, name, command, env):
    try:
        code = subprocess.run(command, cwd=path, env=env, timeout=1800).returncode
        return {"gate": name, "status": "passed" if code == 0 else "failed", "exit_code": code}
    except (OSError, subprocess.TimeoutExpired):
        return {"gate": name, "status": "blocked"}

def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--root", type=Path, default=Path(__file__).resolve().parents[2])
    parser.add_argument("--execute", action="store_true", help="Executa testes e builds locais, sem instalar dependências.")
    args = parser.parse_args()
    root = args.root.resolve()
    env = os.environ.copy()
    # API tests must never use a live MySQL database, mailer, queue or remote media.
    qa_env = dict(env, APP_ENV="testing", APP_DEBUG="false", QA_MODE="sqlite", DB_CONNECTION="sqlite",
                  DB_DATABASE=":memory:", DB_URL="", CACHE_STORE="array", MAIL_MAILER="array",
                  QUEUE_CONNECTION="sync", SESSION_DRIVER="array", MEDIA_DISK="local",
                  MEDIA_FALLBACK_DISK="local", MEDIA_MIRROR_DISK="")
    steps = {
        "api": [("composer", ["composer", "validate", "--strict", "--no-interaction"]),
                ("local_qa", ["bash", "qa/run-local.sh"])],
        "app": [("regression", ["npm", "run", "qa:release"]), ("build", ["npm", "run", "build"])],
        "flutter": [("locked_dependencies", ["flutter", "pub", "get", "--offline", "--enforce-lockfile"]),
                    ("analyze", ["flutter", "analyze", "--no-pub"]), ("test", ["flutter", "test", "--no-pub"])],
        "admin": [("test", ["npm", "test"]), ("build", ["npm", "run", "build"])]
    }
    report = {"schema": "fluxo-repasse-release-code-v1", "homologation": False, "executed": args.execute, "repositories": {}}
    for suffix in REPOS:
        path, result = preflight(root, suffix)
        report["repositories"][suffix] = result
        if args.execute and result["preflight"] == "ready":
            for name, command in steps[suffix]:
                gate = run_gate(path, name, command, qa_env if suffix == "api" else env)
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
        r["preflight"] == "ready" and len(r["gates"]) == len(steps[s]) + 1 and
        all(g["status"] == "passed" for g in r["gates"])
        for s, r in report["repositories"].items())
    report["status"] = "passed" if passed else ("preflight_only" if not args.execute else "blocked_or_failed")
    print(json.dumps(report, ensure_ascii=False, indent=2))
    return 0 if passed or (not args.execute and all(r["preflight"]=="ready" for r in report["repositories"].values())) else 1

if __name__ == "__main__":
    sys.exit(main())
