<?php declare(strict_types=1);

namespace Radebatz\OpenApi\Introspector\Tests\Fixtures;

/**
 * Greet someone.
 *
 * Answers with a greeting for the given name.
 */
function greet(string $name): string
{
    return 'Hello ' . $name;
}
