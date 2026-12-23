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
use Symfony\Component\TypeInfo\Type\UnionType;
use Symfony\Component\TypeInfo\TypeContext\TypeContextFactory;
use Symfony\Component\TypeInfo\TypeIdentifier;
use Symfony\Component\TypeInfo\TypeResolver\StringTypeResolver;

/**
 * Describes an Eloquent model that has no OpenAPI attributes, from what the model says about its
 * JSON.
 *
 * The attributes come from the class's `@property`, `@property-read` and `@property-write` tags,
 * the ones ide-helper and Laravel Idea write, its parents' included, from its casts and from
 * `$appends`. Each is typed by what its JSON is made with: its accessor, else its cast, else its
 * tag. `$hidden` leaves attributes out, and a non-empty `$visible` keeps only the ones it lists. A
 * tag naming a model or a collection of models is a relation, which the JSON holds only when it is
 * loaded, and is left out.
 *
 * A `@property-read` attribute is `readOnly`, a `@property-write` one `writeOnly`.
 *
 * Each type goes to swagger-php as a type expression, read in the class that declares it, so a
 * tag types its attribute as a docblock types a property.
 *
 * It makes the model through Laravel's container. A model that cannot be made is left to the next
 * resolver, with a warning.
 */
class ModelResolver implements KeyResolverInterface, LoggerAwareInterface
{
    use KeyResolverTrait;
    use LoggerAwareTrait;

    protected Casts $casts;

    protected DocBlockParser $docBlockParser;

    protected StringTypeResolver $typeResolver;

    protected TypeContextFactory $typeContexts;

    public function __construct()
    {
        $this->casts = new Casts();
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
        $tags = $this->tags($class);

        // the tags first, then the casts and appended attributes they do not name
        $names = array_unique([...array_keys($tags), ...array_keys($casts), ...$model->getAppends()]);

        $properties = [];
        foreach ($names as $name) {
            if (in_array($name, $hidden, true) || ($visible !== [] && !in_array($name, $visible, true))) {
                continue;
            }

            $property = $this->property($model, $name, $tags[$name] ?? null, $casts[$name] ?? null);
            if ($property instanceof OA\Property) {
                $properties[] = $property;
            }
        }

        // without tags, the attributes a model's table gives it are unknown
        if ($tags === []) {
            $this->logger?->warning(sprintf('%s has no @property tags, described by its casts and appended attributes only', $class));
        }

        $schema = new OA\Schema(type: 'object', properties: $properties);
        $schema->setReflector(new \ReflectionClass($class));

        return $schema;
    }

    /**
     * One attribute, typed by what its JSON is made with: its accessor, else its cast, else its tag.
     *
     * A relation is left out, and so is a tag whose type cannot be read, since it may name one.
     *
     * @param array{string, string, Type<mixed>|null, \ReflectionClass<Model>, string}|null $tag
     */
    protected function property(Model $model, string $name, ?array $tag, ?string $cast): ?OA\Property
    {
        [$tagName, $typeExpression, $type, $declarer, $description] = $tag ?? [null, null, null, new \ReflectionClass($model), ''];
        if ($tag !== null && (!$type instanceof Type || $this->isRelation($type))) {
            return null;
        }

        $appended = in_array($name, $model->getAppends(), true);
        $schema = new OA\Schema(
            description: $description !== '' ? $description : null,
            readOnly: $tagName === '@property-read' || ($tagName === null && $appended) ? true : null,
            writeOnly: $tagName === '@property-write' ? true : null,
        );
        $property = new OA\Property(property: $name, schema: $schema);
        $property->setReflector($declarer);

        $castType = $cast !== null ? $this->casts->typeOf($cast) : null;
        if ($castType !== null) {
            $typeExpression = $type instanceof NullableType ? $castType . '|null' : $castType;
        }

        $accessor = $this->accessor($model, $name);
        if ($accessor instanceof \ReflectionMethod) {
            // an old-style accessor: swagger-php types it from the method's return type or docblock
            return $property->setReflector($accessor)->setTypeExpression(null);
        }

        if (is_array($accessor)) {
            [$typeExpression, $declarer] = $accessor;
            $property->setReflector($declarer);
        }

        return $property->setTypeExpression($typeExpression);
    }

