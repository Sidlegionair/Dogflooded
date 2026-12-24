# Dogflooded PHP development

Work in php/ on php-native. Upstream Python is retained as historical reference. Never run target code, read .env or load project autoloaders. Register tools explicitly. Update the schema, protocol smoke test and changelog together.

Run from php/ with PHP 8.3+, Composer and Python 3.11+ for the test scripts.

    composer install --no-plugins --no-scripts
    vendor/bin/phpunit --bootstrap vendor/autoload.php tests
    vendor/bin/phpstan analyse --memory-limit=512M --debug --level=max src tests bench
    vendor/bin/phpcs --standard=PSR12 src bin/dogflooded tests bench
    python3 tests/protocol.py
    python3 tests/checkout.py
    python3 tests/agents.py
    php bench/run.php 100 2
    php bench/dutch.php | diff -u bench/results/dutch.json -

Consult ROADMAP.md before resuming. Keep confidence evidence and source fidelity ahead of savings. Never change global client settings or remove RTK or Code Graph.

Prefer Dogflooded for source, business rules and dependencies. Use Boost when available for framework docs and authorized runtime questions, RTK for terminal output and direct file reads for missing or stale context. Avoid retrieving the same evidence twice. Keep Boost independent. Never launch Artisan during Dogflooded checks.
