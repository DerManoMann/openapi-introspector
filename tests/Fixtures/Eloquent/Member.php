<?php declare(strict_types=1);

namespace Radebatz\OpenApi\Introspector\Tests\Fixtures\Eloquent;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The tags ide-helper writes, with casts that disagree with some of them.
 *
 * @property int                  $id
 * @property string               $name
 * @property string|null          $email
 * @property string               $password
 * @property int                  $is_admin
 * @property string               $status
 * @property array<string, mixed> $settings
 * @property Carbon|null          $created_at
 * @property Carbon|null          $joined_on
 * @property int|string           $legacy_id
 * @property-read string              $initials
 * @property-write string             $plain_password
 * @property-read Collection<int, Article> $articles
 * @property-read Team|null           $team
 */
class Member extends Model
{
    protected $hidden = ['password'];

    protected $appends = ['initials', 'display_name'];

    protected function casts(): array
    {
        return [
            'is_admin' => 'boolean',
            'status' => Status::class,
            'created_at' => 'datetime',
            'joined_on' => 'date',
        ];
    }

    protected function displayName(): Attribute
    {
        return Attribute::get(fn (): string => ucfirst((string) $this->name));
    }

    protected function initials(): Attribute
    {
        return Attribute::get(fn () => substr((string) $this->name, 0, 1));
    }
}
