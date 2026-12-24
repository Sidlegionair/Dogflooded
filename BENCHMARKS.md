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
| Symbols / edges | 4,800 / 9,000 | 30,000 / 56,250 |
| Cold index, ms | 799.100 | 4,107.845 |
| One changed file, ms | 23.741 | 103.018 |
| PHP peak allocated during indexing and timed loop | 10 MiB | 22 MiB |
| SQLite after close, bytes | 5,550,080 | 33,689,600 |
| Timed calls | 1,800 | 5,625 |
| Timed loop including scoring, ms | 478.777 | 10,905.748 |
| Acknowledged repeats returned as references | 300/300 | 1,875/1,875 |

Nearest-rank warm latencies in milliseconds, with 600 or 1,875 samples per tool. Each task performs a fully qualified name search, forced implementation slice and one-hop outbound graph query through Engine in the same process. No stdio or model latency is included.

| Files | Tool | p50 | p95 | p99 |
|---:|---|---:|---:|---:|
| 1,600 | Search | 0.6055 | 0.8719 | 0.9992 |
| 1,600 | Slice | 0.0836 | 0.1819 | 0.2959 |
| 1,600 | Graph | 0.0327 | 0.0849 | 0.1392 |
| 10,000 | Search | 4.4933 | 7.4734 | 9.3977 |
| 10,000 | Slice | 0.1917 | 0.4395 | 0.8702 |
| 10,000 | Graph | 0.0587 | 0.1430 | 0.2509 |

Each normal single-file edit changed one indexed file. Both incremental probes used a 1 ms interval, waited 3 ms after a same-size rename and hashed just one file. Refresh still enumerates every eligible path. Startup, periodic integrity checks and strict mode read the entire tree. The first request after a two-second interval can absorb that scan. The percentiles do not capture all such stalls. The 1,600-file timed loop finished before the first interval.

## Accuracy and source volume

Each module repeats the same artificial patterns with different names. The manifest contains three retrieval tasks and seven hand-labelled internal method calls per module. All top results and expected slice markers matched. Direct internal call precision and recall were both 1.0 on 700 and 4,375 labels respectively. Scoring includes inferred calls and excludes constructors, builtins, unresolved targets and framework relationships. Do not extrapolate to dynamic Laravel behaviour.

For each run the first 100 payroll probes retrieved the requested symbol and all labelled direct targets within 1,200 estimated source tokens. All 100 found the expected test and route via reverse impact. This checks inclusion only. Extra context and practical task completion were not scored.

Naive full-file retrieval used an estimated 132,600 and 414,375 source tokens. Forced slices used 45,200 and 141,250, a **65.91% reduction** on each workload. The estimate rounds bytes divided by 3.7 upward per fragment. It excludes tool descriptions, metadata, model messages and client overhead. The duplicate probe is separate from the timed workload.

## Matched read comparison

With RTK OSS 1.4.0 on PATH run `python3 bench/compare.py` from php/. This harness generates ten fresh synthetic modules, sets a temporary home and compares 30 known-target read operations. RTK runs externally in the harness only. All 30 expected source markers were present in each representation. [Raw results](php/bench/results/read.json)

| Representation | Estimated tokens |
|---|---:|
| Direct file bytes | 6,630 |
| RTK read stdout | 6,630 |
| Dogflooded source only | 2,260 |
| Source wrapped in a single JSON field | 2,410 |
| Dogflooded verbose MCP text | 4,320 |
| Dogflooded default MCP text | 2,900 |

The default saves **56.26%** against either file reader, up from 34.84% with verbose metadata. All 30 decoded fragments matched the verbose source byte for byte, matched its SHA-256 and appeared in the expected file. These checks do not prove semantic equivalence or task accuracy.

The JSON source field and escaping added about 150 estimated tokens. Other fields added 1,910 in verbose mode and 490 in the new default, a 74.35% drop in metadata overhead. The complete result text fell 32.87%. Both variants were requested separately without acknowledgements. No savings from skipped reads are included.

This compares RTK's default file reader only. Shell output, Git, model reasoning, discovery, protocol framing and tool schema overhead are outside this comparison.

## Agent comparison and integration status

| Configuration | Evidence |
|---|---|
| A · Filesystem | Deterministic full-file volume only |
| B · Filesystem + RTK | RTK read payload measured above |
| C · Filesystem + RTK + Code Graph | No existing Code Graph instance or version identified |
| D · Filesystem + RTK + Dogflooded | Standalone Engine retrieval measured only |

A synthetic Codex CLI baseline ended before inference with HTTP 401 during authentication. No matched agent runs, billed tokens, inference costs, session compaction counts or end-to-end accuracy were measured. Keep Code Graph. A replacement decision requires repeating identical tasks with the same model, reasoning effort, budget, clean contexts and blinded correctness checks across available configurations.

