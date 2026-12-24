<?php

declare(strict_types=1);

namespace Dog;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;

/**
 * Static container candidates. Neither conditions nor provider order are evaluated.
 * @phpstan-import-type Edge from Analyzer
 */
trait LaravelBindings
{
    /** @return list<Edge> */
    private function serviceCall(Expr\MethodCall|Expr\NullsafeMethodCall $node): array
    {
        $receiver = $node->var;
        if ($receiver instanceof Expr\FuncCall && $receiver->name instanceof Node\Name) {
            $helper = strtolower($receiver->name->toString());
            if (!in_array($helper, ['app', 'resolve'], true) || !$receiver->args) {
                return [];
            }
        } elseif (
            ($receiver instanceof Expr\MethodCall || $receiver instanceof Expr\StaticCall)
            && $receiver->name instanceof Node\Identifier
        ) {
            $helper = $receiver->name->toLowerString();
            if (!in_array($helper, ['make', 'makewith', 'get', 'resolve'], true) || !$this->container($receiver)) {
                return [];
            }
        } else {
            return [];
        }
        $edges = [];
        foreach ($this->candidates($receiver) as $contract) {
            $known = $contract !== null && $node->name instanceof Node\Identifier;
            $target = $known ? $contract . '::' . $node->name : null;
            $edges[] = $this->edge($node, 'service_call', $target, 'container ' . $helper . ' method');
        }
        return $edges;
    }

    /** @return list<Edge> */
    private function binding(Expr\CallLike $node, string $method): array
    {
        if ($method === 'register') {
            $provider = $this->arg($node, 0, 'provider');
            return [$this->edge($node, 'provider', $this->reference($provider), 'application register')];
        }
        if ($method === 'tagged') {
            $tag = $this->literal($this->arg($node, 0, 'tag'), 'tag:');
            return [$this->edge($node, 'tagged', $tag, 'container tagged')];
        }
        if ($method === 'tag') {
            $edges = [];
            $abstracts = $this->items($this->arg($node, 0, 'abstracts'));
            foreach ($this->items($this->arg($node, 1, 'tags')) as $value) {
                $tag = $this->literal($value, 'tag:');
                foreach ($abstracts as $abstract) {
                    if (count($edges) >= 64) {
                        $edges[] = $this->edge($node, 'tag', null, 'candidate limit');
                        return $edges;
                    }
                    $target = $tag === null ? null : $this->service($abstract);
                    $edges[] = $this->edge($node, 'tag', $target, 'container tag', $tag);
                }
            }
            return $edges;
        }
        $abstract = $this->arg($node, 0, 'abstract');
        $contract = $this->service($abstract);
        if ($method === 'alias') {
            $alias = $this->service($this->arg($node, 1, 'alias'));
            return [$this->edge($node, 'alias', $alias === null ? null : $contract, 'container alias', $alias)];
        }
        if (in_array($method, ['make', 'makewith', 'get', 'resolve'], true)) {
            return $this->resolveService($node, $this->arg($node, 0, $method === 'get' ? 'id' : 'abstract'), $method);
        }
        $concrete = $this->arg($node, 1, $method === 'instance' ? 'instance' : 'concrete');
        $evidence = 'container ' . $method;
        if ($concrete instanceof Expr\Closure || $concrete instanceof Expr\ArrowFunction) {
            $evidence .= ' factory return';
        }
        $edges = [];
        foreach ($this->candidates($concrete) as $candidate) {
            $edges[] = $this->edge($node, 'bind', $contract === null ? null : $candidate, $evidence, $contract);
        }
        return $edges;
    }

    /** @return list<Edge> */
    private function resolveService(Expr\CallLike $node, ?Expr $value, string $method): array
    {
        $edges = [];
        foreach ($this->candidates($value) as $candidate) {
            $edges[] = $this->edge($node, 'resolve', $candidate, 'container ' . $method);
        }
        return $edges;
    }

    /** @return list<Edge> */
    private function contextual(Expr\MethodCall $node, string $method): array
    {
        $needs = $node->var;
        if (!$needs instanceof Expr\MethodCall || !$this->named($needs, 'needs')) {
            return [];
        }
        $when = $needs->var;
        if (
            !($when instanceof Expr\MethodCall || $when instanceof Expr\StaticCall)
            || !$when->name instanceof Node\Identifier || $when->name->toLowerString() !== 'when'
            || !$this->container($when)
        ) {
            return [];
        }
        $contract = $this->service($this->arg($needs, 0, 'abstract'));
        $targets = match ($method) {
            'giveconfig' => $this->configured($node, 0),
            'givetagged' => [$this->literal($this->arg($node, 0, 'tag'), 'tag:')],
            default => $this->candidates($this->arg($node, 0, 'implementation')),
        };
        $edges = [];
        foreach ($this->items($this->arg($when, 0, 'concrete')) as $value) {
            $consumer = $this->service($value);
            foreach ($targets as $target) {
                if (count($edges) >= 64) {
                    $edges[] = $this->edge($node, 'contextual_bind', null, 'candidate limit');
                    return $edges;
                }
                $candidate = $consumer === null || $contract === null ? null : $target;
                $evidence = 'when/needs/give ' . ($contract ?? '?');
                $edges[] = $this->edge($node, 'contextual_bind', $candidate, $evidence, $consumer);
            }
        }
        return $edges;
    }

