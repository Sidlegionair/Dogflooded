"""Offline MCP stdio smoke test. Run with python3 tests/protocol.py."""

import json
import os
from pathlib import Path
import subprocess
import tempfile


SERVER = Path(__file__).resolve().parents[1] / "bin" / "dogflooded"


def request(method, ident, **params):
    data = {"jsonrpc": "2.0", "method": method}
    if ident is not None:
        data["id"] = ident
    if params:
        data["params"] = params
    return json.dumps(data)


def call(ident, tool, **args):
    return request("tools/call", ident, name=tool, arguments=args)


def exercise(root):
    messages = [
        request("initialize", 1, protocolVersion="2025-11-25",
                capabilities={}, clientInfo={"name": "offline-test", "version": "1"}),
        request("notifications/initialized", None),
        request("tools/list", 2),
        call(3, "code_search", query="Payroll"),
        call(4, "code_slice", symbol="Payroll::total", mode="implementation"),
        call(5, "code_status"),
        call(6, "code_orient"),
        call(7, "code_reset", scope="session"),
        call(8, "code_reset", scope="index"),
        call(9, "code_slice", symbol="Payroll::total", force=1),
        call(10, "code_search", root="/"),
        call(11, "code_search", limit=-1),
        call(12, "code_reset"),
        call(13, "code_slice", symbol="Payroll", mode="eval"),
        call(14, "shell"),
        call(15, "code_graph", symbol="Payroll", depth=9),
        call(16, "code_graph", symbol="Payroll", direction="out", type="implements"),
        call(17, "code_impact", symbol="Payroll::total"),
        call(18, "code_tests", path="Payroll.php"),
        call(19, "code_context", task="Payroll", entryPoints=["Payroll::total"]),
        call(20, "code_impact", path="Payroll.php", symbol="Payroll"),
        call(21, "code_tests"),
        call(22, "code_slice", symbol="Payroll::total", mode="dependencies", dependencies=["Payroll"]),
        call(23, "code_slice", symbol="Payroll::total", verbose=True),
        call(24, "code_context", task="Payroll", entryPoints=["Payroll::total"], verbose=True),
        call(25, "code_slice", symbol="Payroll::total", knownRef="bad"),
        call(26, "code_context", task="Hoe bereken ik het totaal van het salaris?"),
        call(27, "code_context", task="Eindstaat"),
        call(28, "code_graph", symbol="issue", type="return_call", direction="out"),
        call(29, "code_graph", symbol="choose", type="calls", direction="out"),
        "{",
        " " * 262144 + request("ping", "discarded"),
        request("ping", "still-alive"),
    ]
    completed = subprocess.run(
        [SERVER, "--root", root, "--exclude", "Ignored.php",
         "--exclude=Excluded.php", "--refresh-ms", "0"],
        input="\n".join(messages) + "\n", text=True, capture_output=True,
        env={**os.environ, "DOGFLOODED_VOCABULARY": json.dumps({"Eindstaat": "payroll total"}),
             "XDG_CACHE_HOME": str(root.parent / "cache")},
        check=True, timeout=20,
    )
    assert not completed.stderr, completed.stderr
    assert "PayrollHidden" not in completed.stdout
    replies = [json.loads(line) for line in completed.stdout.splitlines()]
    assert all(r["jsonrpc"] == "2.0" for r in replies)
    assert [r.get("id") for r in replies] == [*range(1, 30), None, "still-alive"]
    assert replies[0]["result"]["protocolVersion"] == "2025-11-25"
    assert replies[0]["result"]["capabilities"] == {"tools": {}}
    tools = replies[1]["result"]["tools"]
    assert {t["name"] for t in tools} == {
        "code_context", "code_impact", "code_tests", "code_search", "code_orient", "code_slice", "code_status", "code_reset", "code_graph",
    }
    assert all(t["inputSchema"]["additionalProperties"] is False for t in tools)
    for response in replies[2:8]:
        result = response["result"]
        assert not result.get("isError"), response
        text = result["content"][0]["text"]
        json.loads(text)
        if response["id"] == 3:
            assert "Payroll::total" in text
        if response["id"] == 4:
            assert "return 731;" in text
    for response in replies[8:15]:
        assert response["error"]["code"] == -32602, response
    graph = json.loads(replies[15]["result"]["content"][0]["text"])
    assert graph["edges"][0]["target"] == "Payable"
    for index in (16, 17, 18, 21):
        assert not replies[index]["result"].get("isError"), replies[index]
    for index in (19, 20):
        assert replies[index]["error"]["code"] == -32602, replies[index]
    assert "return 731;" in replies[18]["result"]["content"][0]["text"]
    def payload(ident):
        return json.loads(replies[ident - 1]["result"]["content"][0]["text"])

    assert payload(26)["items"][0]["id"] == "Payroll::total"
    assert payload(27)["items"][0]["id"] == "Payroll::total"
    assert payload(28)["edges"][0]["target"] == "Payroll::total"
    assert {e["target"] for e in payload(29)["edges"]} == {"Monthly::pay", "Weekly::pay"}
    compact, verbose = payload(4), payload(23)
    assert set(compact) == {"source", "at", "ref"}
    assert compact["source"] == verbose["source"]
    assert compact["at"] == f'{verbose["path"]}:{verbose["line"]}'
    assert len(verbose["hash"]) == 64 and "ref" not in verbose
    assert payload(22)["dependencies"][0]["id"] == "Payroll"
    assert "hash" not in payload(22)["dependencies"][0]
    items, details = payload(19)["items"], payload(24)["items"]
    assert items and len(items) == len(details)
    for item, detail in zip(items, details):
        assert all(item[key] == detail[key] for key in ("id", "source", "reason"))
        assert "ref" in item and "hash" in detail
    assert replies[24]["error"]["code"] == -32602
    assert replies[-2]["error"]["code"] == -32700
    assert replies[-1]["result"] == {}


def main():
    with tempfile.TemporaryDirectory() as directory:
        root = Path(directory) / "app"
        root.mkdir()
        (root / "Choice.php").write_text("<?php function choose($ok) { $s = $ok ? new Monthly : new Weekly; $s->pay(); }")
        (root / "Factory.php").write_text("<?php class Factory { function make(): Payroll {} }")
        (root / "Issue.php").write_text("<?php function issue(Factory $f) { $f->make()->total(); }")
        (root / "Payroll.php").write_text(
            "<?php interface Payable {} class Payroll implements Payable { public function total(): int { return 731; } }"
        )
        for name in ("Ignored", "Excluded"):
            (root / f"{name}.php").write_text(f"<?php class PayrollHidden{name} {{}}")
        before = {p.name: p.read_bytes() for p in root.iterdir()}
        exercise(root)
        assert before == {p.name: p.read_bytes() for p in root.iterdir()}
        for args in ([], ["--root", root, "--root", root], ["--root", root, "--bad"]):
            result = subprocess.run([SERVER, *args], input=b"", capture_output=True, timeout=5)
            assert result.returncode == 2 and not result.stdout
    print("MCP stdio smoke test passed")


if __name__ == "__main__":
    main()
