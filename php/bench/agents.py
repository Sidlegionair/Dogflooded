"""Aggregate operator-recorded matched agent trials. Never launch servers or agents."""
import argparse
import json
import math
from pathlib import Path

ARMS = ("vanilla", "boost", "graph", "dog", "dog_boost", "dog_boost_rtk")
PAIRS = (("vanilla", "boost"), ("vanilla", "graph"), ("vanilla", "dog"),
         ("graph", "dog"), ("boost", "dog_boost"), ("dog", "dog_boost"),
         ("dog_boost", "dog_boost_rtk"))
COUNTS = ("input", "cached", "output", "calls", "ms")
PRICES = ("input", "cached", "output")


def summary(rows, rates):
    wins = sum(r["success"] for r in rows)
    totals = {k: sum(r[k] for r in rows) for k in COUNTS}
    cost = ((totals["input"] - totals["cached"]) * rates["input"]
            + totals["cached"] * rates["cached"] + totals["output"] * rates["output"]) / 1e6
    return {**totals, "accuracy": wins / len(rows), "estimated_usd": cost,
            "usd_per_success": cost / wins if wins else None}


def report(data):
    rates = data["usd_per_million"]
    if not isinstance(rates, dict) or set(rates) != set(PRICES) or any(
        type(v) not in (int, float) or not math.isfinite(v) or v < 0 for v in rates.values()
    ):
        raise ValueError("Invalid USD rates")
    runs = {arm: {} for arm in ARMS}
    settings = None
    for row in data["runs"]:
        key = (row["task"], row["repeat"])
        setup = (row["model"], row["revision"], row["settings"])
        if any(not isinstance(s, str) or not s.strip() for s in (*setup, key[0])):
            raise ValueError("Missing task or experiment identifiers")
        if settings is not None and settings != setup:
            raise ValueError("Mixed models, revisions or settings")
        settings = setup
        group = runs[row["arm"]]
        if any(type(row[k]) is not int or row[k] < 0 for k in (*COUNTS, "repeat")):
            raise ValueError("Expected nonnegative integer counts")
        if key in group or row["cached"] > row["input"] or type(row["success"]) is not bool:
            raise ValueError("Duplicate trial or invalid usage or outcome")
        group[key] = row
    if not runs["vanilla"] or any(group.keys() != runs["vanilla"].keys() for group in runs.values()):
        raise ValueError("Each task and repeat needs all six arms")
    results = {arm: summary(group.values(), rates) for arm, group in runs.items()}
    deltas = {}
    for before, after in PAIRS:
        a, b = results[before], results[after]
        deltas[f"{after} minus {before}"] = {
            k: b[k] - a[k] if a[k] is not None and b[k] is not None else None for k in a
        }
    return {"setup": settings, "trials_per_arm": len(runs["vanilla"]),
            "usd_per_million": rates, "totals": results, "changes": deltas}


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("file", type=Path)
    try:
        records = json.loads(parser.parse_args().file.read_text(encoding="utf-8"))
        print(json.dumps(report(records), indent=2, allow_nan=False))
    except (OSError, KeyError, ValueError, TypeError, OverflowError) as error:
        parser.error(str(error))
