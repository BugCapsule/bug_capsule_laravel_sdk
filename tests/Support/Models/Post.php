<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Support\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Synthetic fixture model (table "bc_posts"). */
final class Post extends Model
{
    protected $table = 'bc_posts';
    protected $guarded = [];
    public $timestamps = false;

    /** @return BelongsTo<Author, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(Author::class, 'author_id');
    }
}
