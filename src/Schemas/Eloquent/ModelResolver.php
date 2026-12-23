<?php declare(strict_types=1);

namespace Radebatz\OpenApi\Introspector\Schemas\Eloquent;

use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use OpenApi\Assembler;
use OpenApi\Contracts\KeyResolverInterface;
use OpenApi\Resolver\Concerns\KeyResolverTrait;
use OpenApi\Spec as OA;
use OpenApi\Specification\ComponentKey;
use OpenApi\Utils\DocBlockParser;
use PHPStan\PhpDocParser\Ast\PhpDoc\PhpDocNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\PropertyTagValueNode;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use Symfony\Component\TypeInfo\Type;
use Symfony\Component\TypeInfo\Type\CollectionType;
use Symfony\Component\TypeInfo\Type\GenericType;
use Symfony\Component\TypeInfo\Type\NullableType;
use Symfony\Component\TypeInfo\Type\ObjectType;
use Symfony\Component\TypeInfo\TypeContext\TypeContextFactory;
use Symfony\Component\TypeInfo\TypeResolver\StringTypeResolver;

/**
 * Describes an Eloquent model that has no OpenAPI attributes, from what the model says about its
 * JSON.
 *
 * The attributes come from the class's `@property`, `@property-read` and `@property-write` tags,
 * the ones ide-helper and Laravel Idea write, its parents' included. A cast types an attribute
 * over its tag, since the cast is what the JSON is made with. `$appends` adds accessors, typed by
 * their return type. `$hidden` leaves attributes out, and a non-empty `$visible` keeps only the
 * ones it lists. A tag naming a model or a collection of models is a relation, which the JSON
 * holds only when it is loaded, and is left out.
 *
 * A `@property-read` attribute is `readOnly`, a `@property-write` one `writeOnly`.
 *
 * Each type goes to swagger-php as a type expression, read in the class that declares it, so a
 * tag types its attribute exactly as a docblock types a property.
 *
 * It makes the model through Laravel's container, as `model:show` does, so the application has to
 * be booted. Without it, the class is left to the next resolver, with a warning.
 */
class ModelResolver implements KeyResolverInterface, LoggerAwareInterface
{
    use KeyResolverTrait;
    use LoggerAwareTrait;

    protected DocBlockParser $docBlockParser;

    protected StringTypeResolver $typeResolver;

    protected TypeContextFactory $typeContexts;

    public function __construct(protected Casts $casts = new Casts())
    {
        $this->docBlockParser = new DocBlockParser();
        $this->typeResolver = new StringTypeResolver();
        $this->typeContexts = new TypeContextFactory($this->typeResolver);
    }

    public function resolveKey(ComponentKey $key, Assembler $assembler): bool
    {
        $class = $key->class;
        if (!$key->isPlain() || !is_a($class, Model::class, true) || (new \ReflectionClass($class))->isAbstract()) {
            return false;
        }

        $schema = $this->describe($class);
        if (!$schema instanceof OA\Schema) {
            return false;
        }

        $assembler->getSpecification()->add($schema);

        return true;
    }

    /**
     * The component for a model, or `null` where the model cannot be made.
     *
     * @param class-string<Model> $class
     */
    public function describe(string $class): ?OA\Schema
    {
        try {
            $model = Container::getInstance()->make($class);
        } catch (\Throwable $throwable) {
            $this->logger?->warning(sprintf('Cannot describe %s: the model cannot be made: %s', $class, $throwable->getMessage()));

            return null;
        }

        $casts = $model->getCasts();
        $visible = $model->getVisible();
        $hidden = $model->getHidden();
        $shown = static fn (string $name): bool => !in_array($name, $hidden, true) && ($visible === [] || in_array($name, $visible, true));

        $properties = [];
        foreach ($this->tags($class) as $name => [$tagName, $typeExpression, $type, $declarer]) {
            if (!$shown($name) || ($type instanceof Type && $this->isRelation($type))) {
                continue;
            }

            $schema = new OA\Schema(
                readOnly: $tagName === '@property-read' ? true : null,
                writeOnly: $tagName === '@property-write' ? true : null,
            );
            $property = new OA\Property(property: $name, schema: $schema);
            $property->setReflector($declarer);

            $cast = array_key_exists($name, $casts) ? $this->casts->typeOf($casts[$name]) : null;
            if ($cast !== null) {
                [$typeExpression, $schema->format] = $cast;
                if ($type instanceof NullableType) {
                    $typeExpression .= '|null';
                }
            } elseif (!$type instanceof Type) {
                // a type the tag does not give, or one that cannot be read
                $typeExpression = null;
            }

            $property->setTypeExpression($typeExpression);
            $properties[$name] = $property;
        }

        foreach ($model->getAppends() as $name) {
            if (!$shown($name)) {
                continue;
            }

            $properties[$name] = $this->appended($model, $name, $properties[$name] ?? null);
        }

        $schema = new OA\Schema(type: 'object', properties: array_values($properties));
        $schema->setReflector(new \ReflectionClass($class));

        return $schema;
    }

