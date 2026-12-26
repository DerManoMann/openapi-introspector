<?php declare(strict_types=1);

namespace Radebatz\OpenApi\Introspector\Routing\Laravel;

use Illuminate\Contracts\Routing\UrlRoutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Routing\Route;
use Illuminate\Routing\RouteAction;
use Illuminate\Routing\RouteCollectionInterface;
use Illuminate\Routing\Router;
use Illuminate\Support\Str;
use Laravel\SerializableClosure\SerializableClosure;
use Laravel\SerializableClosure\Serializers\Native;
use Laravel\SerializableClosure\Serializers\Signed;
use Laravel\SerializableClosure\Support\SelfReference;
use Laravel\SerializableClosure\UnsignedSerializableClosure;
use OpenApi\Spec as OA;
use Psr\Log\LoggerInterface;
use Radebatz\OpenApi\Introspector\Routing\ConfigurableAdapterInterface;
use Radebatz\OpenApi\Introspector\Routing\Constraint;
use Radebatz\OpenApi\Introspector\Routing\Handler;
use Radebatz\OpenApi\Introspector\Routing\LazyRoutes;
use Radebatz\OpenApi\Introspector\Routing\Prefix;
use Symfony\Component\HttpFoundation\Response;

/**
 * Reads the routes a Laravel router holds. Everything the introspector knows about a Laravel
 * route comes from here; what a route contributes, and what wins where attributes describe it
 * too, is in the README.
 *
 * It takes the router, its route collection, or any iterable of routes, so a caller that wants
 * only some of them filters first and hands over what is left. A `prefix` comes off every route
 * path that starts with it, for a document whose paths are relative to a server URL carrying it.
 * The logger hears about a form request whose rules cannot be read, and about closure routes read
 * from a cached route table: Laravel keeps a closure's code there, but not its docblock, so such a
 * route has its parameters, body and responses, and no summary or description.
 *
 * {@see fromConfig()} creates it from plain settings, reading the routes from the application's
 * container, for configuration that names it by class.
 *
 * @phpstan-consistent-constructor
 */
