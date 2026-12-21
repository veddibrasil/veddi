<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PlatformAnnouncement extends Model
{
    public const CATEGORIES = [
        'feature' => 'Novidade',
        'improvement' => 'Melhoria',
        'fiscal' => 'Fiscal',
        'fix' => 'Correção',
    ];

    protected $fillable = [
        'title',
        'slug',
        'summary',
        'body_markdown',
        'category',
        'help_url',
        'target_roles',
        'target_modules',
        'published_at',
        'created_by',
    ];

    protected $casts = [
        'target_roles' => 'array',
        'target_modules' => 'array',
        'published_at' => 'datetime',
    ];

    public function reads(): HasMany
    {
        return $this->hasMany(PlatformAnnouncementRead::class, 'announcement_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function scopePublished($query)
    {
        return $query->whereNotNull('published_at')->where('published_at', '<=', now());
    }
}
