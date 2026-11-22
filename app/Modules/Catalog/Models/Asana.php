<?php

namespace App\Modules\Catalog\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Asana extends Model
{
    use HasUuids;

    protected $table = 'catalog_asanas';

    protected $guarded = [];

    public function scopeCountedForQuota(Builder $query, string $workspaceId): Builder
    {
        return $query->where('workspace_id', $workspaceId)->whereNull('archived_at')->where('starter_card', false);
    }

    protected function casts(): array
    {
        return ['archived_at' => 'datetime', 'revision' => 'integer', 'pose_source' => 'array', 'drawing_source' => 'array', 'steps' => 'array', 'teacher_cues' => 'array', 'benefits' => 'array', 'equipment' => 'array', 'precautions' => 'array', 'adaptations' => 'array', 'editorial' => 'array', 'has_bind' => 'boolean', 'starter_card' => 'boolean', 'superseded_starter' => 'boolean'];
    }

    public function aliases(): HasMany
    {
        return $this->hasMany(AsanaAlias::class)->orderBy('id');
    }

    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(Category::class, 'catalog_asana_category');
    }
}