    private function service(?Expr $expr): ?string
    {
        if (!$expr instanceof String_) {
            return $this->reference($expr);
        }
        // Container string IDs are exposed to graph consumers. Do not retain free-form
        // text, credential-looking strings or long opaque identifiers as service IDs.
        if (
            preg_match('/(?:password|passwd|secret|token|api[_-]?key|private[_-]?key|authorization)/i', $expr->value)
            || preg_match('/^(?:sk-|gh[pousr]_|github_pat_|AKIA|ASIA)/', $expr->value)
            || preg_match('/[a-zA-Z0-9]{32,}/', $expr->value)
            || Repository::redact($expr->value) !== $expr->value
        ) {
            return null;
        }
        $name = ltrim($expr->value, '\\');
        if (strlen($name) <= 256 && preg_match('~^[a-zA-Z_]\w*(?:\\\\[a-zA-Z_]\w*)+$~D', $name)) {
            return $name;
        }
        return preg_match('/^[a-zA-Z_][a-zA-Z0-9._-]{0,95}$/D', $expr->value)
            ? 'container:' . $expr->value
            : null;
    }

    /**
     * Collect each statically visible alternative. A null records an unresolvable branch.
     * @return list<string|null>
     */
    private function candidates(?Expr $expr, int $depth = 0): array
    {
        if ($depth >= 12 || $expr === null) {
            return [null];
        }
        if ($expr instanceof Expr\ArrowFunction) {
            return $this->candidates($expr->expr, $depth + 1);
        }
        if ($expr instanceof Expr\Closure) {
            return $this->returns($expr->stmts, $depth + 1);
        }
        if ($expr instanceof Expr\Ternary) {
            return $this->alternatives([$expr->if ?? $expr->cond, $expr->else], $depth);
        }
        if ($expr instanceof Expr\BinaryOp\Coalesce) {
            return $this->alternatives([$expr->left, $expr->right], $depth);
        }
        if ($expr instanceof Expr\Match_) {
            $arms = [];
            foreach ($expr->arms as $arm) {
                $arms[] = $arm->body;
            }
            return $this->alternatives($arms, $depth);
        }
        if ($expr instanceof Expr\New_ && $expr->class instanceof Expr) {
            return $this->candidates($expr->class, $depth + 1);
        }
        if ($expr instanceof Expr\FuncCall && $expr->name instanceof Node\Name) {
            $name = strtolower($expr->name->toString());
            if (in_array($name, ['app', 'resolve'], true)) {
                return $this->candidates($this->arg($expr, 0, 'abstract'), $depth + 1);
            }
            if ($name === 'config') {
                return $this->configured($expr, $depth);
            }
        }
        if (
            ($expr instanceof Expr\MethodCall || $expr instanceof Expr\StaticCall)
            && $expr->name instanceof Node\Identifier
        ) {
            $name = $expr->name->toLowerString();
            if (
                $expr instanceof Expr\StaticCall && $expr->class instanceof Node\Name
                && $this->facade($expr->class) === 'Config' && $name === 'get'
            ) {
                return $this->configured($expr, $depth);
            }
            if (in_array($name, ['make', 'makewith', 'get', 'resolve'], true) && $this->container($expr)) {
                $value = $this->arg($expr, 0, $name === 'get' ? 'id' : 'abstract');
                return $this->candidates($value, $depth + 1);
            }
        }
        return [$this->service($expr)];
    }

    /** @return list<string|null> */
    private function configured(Expr\CallLike $node, int $depth): array
    {
        $key = $this->literal($this->arg($node, 0, 'key'), 'config:');
        $fallback = $this->arg($node, 1, 'default');
        return $fallback === null ? [$key] : [$key, ...$this->candidates($fallback, $depth + 1)];
    }

    /**
     * @param list<Expr> $values
     * @return list<string|null>
     */
    private function alternatives(array $values, int $depth): array
    {
        $targets = [];
        foreach ($values as $value) {
            foreach ($this->candidates($value, $depth + 1) as $target) {
                $targets[$target ?? '?'] = $target;
                if (count($targets) >= 64) {
                    return [...array_values($targets), null];
                }
            }
        }
        return array_values($targets) ?: [null];
    }

    /**
     * Only inspect direct returns and if/elseif/else blocks. Never absorb returns
     * from nested function bodies, anonymous classes or callback arguments.
     * @param array<Stmt> $statements
     * @return list<string|null>
     */
    private function returns(array $statements, int $depth): array
    {
        if ($depth >= 12) {
            return [null];
        }
        $targets = [];
        $complete = false;
        foreach ($statements as $statement) {
            if ($statement instanceof Stmt\Return_) {
                $targets = [...$targets, ...$this->candidates($statement->expr, $depth + 1)];
                $complete = true;
                break;
            }
            if ($statement instanceof Stmt\If_) {
                $branches = [$statement, ...$statement->elseifs];
                if ($statement->else !== null) {
                    $branches[] = $statement->else;
                }
                foreach ($branches as $branch) {
                    $targets = [...$targets, ...$this->returns($branch->stmts, $depth + 1)];
                    if (count($targets) >= 64) {
                        return [...array_slice($targets, 0, 64), null];
                    }
                }
                if ($statement->else !== null && !in_array(null, $targets, true)) {
                    $complete = true;
                    break;
                }
            } elseif (!$statement instanceof Stmt\Expression && !$statement instanceof Stmt\Nop) {
                $targets[] = null;
            }
        }
        if (!$complete) {
            $targets[] = null;
        }
        return array_values(array_unique($targets));
    }
}
