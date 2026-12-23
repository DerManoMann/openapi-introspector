<?php declare(strict_types=1);

namespace Radebatz\OpenApi\Introspector\Tests\Fixtures\Eloquent;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;

/**
 * An accessor that throws, and tags that cannot be read.
 *
 * @property string        $label
 * @property Missing\Thing $unknown
 * @property
 */
class Broken extends Model
{
    protected $appends = ['label'];

    protected function label(): Attribute
    {
        throw new \RuntimeException('no label');
    }
}
