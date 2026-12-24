<?php

declare(strict_types=1);

namespace Dog\Bench;

require __DIR__ . '/fixtures.php';

$root = $argv[1] ?? '';
$count = filter_var($argv[2] ?? '10', FILTER_VALIDATE_INT);
if (count($argv ?? []) > 3 || $count === false) {
    fwrite(STDERR, "Usage: php bench/generate.php /absolute/new-directory [1-10000]\n");
    exit(2);
}
generate($root, $count);
