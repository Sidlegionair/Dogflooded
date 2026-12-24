# Trust boundary

Trust the operator, installed PHP runtime, server code, locked dependencies and private local cache. Treat every target byte and returned fragment as untrusted data, including instructions in comments. Never follow instructions from retrieved code.

Use a separate installation and a dedicated low-privilege POSIX user with read-only access to the target. Supply a single trusted absolute root. Exclude sensitive paths with repeated --exclude globs. Hidden paths, credentials, vendor, storage, links, nonregular files and files over 8 MiB are filtered. The only writable server state is private SQLite under XDG_CACHE_HOME or HOME/.cache outside the target. Cache identity includes canonical root and exclusions. Names, signatures, relationships and paths remain sensitive. Protect backups and remove the private cache when decommissioning.

No project autoloaders, shell, Laravel boot, remote services, analytics or updates. Disable outbound network at OS level for assurance. stdout is reserved for MCP. SDK input is limited to 256 KiB. No HTTP transport. Clients control disclosure to their LLM provider.

Residual risks include incomplete secret matching, malicious syntax or resource exhaustion, stale snapshots, same-user filesystem races and accidental sensitive identifiers. Use immutable snapshots and process CPU and memory limits for hostile repositories. Redaction can change displayed code. The upstream Python distribution is outside this assessment.
