<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Support\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Synthetic fixture model (table "bc_authors"). */
final class Author extends Model
{
    protected $table = 'bc_authors';
    protected $guarded = [];
    public $timestamps = false;

    /** @return HasMany<Post, $this> */
    public function posts(): HasMany
    {
        return $this->hasMany(Post::class, 'author_id');
    }
}
