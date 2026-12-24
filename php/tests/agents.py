"""Arithmetic fixtures only. No agent or Laravel process runs here."""
import importlib.util
import json
import re
import tomllib
import unittest
from pathlib import Path

root = Path(__file__).resolve().parents[1]
spec = importlib.util.spec_from_file_location("matrix", root / "bench/agents.py")
matrix = importlib.util.module_from_spec(spec)
spec.loader.exec_module(matrix)


class Matrix(unittest.TestCase):
    def setUp(self):
        self.rows = [dict(arm=arm, model="fixture", settings="fixed", revision="test",
                          task="one", repeat=i, input=100, cached=40, output=10,
                          calls=2, ms=50, success=i == 0 and arm != "graph")
                     for arm in matrix.ARMS for i in range(2)]
        self.data = dict(usd_per_million=dict(input=2, cached=1, output=4), runs=self.rows)

    def test_accounting(self):
        self.rows[-1]["calls"] = 1
        result = matrix.report(self.data)
        self.assertAlmostEqual(result["totals"]["dog"]["usd_per_success"], .0004)
        self.assertEqual(result["totals"]["dog"]["accuracy"], .5)
        self.assertIsNone(result["changes"]["dog minus graph"]["usd_per_success"])
        self.assertEqual(result["changes"]["dog_boost_rtk minus dog_boost"]["calls"], -1)

    def test_invalid(self):
        for change in (dict(model="other"), dict(cached=101), dict(success=1),
                       dict(repeat=1), dict(task="missing"), dict(calls=-1)):
            with self.assertRaises(ValueError):
                matrix.report(dict(self.data, runs=[self.rows[0] | change, *self.rows[1:]]))

    def test_client_examples(self):
        section = (root.parent / "README.md").read_text().split("## Connect a client")[1].split("## Try")[0]
        toml, claude, opencode = re.findall(r"```(?:toml|json)\n(.*?)```", section, re.S)
        for group in (tomllib.loads(toml)["mcp_servers"], json.loads(claude)["mcpServers"],
                      json.loads(opencode)["mcp"]):
            self.assertEqual(set(group), {"dogflooded", "laravel-boost"})
            for name, cfg in group.items():
                cmd = cfg["command"]
                argv = cmd if isinstance(cmd, list) else [cmd, *cfg["args"]]
                self.assertEqual(argv, ["php", "/work/application/artisan", "boost:mcp"]
                                 if name == "laravel-boost" else
                                 ["php", "/opt/Dogflooded/php/bin/dogflooded", "--root", "/work/application"])


if __name__ == "__main__":
    unittest.main()
