<?php

namespace TestApp\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Panneau\Casts\AsDateRange;
use Panneau\Casts\AsMoney;

class Post extends Model
{
    protected $guarded = [];

    protected $hidden = ['secret', 'preview_password'];

    protected function casts(): array
    {
        return [
            'featured' => 'boolean',
            'team_id' => 'integer',
            'subtitle' => 'array',
            'slug' => 'array',
            'blocks' => 'array',
            'seo' => 'array',
            'details' => 'array',
            'address' => 'array',
            'link' => 'array',
            'published_at' => 'datetime',
            'dates' => AsDateRange::columns('starts_at', 'ends_at', timeZone: 'time_zone', allDay: 'all_day'),
            'price' => AsMoney::class.':price_cents,currency',
        ];
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(Author::class);
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class);
    }

    /**
     * The same tags, on a polymorphic pivot shared with other models.
     */
    public function topics(): MorphToMany
    {
        return $this->morphToMany(Tag::class, 'taggable');
    }

    /**
     * Not a relation: a field named "archive" must never call it.
     */
    public function archive(): void
    {
        $this->status = 'archived';
        $this->save();
    }
}
