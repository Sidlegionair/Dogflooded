<?php

declare(strict_types=1);

namespace Dog;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;

/**
 * Recognise static Laravel patterns. Even literal registrations need not run.
 * @phpstan-import-type Edge from Analyzer
 */
final class LaravelResolver
{
    use LaravelBindings;

    /** @var \WeakMap<Expr\CallLike,bool> */
    private \WeakMap $expanded;

    private readonly RouteGroups $groups;

    public function __construct()
    {
        $this->expanded = new \WeakMap();
        $this->groups = new RouteGroups();
    }


    /** @return list<Edge> */
    public function __invoke(Node $node, string $owner, ?string $class, string $path): array
    {
        $grouped = ($this->groups)($node, $owner, $class, $path);
        if ($grouped !== [] || $this->groups->isGroupPart($node)) {
            return $grouped;
        }
        if ($node instanceof Stmt\ClassMethod && $class !== null) {
            return $this->method($node, $class);
        }
        if ($node instanceof Stmt\Property && $class !== null) {
            return $this->registrations($node, $class);
        }
        if ($node instanceof Node\Attribute && $class !== null && $this->shortName($node->name) === 'Scope') {
            return [$this->edge($node, 'scope', $owner, '#[Scope]', $class)];
        }
        if ($node instanceof Stmt\Return_ && $class !== null && $owner === $class . '::getFacadeAccessor') {
            $edges = [];
            foreach ($this->candidates($node->expr) as $accessor) {
                $edges[] = $this->edge($node, 'facade_accessor', $accessor, 'getFacadeAccessor', $class);
            }
            return $edges;
        }
        if ($node instanceof Stmt\Return_ && str_ends_with($owner, 'Request::rules')) {
            return $this->rules($node->expr);
        }
        if (
            $node instanceof Stmt\Return_ && $node->expr instanceof Expr\Array_
            && preg_match('~(?:^|/)bootstrap/providers\.php$~', $path)
        ) {
            $providers = [];
            foreach ($node->expr->items as $item) {
                $providers[] = $this->edge($item, 'provider', $this->reference($item->value), 'provider list');
            }
            return $providers;
        }
        if ($node instanceof Stmt\Return_ && preg_match('~(?:^|/)config/([^/]+)\.php$~', $path, $match)) {
            return $this->configuration($node->expr, $match[1], $owner);
        }
        if ($node instanceof Expr\New_ && $this->testPath($path)) {
            return [$this->edge($node, 'tests', $this->reference($node), 'test constructs class')];
        }
        if (!$node instanceof Expr\CallLike || $node->isFirstClassCallable()) {
            return [];
        }
        if ($node instanceof Expr\FuncCall && $node->name instanceof Node\Name) {
            return $this->helper($node, $path);
        }
        if ($node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall) {
            $calls = $this->serviceCall($node);
            if ($calls) {
                return $calls;
            }
        }
        if (
            !($node instanceof Expr\StaticCall || $node instanceof Expr\MethodCall)
            || !$node->name instanceof Node\Identifier
        ) {
            return [];
        }
        $method = $node->name->toLowerString();
        $static = $node instanceof Expr\StaticCall && $node->class instanceof Node\Name ? $node->class : null;
        $facade = $static === null ? '' : $this->facade($static);
        $edges = [];
        if ($node instanceof Expr\MethodCall && in_array($method, ['only','except'], true)) {
            return $this->resources($node);
        }
        if ($method === 'alias' && $node instanceof Expr\MethodCall && $this->variableReceiver($node, 'middleware')) {
            return $this->aliases($this->arg($node, 0, 'aliases'));
        }
        if ($facade !== '') {
            $edges[] = $this->edge($node, 'facade', $this->resolved($static), 'facade call');
        }
        $verbs = ['get', 'post', 'patch', 'put', 'delete', 'any', 'match', 'options'];
        if ($facade === 'Validator' && in_array($method, ['make', 'validate'], true)) {
            return [...$edges, ...$this->rules($this->arg($node, 1, 'rules'))];
        }
        if ($method === 'validate' && $this->variableReceiver($node, 'request')) {
            return $this->rules($this->arg($node, 0, 'rules'));
        }
        if ($facade === 'Route' && in_array($method, $verbs, true)) {
            $action = $this->arg($node, $method === 'match' ? 2 : 1, 'action');
            $edges[] = $this->edge($node, 'route', $this->action($action, '__invoke'), 'Route::' . $method);
        } elseif ($facade === 'Route' && in_array($method, ['resource', 'apiresource', 'controller'], true)) {
            if ($method !== 'controller') {
                return array_merge($edges, $this->resources($node));
            }
            $controller = $this->arg($node, 0, 'controller');
            $edges[] = $this->edge($node, 'route', $this->reference($controller), 'Route::' . $method);
        } elseif ($method === 'addglobalscope' && $static !== null) {
            $scope = $this->reference($this->arg($node, 0, 'scope'));
            $edges[] = $this->edge($node, 'global_scope', $scope, 'addGlobalScope', $this->resolved($static) ?? $class);
        } elseif ($method === 'middleware') {
            foreach ($this->items($this->arg($node, 0, 'middleware')) as $item) {
                $target = $this->middleware($item);
                $edges[] = $this->edge($node, 'middleware', $target, 'middleware registration');
            }
        } elseif ($facade === 'Event' && $method === 'listen') {
            $event = $this->reference($this->arg($node, 0, 'events'));
            $action = $this->action($this->arg($node, 1, 'listener'), 'handle');
            $edges[] = $this->edge($node, 'listen', $event === null ? null : $action, 'Event::listen', $event);
        } elseif ($facade === 'Gate' && $method === 'policy') {
            $model = $this->reference($this->arg($node, 0, 'class'));
            $policy = $this->reference($this->arg($node, 1, 'policy'));
            $edges[] = $this->edge($node, 'policy', $model === null ? null : $policy, 'Gate::policy', $model);
        } elseif ($facade === 'Gate' && $method === 'define') {
            $key = $this->literal($this->arg($node, 0, 'ability'), 'gate:');
            $action = $this->action($this->arg($node, 1, 'callback'), '__invoke');
            $edges[] = $this->edge($node, 'gate', $key === null ? null : $action, 'Gate::define', $key);
        } elseif ($facade === 'Schema' && in_array($method, ['create','table','dropifexists','drop'], true)) {
            $table = $this->literal($this->arg($node, 0, 'table'), 'table:');
            $edges[] = $this->edge($node, 'migration', $table, 'Schema::' . $method);
        } elseif ($facade === 'Config' && $method === 'get') {
            $key = $this->literal($this->arg($node, 0, 'key'), 'config:');
            $edges[] = $this->edge($node, 'config', $key, 'Config::get');
        } elseif ($facade === 'Schedule' || $this->variableReceiver($node, 'schedule')) {
            if (in_array($method, ['command', 'job', 'call'], true)) {
                $input = $this->arg($node, 0, $method);
                $target = $this->reference($input) ?? $this->literal($input, 'command:');
                $edges[] = $this->edge($node, 'schedule', $target, 'scheduled ' . $method);
            }
        } elseif ($method === 'dispatch' && $facade === 'Event') {
            $event = $this->reference($this->arg($node, 0, 'event'));
            $edges[] = $this->edge($node, 'event', $event, 'Event::dispatch');
        } elseif (in_array($method, ['dispatch', 'dispatchsync', 'dispatchafterresponse'], true)) {
            $job = $static === null || $facade === 'Bus'
                ? $this->reference($this->arg($node, 0, 'command'))
                : $this->resolved($static);
            $target = $job === null ? null : $job . '::handle';
            $edges[] = $this->edge($node, 'dispatch', $target, 'possible job dispatch');
        } elseif (
            in_array($method, [
                'bind', 'bindif', 'singleton', 'singletonif', 'scoped', 'scopedif', 'instance',
                'alias', 'make', 'makewith', 'get', 'resolve', 'tag', 'tagged', 'register',
            ], true)
            && $this->container($node)
        ) {
            return [...$edges, ...$this->binding($node, $method)];
        } elseif ($node instanceof Expr\MethodCall && in_array($method, ['give', 'giveconfig', 'givetagged'], true)) {
            return $this->contextual($node, $method);
        } elseif ($this->variableReceiver($node, 'this')) {
            $edges = $this->instance($node, $method, $path);
        } elseif ($static !== null && $method === 'factory') {
            $edges[] = $this->edge($node, 'factory', $this->resolved($static), 'model factory');
        } elseif ($static !== null && $this->testPath($path) && !$static->isSpecialClassName()) {
            $target = $this->resolved($static) . '::' . $node->name;
            $edges[] = $this->edge($node, 'tests', $target, 'test static reference');
        }
        return $edges;
    }

