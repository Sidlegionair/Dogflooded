# MCP contract v2

The stdio server advertises the complete input JSON Schemas via tools/list. Each tools/call result carries one JSON object encoded in content[0].text. Unknown inputs are rejected. Tool failures set isError and include an error code. Paths are relative to the configured repository. Symbol IDs use the fully qualified name without a leading backslash and Class::member for members. Use the ID from search for closures, anonymous classes and file scopes. Lines are one-based.

| Tool | Input | Successful result |
|---|---|---|
| code_orient | Optional path prefix, limit | architecture with psr4 and optional deptrac, kinds with counts, symbols with id, kind, path and line |
| code_search | Optional query, kind, namespace, signature, path prefix, limit | symbols with id, kind, path, line, endLine, signature |
| code_slice | Required symbol, optional path, mode, budget, dependencies, verbose, knownRef, knownHash, force, restore | source, at and ref, or an acknowledged reference or explicit omission |
| code_graph | Required symbol, optional direction out/in/both, depth, type, limit | edges, cycles as arrays of IDs, truncated |
| code_impact | Exactly one of symbol, path or diff, optional depth, limit | roots, consumers, entryPoints, tests, gaps, truncated and optional unmapped count |
| code_tests | Exactly one of symbol or path, optional depth, limit | roots, tests, gaps, truncated |
| code_context | Required task, optional entryPoints, verbose and budget | items with reasons, estimatedTokens, truncated, omitted and optional retrievalLimited |
| code_status | Empty object | files, symbols, edges, diagnostics count, lastChanged, refreshMs and session counters |
| code_reset | Required scope session or index | reset scope. Rebuilding the index also forgets the current process's session. |

Edge records contain source, target, type, path, line, confidence, evidence and traversal depth. Exact observations describe PHP declarations or statically identified references. Inferred candidates may depend on framework conventions or dynamic dispatch. Unresolved expressions have insufficient evidence. An edge is not proof of execution. A bounded traversal may omit cycles outside its visible graph. Test gaps mean no evidence was found within the search, never measured absence of coverage.

## Migration from v1

The v0.3 server changes the default metadata for code_slice and code_context. Set `verbose: true` on either tool to retain the previous shape with id, kind, path, line, endLine, mode, estimatedTokens and SHA-256 hash on each complete fragment. Other tools keep their previous formats.

A complete top-level slice returns source, at (repository-relative path followed by a colon and the first line), and ref (16 hex characters). Nested context items and dependencies retain their IDs. Ranking reasons, package estimates, truncation flags, error details and omissions remain available. This metadata setting is independent of the source mode.

Send the previous ref as knownRef to code_slice only when you possess the full fragment in the same session and mode. A confirmed match returns reference=true, id, at, mode and the full hash. If knownHash is supplied it takes precedence. An unknown, evicted or stale ref causes a fresh read within budget. A reset or restart invalidates all refs. Restore works only with knownHash.

## Slices and context

Modes are implementation (default), imports, signature, skeleton, compact and dependencies. A skeleton abbreviates method bodies. Compact removes redundant whitespace tokens. Imports includes namespace and use statements in scope. Dependency expansion runs only in dependencies mode. Supply up to 24 symbol IDs, omit the list for direct discovery, or send an empty list to skip expansion. Each dependency has its own digest. An omitted ID may be external, ambiguous or too large. Retry with a narrower mode, a path for ambiguous definitions or a larger budget. A source_changed_retry error invalidates freshness and requires a new call.

Source budgets default to 8,000 and range from 1 to 100,000 estimated tokens. Divide UTF-8 bytes by 3.7 and round up per fragment. Estimates exclude the JSON envelope. The hash is lowercase SHA-256 of returned source bytes after redaction. Include knownHash only when that complete representation remains available. Without either acknowledgement the server returns source within budget. Use force for a fresh read. After compaction, reset the session and omit hashes for discarded material. Use restore with knownHash only for explicitly retained content after a reset or restart. No shared agent history.

Input lines are capped at 256 KiB. Search and orientation return at most 100 records. Graph depth is at most 8, with a default of 2 and a maximum of 500 edges. A unified diff is data only and must fit 65,536 bytes. No Git operations or source changes occur.

## Version 0.2 additions

code_status includes lastHashed and lastChanged for the most recent refresh. affectedFiles lists up to 20 relative paths and diagnostic counts when errors exist. A response_too_large error signals that the 2 MiB JSON result cap was exceeded. Retry with smaller limits and discard session acknowledgements.

Follow implements_method, inherits_method and specialized_return edges for statically inferred dispatch. Framework-specific evidence includes middleware_alias, validation_rule and facade_accessor edges. Dynamic values can remain unresolved. The default mode avoids rehashing stable files between periodic full scans.

### Dutch tasks and Laravel candidates

Try code_context with `{"task":"Waar berekenen we de onkostenvergoeding?","budget":2000}`. Dutch and English use the same local vocabulary. For ambiguous terms supply entryPoints or use code_search for literal identifiers.

For a caller named Billing::send try code_graph with `{"symbol":"Billing::send","direction":"out","type":"resolved_call"}`. Inspect evidence and confidence. The graph can include multiple inferred implementations and an unresolved ? for a dynamic branch. An empty list does not rule out runtime dispatch. Remove the type filter to see direct references too.

### Optional context hints

Set DOGFLOODED_VOCABULARY on one server process to `{"ATV":"leave balance"}`. The map accepts up to 128 entries in 16 KiB. Use whole-word aliases up to 64 bytes and one to eight ASCII expansion words up to 96 bytes. Invalid settings return invalid_vocabulary. Restart the process to change settings.

A query such as “Wat verandert vanaf 1 januari 2026 voor klant X?” can promote ordered comparisons with the literal 2026-01-01 and equality checks on customer or account variables. ISO dates also work. Only the first recognized date is used. Customer hints apply across customers. Inspect the returned source for actual applicability, including indirect configuration and date ranges.

### Following method results

Use code_graph with `{"symbol":"Checkout::submit","direction":"out","type":"return_call","depth":1}`. Inspect evidence to identify the producing method or Eloquent model. Reverse traversal from a candidate method finds consumers. The direct calls observation may remain unresolved alongside the inferred return_call.

Supported cases include named native method returns, existing specialized template returns, and first, last, sole or firstOrFail on annotated Laravel collections. Static Eloquent roots require indexed ancestry to Illuminate\Database\Eloquent\Model. Known filters can precede a single-result terminal. Dynamic find IDs, transformed collections and custom builder methods can stop inference. A matching shape cannot prove runtime behavior. Conditional object alternatives appear under calls with inferred confidence.
