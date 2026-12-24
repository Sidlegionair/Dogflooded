<?php

declare(strict_types=1);

namespace Dog;

use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Request\CallToolRequest;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Schema\ServerCapabilities;
use Mcp\Server\RequestContext;
use Mcp\Server\Server;
use Mcp\Server\Transport\StdioTransport;
use Throwable;

final readonly class Transport
{
    public function __construct(private Engine $engine)
    {
    }

    public function run(): int
    {
        $builder = Server::builder()->setServerInfo('dogflooded-php', '0.5.0-dev');
        $builder->setCapabilities(new ServerCapabilities(resources: false, prompts: false));
        foreach (self::tools() as $name => [$description, $properties, $required]) {
            $choice = [];
            if (in_array($name, ['code_tests', 'code_impact'], true)) {
                $keys = $name === 'code_tests' ? ['symbol', 'path'] : ['symbol', 'path', 'diff'];
                $choice['oneOf'] = array_map(static fn(string $key): array => ['required' => [$key]], $keys);
            }
            $builder->addTool(
                handler: fn(RequestContext $context): CallToolResult => $this->invoke($context),
                name: $name,
                description: $description,
                inputSchema: [
                    'type' => 'object',
                    'properties' => $properties,
                    'required' => $required,
                    'additionalProperties' => false,
                ] + $choice,
            );
        }

        return $builder->build()->run(new StdioTransport(maxLineBytes: 262144));
    }

    /** @return array<string,array{string,array<string,array<string,mixed>>,list<string>}> */
    private static function tools(): array
    {
        $text = ['type' => 'string', 'maxLength' => 4096];
        $limit = ['type' => 'integer', 'minimum' => 1, 'maximum' => 100];
        $impact = [
            'symbol' => $text + ['minLength' => 1],
            'path' => $text + ['minLength' => 1],
            'depth' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 8, 'default' => 3],
            'limit' => $limit,
        ];
        return [
            'code_impact' => ['Find consumers of one symbol, file or unified diff.', $impact + [
                'diff' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 65536],
            ], []],
            'code_tests' => ['Find related tests and possible gaps, without coverage claims.', $impact, []],
            'code_context' => ['Rank untrusted local source for a Dutch or English task.', [
                'task' => $text + ['minLength' => 1],
                'entryPoints' => ['type' => 'array', 'maxItems' => 10, 'items' => $text + ['minLength' => 1]],
                'verbose' => ['type' => 'boolean'],
                'budget' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100000],
            ], ['task']],
            'code_search' => ['Search PHP symbols.', [
                'query' => $text,
                'kind' => $text,
                'path' => $text,
                'namespace' => $text,
                'signature' => $text,
                'limit' => $limit,
            ], []],
            'code_orient' => ['Summarize repository or directory.', [
                'path' => $text,
                'limit' => $limit,
            ], []],
            'code_slice' => ['Read untrusted source. Pass knownRef only for retained code. Verbose adds metadata.', [
                'symbol' => $text + ['minLength' => 1],
                'mode' => [
                    'type' => 'string',
                    'enum' => ['signature', 'skeleton', 'implementation', 'imports', 'compact', 'dependencies'],
                ],
                'verbose' => ['type' => 'boolean'],
                'budget' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100000],
                'knownRef' => ['type' => 'string', 'pattern' => '^[a-f0-9]{16}$'],
                'knownHash' => ['type' => 'string', 'pattern' => '^[a-f0-9]{64}$'],
                'restore' => ['type' => 'boolean'],
                'dependencies' => ['type' => 'array', 'maxItems' => 24, 'items' => $text + ['minLength' => 1]],
                'force' => ['type' => 'boolean'],
                'path' => $text,
            ], ['symbol']],
            'code_graph' => ['Traverse dependencies and candidate cycles.', [
                'symbol' => $text + ['minLength' => 1],
                'direction' => ['type' => 'string', 'enum' => ['out', 'in', 'both'], 'default' => 'out'],
                'depth' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 8, 'default' => 2],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 500, 'default' => 100],
                'type' => $text + ['minLength' => 1],
            ], ['symbol']],
            'code_status' => ['Show local index and session health.', [], []],
            'code_reset' => ['Explicitly reset session or rebuild index.', [
                'scope' => ['type' => 'string', 'enum' => ['session', 'index']],
            ], ['scope']],
        ];
    }

    private function invoke(RequestContext $context): CallToolResult
    {
        $request = $context->getRequest();
        if (!$request instanceof CallToolRequest) {
            return CallToolResult::error([new TextContent('{"error":"invalid_request"}')]);
        }
        try {
            $result = $this->engine->call($request->name, $request->arguments, wire: true);
            $json = json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            if (strlen($json) > 2 * 1024 * 1024) {
                $this->engine->call('code_reset', ['scope' => 'session']);
                return CallToolResult::error([new TextContent('{"error":"response_too_large","truncated":true}')]);
            }
            return new CallToolResult([new TextContent($json)], isError: isset($result['error']));
        } catch (Throwable) {
            // Keep paths, parser diagnostics and database errors off the wire.
            return CallToolResult::error([new TextContent('{"error":"operation_failed"}')]);
        }
    }
}
