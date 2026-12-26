<?php declare(strict_types=1);

namespace Radebatz\OpenApi\Introspector\Tests\Routing\Laravel;

use Illuminate\Events\Dispatcher;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Laravel\SerializableClosure\SerializableClosure;
use OpenApi\Spec as OA;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Radebatz\OpenApi\Introspector\Routing\Laravel\Authentication;
use Radebatz\OpenApi\Introspector\Routing\Laravel\LaravelAdapter;
use Radebatz\OpenApi\Introspector\Tests\Fixtures\AccountController;
use Radebatz\OpenApi\Introspector\Tests\Fixtures\FormRequestController;
use Radebatz\OpenApi\Introspector\Tests\Fixtures\PingController;
use Radebatz\OpenApi\Introspector\Tests\Fixtures\Post;
use Radebatz\OpenApi\Introspector\Tests\Fixtures\PostsController;
use Radebatz\OpenApi\Introspector\Tests\Fixtures\StorePostRequest;
use Radebatz\OpenApi\Introspector\Tests\Fixtures\TypedController;
use Radebatz\OpenApi\Introspector\Tests\Fixtures\UnbuildableController;
use Radebatz\OpenApi\Introspector\Tests\Fixtures\UsersController;

final class LaravelAdapterTest extends TestCase
{
    public function testHeadIsDroppedAsAnArtefactOfGet(): void
    {
        $router = new Router(new Dispatcher());
        $router->get('users', [UsersController::class, 'index']);

        $operations = $this->operations(new LaravelAdapter($router));

        $this->assertCount(1, $operations);
        $this->assertSame('get', $operations[0]->method);
        $this->assertSame('/users', $operations[0]->path);
    }

    public function testAFallbackRouteIsNotAnEndpoint(): void
    {
        $router = new Router(new Dispatcher());
        $router->fallback(static fn (): string => 'nope');

        $this->assertSame([], $this->operations(new LaravelAdapter($router)));
    }

    public function testAControllerActionCarriesItsReflector(): void
    {
        $router = new Router(new Dispatcher());
        $router->get('users/{id}', [UsersController::class, 'show']);

        $reflector = $this->operations(new LaravelAdapter($router))[0]->getReflector();

        $this->assertInstanceOf(\ReflectionMethod::class, $reflector);
        $this->assertSame('show', $reflector->getName());
    }

    public function testAnInvokableControllerCarriesItsInvoke(): void
    {
        $router = new Router(new Dispatcher());
        $router->get('ping', PingController::class);

        $reflector = $this->operations(new LaravelAdapter($router))[0]->getReflector();

        $this->assertInstanceOf(\ReflectionMethod::class, $reflector);
        $this->assertSame(PingController::class, $reflector->getDeclaringClass()->getName());
        $this->assertSame('__invoke', $reflector->getName());
    }

    public function testAClosureRouteCarriesTheClosure(): void
    {
        $router = new Router(new Dispatcher());
        $router->get('ping', static fn (): string => 'pong');

        $reflector = $this->operations(new LaravelAdapter($router))[0]->getReflector();
        $this->assertInstanceOf(\ReflectionFunction::class, $reflector);
        $this->assertTrue($reflector->isClosure());
    }

    public function testACachedClosureRouteKeepsItsSignatureAndIsReported(): void
    {
        $logger = new class () extends AbstractLogger {
            /** @var list<string> */
            public array $messages = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->messages[] = (string) $message;
            }
        };
        $router = new Router(new Dispatcher());
        $router->post('posts/{post}', static fn (StorePostRequest $request, Post $post): null => null);
        $router->get('ping', static fn (): string => 'pong');
        $router->get('users', [UsersController::class, 'index']);
        // what `route:cache` stores
        foreach ($router->getRoutes()->getRoutes() as $route) {
            $route->prepareForSerialization();
        }

        [$update, $ping, $users] = $this->operations(new LaravelAdapter($router, logger: $logger));

