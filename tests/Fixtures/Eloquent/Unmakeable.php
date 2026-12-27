<?php declare(strict_types=1);

namespace Radebatz\OpenApi\Introspector\Tests\Fixtures\Eloquent;

use Illuminate\Database\Eloquent\Model;

/**
 * A model the container cannot make.
 *
 * @property int $id
 */
class Unmakeable extends Model
{
    public function __construct(string $tenant)
    {
        parent::__construct(['tenant' => $tenant]);
    }
}
