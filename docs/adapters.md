# Adapters

An adapter reads a framework's route table and yields one partial operation per method and path
it routes. The introspector folds those into the document the builder assembles, as described in
[What wins](fold.md).

```php
use Radebatz\OpenApi\Introspector\Routing\Laravel\LaravelAdapter;
use Radebatz\OpenApi\Introspector\Routing\Slim\SlimAdapter;

new LaravelAdapter($router);
new SlimAdapter($app->getRouteCollector());
```

## Adapter options

Every option has a default, so the routes are the only argument an adapter needs. The others are
best passed by name.

| Option | Default | Adapters | |
| --- | --- | --- | --- |
| `routes` | | both | the route table, or any iterable of routes, see [Routes](routes.md) |
| `nameAsOperationId` | `false` | both | [Operation ids](#operation-ids) |
| `handler` | `new Handler()` | both | [Handlers](#handlers) |
| `constraint` | `new Constraint()` | both | [Constraints](#constraints) |
| `prefix` | `''` | both | [Paths relative to a server](routes.md#paths-relative-to-a-server) |
| `rules` | `new ValidationRules()` | Laravel | [Form requests](laravel.md#form-requests) |
| `logger` | `null` | Laravel | [Form requests](laravel.md#form-requests) |
| `authentication` | `new Authentication()` | Laravel | [Authentication](laravel.md#authentication) |
| `middleware` | `new Middleware()` | Laravel | [Other middleware](laravel.md#other-middleware) |

`Handler` and `Constraint` are in `Radebatz\OpenApi\Introspector\Routing`, `ValidationRules`,
`Authentication` and `Middleware` in `Radebatz\OpenApi\Introspector\Routing\Laravel`.

An adapter behind `ConfigurableAdapterInterface` also creates itself from plain settings, which
is how [`RoutesPlugin`](../README.md#as-a-plugin) builds it from configuration.
`LaravelAdapter` is one, with [its own settings](laravel.md#from-settings). `SlimAdapter` is not:
its routes come from the app object, which configuration cannot hold.

## What a route contributes

* One operation per method and path. A route with several methods on one path, such as Laravel's
  `Route::match(['get', 'post'], ...)`, is one operation per method, all served by the same
  handler. `HEAD` is dropped as an artefact of `GET`.
* Its path parameters, each with a schema from the route's [constraint](#constraints).
* The handler's reflector, for a class method, a closure or a function. The pipeline derives the
  summary, the description and the parameters from it, as it would for a scanned method. A closure
  gets its id from the route's method and path, except on swagger-php 7.12 and older: see
  [Operation ids](#operation-ids). Laravel routes to a function only as a first-class callable,
  such as `greet(...)`, and rejects a function name.

The Laravel adapter contributes more from what Laravel itself does with a route: see
[Laravel](laravel.md).

## Operation ids

A route name becomes the `operationId` only when the adapter is asked to, because that is a
convention and not a fact:

```php
new LaravelAdapter($router, nameAsOperationId: true);
```

A route without a name gets the id swagger-php derives, as without the option.

**Closures on swagger-php 7.12 and older:** swagger-php derives a closure's id from its name as
well as the route's method and path, so it differs from the id the route had before it carried
the closure. From PHP 8.4 that name holds the file and line the closure is declared at, so the id
also differs between checkouts and changes whenever lines move above the closure. Naming the route
and turning on `nameAsOperationId` gives it a stable id. From 7.13, swagger-php derives it from the
route's method and path alone.

## Handlers

A `Handler` resolves a route's handler to the reflector the pipeline derives from.
`reflectCallable()` reads the method forms the routers accept: `Class:method`, `Class::method`,
`Class@method`, `[Class, 'method']`, `[$object, 'method']`, and an invokable class name or
instance. `reflectFunction()` reads a closure and a function name. The adapters call
`reflectHandler()`, which tries a method first and a function after it.

A route parameter gets the handler's parameter of the same name, so the pipeline reads its type,
but only for a scalar. A class type, such as a model Laravel binds from the route's value, says
nothing about the value in the path and is not read.

Extend it for a project's own handler conventions, such as a command class:

```php
use Radebatz\OpenApi\Introspector\Routing\Handler;

final class CommandHandler extends Handler
{
    public function reflectCallable(mixed $callable): ?\ReflectionMethod
    {
        if (is_string($callable) && str_ends_with($callable, 'Command')) {
            return $this->reflect($callable, 'handle');
        }

        return parent::reflectCallable($callable);
    }
}

new LaravelAdapter($router, handler: new CommandHandler());
```

## Constraints

A route parameter's constraint, such as Laravel's `where('id', '[0-9]+')` or Slim's
`{id:[0-9]+}`, becomes the parameter's `pattern`. A `Constraint` turns it into a schema:

* The type is `integer` where the pattern admits nothing else.
* Otherwise the type comes from the handler's parameter of the same name, if that is typed `int`,
  `float`, `string` or `bool`.
* Otherwise it is `string`.

The patterns read as integers are a list on the class. A subclass replaces it, or overrides
`type()` for anything else:

```php
use Radebatz\OpenApi\Introspector\Routing\Constraint;

final class ProjectConstraint extends Constraint
{
    protected array $integer = ['[0-9]+', '\d+', '[1-9][0-9]*'];
}

new LaravelAdapter($router, constraint: new ProjectConstraint());
```
