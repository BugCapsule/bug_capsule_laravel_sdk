<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Support\Models;

use Illuminate\Database\Eloquent\Model;

/** Synthetic fixture model whose attributes carry canaries (table "bc_secrets"). */
final class Secret extends Model
{
    protected $table = 'bc_secrets';
    protected $guarded = [];
    public $timestamps = false;
}
