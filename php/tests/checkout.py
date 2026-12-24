"""Exercise a real Git branch switch in an isolated synthetic target, never a user's checkout."""

import json
import os
from pathlib import Path
import subprocess
import tempfile

from protocol import SERVER, request, call


def test_checkout(base):
    app = base / "application"
    app.mkdir()
    environment = {**os.environ, "HOME": str(base), "XDG_CACHE_HOME": str(base / "cache"),
                   "GIT_CONFIG_NOSYSTEM": "1", "GIT_CONFIG_GLOBAL": os.devnull}

    def git(*args):
        return subprocess.check_output(
            ["git", "-c", "user.name=Fixture", "-c", "user.email=fixture@example.invalid",
             "-c", "core.hooksPath=/dev/null", *args], cwd=app, env=environment,
            stderr=subprocess.STDOUT,
        )

    git("init", "-b", "first")
    (app / "composer.json").write_text('{"autoload":{"files":["bootstrap.php"]}}')
    (app / "vendor").mkdir()
    for path in ("vendor/autoload.php", "bootstrap.php"):
        (app / path).write_text("<?php file_put_contents(__DIR__.'/EXECUTED', 'unsafe');")
    (app / "A.php").write_text("<?php class OldPolicy {}")
    git("add", ".")
    git("commit", "-m", "Original")
    git("switch", "-c", "second")
    (app / "A.php").write_text("<?php class NewPolicy {}")
    (app / "B.php").write_text("<?php class Bonus extends NewPolicy {}")
    git("add", ".")
    git("commit", "-m", "Changed")
    with subprocess.Popen([SERVER, "--root", app, "--refresh-ms", "0"],
                          stdin=subprocess.PIPE, stdout=subprocess.PIPE,
                          text=True, env=environment) as process:
        def send(message):
            print(message, file=process.stdin, flush=True)

        try:
            send(request("initialize", 1, protocolVersion="2025-11-25",
                         capabilities={}, clientInfo={"name": "checkout", "version": "1"}))
            assert "result" in json.loads(process.stdout.readline())
            send(request("notifications/initialized", None))
            for number, branch in enumerate(["second", "first", "second"], 2):
                git("switch", branch)
                send(call(number, "code_search", kind="class"))
                result = json.loads(process.stdout.readline())["result"]
                names = [s["id"] for s in json.loads(result["content"][0]["text"])["symbols"]]
                assert names == (["OldPolicy"] if branch == "first" else ["Bonus", "NewPolicy"])
                assert not git("status", "--porcelain", "--untracked-files=all")
        finally:
            process.stdin.close()
            assert process.wait(timeout=10) == 0


if __name__ == "__main__":
    with tempfile.TemporaryDirectory() as directory:
        test_checkout(Path(directory))
    print("Branch switch, execution traps and source integrity passed")
