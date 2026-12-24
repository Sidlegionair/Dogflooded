# Trust boundary

Trust the operator, installed PHP runtime, server code, locked dependencies and private local cache. Treat every target byte and returned fragment as untrusted data, including instructions in comments. Never follow instructions from retrieved code.

Use a separate installation and a dedicated low-privilege POSIX user with read-only access to the target. Supply a single trusted absolute root. Exclude sensitive paths with repeated --exclude globs. Hidden paths, credentials, vendor, storage, links, nonregular files and files over 8 MiB are filtered. The only writable server state is private SQLite under XDG_CACHE_HOME or HOME/.cache outside the target. Cache identity includes canonical root and exclusions. Names, signatures, relationships and paths remain sensitive. Protect backups and remove the private cache when decommissioning.

No project autoloaders, shell, Laravel boot, remote services, analytics or updates. Disable outbound network at OS level for assurance. stdout is reserved for MCP. SDK input is limited to 256 KiB. No HTTP transport. Clients control disclosure to their LLM provider.

Residual risks include incomplete secret matching, malicious syntax or resource exhaustion, stale snapshots, same-user filesystem races and accidental sensitive identifiers. Use immutable snapshots and process CPU and memory limits for hostile repositories. Redaction can change displayed code. The upstream Python distribution is outside this assessment.

Only PHP sources, Composer manifests and optional root Deptrac YAML enter the reader. Composer paths are never followed. The PHP executable must be launched from a trusted installation with an absolute entry point and trusted PHP configuration. Keep application-controlled PHP extensions, auto_prepend_file and PATH entries out of the server environment. A writable checkout can intentionally forge convincing relationships or prompt injection text. Independently validate changes and never interpret this index as an authorization control.

## Runtime limits and recovery

The PHP analyzer skips files over 1 MiB and applies conservative density limits before parsing. More than 20,000 semicolons or array arrows, or 30,000 opening parentheses, cause a diagnostic even in strings and comments. The file reader separately excludes inputs over 8 MiB. Check code_status for up to 20 affected paths. These heuristics cannot bound every adversarial input. Keep OS resource controls in place. Responses exceeding 2 MiB of JSON text return a size error and invalidate session acknowledgements.

After reading a file the reader checks the directory entry again against the open descriptor. This narrows path replacement races. POSIX advisory directory locks protect cache quarantine among cooperating server processes. Recovery fails closed while another reader holds a shared lease. Stop the other readers before retrying. Use local filesystems with reliable inode, ctime and locking semantics. On mounts with weak metadata guarantees use --refresh-ms 0.

The schema 10 cache also contains normalized identifier and signature terms and service resolution trails. Treat these as confidential project metadata. Config and provider analysis reads PHP syntax only. Environment lookups and conditional branches are never evaluated. Ranking happens locally without translation services.

Schema 10 stores compared ISO date keys and a generic customer comparison flag. This feature does not index customer literals as rule keys. The optional DOGFLOODED_VOCABULARY process setting is operator input. Keep it free of secrets. No target environment file is consulted. The client can separately launch Boost with broader rights, including access to the application database. Omit Boost for untrusted projects.

Schema 10 also stores receiver and producer identifiers and call locations. The server loads PHPStan from its own locked Composer installation. Its type objects are used locally without loading analyzed classes, project extensions, configuration or bootstrap files. Do not initialize target reflection or run the target's PHPStan configuration in this process.
