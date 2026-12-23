<?php declare(strict_types=1);

namespace Radebatz\OpenApi\Introspector\Tests\Fixtures\Eloquent;

/**
 * Only what `$visible` lists, with an accessor in the old style.
 *
 * @property string|null $title
 * @property string      $body
 * @property string      $internal_note
 */
class Article extends Record
{
    protected $visible = ['id', 'title', 'body', 'word_count'];

    protected $appends = ['word_count'];

    public function getWordCountAttribute(): int
    {
        return str_word_count((string) $this->body);
    }
}
