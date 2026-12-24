<?php

declare(strict_types=1);

namespace Dog;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class VocabularyTest extends TestCase
{
    public function testExpansionIsAdditiveBoundedAndNotRecursive(): void
    {
        $vocabulary = new Vocabulary('{"ATV":"leave balance","leave":"absence","één dag":"overtime"}');
        self::assertSame(['atv', 'leave', 'balance'], $vocabulary->words('ATV, atv!'));
        self::assertSame(TaskTerms::words('satv atv123'), $vocabulary->words('satv atv123'));
        self::assertContains('overtime', $vocabulary->words('ÉÉN DAG'));
        self::assertNotContains('overtime', $vocabulary->words('één dagdeel'));
        self::assertSame(['atv'], (new Vocabulary('{}'))->words('ATV'));
        self::assertSame(['atv'], TaskTerms::words('ATV'));
    }

    public function testMalformedOrOversizedMapsAreRejectedAsAWhole(): void
    {
        $tooMany = array_fill_keys(array_map(static fn(int $i): string => 'alias' . $i, range(1, 129)), 'pay');
        $invalidMaps = [
            '{', '[]', 'null', '0', '{"ATV":true}', '{"alias":["pay"]}', '{"ATV":"pay","atv":"other"}',
            '{"user.*":"payment"}', '{"ok":"tax","bad":"file:///tmp/config"}', '{"alias":"the"}',
            '{"alias":"one two three four five six seven eight nine"}', str_repeat(' ', 16384) . '{}',
            json_encode($tooMany, JSON_THROW_ON_ERROR),
            json_encode([str_repeat('a', 65) => 'pay'], JSON_THROW_ON_ERROR),
            json_encode(['ok' => str_repeat('a', 97)], JSON_THROW_ON_ERROR),
        ];
        foreach ($invalidMaps as $invalid) {
            try {
                new Vocabulary($invalid);
                self::fail('Accepted invalid configuration');
            } catch (InvalidArgumentException $exception) {
                self::assertStringNotContainsString($invalid, $exception->getMessage());
            }
        }
    }

    public function testOperatorAliasesExpandOnlyQueriesWithoutChangingTheIndex(): void
    {
        $root = sys_get_temp_dir() . '/terms-' . bin2hex(random_bytes(12));
        mkdir($root, 0700);
        $before = getenv('DOGFLOODED_VOCABULARY');
        try {
            file_put_contents($root . '/Time.php', '<?php class Time { public function leaveBalance() {} }');
            putenv('DOGFLOODED_VOCABULARY');
            $engine = new Engine(new Repository($root));
            $task = ['task' => 'ATV'];
            self::assertSame([], $engine->call('code_context', $task)['items']);
            putenv('DOGFLOODED_VOCABULARY={"atv":"leave balance"}');
            $items = $engine->call('code_context', ['task' => 'ATV!'])['items'];
            self::assertIsArray($items);
            self::assertSame(['Time::leaveBalance'], array_column($items, 'id'));
            self::assertSame([], $engine->call('code_search', ['query' => 'ATV'])['symbols']);
            putenv('DOGFLOODED_VOCABULARY=broken');
            self::assertSame(['error' => 'invalid_vocabulary'], $engine->call('code_context', $task));
            putenv('DOGFLOODED_VOCABULARY');
            self::assertSame([], $engine->call('code_context', $task)['items']);
        } finally {
            putenv($before === false ? 'DOGFLOODED_VOCABULARY' : 'DOGFLOODED_VOCABULARY=' . $before);
            unlink($root . '/Time.php');
            rmdir($root);
        }
    }
}