    /** @return list<Edge> */
    private function instance(Expr\CallLike $node, string $method, string $path): array
    {
        $relations = [
            'hasone', 'hasmany', 'belongsto', 'belongstomany', 'hasonethrough', 'hasmanythrough',
            'morphone', 'morphmany', 'morphto', 'morphtomany', 'morphedbymany',
        ];
        if (in_array($method, $relations, true)) {
            $target = $method === 'morphto' ? null : $this->reference($this->arg($node, 0, 'related'));
            return [$this->edge($node, 'relationship', $target, 'Eloquent ' . $method)];
        }
        if ($method === 'call' && str_contains(strtolower($path), 'seeder')) {
            $edges = [];
            foreach ($this->items($this->arg($node, 0, 'class')) as $seeder) {
                $edges[] = $this->edge($node, 'seeder', $this->reference($seeder), 'seeder call');
            }
            return $edges;
        }
        return [];
    }

    /** @return list<Edge> */
    private function helper(Expr\FuncCall $node, string $path): array
    {
        if (!$node->name instanceof Node\Name) {
            return [];
        }
        $name = strtolower($node->name->toString());
        if ($name === 'config') {
            $target = $this->literal($this->arg($node, 0, 'key'), 'config:');
            return [$this->edge($node, 'config', $target, 'config helper')];
        }
        if (in_array($name, ['app', 'resolve'], true)) {
            if ($name === 'app' && !$node->args) {
                return [];
            }
            return $this->resolveService($node, $this->arg($node, 0, 'abstract'), $name);
        }
        if (in_array($name, ['event', 'dispatch', 'dispatch_sync'], true)) {
            $type = $name === 'event' ? 'event' : 'dispatch';
            $target = $this->reference($this->arg($node, 0, $type === 'event' ? 'event' : 'job'));
            if ($type === 'dispatch' && $target !== null) {
                $target .= '::handle';
            }
            return [$this->edge($node, $type, $target, $name . ' helper')];
        }
        if ($this->testPath($path) && in_array($name, ['test', 'it'], true)) {
            $callback = $this->arg($node, 1, 'closure');
            if ($callback instanceof Expr\Closure || $callback instanceof Expr\ArrowFunction) {
                $target = '@closure:' . $path . ':' . $callback->getStartFilePos();
                return [$this->edge($node, 'test_case', $target, 'Pest ' . $name)];
            }
        }
        return [];
    }

