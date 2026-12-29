"""One generation run: fresh folder -> agent -> docker -> hidden tests -> results/runs.csv"""
import argparse, csv, hashlib, json, shutil, socket, subprocess, sys, time
import urllib.error, urllib.request
import xml.etree.ElementTree as ET
from datetime import datetime
from pathlib import Path

# The prompt is sent to every agent on stdin.
AGENTS = {
    "commandcode": ["command-code", "-p", "--output-format", "json", "--skip-onboarding", "--trust", "--yolo", "--max-turns", "200"],
    "claude": ["claude", "-p", "--output-format", "json", "--dangerously-skip-permissions"],
    "codex": ["codex", "exec", "--sandbox", "workspace-write", "--skip-git-repo-check", "--json", "-"],
}
MODULES = ["auth", "posts", "comments", "search", "roles", "tags", "attachments",
           "pagination", "notifications", "export"]
LEVELS = {"L1": ["modules", "api"]}
LEVELS["L2"] = LEVELS["L1"] + ["data", "security"]
LEVELS["L3"] = LEVELS["L2"] + ["product", "ui", "ux", "tests", "ops"]
ROOT = Path(__file__).resolve().parent.parent
FIELDS = ["run", "module", "level", "agent", "model", "status", "agent_seconds", "passed", "failed",
          "errors", "total", "leak_suspect", "recipes_sha256", "usage"]


def port_busy():
    with socket.socket() as s:
        return s.connect_ex(("127.0.0.1", 8000)) == 0


def port_stays_busy(seconds=60):
    end = time.time() + seconds  # Docker Desktop can release a port with a delay
    while port_busy() and time.time() < end:
        time.sleep(2)
    return port_busy()


def compose(folder, *args, log):
    return subprocess.run(["docker", "compose", *args], cwd=folder, stdout=log, stderr=subprocess.STDOUT).returncode


def prepare(folder, module, level):
    index = MODULES.index(module)
    source = ROOT / "benchmark" / (f"reference/{MODULES[index - 1]}" if index else "base")
    if not source.is_dir():
        sys.exit(f"Missing {source}")
    shutil.copytree(source, folder, ignore=shutil.ignore_patterns(
        "vendor", "node_modules", ".env", ".git", "NOTES.md", "BLOCKED.md", "recipes",
        ".commandcode"))  # learned preferences of the agent that built the reference
    later = set(MODULES[index + 1:])
    files = [ROOT / "recipes" / "stack.recipe"] + [
        f for kind in LEVELS[level] for f in sorted((ROOT / "recipes" / kind).rglob("*.recipe"))
        if f.stem not in later and not f.name.startswith("_")]
    digest = hashlib.sha256()
    for f in files:
        target = folder / f.relative_to(ROOT)
        target.parent.mkdir(parents=True, exist_ok=True)
        shutil.copy(f, target)
        digest.update(f.relative_to(ROOT).as_posix().encode() + f.read_bytes().replace(b"\r\n", b"\n"))
    missing = [f"{kind}/{module}" for kind in LEVELS["L1"] if not (ROOT / f"recipes/{kind}/{module}.recipe").is_file()]
    if missing:
        sys.exit(f"Missing recipes: {missing}")
    return digest.hexdigest()


def run_agent(folder, out, agent, model):
    command = list(AGENTS[agent])
    if model:
        at = len(command) - 1 if command[-1] == "-" else len(command)  # codex: "-" stays last
        command[at:at] = ["--model", model]
    command[0] = shutil.which(command[0]) or sys.exit(f"Not found in PATH: {command[0]}")
    prompt = (ROOT / "generator" / "master-prompt.md").read_bytes()
    start = time.time()
    with open(out / "agent.log", "wb") as log:
        try:
            code = subprocess.run(command, cwd=folder, input=prompt, stdout=log,
                                  stderr=subprocess.STDOUT, timeout=5400).returncode
        except subprocess.TimeoutExpired:
            code = "timeout"
    return code, round(time.time() - start)


def usage_from(log):
    found = ""
    for line in log.splitlines():
        try:
            found = json.dumps(json.loads(line)["usage"])
        except (ValueError, KeyError, TypeError):
            pass
    return found