    /**
     * The accessor that types an attribute: an old-style `getXAttribute()` method, or a new-style
     * `Attribute` getter closure as its return type and the class declaring it. `null` where
     * neither declares a type.
     *
     * @return \ReflectionMethod|array{string, \ReflectionClass<object>}|null
     */
    protected function accessor(Model $model, string $name): \ReflectionMethod|array|null
    {
        $legacy = 'get' . Str::studly($name) . 'Attribute';
        if (method_exists($model, $legacy)) {
            $method = new \ReflectionMethod($model, $legacy);
            if ($method->hasReturnType() || str_contains((string) $method->getDocComment(), '@return')) {
                return $method;
            }
        }

        $method = Str::camel($name);
        if (!method_exists($model, $method)) {
            return null;
        }

        $reflector = new \ReflectionMethod($model, $method);
        if ((string) $reflector->getReturnType() !== Attribute::class) {
            return null;
        }

        try {
            $attribute = $reflector->invoke($model);
        } catch (\Throwable $throwable) {
            $this->logger?->warning(sprintf('%s::%s() throws, $%s typed without it: %s', $reflector->class, $method, $name, $throwable->getMessage()));

            return null;
        }

        if (!$attribute instanceof Attribute || !$attribute->get instanceof \Closure) {
            return null;
        }

        $returnType = (new \ReflectionFunction($attribute->get))->getReturnType();

        return $returnType instanceof \ReflectionType ? [$this->typeExpression($returnType), $reflector->getDeclaringClass()] : null;
    }

    /**
     * The `@property` tags of a class and its parents, by name, a child's tag replacing its parent's.
     *
     * Each holds the tag name, its type as written, that type read (`null` where it cannot be),
     * the class declaring the tag, and its description.
     *
     * @param class-string<Model> $class
     *
     * @return array<string, array{string, string, Type<mixed>|null, \ReflectionClass<Model>, string}>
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
                if (!in_array($tag->name, ['@property', '@property-read', '@property-write'], true)) {
                    continue;
                }

                if (!$tag->value instanceof PropertyTagValueNode) {
                    $this->logger?->warning(sprintf('%s has a %s tag that cannot be read, left out', $reflector->name, $tag->name));

                    continue;
                }

                $name = ltrim($tag->value->propertyName, '$');
                try {
                    $type = $this->typeResolver->resolve((string) $tag->value->type, $this->typeContexts->createFromClassName($reflector->name));
                } catch (\Throwable) {
                    $this->logger?->warning(sprintf('%s has an unsupported type "%s" for $%s, left out', $reflector->name, $tag->value->type, $name));
                    $type = null;
                }

                $tags[$name] = [$tag->name, (string) $tag->value->type, $type, $reflector, $tag->value->description];
            }
        }

        return $tags;
    }

    /**
     * Whether a tag's type is a relation: a model, an Eloquent collection or a list of models, or a
     * union of them.
     *
     * @param Type<mixed> $type
     */
    protected function isRelation(Type $type): bool
    {
        return match (true) {
            $type instanceof NullableType => $this->isRelation($type->getWrappedType()),
            $type instanceof UnionType => array_filter($type->getTypes(), fn (Type $member): bool => !$member->isIdentifiedBy(TypeIdentifier::NULL) && !$this->isRelation($member)) === [],
            // `Collection<int, Post>` comes as a collection of a generic of the class, `Post[]` as a collection of the class
            $type instanceof CollectionType => $this->isRelation($type->getWrappedType()) || $this->isRelation($type->getCollectionValueType()),
            $type instanceof GenericType => $this->isRelation($type->getWrappedType()),
            $type instanceof ObjectType => is_a($type->getClassName(), Model::class, true) || is_a($type->getClassName(), Collection::class, true),
            default => false,
        };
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
