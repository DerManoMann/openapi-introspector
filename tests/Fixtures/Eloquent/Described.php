<?php declare(strict_types=1);

namespace Radebatz\OpenApi\Introspector\Tests\Fixtures\Eloquent;

use Illuminate\Database\Eloquent\Model;
use OpenApi\Spec as OA;

/**
 * A model that describes itself: its attributes win over its tags.
 *
 * @property int    $id
 * @property string $secret
 */
#[OA\Schema(properties: [new OA\Property(property: 'id', schema: new OA\Schema(type: 'integer'))])]
class Described extends Model
{
}
