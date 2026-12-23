<?php declare(strict_types=1);

namespace Radebatz\OpenApi\Introspector\Tests\Fixtures\Eloquent;

enum Status: string
{
    case Active = 'active';
    case Banned = 'banned';
}
