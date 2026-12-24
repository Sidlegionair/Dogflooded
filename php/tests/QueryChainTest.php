<?php

declare(strict_types=1);

namespace Dog;

use PhpParser\Node\Stmt;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;

final class QueryChainTest extends TestCase
{
    private function candidate(string $expression): ?string
    {
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $nodes = $parser->parse('<?php use Domain\Employee as Person; ' . $expression . ';');
        self::assertNotNull($nodes);
        $resolver = new NameResolver(null, ['replaceNodes' => false]);
        $statement = (new NodeTraverser($resolver))->traverse($nodes)[1];
        self::assertInstanceOf(Stmt\Expression::class, $statement);
        return QueryChain::model($statement->expr, 'Domain\User');
    }

    public function testSingleResult(): void
    {
        $chains = [
            'Person::query()->where("active", true)->with("roles")->first()',
            'Person::whereNull("deleted_at")->latest()->firstOrFail()',
            'Person::find(7)',
            'Person::query()->findOrFail("identifier")',
            'Person::sole()',
        ];
        foreach ($chains as $chain) {
            self::assertSame('Domain\Employee', $this->candidate($chain), $chain);
        }
        self::assertSame('Domain\User', $this->candidate('self::query()->first()'));
        self::assertSame('Domain\User', $this->candidate('static::whereKey(3)->first()'));
    }

    public function testAmbiguousOrTransformedResultsAreRejected(): void
    {
        $chains = [
            'Person::query()->get()', 'Person::pluck("id")->first()', 'Person::find([1, 2])',
            'Person::find($unknown)', 'Person::query()->count()', 'Person::first(...)',
            'Person::query()->toBase()->first()', 'Person::query()->custom()->first()',
            '$class::first()', 'Person::$method()->first()', 'parent::first()',
            'Person::query()' . str_repeat('->latest()', 17) . '->first()',
        ];
        foreach ($chains as $chain) {
            self::assertNull($this->candidate($chain), $chain);
        }
    }
}
