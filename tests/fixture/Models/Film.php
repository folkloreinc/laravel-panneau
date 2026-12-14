<?php

namespace TestApp\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Film extends Model
{
    protected $guarded = [];

    public function selection(): BelongsTo
    {
        return $this->belongsTo(Selection::class);
    }
}
