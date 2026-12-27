<?php declare(strict_types=1);

namespace Radebatz\OpenApi\Introspector\Tests\Fixtures\Eloquent;

use Illuminate\Database\Eloquent\Model;

/**
 * A parent model whose tags its children inherit.
 *
 * @property int    $id
 * @property string $title
 */
abstract class Record extends Model
{
}
