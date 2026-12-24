# Dogflooded PHP architecture

The fork retains AussieIce/Dogflooded history, license and original project at 31a92394b1353fbf303b1c05058064be97c7b82d (MIT, copyright 2026). The independent Composer package lives in php/. Only its own locked dependencies run.

## Upstream review

Inventory covers all 53 tracked entries by subsystem. Inspection was static, with selected code paths reviewed in depth. Upstream tests were not run.

|Subsystem|Decision|Reason|
|---|---|---|
|LICENSE and history|Retain|Original notices and provenance|
|Python MCP, schemas and entry points|Replace|Official mcp/sdk v0.10.0 supports bounded lines, manual registration and stdio. Avoid framework boot and HTTP. Isolate experimental API in Transport.|
|vibe_map, slice, TS AST, search|Replace|Python ast and generic matching lack PHP name and type semantics. Keep byte-precise source retrieval.|
|vibe_mcp_cache, state, memory|Replace|In-memory mtime and size fingerprints miss same-size edits. Use per-root content hashes.|
|vibe_graph, context, diff|Adapt|Bounded traversal and cycle detection are useful. Store confidence and evidence for each observation.|
|Session TTL, epoch and SHA-256, common token estimate|Adapt|Hash alone cannot establish client possession. Distinguish estimated tokens from billed usage.|
|apply, batch, codemod, hooks, run, ship, verify, setup, scaffold, probe|Exclude|Mutation, subprocess or network capabilities outside security boundary|
|audit, session audit, design, split, agent rules, references, resources, plugin and client manifests|Exclude|Separate workflows and assumptions about trusted content|
|Python packaging, workflows, assets, docs, benchmark, 33 upstream test methods|Keep separate|Original distribution has unrelated edit, rollback, automation and metering tests. Use new PHPUnit and protocol fixtures.|

## Runtime

Transport registers typed tools explicitly. Engine dispatches to Index, which owns SQLite and calls Analyzer on validated Repository bytes. The parser resolves PHP names without executing declarations. Slice reads revalidate the file hash before using fresh AST spans. Persist bounded redacted signatures and locations, never ASTs or full file blobs. See SECURITY.md for trust assumptions.
