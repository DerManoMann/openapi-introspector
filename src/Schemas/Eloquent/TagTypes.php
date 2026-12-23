<?php declare(strict_types=1);

namespace Radebatz\OpenApi\Introspector\Schemas\Eloquent;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use OpenApi\Spec as OA;
use Symfony\Component\TypeInfo\Type;
use Symfony\Component\TypeInfo\Type\BuiltinType;
use Symfony\Component\TypeInfo\Type\CollectionType;
use Symfony\Component\TypeInfo\Type\GenericType;
use Symfony\Component\TypeInfo\Type\NullableType;
use Symfony\Component\TypeInfo\Type\ObjectType;

/**
 * The schema of a model attribute, from its tag's type or from its cast.
 *
 * The tag half is a stand-in. swagger-php maps a type to a schema in its `Types` augmenter, with
 * the component index, `unmatched` and the nullable form of the version in use, but it only starts
 * from a reflector, and a tag has none. What swagger-php should expose for this is drafted from
 * here; until then the common cases are mapped by hand.
 */
class TagTypes
{
    /**
     * The schema for a tag's type: `null` where it says nothing, `false` for a relation.
     *
     * @param Type<mixed>|null $type
     */
    public function schema(?Type $type): OA\Schema|false|null
    {
        if (!$type instanceof Type) {
            return null;
        }

        $nullable = $type instanceof NullableType;
        if ($type instanceof NullableType) {
            $type = $type->getWrappedType();
        }

        if ($this->isRelation($type)) {
            return false;
        }

        $schema = $this->map($type);
        if ($schema instanceof OA\Schema && $nullable) {
            $schema->nullable = true;
        }

        return $schema;
    }

    /**
     * The schema a cast gives an attribute, or `null` where the cast says no more than the tag.
     */
    public function cast(string $cast, bool $nullable): ?OA\Schema
    {
        [$name] = explode(':', $cast, 2);
        $format = str_contains($cast, ':');

        $schema = match (strtolower($name)) {
            'int', 'integer', 'timestamp' => new OA\Schema(type: 'integer'),
            'real', 'float', 'double' => new OA\Schema(type: 'number'),
            'decimal', 'string', 'hashed' => new OA\Schema(type: 'string'),
            'bool', 'boolean' => new OA\Schema(type: 'boolean'),
            'object' => new OA\Schema(type: 'object'),
            'date', 'immutable_date' => $format ? new OA\Schema(type: 'string') : new OA\Schema(type: 'string', format: 'date'),
            'datetime', 'immutable_datetime', 'custom_datetime', 'immutable_custom_datetime' => $format ? new OA\Schema(type: 'string') : new OA\Schema(type: 'string', format: 'date-time'),
            default => is_a($name, \BackedEnum::class, true) ? $this->enum($name) : null,
        };

        if ($schema instanceof OA\Schema && $nullable) {
            $schema->nullable = true;
        }

        return $schema;
    }

    /**
     * @param Type<mixed> $type
     */
    protected function map(Type $type): ?OA\Schema
    {
        if ($type instanceof BuiltinType) {
            return match ($type->getTypeIdentifier()->value) {
                'int' => new OA\Schema(type: 'integer'),
                'float' => new OA\Schema(type: 'number'),
                'string' => new OA\Schema(type: 'string'),
                'bool', 'true', 'false' => new OA\Schema(type: 'boolean'),
                'array', 'iterable' => new OA\Schema(type: 'array'),
                'object' => new OA\Schema(type: 'object'),
                default => null,
            };
        }

        if ($type instanceof CollectionType) {
            $values = $this->map($type->getCollectionValueType()) ?? new OA\Schema();
            $keys = $type->getCollectionKeyType();

            // string keys make a map; int keys, or none, a list
            return $keys instanceof BuiltinType && $keys->getTypeIdentifier()->value === 'string'
                ? new OA\Schema(type: 'object', additionalProperties: $values)
                : new OA\Schema(type: 'array', items: $values);
        }

        if ($type instanceof ObjectType) {
            $class = ltrim($type->getClassName(), '\\');

            return match (true) {
                is_a($class, \DateTimeInterface::class, true) => new OA\Schema(type: 'string', format: 'date-time'),
                is_a($class, \BackedEnum::class, true) => $this->enum($class),
                default => new OA\Schema(ref: $class),
            };
        }

        // another union, as webman reads it: anything
        return null;
    }

    /**
     * A backed enum inline, by its values, as swagger-php describes one that is no component.
     *
     * @param class-string<\BackedEnum> $class
     */
    protected function enum(string $class): OA\Schema
    {
        $values = array_map(static fn (\BackedEnum $case): int|string => $case->value, $class::cases());

        return new OA\Schema(type: is_int($values[0] ?? '') ? 'integer' : 'string', enum: $values);
    }

    /**
     * @param Type<mixed> $type
     */
    protected function isRelation(Type $type): bool
    {
        // `Collection<int, Post>` comes as a collection of a generic of the class
        while ($type instanceof GenericType || $type instanceof CollectionType) {
            $type = $type->getWrappedType();
        }

        return $type instanceof ObjectType && (is_a($type->getClassName(), Model::class, true) || is_a($type->getClassName(), Collection::class, true));
    }
}
