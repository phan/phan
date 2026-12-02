<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Attributes declared as laravel-ide-helper declares them (from the column types)
 *
 * @property int $count
 * @property int $active
 * @property \DateTimeImmutable|null $published_at
 * @property string $options
 * @property string $nickname
 * @property int $legacy_settings
 * @property-write int $write_only
 */
class Account extends Model
{
    /** A real property of the model: PHP sets it, Eloquent does not convert the value */
    public int $real_count = 0;

    /** @var array<string,string> */
    protected $casts = [
        'options' => 'array',
    ];

    /** A set mutator */
    public function setNicknameAttribute(mixed $value): void
    {
    }
}
