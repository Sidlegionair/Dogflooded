# Retrieval benchmarks

## Reproduce

From php/ after Composer installation, run the following. Both invocations create and delete their own temporary synthetic application and private cache. No customer data or application bootstrap is used.

```sh
php bench/run.php 100 2
php bench/run.php 625 1
```

[100 modules, two rounds](php/bench/results/100.json) · [625 modules, one round](php/bench/results/625.json)

Local run on Linux x86-64, PHP CLI 8.4.27, SQLite 3.46.1, AMD EPYC 9V45 host, two CPU quota. Each run starts with an empty index. Source files have just been generated and may already be in the OS page cache. These are single-run observations, not service-level guarantees.

| Metric | 1,600 PHP files | 10,000 PHP files |
|---|---:|---:|
| Symbols / edges | 4,800 / 8,800 | 30,000 / 55,000 |
| Cold index, ms | 556.669 | 3,419.837 |
| One changed file, ms | 39.746 | 206.539 |
| PHP peak allocated during indexing and timed loop | 10 MiB | 16 MiB |
| SQLite after close, bytes | 5,275,648 | 31,985,664 |
| Timed calls | 1,800 | 5,625 |
| Timed loop including scoring, ms | 450.394 | 10,481.056 |
| Acknowledged repeats returned as references | 300/300 | 1,875/1,875 |

Nearest-rank warm latencies in milliseconds, with 600 or 1,875 samples per tool. Each task performs a fully qualified name search, forced implementation slice and one-hop outbound graph query through Engine in the same process. No stdio or model latency is included.

| Files | Tool | p50 | p95 | p99 |
|---:|---|---:|---:|---:|
| 1,600 | Search | 0.5877 | 0.8496 | 1.4405 |
| 1,600 | Slice | 0.0646 | 0.1379 | 0.1938 |
| 1,600 | Graph | 0.0305 | 0.0660 | 0.1493 |
| 10,000 | Search | 4.0793 | 6.8273 | 14.8079 |
| 10,000 | Slice | 0.1065 | 0.2376 | 0.5201 |
| 10,000 | Graph | 0.0442 | 0.1119 | 0.1804 |

Each normal single-file edit changed one indexed file. Refresh still reads and hashes the entire eligible tree. The first request after a two-second interval can absorb that scan. The percentiles do not capture all such stalls. The 1,600-file timed loop finished before the first interval.

## Accuracy and source volume

Each module repeats the same artificial patterns with different names. The manifest contains three retrieval tasks and seven hand-labelled internal method calls per module. All top results and expected slice markers matched. Direct internal call precision and recall were both 1.0 on 700 and 4,375 labels respectively. Scoring includes inferred calls and excludes constructors, builtins, unresolved targets and framework relationships. Do not extrapolate to dynamic Laravel behaviour.

For each run the first 100 payroll probes retrieved the requested symbol and all labelled direct targets within 1,200 estimated source tokens. All 100 found the expected test and route via reverse impact. This checks inclusion only. Extra context and practical task completion were not scored.

Naive full-file retrieval used an estimated 132,600 and 414,375 source tokens. Forced slices used 45,200 and 141,250, a **65.91% reduction** on each workload. The estimate rounds bytes divided by 3.7 upward per fragment. It excludes tool descriptions, metadata, model messages and client overhead. The duplicate probe is separate from the timed workload.

## Agent comparison and integration status

| Configuration | Evidence |
|---|---|
| A · Filesystem | Deterministic full-file volume only |
| B · Filesystem + RTK | RTK unavailable |
| C · Filesystem + RTK + Code Graph | Integrations unavailable |
| D · Filesystem + RTK + Dogflooded | Standalone Engine retrieval measured only |

No matched agent runs, billed tokens, inference costs, session compaction counts or end-to-end accuracy were measured. Keep Code Graph. A replacement decision requires repeating identical tasks with the same model, reasoning effort, budget, clean contexts and blinded correctness checks across available configurations.

The Codex CLI 0.172.0-alpha.2 accepted the README TOML under an isolated CODEX_HOME. JSON examples passed syntax checks. OpenCode, Cursor and Claude Code were unavailable for live checks. No global configurations were changed. The actual stdio handshake and all nine tools were exercised through tests/protocol.py. Linux syscall tracing of this harness observed no network calls. Clean production and development installs used an offline Composer cache. tests/checkout.py switched branches in a real disposable Git repository, verified expected declarations and checked for source changes or executed bootstrap traps.

[GitHub Actions](https://github.com/Sidlegionair/Dogflooded/actions/runs/51535696247) passed on PHP 8.3 and 8.4, including PHPUnit, maximum PHPStan, style, stdio, Git checkout and a small benchmark smoke test.