readonly class LaravelAdapter implements ConfigurableAdapterInterface
{
    /**
     * @param Router|RouteCollectionInterface|iterable<Route> $routes
     */
    public function __construct(
        protected Router|RouteCollectionInterface|iterable $routes,
        protected bool $nameAsOperationId = false,
        protected Handler $handler = new Handler(),
        protected Constraint $constraint = new Constraint(),
        protected string $prefix = '',
        protected ValidationRules $rules = new ValidationRules(),
        protected ?LoggerInterface $logger = null,
        protected Authentication $authentication = new Authentication(),
        protected Middleware $middleware = new Middleware(),
    ) {
    }

    /**
     * The routes in a middleware group of the running application, read when the document is
     * built rather than here, so the application can register them after this runs.
     *
     * Settings, all optional:
     *
     * - `middleware`: the group whose routes are documented, or a list of groups, `api` by default
     * - `schemes`: the security scheme each guard stands for, such as `['sanctum' => 'bearerAuth']`, none by default
     * - `defaultGuard`: the guard a bare `auth` uses, the application's `auth.defaults.guard` by default, `web` where it sets none
     * - `nameAsOperationId`: a bool, `false` by default
     * - `prefix`: the path a server URL carries, taken off each route path that starts with it, none by default
     * - `routeSource`: a {@see RouteSource} subclass to read the routes and the default guard from, created with no arguments
     */
    public static function fromConfig(array $config, ?LoggerInterface $logger = null): static
    {
        $middleware = ['api'];
        $schemes = [];
        $defaultGuard = null;
        $nameAsOperationId = false;
        $prefix = '';
        $source = new RouteSource();

        foreach ($config as $name => $value) {
            switch ($name) {
                case 'middleware':
                    $groups = is_string($value) ? [$value] : $value;
                    if (!is_array($groups) || $groups === [] || !array_is_list($groups) || array_filter($groups, static fn (mixed $group): bool => is_string($group) && $group !== '') !== $groups) {
                        throw self::invalid($name, $value, 'a middleware group name, or a list of them');
                    }
                    $middleware = $groups;
                    break;
                case 'schemes':
                    if (!is_array($value) || array_filter($value, is_string(...)) !== $value || array_filter(array_keys($value), is_string(...)) !== array_keys($value)) {
                        throw self::invalid($name, $value, 'guard names mapped to security scheme names');
                    }
                    $schemes = $value;
                    break;
                case 'defaultGuard':
                    if (!is_string($value) || $value === '') {
                        throw self::invalid($name, $value, 'a guard name');
                    }
                    $defaultGuard = $value;
                    break;
                case 'nameAsOperationId':
                    if (!is_bool($value)) {
                        throw self::invalid($name, $value, 'a bool');
                    }
                    $nameAsOperationId = $value;
                    break;
                case 'prefix':
                    if (!is_string($value)) {
                        throw self::invalid($name, $value, 'a path, such as "/api"');
                    }
                    $prefix = $value;
                    break;
                case 'routeSource':
                    if (!is_string($value) || !is_a($value, RouteSource::class, true) || !self::creatable($value)) {
                        throw self::invalid($name, $value, 'the name of ' . RouteSource::class . ' or a subclass, created with no arguments');
                    }
                    $source = new $value();
                    break;
                default:
                    throw new \InvalidArgumentException(sprintf(
                        'Unknown setting "%s" for %s. Expected one of "middleware", "schemes", "defaultGuard", "nameAsOperationId", "prefix", "routeSource".',
                        $name,
                        self::class,
                    ));
            }
        }

        return new static(
            new LazyRoutes(static fn (): array => $source->routes($middleware)),
            nameAsOperationId: $nameAsOperationId,
            prefix: $prefix,
            logger: $logger,
            authentication: new Authentication($schemes, $defaultGuard ?? $source->defaultGuard(...)),
        );
    }

    /**
     * @param class-string $class
     */
    protected static function creatable(string $class): bool
    {
        $reflector = new \ReflectionClass($class);

        return $reflector->isInstantiable() && ($reflector->getConstructor()?->getNumberOfRequiredParameters() ?? 0) === 0;
    }

    protected static function invalid(string $name, mixed $value, string $expected): \InvalidArgumentException
    {
        return new \InvalidArgumentException(sprintf(
            'Invalid value %s for the "%s" setting of %s. Expected %s.',
            is_string($value) ? '"' . $value . '"' : get_debug_type($value),
            $name,
            self::class,
            $expected,
        ));
    }

    public function operations(): iterable
    {
        $routes = match (true) {
            $this->routes instanceof Router => $this->routes->getRoutes()->getRoutes(),
            $this->routes instanceof RouteCollectionInterface => $this->routes->getRoutes(),
            default => $this->routes,
        };

        $cached = 0;
        foreach ($routes as $route) {
            if ($route->isFallback) {
                continue;
            }

            $uses = $route->getAction('uses');
            if (RouteAction::containsSerializedClosure($route->getAction())) {
                $uses = $this->unserializeClosure($route);
                $cached += $uses instanceof \Closure ? 1 : 0;
            }

            $reflector = $this->handler->reflectHandler($uses);
            $name = $this->nameAsOperationId ? $route->getName() : null;
            $input = $this->input($reflector, $route);
            $middleware = $this->routeMiddleware($route);
            $guards = $this->authentication->guards($middleware);
            $statuses = $this->middleware->statuses($middleware);

            foreach ($this->paths($route) as [$path, $parameters]) {
                foreach ($this->methods($route) as $method) {
                    $inBody = in_array($method, ['post', 'put', 'patch'], true);
                    $operation = new OA\Operation(
                        path: Prefix::strip($this->prefix, $path),
                        method: $method,
                        operationId: $name,
                        parameters: $this->parameters($parameters, $route->wheres, $reflector, $inBody ? [] : $input ?? []),
                        requestBody: $inBody ? $this->requestBody($input ?? []) : null,
                        responses: $this->responses($parameters, $reflector, $input !== null, $guards !== null, $statuses),
                        security: $guards !== null ? $this->authentication->requirements($guards, $middleware) : null,
                    );
                    $operation->setReflector($reflector);

                    yield $operation;
                }
            }
        }

        if ($cached > 0) {
            $this->logger?->warning(sprintf('%d closure routes come from the route cache, which keeps no docblock: they have no summary or description', $cached));
        }
    }

    /**
     * The closure a cached route table holds as a string, unserialized with the classes Laravel
     * allows when it runs the route. `null` where it cannot be, with a warning.
     */
    private function unserializeClosure(Route $route): ?\Closure
    {
        try {
            // a cache that does not unserialize raises a notice and gives `false`; the warning below says it
            $closure = @unserialize($route->getAction('uses'), ['allowed_classes' => [
                SerializableClosure::class,
                UnsignedSerializableClosure::class,
                Native::class,
                Signed::class,
                SelfReference::class,
            ]]);
            if ($closure instanceof SerializableClosure || $closure instanceof UnsignedSerializableClosure) {
                return $closure->getClosure();
            }

            $reason = error_get_last()['message'] ?? 'not a serialized closure';
        } catch (\Throwable $throwable) {
            $reason = $throwable->getMessage();
        }

        $this->logger?->warning(sprintf('Cannot read the cached closure of %s: %s', $route->uri(), $reason));

        return null;
    }

    /**
     * @return list<string>
     */
    protected function methods(Route $route): array
    {
        $methods = array_map(strtolower(...), $route->methods());

        if (in_array('get', $methods, true)) {
            $methods = array_diff($methods, ['head']);
        }

        return array_values($methods);
    }

    /**
     * A route with optional parameters serves one path per combination present, so it is
     * yielded as that many paths.
     *
     * @return iterable<array{string, list<string>}> path and the parameters on it
     */
    protected function paths(Route $route): iterable
    {
        $uri = '/' . ltrim($route->uri(), '/');
        preg_match_all('/\{(\w+)\??\}/', $uri, $matches);
        $names = $matches[1];
        $optional = array_keys($route->getOptionalParameterNames());
        $required = array_values(array_diff($names, $optional));

        for ($present = count($optional); $present >= 0; $present--) {
            $path = $uri;
            foreach (array_slice($optional, $present) as $absent) {
                $path = (string) preg_replace('#/\{' . preg_quote($absent, '#') . '\?\}#', '', $path);
            }
            $path = str_replace('?}', '}', $path);

            yield [$path === '' ? '/' : $path, array_merge($required, array_slice($optional, 0, $present))];
        }
    }

    /**
     * @param list<string>                          $names
     * @param array<string, string>                 $wheres
     * @param array<string, array{OA\Schema, bool}> $query
     *
     * @return list<OA\Parameter>|null
     */
    protected function parameters(array $names, array $wheres, ?\ReflectionFunctionAbstract $handler, array $query): ?array
    {
        $parameters = [];
        foreach ($names as $name) {
            $reflector = $this->handler->parameter($handler, $name);
            $parameter = new OA\Parameter\Path(name: $name, schema: $this->constraint->schema($wheres[$name] ?? null, $reflector instanceof \ReflectionParameter));
            $parameter->setReflector($reflector);
            $parameters[] = $parameter;
        }

        foreach ($query as $name => [$schema, $required]) {
            $parameters[] = new OA\Parameter\Query(name: $name, required: $required ?: null, schema: $schema->copy());
        }

        return $parameters === [] ? null : $parameters;
    }

    /**
     * @param array<string, array{OA\Schema, bool}> $fields
     */
    protected function requestBody(array $fields): ?OA\RequestBody
    {
        if ($fields === []) {
            return null;
        }

        $properties = [];
        $required = [];
        foreach ($fields as $name => [$schema, $isRequired]) {
            $properties[$name] = $schema->copy();
            if ($isRequired) {
                $required[] = $name;
            }
        }

        return new OA\RequestBody(
            required: $required !== [] ?: null,
            content: new OA\Schema(type: 'object', properties: $properties, required: $required ?: null),
        );
    }

    /**
     * @param list<string> $names
     * @param list<int>    $statuses what the route's middleware can answer with
     *
     * @return list<OA\Response>|null
     */
    protected function responses(array $names, ?\ReflectionFunctionAbstract $handler, bool $validates, bool $authenticates, array $statuses): ?array
    {
        $codes = $statuses;
        if ($authenticates) {
            $codes[] = Response::HTTP_UNAUTHORIZED;
        }
        foreach ($names as $name) {
            if ($this->isBound($handler, $name)) {
                $codes[] = Response::HTTP_NOT_FOUND;
                break;
            }
        }
        if ($validates) {
            $codes[] = Response::HTTP_UNPROCESSABLE_ENTITY;
        }

        $codes = array_unique($codes);
        sort($codes);

        return array_map(static fn (int $code): OA\Response => new OA\Response(response: $code, description: Response::$statusTexts[$code] ?? 'Error'), $codes) ?: null;
    }

    /**
     * The route's middleware and its controller's, less what the route excludes.
     *
     * Reading a controller's middleware can build the controller, which needs what the application
     * provides; where that fails, the route's own middleware is what there is.
     *
     * @return list<mixed>
     */
    protected function routeMiddleware(Route $route): array
    {
        try {
            $middleware = $route->gatherMiddleware();
        } catch (\Throwable) {
            $middleware = $route->middleware();
        }

        return array_values(array_diff(array_filter($middleware, is_string(...)), $route->excludedMiddleware()));
    }

    /**
     * The fields a handler's form request validates, or `null` where it takes none.
     *
     * Laravel validates a `FormRequest` in the signature before the handler runs, and answers 422
     * when it fails. Its `rules()` is called here on a bare instance, outside any request, so one
     * that reads the user, the route or the input sees none of them. Where that fails, the fields
     * are left out and the logger says why; the request still validates, so the 422 stays.
     *
     * @return array<string, array{OA\Schema, bool}>|null
     */
    protected function input(?\ReflectionFunctionAbstract $handler, Route $route): ?array
    {
        foreach ($handler?->getParameters() ?? [] as $parameter) {
            $type = $parameter->getType();
            if (!$type instanceof \ReflectionNamedType || $type->isBuiltin() || !is_a($class = $type->getName(), FormRequest::class, true)) {
                continue;
            }

            if (!method_exists($class, 'rules')) {
                return [];
            }

            try {
                if ((new \ReflectionMethod($class, 'rules'))->getNumberOfRequiredParameters() > 0) {
                    throw new \RuntimeException('rules() takes arguments');
                }
                // a warning, such as reading a property of the user there is none of, fails it too
                set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
                    throw new \ErrorException($message, 0, $severity, $file, $line);
                });
                try {
                    $rules = (new $class())->rules();
                } finally {
                    restore_error_handler();
                }
            } catch (\Throwable $throwable) {
                $this->logger?->warning(sprintf('Cannot read the rules of %s for %s: %s', $class, $route->uri(), $throwable->getMessage()));

                return [];
            }

            return is_array($rules) ? $this->rules->fields($rules) : [];
        }

        return null;
    }

    /**
     * Whether Laravel binds a placeholder to a model and answers 404 when no row matches.
     *
     * Implicit binding, as Laravel does it: the handler's parameter of that name, or of its
     * camel case form, is typed with a routable class, such as an Eloquent model. A default does
     * not change that: Laravel only skips binding where an optional placeholder is absent, and
     * then the placeholder is not on the path asked about.
     */
    protected function isBound(?\ReflectionFunctionAbstract $handler, string $name): bool
    {
        foreach ($handler?->getParameters() ?? [] as $parameter) {
            if ($parameter->getName() !== $name && Str::snake($parameter->getName()) !== $name) {
                continue;
            }

            $type = $parameter->getType();

            return $type instanceof \ReflectionNamedType
                && !$type->isBuiltin()
                && is_a($type->getName(), UrlRoutable::class, true);
        }

        return false;
    }
}
