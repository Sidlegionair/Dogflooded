# Dogflooded PHP architecture

The fork retains AussieIce/Dogflooded history, license and original project at 31a92394b1353fbf303b1c05058064be97c7b82d (MIT, copyright 2026). The independent Composer package lives in php/. Only its own locked dependencies run.

## Upstream review

Inventory covers all 54 tracked entries (30 Python files, 668 function definitions) by subsystem. Inspection was static, with selected code paths reviewed in depth. Upstream tests were not run.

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

## Graph and refresh

SQLite WAL supports concurrent readers. An immediate write transaction reconciles allowed files by SHA-256 on startup and lazily every two seconds. Refresh zero checks every request. The default scan enumerates permitted files and reuses a digest only when its SQLite hash and process-local device, inode, size, mode, mtime and ctime match. Same-second metadata stays ineligible for reuse. Every minute of active querying, on clock rollback and at restart, all contents are rechecked. Slice requests always hash current bytes. Deletions cascade to declarations and outgoing edges. Named target references remain valid observations even when a declaration disappears. Resolution by name is independent of declaration availability. Graph traversal uses a single snapshot, bounded breadth-first expansion and Tarjan components over visible edges. Inferred cycles are candidates. Unresolved edges are leaves. No runtime call graph is claimed.

## Laravel and modules

Analyzer visits resolved PHP AST nodes and passes them to LaravelResolver. Framework annotations remain inferred or unresolved, even for a literal registration. The presence of a registration does not prove execution. Contract bindings and listener registrations may use a logical source different from the declaring provider. The path and line identify the evidence. PHP declarations are indexed by their actual namespace across all allowed module directories. PSR-4 metadata only describes layout. It never authorizes following a path.

Orientation reads bounded composer.json manifests as JSON. It can sample declarative deptrac.yaml or deptrac.yml at the root with literal directory collectors ending in /.*, optional literal paths and direct ruleset allowlists. No external includes, aliases, custom tags, arbitrary regular expressions or executable PHP configuration. Unsupported inputs are reported. This sample is advisory, not a Deptrac conformance check.

## Session protocol

Each stdio process remembers up to 4,096 content digests indexed by path, identity and representation. Source is returned by default. A client can acknowledge retained bytes with knownHash or a random session-local knownRef. The server verifies the current SHA-256 against the retained digest for that path, identity and representation. Compact serialization applies only to MCP slices and context packages. The internal retrieval records retain full metadata. The process must have seen that complete representation, or the client explicitly asserts possession using restore. A reset clears memory and counters. Force bypasses suppression. Clients must discard acknowledgements when context is lost. No persistent session files.

Budget estimates count source bytes divided by 3.7 and rounded upward per fragment. JSON envelopes, references and omissions are outside the source budget. Whole fragments are omitted rather than cutting declarations halfway. Partial responses never register missing content. --no-metrics disables session counters. Reported savings describe avoided source only.

## Retrieval and impact

Schema 10 stores inclusive byte spans. Implementation reads validate current content before slicing without reparsing. Skeletons and imports use a fresh AST. Every tool reads a consistent SQLite snapshot. Multiple file reads remain subject to concurrent edits. Reverse impact maps a unified diff to new-side line spans and groups reachable evidence. Deleted files cannot be mapped without history. Task retrieval takes up to 24 normalized terms, up to twelve symbol matches and bounded graph walks. Explicit entry points constrain lexical matches to their namespaces. Ranking favours requested symbols, implementations, direct dependencies, task matches, tests and indirect edges. At most 32 candidates are assembled. Results do not rely on embeddings or network calls.

## Static dispatch and framework rules

Changes mark both old and new type names. Within the same transaction, Dispatch follows reverse inheritance, trait and interface references, removes obsolete candidate edges and regenerates affected relationships. Method resolution traverses up to 128 distinct ancestor types per direct link. Inferred candidates include interface implementations, inherited and trait methods, and simple concrete template substitutions for inherited PHPDoc return types. Aliases, competing traits and runtime dispatch require review.

Laravel registrations recognize resource and API resource actions, literal only/except filters, conventional middleware maps, facade accessors, direct closure factories and FormRequest rule references. Static observations retain their source location. No binding is selected by runtime precedence. A registration may be conditional or overridden.

## Bilingual tasks and service dispatch

TaskTerms splits identifiers, folds common Dutch accents and maps a finite Dutch and English vocabulary onto shared terms. It splits recognized two-part compounds with an optional linking s. Method names carry more weight than class names, framework roles, namespaces, calls, paths and signatures. SQLite stores up to 64 weighted terms per symbol and removes them with the symbol. Rebuild the index after changing the vocabulary.

ServiceDispatch tracks old and new registration keys. A recursive SQLite query follows reverse aliases, config references and bindings to identify callers to reconcile alongside changed files. Resolution explores at most 64 service nodes per call, filters contextual registrations by consumer and preserves alternatives. Derived edges retain the call location and a bounded evidence trail. Inspect the underlying registration edges for provider locations. Static candidates may include inactive providers, overridden defaults, case-insensitive key matches and methods unavailable at runtime.

## Independent MCP servers

The client routes requests. Dogflooded retains nine stdio tools, a private SQLite index and local PHP parsing, including for plain PHP projects. There is no Boost or Laravel MCP dependency, detection, adapter, shared cache or server-to-server connection. Boost runs separately under the application's trust policy. Its runtime access and logs fall outside Dogflooded's read-only boundary. Reconsider coupling only with evidence of a measurable benefit and a security review.

Schema 9 introduced inferred PHPDoc collection elements. PHPStan's PHPDoc parser supplies syntax for annotated parameters, properties and same-class method returns. Selected collection operations preserve element types. Arbitrary transformations and runtime dispatch remain uncertain. Query aliases come from the server operator, expand once and share the 24-term limit. Invalid vocabulary returns invalid_vocabulary on code_context.

## Call results across files

Schema 10 stores pending call sites in flows, keyed by receiver owner and source path. Analyzer tracks straight-line assignments and direct chains. A producer identifies a method, a method followed by [] for a collection element, or a candidate Eloquent model. ReturnDispatch uses the dirty types that Dispatch expanded to include descendants, plus changed source paths. It regenerates return_call edges in the same SQLite transaction after resolving template returns. Base class deletion can therefore remove inferred model calls in unchanged files.

For a ternary or match with up to 16 known object or null alternatives, ReceiverTypes constructs PHPStan ObjectType and UnionType values for possible objects. Null contributes no method target. Unknown arms stop that inference. These operations need no reflection provider. Full PHPStan project analysis would introduce a different trust model and is excluded.