def wait_for_app(seconds=300):
    end = time.time() + seconds
    while time.time() < end:
        try:
            urllib.request.urlopen(urllib.request.Request(
                "http://localhost:8000/api/login", headers={"Accept": "application/json"}), timeout=10)
            return True
        except urllib.error.HTTPError as e:
            if e.code < 500:
                return True
        except OSError:
            pass
        time.sleep(3)
    return False


def run_tests(out, module):
    files = [f"tests/test_{m}.py" for m in MODULES[:MODULES.index(module) + 1]]
    report = out / "junit.xml"
    with open(out / "pytest.log", "wb") as log:
        subprocess.run([sys.executable, "-m", "pytest", *files, f"--junitxml={report}"],
                       cwd=ROOT / "benchmark", stdout=log, stderr=subprocess.STDOUT)
    suite = ET.parse(report).getroot().find("testsuite")
    total, failed, errors, skipped = (int(suite.get(k)) for k in ("tests", "failures", "errors", "skipped"))
    return {"passed": total - failed - errors - skipped, "failed": failed, "errors": errors, "total": total}


def main():
    p = argparse.ArgumentParser()
    p.add_argument("module", choices=MODULES)
    p.add_argument("--agent", choices=AGENTS, default="commandcode")
    p.add_argument("--model")
    p.add_argument("--level", choices=LEVELS, default="L1")
    p.add_argument("--keep", action="store_true", help="leave the app running after the tests")
    a = p.parse_args()
    if port_busy():
        sys.exit("Port 8000 is busy. Find the old app with 'docker compose ls' and stop it.")

    run = f"{datetime.now():%m%d-%H%M%S}-{a.module}-{a.level}-{a.agent}".lower()
    folder = ROOT.parent / "runs" / run
    sha = prepare(folder, a.module, a.level)
    out = ROOT / "results" / "runs" / run
    out.mkdir(parents=True)
    row = dict(run=run, module=a.module, level=a.level, agent=a.agent, model=a.model or "default",
               recipes_sha256=sha)

    print(f"Agent is working in {folder} ...")
    code, row["agent_seconds"] = run_agent(folder, out, a.agent, a.model)
    log = (out / "agent.log").read_text(encoding="utf-8", errors="replace")
    row["usage"] = usage_from(log)
    # A hint only: the agent can reach the whole disk, so look for traces of the hidden files.
    row["leak_suspect"] = any(s in log.replace("\\", "/") for s in (f"{ROOT.name}/", "benchmark/"))
    notes = [n for n in ("NOTES.md", "BLOCKED.md") if (folder / n).is_file()]
    for n in notes:
        shutil.copy(folder / n, out / n)

    if "BLOCKED.md" in notes:
        row["status"] = "blocked"
    elif code not in (0, 8, "timeout"):  # 8 = turn limit: test what was built
        row["status"] = f"agent_exit_{code}"
    else:
        with open(out / "docker.log", "wb") as docker_log:
            compose(folder, "down", "-v", log=docker_log)  # the agent may have started it
            if port_stays_busy():
                row["status"] = "port_busy_after_agent"
            elif compose(folder, "up", "-d", "--build", log=docker_log) != 0 or not wait_for_app():
                row["status"] = "app_did_not_start"
                compose(folder, "logs", "--no-color", log=docker_log)
            else:
                time.sleep(5)
                row.update(run_tests(out, a.module), status=f"tested_agent_exit_{code}" if code else "tested")
            if not a.keep:
                compose(folder, "down", "-v", log=docker_log)

    table = ROOT / "results" / "runs.csv"
    new = not table.exists()
    with open(table, "a", newline="", encoding="utf-8") as f:
        writer = csv.DictWriter(f, FIELDS)
        if new:
            writer.writeheader()
        writer.writerow(row)
    print(*(f"{k}: {row.get(k, '')}" for k in FIELDS if k not in ("usage", "recipes_sha256")), sep="\n")
    print(f"Logs: {out}")


if __name__ == "__main__":
    main()