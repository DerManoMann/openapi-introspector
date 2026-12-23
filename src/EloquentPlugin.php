<?php declare(strict_types=1);

namespace Radebatz\OpenApi\Introspector;

use Illuminate\Database\Eloquent\Model;
use OpenApi\Builder\Hooks;
use OpenApi\Contracts\PluginInterface;
use OpenApi\Resolver;
use OpenApi\Utils\TypedList;
use Radebatz\OpenApi\Introspector\Schemas\Eloquent\ModelResolver;

/**
 * Describes Eloquent models: a referenced model class becomes a component, made of the
 * attributes its JSON holds.
 *
 * ```php
 * (new Builder())->withPlugins([EloquentPlugin::class]);
 * ```
 *
 * A model with spec attributes of its own is described by them, as any class is. It takes no
 * settings, and does nothing where Eloquent is not installed. Models are made through Laravel's
 * container, so the application has to be booted.
 */
class EloquentPlugin implements PluginInterface
{
    public function configure(Hooks $hooks, array $config): void
    {
        if ($config !== []) {
            throw new \InvalidArgumentException(sprintf('%s takes no settings, got "%s".', static::class, implode('", "', array_keys($config))));
        }

        if (!class_exists(Model::class)) {
            return;
        }

        $hooks->withResolver(static function (Resolver $chain): void {
            $chain->withResolvers(static function (TypedList $resolvers): void {
                $resolvers->add(new ModelResolver());
            });
        });
    }
}
