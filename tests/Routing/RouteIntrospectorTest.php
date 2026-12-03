<?php declare(strict_types=1);

namespace Radebatz\OpenApi\Introspector\Tests\Routing;

use Illuminate\Events\Dispatcher;
use Illuminate\Routing\Router;
use OpenApi\Augmenter\OperationIds;
use OpenApi\Builder;
use OpenApi\Builder\Mode;
use OpenApi\Spec as OA;
use OpenApi\Specification;
use PHPUnit\Framework\TestCase;
use Radebatz\OpenApi\Introspector\Routing\AdapterInterface;
use Radebatz\OpenApi\Introspector\Routing\Inventory\Entry;
use Radebatz\OpenApi\Introspector\Routing\Laravel\Authentication;
use Radebatz\OpenApi\Introspector\Routing\Laravel\LaravelAdapter;
use Radebatz\OpenApi\Introspector\Routing\RouteIntrospector;
use Radebatz\OpenApi\Introspector\Routing\Status;
use Radebatz\OpenApi\Introspector\Tests\Fixtures\AccountController;
use Radebatz\OpenApi\Introspector\Tests\Fixtures\AttributedController;

use function Radebatz\OpenApi\Introspector\Tests\Fixtures\greet;

use Radebatz\OpenApi\Introspector\Tests\Fixtures\PostsController;
use Radebatz\OpenApi\Introspector\Tests\Fixtures\TypedController;

use Radebatz\OpenApi\Introspector\Tests\Fixtures\UsersController;

/**
 * The introspector inside a real swagger-php build: what an adapter yields reaches the
 * document through the pipeline, attributes win where they already describe a route, and
 * the inventory says which was which.
 */
final class RouteIntrospectorTest extends TestCase
{
    public function testARoutedOperationIsDerivedFromItsHandler(): void
    {
        $router = new Router(new Dispatcher());
        $router->get('users/{id}', [UsersController::class, 'show'])->where('id', '[0-9]+');

        $introspector = (new RouteIntrospector())->addAdapter(new LaravelAdapter($router));
        $document = $introspector->register($this->builder())->build()->toArray();

        $operation = $document['paths']['/users/{id}']['get'];
        $this->assertSame('Show one user.', $operation['summary'], 'the summary is read from the handler docblock');
        $this->assertSame('id', $operation['parameters'][0]['name']);
        $this->assertSame('path', $operation['parameters'][0]['in']);
        $this->assertSame('integer', $operation['parameters'][0]['schema']['type'], 'a digits-only constraint is an integer');
        $this->assertSame('[0-9]+', $operation['parameters'][0]['schema']['pattern']);

        $entry = $introspector->inventory()->get('get', '/users/{id}');
        $this->assertInstanceOf(Entry::class, $entry);
        $this->assertSame(Status::Introspected, $entry->status);
        $this->assertSame(LaravelAdapter::class, $entry->adapter);
    }

    public function testAttributesWinWhereTheyDescribeTheRoute(): void
    {
        $router = new Router(new Dispatcher());
        $router->get('users', [UsersController::class, 'index']);

        $introspector = (new RouteIntrospector())->addAdapter(new LaravelAdapter($router));
        $document = $introspector->register($this->builder()->addSource(new \ReflectionClass(AttributedController::class)))
            ->build()
            ->toArray();

        $operation = $document['paths']['/users']['get'];
        $this->assertSame('All the users', $operation['summary'], 'the attribute is kept whole');
        $this->assertSame('All users', $operation['responses'][200]['description']);

        $entry = $introspector->inventory()->get('get', '/users');
        $this->assertInstanceOf(Entry::class, $entry);
        $this->assertSame(Status::Matched, $entry->status);
        $this->assertSame(LaravelAdapter::class, $entry->adapter, 'the entry says which adapter serves the route');
    }

    public function testADescribedOperationNoRouteServesIsUnrouted(): void
    {
        $introspector = (new RouteIntrospector())->addAdapter(new LaravelAdapter(new Router(new Dispatcher())));
        $document = $introspector->register($this->builder()->addSource(new \ReflectionClass(AttributedController::class)))
            ->build()
            ->toArray();

        $this->assertArrayHasKey('/legacy', $document['paths'], 'the document is not the place to drop it');

        $entry = $introspector->inventory()->get('get', '/legacy');
        $this->assertInstanceOf(Entry::class, $entry);
        $this->assertSame(Status::Unrouted, $entry->status);
        $this->assertNull($entry->adapter);
        $this->assertCount(2, $introspector->inventory()->entries(Status::Unrouted));
    }

    public function testAClosureRouteTakesItsDocblock(): void
    {
        $router = new Router(new Dispatcher());
        /**
         * Show a post.
         *
         * Answers with the post of the given id.
         *
         * @param int $id The post's id
         */
        $show = static fn (int $id): string => 'post ' . $id;
        $router->get('posts/{id}', $show);
        $router->get('ping', static fn (): string => 'pong');

        $document = (new RouteIntrospector())->addAdapter(new LaravelAdapter($router))
            ->register($this->builder())
            ->build()
            ->toArray();

        $operation = $document['paths']['/posts/{id}']['get'];
        $this->assertSame('Show a post.', $operation['summary']);
        $this->assertSame('Answers with the post of the given id.', $operation['description']);
        $this->assertSame('integer', $operation['parameters'][0]['schema']['type'], "the closure's parameter types the placeholder");
        $this->assertSame("The post's id", $operation['parameters'][0]['description']);

        $this->assertArrayNotHasKey('summary', $document['paths']['/ping']['get'], 'a closure without a docblock is contributed bare');
    }