        $this->assertInstanceOf(\ReflectionFunction::class, $ping->getReflector());
        $this->assertInstanceOf(OA\RequestBody::class, $update->requestBody);
        $this->assertSame([404, 422], array_map(static fn (OA\Response $response): int|string|null => $response->response, $update->responses ?? []));
        $this->assertInstanceOf(\ReflectionMethod::class, $users->getReflector());
        $this->assertSame(['2 closure routes come from the route cache, which keeps no docblock: they have no summary or description'], $logger->messages);
    }

    public function testACachedClosureThatCannotBeReadIsReported(): void
    {
        $logger = new class () extends AbstractLogger {
            /** @var list<string> */
            public array $messages = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->messages[] = (string) $message;
            }
        };
        $router = new Router(new Dispatcher());
        $route = $router->get('ping', static fn (): string => 'pong');
        $route->prepareForSerialization();
        // a cache written by a different serializer
        $route->setAction(['uses' => substr($route->getAction('uses'), 0, 80)] + $route->getAction());

        [$ping] = $this->operations(new LaravelAdapter($router, logger: $logger));

        $this->assertNull($ping->getReflector());
        $this->assertCount(1, $logger->messages);
        $this->assertStringStartsWith('Cannot read the cached closure of ping: ', $logger->messages[0]);
    }

    public function testACachedClosureSignedWithAnotherKeyIsReported(): void
    {
        $logger = new class () extends AbstractLogger {
            /** @var list<string> */
            public array $messages = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->messages[] = (string) $message;
            }
        };
        $router = new Router(new Dispatcher());
        $route = $router->get('ping', static fn (): string => 'pong');
        SerializableClosure::setSecretKey('the key the cache was written with');
        $route->setAction(['uses' => serialize(new SerializableClosure($route->getAction('uses')))] + $route->getAction());
        SerializableClosure::setSecretKey('another key');

        try {
            [$ping] = $this->operations(new LaravelAdapter($router, logger: $logger));
        } finally {
            SerializableClosure::setSecretKey(null);
        }

        $this->assertNull($ping->getReflector());
        $this->assertCount(1, $logger->messages);
        $this->assertStringStartsWith('Cannot read the cached closure of ping: ', $logger->messages[0]);
    }

    public function testAWhereBecomesTheParameterPattern(): void
    {
        $router = new Router(new Dispatcher());
        $router->get('users/{id}/posts/{slug}', [UsersController::class, 'show'])->where('id', '[0-9]+');

        $parameters = $this->operations(new LaravelAdapter($router))[0]->parameters;

        $this->assertNotNull($parameters);
        $this->assertCount(2, $parameters);
        $this->assertSame('id', $parameters[0]->name);
        $this->assertInstanceOf(OA\Schema::class, $id = $parameters[0]->schema);
        $this->assertSame('integer', $id->type);
        $this->assertSame('[0-9]+', $id->pattern);
        $this->assertSame('slug', $parameters[1]->name);
        $this->assertInstanceOf(OA\Schema::class, $slug = $parameters[1]->schema);
        $this->assertSame('string', $slug->type);
        $this->assertNull($slug->pattern);
    }

    public function testAnOptionalParameterYieldsOnePathPerCombination(): void
    {
        $router = new Router(new Dispatcher());
        $router->get('users/{id?}', [UsersController::class, 'show']);

        $operations = $this->operations(new LaravelAdapter($router));

        $this->assertSame(['/users/{id}', '/users'], array_map(static fn (OA\Operation $operation): ?string => $operation->path, $operations));
        $this->assertCount(1, $operations[0]->parameters ?? []);
        $this->assertNull($operations[1]->parameters);
    }

    public function testARouteNameBecomesTheOperationIdOnlyWhenAsked(): void
    {
        $router = new Router(new Dispatcher());
        $router->get('users', [UsersController::class, 'index'])->name('users.index');

        $this->assertNull($this->operations(new LaravelAdapter($router))[0]->operationId);
        $this->assertSame('users.index', $this->operations(new LaravelAdapter($router, nameAsOperationId: true))[0]->operationId);
    }

    public function testAFilteredListOfRoutesYieldsOnlyThoseRoutes(): void
    {
        $router = new Router(new Dispatcher());
        $router->get('api/users', [UsersController::class, 'index'])->middleware('api');
        $router->get('sanctum/csrf-cookie', static fn (): string => 'cookie');

        $routes = array_filter(
            $router->getRoutes()->getRoutes(),
            static fn (Route $route): bool => in_array('api', $route->middleware(), true),
        );

        $operations = $this->operations(new LaravelAdapter($routes));

        $this->assertCount(1, $operations);
        $this->assertSame('/api/users', $operations[0]->path);
    }

    public function testAPrefixComesOffThePathsThatStartWithIt(): void
    {
        $router = new Router(new Dispatcher());
        $router->get('api/users', [UsersController::class, 'index']);
        $router->get('api', [UsersController::class, 'index']);
        $router->get('apis', [UsersController::class, 'index']);
        $router->get('dashboard', [UsersController::class, 'index']);

        $paths = array_map(
            static fn (OA\Operation $operation): ?string => $operation->path,
            $this->operations(new LaravelAdapter($router, prefix: '/api')),
        );

        $this->assertSame(['/users', '/', '/apis', '/dashboard'], $paths, 'whole segments only, and a path without it is left alone');
    }

    public function testAScalarSignatureTypeCarriesTheParameterReflector(): void
    {
        $router = new Router(new Dispatcher());
        $router->get('number/{id}', [TypedController::class, 'number']);
        $router->get('bound/{user}', [TypedController::class, 'bound']);
        $router->get('untyped/{id}', [TypedController::class, 'untyped']);

        [$number, $bound, $untyped] = array_map(
            static fn (OA\Operation $operation): OA\Parameter => ($operation->parameters ?? [])[0],
            $this->operations(new LaravelAdapter($router)),
        );

        $this->assertInstanceOf(\ReflectionParameter::class, $number->getReflector());
        $this->assertInstanceOf(OA\Schema::class, $number->schema);
        $this->assertNull($number->schema->type, 'the type is read from the signature');
        $this->assertNull($bound->getReflector(), 'a class type is route-model binding, not the path value');
        $this->assertNull($untyped->getReflector());
        $this->assertInstanceOf(OA\Schema::class, $untyped->schema);
        $this->assertSame('string', $untyped->schema->type);
    }

    public function testAPlaceholderBoundToAModelGetsANotFound(): void
    {
        $router = new Router(new Dispatcher());
        $router->get('posts/{post}', [PostsController::class, 'show']);
        $router->get('blog/{blog_post}', [PostsController::class, 'snake']);
        $router->get('maybe/{post?}', [PostsController::class, 'defaulted']);
        $router->get('bound/{user}', [TypedController::class, 'bound']);
        $router->get('number/{id}', [TypedController::class, 'number']);

        [$model, $snake, $defaulted, $omitted, $bound, $number] = array_map(
            static fn (OA\Operation $operation): ?array => $operation->responses,
            $this->operations(new LaravelAdapter($router)),
        );

        $this->assertNotNull($model);
        $this->assertCount(1, $model);
        $this->assertSame(404, $model[0]->response);
        $this->assertSame('Not Found', $model[0]->description);
        $this->assertNotNull($snake, 'a snake case placeholder binds the camel case parameter');
        $this->assertNotNull($defaulted, 'a default does not help where the placeholder has a value and no row matches');
        $this->assertNull($omitted, 'without the optional placeholder there is nothing to bind');
        $this->assertNull($bound, 'a class that is not routable is not bound');
        $this->assertNull($number);
    }

    public function testAFormRequestDescribesTheInputAndA422(): void
    {
        $router = new Router(new Dispatcher());
        $router->post('posts', [FormRequestController::class, 'store']);
        $router->get('posts', [FormRequestController::class, 'search']);
        $router->get('posts/{post}', [PostsController::class, 'show']);

        [$store, $search, $show] = $this->operations(new LaravelAdapter($router));

        $this->assertInstanceOf(OA\RequestBody::class, $body = $store->requestBody);
        $this->assertTrue($body->required);
        $this->assertSame([422], array_map(static fn (OA\Response $response): int|string|null => $response->response, $store->responses ?? []));
        $this->assertNull($store->parameters, 'a body, no query');

        $this->assertNull($search->requestBody);
        $query = $search->parameters ?? [];
        $this->assertSame(['q', 'page'], array_map(static fn (OA\Parameter $parameter): ?string => $parameter->name, $query));
        $this->assertSame(['query', 'query'], array_map(static fn (OA\Parameter $parameter): ?string => $parameter->in, $query));
        $this->assertTrue($query[0]->required);
        $this->assertNull($query[1]->required);

        $this->assertSame([404], array_map(static fn (OA\Response $response): int|string|null => $response->response, $show->responses ?? []), 'no form request, no 422');
    }

    public function testAClosureIsBoundAndValidatedAsAControllerMethodIs(): void
    {
        $router = new Router(new Dispatcher());
        $router->post('posts/{post}', static fn (StorePostRequest $request, Post $post): null => null);

        [$update] = $this->operations(new LaravelAdapter($router));

        $this->assertInstanceOf(OA\RequestBody::class, $update->requestBody);
        $this->assertSame([404, 422], array_map(static fn (OA\Response $response): int|string|null => $response->response, $update->responses ?? []));
    }

    public function testRulesThatCannotBeReadKeepThe422(): void
    {
        $logger = new class () extends AbstractLogger {
            /** @var list<string> */
            public array $messages = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->messages[] = (string) $message;
            }
        };
        $router = new Router(new Dispatcher());
        $router->post('users/name', [FormRequestController::class, 'rename']);

        [$rename] = $this->operations(new LaravelAdapter($router, logger: $logger));

        $this->assertNull($rename->requestBody);
        $this->assertSame([422], array_map(static fn (OA\Response $response): int|string|null => $response->response, $rename->responses ?? []));
        $this->assertCount(1, $logger->messages);
        $this->assertStringContainsString('UserBoundRequest', $logger->messages[0]);
    }

    public function testAuthenticationMiddlewareAddsA401AndTheMappedScheme(): void
    {
        $router = new Router(new Dispatcher());
        $router->get('account', [AccountController::class, 'show'])->middleware('auth:sanctum');
        $router->get('profile', [AccountController::class, 'show'])->middleware('auth:web');
        $router->get('open', [AccountController::class, 'show'])->middleware('auth:sanctum')->withoutMiddleware('auth:sanctum');
        $router->get('ping', [PingController::class, '__invoke']);

        [$account, $profile, $open, $ping] = $this->operations(new LaravelAdapter($router, authentication: new Authentication(['sanctum' => 'bearerAuth'])));
        $codes = static fn (OA\Operation $operation): array => array_map(static fn (OA\Response $response): int|string|null => $response->response, $operation->responses ?? []);

        $this->assertSame([401], $codes($account));
        $this->assertSame(['bearerAuth'], array_map(static fn (OA\Security\Requirement $requirement): ?string => $requirement->scheme, $account->security ?? []));
        $this->assertSame([401], $codes($profile));
        $this->assertNull($profile->security, 'a guard without a scheme gets the 401 alone');
        $this->assertSame([], $codes($open), 'excluded middleware does not authenticate');
        $this->assertNull($ping->security);
    }

    public function testMiddlewareAddsTheStatusesItAnswersWith(): void
    {
        $router = new Router(new Dispatcher());
        $router->get('account', [AccountController::class, 'show'])->middleware(['auth', 'can:view,account', 'throttle:60,1']);
        $router->get('reports', [AccountController::class, 'show'])->middleware(['ability:reports', 'password.confirm']);
        $router->get('open', [AccountController::class, 'show'])->middleware('can:view')->withoutMiddleware('can:view');

        [$account, $reports, $open] = $this->operations(new LaravelAdapter($router));
        $codes = static fn (OA\Operation $operation): array => array_map(static fn (OA\Response $response): int|string|null => $response->response, $operation->responses ?? []);

        $this->assertSame([401, 403, 429], $codes($account));
        $this->assertSame(['Unauthorized', 'Forbidden', 'Too Many Requests'], array_map(static fn (OA\Response $response): ?string => $response->description, $account->responses ?? []));
        $this->assertSame([403, 423], $codes($reports));
        $this->assertSame([], $codes($open), 'excluded middleware answers nothing');
    }

    public function testPassportScopesReachTheSecurity(): void
    {
        $router = new Router(new Dispatcher());
        $router->get('orders', [AccountController::class, 'show'])->middleware(['auth:api', 'scope:orders:read,orders:admin']);

        [$orders] = $this->operations(new LaravelAdapter($router, authentication: new Authentication(['api' => 'passport'])));

        $this->assertSame([['orders:read'], ['orders:admin']], array_map(static fn (OA\Security\Requirement $requirement): ?array => $requirement->scopes, $orders->security ?? []));
    }

    public function testAControllerThatCannotBeBuiltKeepsTheRoutesMiddleware(): void
    {
        $router = new Router(new Dispatcher());
        $router->get('legacy', [UnbuildableController::class, 'show'])->middleware('auth');

        [$legacy] = $this->operations(new LaravelAdapter($router));

        $this->assertSame([401], array_map(static fn (OA\Response $response): int|string|null => $response->response, $legacy->responses ?? []));
    }

    /**
     * @return list<OA\Operation>
     */
    private function operations(LaravelAdapter $adapter): array
    {
        return iterator_to_array($adapter->operations(), false);
    }
}
