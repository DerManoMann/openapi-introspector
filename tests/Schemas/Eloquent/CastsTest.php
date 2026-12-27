<?php declare(strict_types=1);

namespace Radebatz\OpenApi\Introspector\Tests\Schemas\Eloquent;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Radebatz\OpenApi\Introspector\Schemas\Eloquent\Casts;
use Radebatz\OpenApi\Introspector\Tests\Fixtures\Eloquent\Status;

final class CastsTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function casts(): iterable
    {
        yield 'integer' => ['integer', 'int'];
        yield 'timestamp' => ['timestamp', 'int'];
        yield 'float' => ['float', 'float'];
        yield 'decimal' => ['decimal:2', 'string'];
        yield 'hashed' => ['hashed', 'string'];
        yield 'boolean' => ['boolean', 'bool'];
        yield 'object' => ['object', 'object'];
        yield 'date' => ['date', '\\' . \DateTimeInterface::class];
        yield 'immutable_datetime' => ['immutable_datetime', '\\' . \DateTimeInterface::class];
        yield 'a formatted date' => ['date:Y-m-d', 'string'];
        yield 'custom_datetime' => ['custom_datetime', 'string'];
        yield 'an enum' => [Status::class, '\\' . Status::class];
        yield 'array' => ['array', null];
        yield 'encrypted' => ['encrypted', null];
        yield 'a custom cast' => [\stdClass::class, null];
    }

    #[DataProvider('casts')]
    public function testTheTypeOfACast(string $cast, ?string $typeExpression): void
    {
        $this->assertSame($typeExpression, (new Casts())->typeOf($cast));
    }
}