    /** @return list<Edge> */
    private function method(Stmt\ClassMethod $node, string $class): array
    {
        $name = $node->name->toString();
        $edges = [];
        if ($name === '__construct' || str_ends_with($class, 'Controller')) {
            foreach ($node->params as $param) {
                $type = $param->type instanceof Node\NullableType ? $param->type->type : $param->type;
                if ($type instanceof Node\Name) {
                    $target = $this->resolved($type);
                    $kind = str_ends_with($target ?? '', 'Request') ? 'request' : 'inject';
                    $edges[] = $this->edge($param, $kind, $target, 'typed parameter');
                }
            }
        }
        $role = match (true) {
            preg_match('/^scope[A-Z]/', $name) === 1 => 'scope',
            preg_match('/^get.+Attribute$/', $name) === 1 => 'accessor',
            preg_match('/^set.+Attribute$/', $name) === 1 => 'mutator',
            $node->returnType instanceof Node\Name
                && $this->resolved($node->returnType) === 'Illuminate\Database\Eloquent\Casts\Attribute' => 'attribute',
            $name === 'rules' && str_ends_with($class, 'Request') => 'validation',
            $name === 'casts' => 'casts',
            $name === 'handle' && str_ends_with($class, 'Command') => 'command',
            $name === 'handle' && str_ends_with($class, 'Middleware') => 'middleware',
            $name === 'definition' && str_ends_with($class, 'Factory') => 'factory',
            default => null,
        };
        if ($role !== null) {
            $edges[] = $this->edge($node, $role, $class . '::' . $name, 'method convention', $class);
        }
        return $edges;
    }