    public function testAClosureIsIdentifiedByMethodAndPath(): void
    {
        $probe = new Specification();
        $probe->add($operation = (new OA\Operation(path: '/probe', method: 'get'))->setReflector(new \ReflectionFunction(static fn (): null => null)));
        (new OperationIds(hash: false))($probe);
        if ($operation->operationId !== 'GET::/probe') {
            $this->markTestSkipped("this swagger-php derives a closure's id from its name");
        }

        $router = new Router(new Dispatcher());
        $router->get('ping', static fn (): string => 'pong');

        $document = (new RouteIntrospector())->addAdapter(new LaravelAdapter($router))
            ->register($this->builder())
            ->build()
            ->toArray();

        $this->assertSame(md5('GET::/ping'), $document['paths']['/ping']['get']['operationId']);
    }

    public function testAFunctionRouteTakesItsDocblock(): void
    {
        $router = new Router(new Dispatcher());
        $router->get('greet/{name}', greet(...));

        $document = (new RouteIntrospector())->addAdapter(new LaravelAdapter($router))
            ->register($this->builder())
            ->build()
            ->toArray();

        $operation = $document['paths']['/greet/{name}']['get'];
        $this->assertSame('Greet someone.', $operation['summary']);
        $this->assertSame('Answers with a greeting for the given name.', $operation['description']);
    }

    public function testTheFirstAdapterToYieldAKeyWins(): void
    {
        $introspector = (new RouteIntrospector())->addAdapter(
            $this->adapter(new OA\Operation\Get(path: '/things', operationId: 'first')),
            $this->adapter(new OA\Operation\Get(path: '/things', operationId: 'second')),
        );

        $specification = new Specification();
        $inventory = $introspector->introspect($specification);

        $this->assertCount(1, $specification->operations);
        $this->assertSame('first', $specification->operations[0]->operationId);
        $this->assertCount(1, $inventory->entries());
    }

    public function testAnOperationWithoutAPathIsADefectInTheAdapter(): void
    {
        $introspector = (new RouteIntrospector())->addAdapter($this->adapter(new OA\Operation(method: 'get')));

        $this->expectException(\InvalidArgumentException::class);
        $introspector->introspect(new Specification());
    }

    public function testTheInventoryExistsOnlyAfterIntrospection(): void
    {
        $this->expectException(\LogicException::class);
        (new RouteIntrospector())->inventory();
    }

    public function testAPathParameterTakesItsTypeFromTheSignature(): void
    {
        $router = new Router(new Dispatcher());
        $router->get('number/{id}', [TypedController::class, 'number']);
        $router->get('text/{slug}', [TypedController::class, 'text']);
        $router->get('digits/{slug}', [TypedController::class, 'text'])->where('slug', '[0-9]+');
        $router->get('bound/{user}', [TypedController::class, 'bound']);

        $document = (new RouteIntrospector())->addAdapter(new LaravelAdapter($router))->register($this->builder())->build()->toArray();
        $type = static fn (string $path): mixed => $document['paths'][$path]['get']['parameters'][0]['schema']['type'] ?? null;

        $this->assertSame('integer', $type('/number/{id}'));
        $this->assertSame('string', $type('/text/{slug}'));
        $this->assertSame('integer', $type('/digits/{slug}'), 'what the route matches wins over the signature');
        $this->assertSame('string', $type('/bound/{user}'), 'a bound model says nothing about the path value');
    }

    public function testAContributedRouteKeepsItsNotFound(): void
    {
        $router = new Router(new Dispatcher());
        $router->get('posts/{post}', [PostsController::class, 'show']);

        $introspector = (new RouteIntrospector())->addAdapter(new LaravelAdapter($router));
        $first = $introspector->register($this->builder())->build()->toArray();
        $second = $introspector->register($this->builder())->build()->toArray();

        $this->assertSame('Not Found', $first['paths']['/posts/{post}']['get']['responses'][404]['description'] ?? null);
        $this->assertSame($first, $second, 'the route kept for the next build is unchanged');
    }

    public function testAContributedRouteKeepsItsSecurity(): void
    {
        $router = new Router(new Dispatcher());
        $router->get('account', [AccountController::class, 'show'])->middleware('auth:sanctum');

        $introspector = (new RouteIntrospector())->addAdapter(new LaravelAdapter($router, authentication: new Authentication(['sanctum' => 'bearerAuth'])));
        $first = $introspector->register($this->builder())->build()->toArray();
        $second = $introspector->register($this->builder())->build()->toArray();

        $this->assertSame([['bearerAuth' => []]], $first['paths']['/account']['get']['security'] ?? null);
        $this->assertSame($first, $second, 'the route kept for the next build is unchanged');
    }

    private function builder(): Builder
    {
        return (new Builder())
            ->setMode(Mode::SPEC)
            ->withSpecification(static function (Specification $specification): void {
                $specification->add(new OA\Info(title: 'Introspected', version: '1.0.0'));
            });
    }

    private function adapter(OA\Operation ...$operations): AdapterInterface
    {
        return new class (array_values($operations)) implements AdapterInterface {
            /**
             * @param list<OA\Operation> $operations
             */
            public function __construct(private readonly array $operations)
            {
            }

            public function operations(): iterable
            {
                return $this->operations;
            }
        };
    }
}
