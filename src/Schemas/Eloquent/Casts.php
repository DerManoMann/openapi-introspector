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
     * The type expression and format for a cast, or `null` where the cast says no more than the tag.
     *
     * @return array{string, string|null}|null
     */
    public function typeOf(string $cast): ?array
    {
        [$name] = explode(':', $cast, 2);
        // a format of its own makes the date a plain string
        $formatted = str_contains($cast, ':');

        return match (strtolower($name)) {
            'int', 'integer', 'timestamp' => ['int', null],
            'real', 'float', 'double' => ['float', null],
            'decimal', 'string', 'hashed' => ['string', null],
            'bool', 'boolean' => ['bool', null],
            'object' => ['object', null],
            'date', 'immutable_date' => ['string', $formatted ? null : 'date'],
            'datetime', 'immutable_datetime', 'custom_datetime', 'immutable_custom_datetime' => $formatted ? ['string', null] : ['\\' . \DateTimeInterface::class, null],
            default => is_a($name, \BackedEnum::class, true) ? ['\\' . ltrim($name, '\\'), null] : null,
        };
    }
}