    /** @return list<Edge> */
    private function registrations(Stmt\Property $node, string $class): array
    {
        $edges = [];
        foreach ($node->props as $prop) {
            $name = $prop->name->toString();
            if (in_array($name, ['routeMiddleware', 'middlewareAliases', 'middlewareGroups'], true)) {
                array_push($edges, ...$this->aliases($prop->default));
            }
            if ($name === 'model') {
                $edges[] = $this->edge($prop, 'factory', $this->reference($prop->default), 'factory model', $class);
            }
            if ($name === 'signature' && $prop->default instanceof String_) {
                $command = explode(' ', trim($prop->default->value), 2)[0];
                if (preg_match('/^[a-zA-Z0-9:_-]+$/D', $command)) {
                    $edges[] = $this->edge($prop, 'command', $class . '::handle', 'signature', 'command:' . $command);
                }
            }
            $type = match ($name) {
                'listen' => 'listen',
                'policies' => 'policy',
                'bindings', 'singletons' => 'bind',
                'casts' => 'cast',
                default => null,
            };
            if (!$prop->default instanceof Expr\Array_ || $type === null) {
                continue;
            }
            foreach ($prop->default->items as $item) {
                if ($type === 'bind') {
                    $contract = $this->service($item->key);
                    foreach ($this->candidates($item->value) as $candidate) {
                        $target = $contract === null ? null : $candidate;
                        $edges[] = $this->edge($item, 'bind', $target, '$' . $name, $contract);
                    }
                    continue;
                }
                $source = $type === 'cast' ? $class : $this->reference($item->key);
                foreach ($this->items($item->value) as $value) {
                    $target = $this->reference($value);
                    if ($type === 'listen' && $target !== null) {
                        $target .= '::handle';
                    }
                    if ($type !== 'cast' || $target !== null) {
                        $edges[] = $this->edge($item, $type, $source === null ? null : $target, '$' . $name, $source);
                    }
                }
            }
        }
        return $edges;
    }

    /** @return list<Edge> */
    private function configuration(?Expr $value, string $prefix, string $owner): array
    {
        $edges = [];
        if ($value instanceof Expr\Array_) {
            foreach ($value->items as $item) {
                $key = $this->literal($item->key, $prefix . '.');
                if ($key !== null && strlen($key) <= 256) {
                    $edges[] = $this->edge($item, 'config_file', $owner, 'config key', 'config:' . $key);
                    if ($key === 'app.providers' && $item->value instanceof Expr\Array_) {
                        foreach ($item->value->items as $provider) {
                            $name = $this->reference($provider->value);
                            $edges[] = $this->edge($provider, 'provider', $name, 'app.providers');
                        }
                    }
                    if (!$item->value instanceof Expr\Array_) {
                        $targets = $this->candidates($item->value);
                        $classes = array_filter($targets, static fn(?string $target): bool =>
                            $target !== null && !str_starts_with($target, 'container:'));
                        if ($classes) {
                            foreach ($targets as $target) {
                                $resolved = in_array($target, $classes, true) ? $target : null;
                                $source = 'config:' . $key;
                                $edges[] = $this->edge($item, 'config_class', $resolved, 'config value', $source);
                            }
                        }
                    }
                    foreach ($this->configuration($item->value, $key, $owner) as $edge) {
                        $edges[] = $edge;
                    }
                }
            }
        }
        return $edges;
    }

