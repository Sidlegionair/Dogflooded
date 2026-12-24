<?php

declare(strict_types=1);

namespace Dog;

use InvalidArgumentException;
use stdClass;

/** Operator-provided synonyms affect only the current context query. */
final readonly class Vocabulary
{
    /** @var array<string,string> */
    private array $aliases;

    public function __construct(string $json)
    {
        if ($json === '') {
            $this->aliases = [];
            return;
        }
        $map = strlen($json) <= 16384 ? json_decode($json, false, 3) : null;
        if (!$map instanceof stdClass || count((array) $map) > 128) {
            throw new InvalidArgumentException('Invalid vocabulary');
        }
        $aliases = [];
        foreach (get_object_vars($map) as $alias => $phrase) {
            if (
                !is_string($alias) || strlen($alias) > 64
                || !preg_match('/\A\p{L}[\p{L}\p{M}\d]*(?:[ _-]\p{L}[\p{L}\p{M}\d]*)*\z/u', $alias)
                || !is_string($phrase) || strlen($phrase) > 96
                || !preg_match('/\A[A-Za-z][A-Za-z0-9]*(?:[ _-][A-Za-z][A-Za-z0-9]*){0,7}\z/', $phrase)
                || TaskTerms::words($phrase) === []
            ) {
                throw new InvalidArgumentException('Invalid vocabulary entry');
            }
            $key = mb_strtolower($alias, 'UTF-8');
            if (isset($aliases[$key])) {
                throw new InvalidArgumentException('Ambiguous vocabulary entry');
            }
            $aliases[$key] = $phrase;
        }
        $this->aliases = $aliases;
    }

    public static function fromEnvironment(): self
    {
        $json = getenv('DOGFLOODED_VOCABULARY');
        return new self($json === false ? '' : $json);
    }

    /** @return list<string> */
    public function words(string $task): array
    {
        if (!$this->aliases) {
            return TaskTerms::words($task);
        }
        $query = mb_strtolower($task, 'UTF-8');
        $parts = [$task];
        foreach ($this->aliases as $alias => $phrase) {
            // Match the original text only. An expansion cannot trigger another alias.
            $pattern = '/(?<![\p{L}\p{M}\d_])' . preg_quote($alias, '/') . '(?![\p{L}\p{M}\d_])/u';
            if (preg_match($pattern, $query)) {
                $parts[] = $phrase;
            }
        }
        return TaskTerms::words(implode(' ', $parts));
    }
}
