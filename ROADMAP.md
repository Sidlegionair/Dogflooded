# PHP development handoff

The php-native branch is an experimental evaluation build. M1 through M6 have local implementation checkpoints. See CHANGELOG.md, AGENTS.md and BENCHMARKS.md for reproducible checks. Production readiness and integration parity remain open.

## Next priorities

1. Measure real agent performance on comparable, authorized enterprise tasks before considering Code Graph replacement. Verify all four clients in live sessions and extend the PHP matrix to newer releases.
2. Bound refresh tail latency on larger heterogeneous projects. Content reconciliation currently reads all permitted files at each interval. SQLite has one writer. Test recovery during concurrent corruption and crashes.
3. Extend receiver inference, inherited method resolution, PHPDoc template substitution, case-sensitive constant and property identities, dynamic provider registration and framework-version fixtures. External declarations can be absent. Configurable project-specific semantic rules are still limited to namespaces, layout, exclusions and a Deptrac subset.
4. Evaluate broader Laravel patterns including resource expansion, middleware alias chains, provider precedence, custom facade mappings and validation DSLs. Runtime branching cannot be verified statically.
5. Improve retrieval ranking across languages and namespaces. Current lexical ranking is bounded and uses names and signatures. Very large responses may have significant overhead beyond source budgets. Diff mapping only sees the indexed new side. Add actual coverage import separately if available.
6. Harden against adversarial syntax, memory exhaustion, same-user filesystem races and sensitive literals. Review SECURITY.md before use with confidential repositories. Maintain the SDK pin and validate protocol changes on upgrade.
