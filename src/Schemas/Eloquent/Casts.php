<?php declare(strict_types=1);

namespace Radebatz\OpenApi\Introspector\Schemas\Eloquent;

/**
 * The type a cast gives a model attribute, written as a type expression for swagger-php to read.
 *
 * Laravel's built-in casts and backed enums are known. A custom cast says nothing here, and the
 * attribute keeps its tag's type.
 */
class Casts
{
    /**
     * The type expression for a cast, or `null` where the cast says no more than the tag.
     */
    public function typeOf(string $cast): ?string
    {
        [$name] = explode(':', $cast, 2);

        return match (strtolower($name)) {
            'int', 'integer', 'timestamp' => 'int',
            'real', 'float', 'double' => 'float',
            'decimal', 'string', 'hashed' => 'string',
            'bool', 'boolean' => 'bool',
            'object' => 'object',
            // `serializeDate()` writes a date as a date-time, and a format of its own as a plain string
            'date', 'immutable_date', 'datetime', 'immutable_datetime' => str_contains($cast, ':') ? 'string' : '\\' . \DateTimeInterface::class,
            'custom_datetime', 'immutable_custom_datetime' => 'string',
            default => is_a($name, \BackedEnum::class, true) ? '\\' . ltrim($name, '\\') : null,
        };
    }
}