    /** @return list<Edge> */
    private function resources(Expr\MethodCall|Expr\StaticCall $node): array
    {
        if (isset($this->expanded[$node])) {
            return [];
        }
        $filters = [];
        $call = $node;
        while ($call instanceof Expr\MethodCall && $call->name instanceof Node\Identifier) {
            $op = $call->name->toLowerString();
            if (!in_array($op, ['only', 'except'], true)) {
                return [];
            }
            $filters[$op] ??= $this->arg($call, 0, 'methods');
            $call = $call->var;
        }
        if (
            !$call instanceof Expr\StaticCall || !$call->class instanceof Node\Name
            || $this->facade($call->class) !== 'Route' || !$call->name instanceof Node\Identifier
            || !in_array($call->name->toLowerString(), ['resource','apiresource'], true)
        ) {
            return [];
        }
        for ($current = $node; $current instanceof Expr\MethodCall; $current = $current->var) {
            $this->expanded[$current] = true;
        }
        $this->expanded[$call] = true;
        $controller = $this->reference($this->arg($call, 1, 'controller'));
        $methods = ['index','show','store','update','destroy'];
        if ($call->name->toLowerString() === 'resource') {
            array_push($methods, 'create', 'edit');
        }
        $options = $this->arg($call, 2, 'options');
        if ($options instanceof Expr\Array_) {
            foreach ($options->items as $item) {
                if ($item->key instanceof String_ && in_array($item->key->value, ['only','except'], true)) {
                    $filters[$item->key->value] ??= $item->value;
                }
            }
        } elseif ($options !== null) {
            $controller = null;
        }
        foreach ($filters as $op => $values) {
            $names = [];
            foreach ($this->items($values) as $item) {
                if (!$item instanceof String_) {
                    $controller = null;
                    break;
                }
                $names[] = $item->value;
            }
            $methods = $op === 'only' ? array_intersect($methods, $names) : array_diff($methods, $names);
        }
        if ($controller === null) {
            return [$this->edge($call, 'route', null, 'dynamic resource registration')];
        }
        $result = [];
        foreach ($methods as $method) {
            $result[] = $this->edge($call, 'route', $controller . '::' . $method, 'resource action');
        }
        return $result;
    }

    /** @return list<Edge> */
    private function aliases(?Expr $map): array
    {
        if (!$map instanceof Expr\Array_) {
            return [];
        }
        $edges = [];
        foreach ($map->items as $item) {
            $alias = $this->literal($item->key, 'middleware:');
            foreach ($this->items($item->value) as $value) {
                $target = $this->middleware($value);
                $edges[] = $this->edge($item, 'middleware_alias', $alias === null ? null : $target, 'alias', $alias);
            }
        }
        return $edges;
    }

    /** @return list<Edge> */
    private function rules(?Expr $rules): array
    {
        if (!$rules instanceof Expr\Array_) {
            return [];
        }
        $edges = [];
        foreach ($rules->items as $field) {
            foreach ($this->items($field->value) as $rule) {
                $target = $this->reference($rule);
                if ($target !== null) {
                    $edges[] = $this->edge($field, 'validation_rule', $target, 'validation rule');
                } elseif ($rule instanceof String_) {
                    foreach (explode('|', $rule->value) as $spec) {
                        $name = explode(':', $spec, 2)[0];
                        if (preg_match('/^[a-z_]{1,48}$/D', $name)) {
                            $edges[] = $this->edge($rule, 'validation_rule', 'rule:' . $name, 'validation rule');
                        }
                        if (in_array($name, ['regex','not_regex'], true)) {
                            break;
                        }
                    }
                }
            }
        }
        return $edges;
    }

    private function middleware(?Expr $expr): ?string
    {
        if ($expr instanceof String_) {
            $key = explode(':', $expr->value, 2)[0];
            return preg_match('/^[a-zA-Z0-9._-]{1,128}$/D', $key) ? 'middleware:' . $key : null;
        }
        return $this->reference($expr);
    }

    private function named(Expr\MethodCall $node, string $name): bool
    {
        return $node->name instanceof Node\Identifier && $node->name->toLowerString() === $name;
    }

    private function variableReceiver(Expr\CallLike $node, string $name): bool
    {
        return $node instanceof Expr\MethodCall && $node->var instanceof Expr\Variable && $node->var->name === $name;
    }