Isolated local checks used the actual server with a disposable PHP directory. Codex app-server 0.172.0-alpha.2 listed all nine tools. Claude Code 2.1.358 and OpenCode 1.19.6 reported connected. Cursor Agent CLI 2026.12.23-045d656 reported ready. This checks local MCP connectivity only. GUI behavior and model-driven tool selection remain untested. No global configurations were changed. The actual stdio handshake and all nine tools were exercised through tests/protocol.py. Linux syscall tracing of this harness observed no network calls. Clean production and development installs used an offline Composer cache. tests/checkout.py switched branches in a real disposable Git repository, verified expected declarations and checked for source changes or executed bootstrap traps.

[GitHub Actions](https://github.com/Sidlegionair/Dogflooded/actions/runs/51535696247) passed on PHP 8.3 and 8.4, including PHPUnit, maximum PHPStan, style, stdio, Git checkout and a small benchmark smoke test.

## 0.4.0 bilingual ranking and indexing

Run `php bench/dutch.php` in php/ to reproduce the [current rankings](php/bench/results/dutch.json). The [baseline](php/bench/results/dutch-before.json) used the same harness against e32e93d. Each language used 15 paired tasks on one synthetic payroll module without entry points. Success requires the exact expected method ID. MRR averages reciprocal rank with misses scored zero.

| Language | First before → after | Top three before → after | MRR before → after |
|---|---|---|---|
| Dutch | 0 → 12 | 0 → 15 | 0.022 → 0.900 |
| English | 5 → 12 | 8 → 15 | 0.438 → 0.900 |

These prompts informed vocabulary tuning. This regression set cannot establish performance on unseen repositories or agent task accuracy. The service dispatch tests check specific expected alternatives and invalidation. Production precision and recall remain unmeasured.

The [new 625-module run](php/bench/results/dispatch-625.json) used `php bench/run.php 625 1`. Compared with the earlier 625-module snapshot above, cold indexing increased from 4.11 to 7.39 seconds, index size from 33.69 to 50.88 MB and one-file refresh from 103 to 135 ms. The refresh hashed one file. Warm p95 was 5.70 ms for symbol search and 0.117 ms for graph traversal. All 100 seeded payroll probes passed for context, related tests and routes. These are individual runs on synthetic data. They do not isolate the cost of each change.

## Matched agent comparison

The earlier filesystem comparisons measure retrieval only. No six-arm agent results are available. From php/ run `python3 bench/agents.py trials.json` on independently collected records. This offline scorer never starts an agent, Boost or the target application.

| arm | Enabled alongside native tools |
|---|---|
| vanilla | none |
| boost | Laravel Boost |
| graph | Code Graph |
| dog | Dogflooded |
| dog_boost | Dogflooded and Boost |
| dog_boost_rtk | Dogflooded, Boost and RTK |

Use a trusted disposable Laravel fixture with synthetic data. Pin the checkout, client, server versions, model, effort, budget, cache policy and grading rubric. Disable unrelated hooks. Randomize order within each task and repeat, reset context and application state, and include tool descriptions and retries in usage. Test source-only, documentation, mixed runtime and change-impact questions. Grade blinded against predetermined answers or tests. Count completed failures and timeouts as unsuccessful. Discard and repeat infrastructure failures across the entire matched block.

The JSON object contains `usd_per_million` with numeric input, cached and output rates, and a `runs` array. Each run supplies these fields.

| Fields | Meaning |
|---|---|
| arm, task, repeat | Arm ID, fixed prompt ID and nonnegative integer repetition |
| revision, model, settings | Nonempty strings identifying identical repository, model and shared experiment settings |
| input, cached, output | Total input including cached tokens, cached subset and output from client usage |
| calls, ms, success | All tool calls, elapsed milliseconds and Boolean rubric result |

Use integer counts and actual rates. Leave unavailable experiments unreported. The scorer requires every task and repeat in each arm. It totals tokens, calls and duration and reports the fraction correct. Estimated USD charges uncached input, cached input and output separately and excludes infrastructure. Cost per success includes failed attempts in total spend and is null without successes.

Changes are signed after minus before. Compare each single server with vanilla and Dogflooded directly with Code Graph. Compare the pair with Boost alone for Dogflooded's incremental effect and with Dogflooded alone for Boost's effect. Adding RTK to the pair measures its conditional contribution. Effects can interact. Never attribute the full stack's savings to a single tool.

## 0.5 development checkpoint

[10,000-file result](php/bench/results/return-625.json) from `php bench/run.php 625 1` on PHP 8.4.27. Cold indexing took 7.29 seconds. Warm p95 was 6.17 ms for search, 0.344 ms for slicing and 0.120 ms for graph traversal. A one-file refresh hashed one file and took 109.645 ms. The index occupied 51,269,632 bytes. All 100 seeded payroll probes passed for context, related tests and routes. This single synthetic run does not measure agent performance or general precision of the new edges.
