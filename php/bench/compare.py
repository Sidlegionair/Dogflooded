"""Compare read payloads on fresh synthetic files. Never invoke a target application's tools."""

import json
import math
import os
from pathlib import Path
import subprocess
import tempfile

PACKAGE = Path(__file__).resolve().parents[1]


def run(directory):
    root = directory / "fixture"
    env = {**os.environ, "HOME": str(directory), "XDG_CACHE_HOME": str(directory / "cache"),
           "XDG_CONFIG_HOME": str(directory / "config"), "XDG_DATA_HOME": str(directory / "data"),
           "RTK_NO_TELEMETRY": "1"}
    subprocess.run(["php", PACKAGE / "bench/generate.php", root, "10"], env=env, check=True)
    tasks = json.loads((root / "manifest.json").read_text())["tasks"]
    stats = {name: {"estimatedTokens": 0, "markerHits": 0} for name in ("file", "rtk", "slice", "mcpText")}
    with subprocess.Popen(["php", PACKAGE / "bin/dogflooded", "--root", root],
                          stdin=subprocess.PIPE, stdout=subprocess.PIPE, env=env, text=True) as server:
        def send(method, params, ident=None):
            data = dict(jsonrpc="2.0", method=method, params=params)
            if ident is not None:
                data["id"] = ident
            print(json.dumps(data), file=server.stdin, flush=True)
            if ident is not None:
                return json.loads(server.stdout.readline())["result"]

        try:
            send("initialize", dict(protocolVersion="2025-11-25", capabilities={},
                                    clientInfo=dict(name="bench", version="1")), 1)
            send("notifications/initialized", {})
            for i, task in enumerate(tasks, 2):
                path = root / task["path"]
                result = send("tools/call", dict(name="code_slice", arguments=dict(symbol=task["symbol"])), i)
                content = result["content"][0]["text"]
                read = subprocess.run(["rtk", "read", path], cwd=root, env=env,
                                      capture_output=True, check=True).stdout
                for name, body in {"file": path.read_bytes(), "rtk": read,
                                   "slice": json.loads(content)["source"].encode(),
                                   "mcpText": content.encode()}.items():
                    stats[name]["estimatedTokens"] += math.ceil(len(body) / 3.7)
                    stats[name]["markerHits"] += int(task["contains"].encode() in body)
        finally:
            server.stdin.close()
            server.wait(timeout=10)
    version = subprocess.check_output(["rtk", "--version"], env=env, text=True).strip()
    print(json.dumps(dict(tasks=len(tasks), rtk=version, results=stats), indent=2))


if __name__ == "__main__":
    with tempfile.TemporaryDirectory() as temp:
        run(Path(temp))