    /**
     * An appended attribute: typed by its accessor where it declares a return type, by its tag otherwise.
     */
    protected function appended(Model $model, string $name, ?OA\Property $tagged): OA\Property
    {
        $legacy = 'get' . Str::studly($name) . 'Attribute';
        if (method_exists($model, $legacy) && (new \ReflectionMethod($model, $legacy))->hasReturnType()) {
            // a real member: swagger-php types it from the method's return type
            $property = new OA\Property(property: $name, schema: new OA\Schema(readOnly: true));
            $property->setReflector(new \ReflectionMethod($model, $legacy));

            return $property;
        }

        $method = Str::camel($name);
        if (method_exists($model, $method)) {
            $reflector = new \ReflectionMethod($model, $method);
            if ((string) $reflector->getReturnType() === Attribute::class) {
                $attribute = $reflector->invoke($model);
                if ($attribute instanceof Attribute && $attribute->get instanceof \Closure) {
                    $returnType = (new \ReflectionFunction($attribute->get))->getReturnType();
                    if ($returnType instanceof \ReflectionType) {
                        $property = new OA\Property(property: $name, schema: new OA\Schema(readOnly: true));
                        $property->setReflector(new \ReflectionClass($model));

                        return $property->setTypeExpression($this->typeExpression($returnType));
                    }
                }
            }
        }

        return $tagged ?? new OA\Property(property: $name, schema: new OA\Schema(readOnly: true));
    }

    /**
     * The `@property` tags of a class and its parents, by name, a child's tag replacing its parent's.
     *
     * @param class-string<Model> $class
     *
     * @return array<string, array{string, string, Type<mixed>|null, \ReflectionClass<Model>}> the tag name, its type as
     *                                                                                         written, that type read (`null`
     *                                                                                         where it cannot be), and the
     *                                                                                         class declaring the tag
     */
    protected function tags(string $class): array
    {
        $lineage = [];
        for ($reflector = new \ReflectionClass($class); $reflector !== false && $reflector->name !== Model::class; $reflector = $reflector->getParentClass()) {
            $lineage[] = $reflector;
        }

        $tags = [];
        foreach (array_reverse($lineage) as $reflector) {
            $phpDoc = $this->docBlockParser->parsePhpDoc($reflector->getDocComment() ?: null);
            if (!$phpDoc instanceof PhpDocNode) {
                continue;
            }

            foreach ($phpDoc->getTags() as $tag) {
                if (!$tag->value instanceof PropertyTagValueNode) {
                    continue;
                }

                $name = ltrim($tag->value->propertyName, '$');
                try {
                    $type = $this->typeResolver->resolve((string) $tag->value->type, $this->typeContexts->createFromClassName($reflector->name));
                } catch (\Throwable) {
                    $this->logger?->warning(sprintf('%s has an unsupported type "%s" for $%s, left untyped', $reflector->name, $tag->value->type, $name));
                    $type = null;
                }

                $tags[$name] = [$tag->name, (string) $tag->value->type, $type, $reflector];
            }
        }

        return $tags;
    }

    /**
     * Whether a tag's type is a relation: a model, or a collection of models, alone or nullable.
     *
     * @param Type<mixed> $type
     */
    protected function isRelation(Type $type): bool
    {
        // `Collection<int, Post>` comes as a collection of a generic of the class
        while ($type instanceof NullableType || $type instanceof GenericType || $type instanceof CollectionType) {
            $type = $type->getWrappedType();
        }

        return $type instanceof ObjectType && (is_a($type->getClassName(), Model::class, true) || is_a($type->getClassName(), Collection::class, true));
    }

    /**
     * A declared PHP type as a type expression, each class name fully qualified.
     */
    protected function typeExpression(\ReflectionType $type): string
    {
        if ($type instanceof \ReflectionNamedType) {
            $name = $type->isBuiltin() || in_array($type->getName(), ['self', 'static'], true) ? $type->getName() : '\\' . $type->getName();

            return $type->allowsNull() && $name !== 'mixed' && $name !== 'null' ? $name . '|null' : $name;
        }

        $glue = $type instanceof \ReflectionIntersectionType ? '&' : '|';
        $members = array_map(
            fn (\ReflectionType $member): string => $member instanceof \ReflectionIntersectionType ? '(' . $this->typeExpression($member) . ')' : $this->typeExpression($member),
            $type instanceof \ReflectionUnionType || $type instanceof \ReflectionIntersectionType ? $type->getTypes() : [],
        );

        return implode($glue, $members);
    }
}