    private function container(Expr\StaticCall|Expr\MethodCall $node): bool
    {
        if ($node instanceof Expr\StaticCall) {
            return $node->class instanceof Node\Name && $this->facade($node->class) === 'App';
        }
        $receiver = $node->var;
        if ($receiver instanceof Expr\FuncCall && $receiver->name instanceof Node\Name && !$receiver->args) {
            return strtolower($receiver->name->toString()) === 'app';
        }
        return $this->variableReceiver($node, 'app') || $this->variableReceiver($node, 'container') || (
            $receiver instanceof Expr\PropertyFetch && $receiver->var instanceof Expr\Variable
            && $receiver->var->name === 'this' && $receiver->name instanceof Node\Identifier
            && $receiver->name->toString() === 'app'
        );
    }

    private function arg(Expr\CallLike $call, int $position, string $name): ?Expr
    {
        foreach ($call->getRawArgs() as $index => $arg) {
            if (!$arg instanceof Node\Arg || $arg->unpack) {
                return null;
            }
            if ($arg->name !== null ? $arg->name->toString() === $name : $position === $index) {
                return $arg->value;
            }
        }
        return null;
    }

    private function action(?Expr $expr, string $method): ?string
    {
        if ($expr instanceof Expr\Array_) {
            $name = $expr->items[1]->value ?? null;
            if (!$name instanceof String_ || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $name->value)) {
                return null;
            }
            $method = $name->value;
            $expr = $expr->items[0]->value ?? null;
        }
        $class = $this->reference($expr);
        return $class === null ? null : $class . '::' . $method;
    }

    private function reference(?Expr $expr): ?string
    {
        if ($expr instanceof Expr\New_ && $expr->class instanceof Node\Name) {
            return $this->resolved($expr->class);
        }
        if (
            $expr instanceof Expr\ClassConstFetch && $expr->class instanceof Node\Name
            && $expr->name instanceof Node\Identifier && $expr->name->toLowerString() === 'class'
        ) {
            return $this->resolved($expr->class);
        }
        return null;
    }

    private function literal(?Expr $expr, string $prefix): ?string
    {
        if (!$expr instanceof String_ || !preg_match('/^[a-zA-Z0-9._:-]{1,128}$/D', $expr->value)) {
            return null;
        }
        if (($prefix === 'tag:' || $prefix === 'config:') && $this->service($expr) === null) {
            return null;
        }
        return $prefix . $expr->value;
    }

    /** @return list<Expr|null> */
    private function items(?Expr $expr): array
    {
        if (!$expr instanceof Expr\Array_) {
            return [$expr];
        }
        $values = [];
        foreach ($expr->items as $item) {
            $values[] = $item->value;
        }
        return $values;
    }

    private function resolved(?Node\Name $name): ?string
    {
        if ($name === null || $name->isSpecialClassName()) {
            return null;
        }
        $resolved = $name->getAttribute('resolvedName');
        return $resolved instanceof Node\Name ? $resolved->toString() : $name->toString();
    }

    private function shortName(Node\Name $name): string
    {
        $parts = explode('\\', $this->resolved($name) ?? '');
        return (string) end($parts);
    }

    private function facade(Node\Name $name): string
    {
        $class = $this->resolved($name) ?? '';
        if (str_starts_with($class, 'Illuminate\\Support\\Facades\\')) {
            return $this->shortName($name);
        }
        $facades = ['Route', 'Event', 'Gate', 'App', 'Bus', 'Config', 'Schedule', 'Schema', 'Validator'];
        return in_array($class, $facades, true) ? $class : '';
    }

    private function testPath(string $path): bool
    {
        return str_ends_with($path, 'Test.php') || preg_match('~(?:^|/)tests/~i', $path) === 1;
    }

    /** @return Edge */
    private function edge(Node $node, string $type, ?string $target, string $evidence, ?string $source = null): array
    {
        $edge = [
            'target' => $target ?? '?', 'type' => $type, 'line' => $node->getStartLine(),
            'confidence' => $target === null ? 'unresolved' : 'inferred', 'evidence' => $evidence,
        ];
        if ($source !== null) {
            $edge['source'] = $source;
        }
        return $edge;
    }
}
