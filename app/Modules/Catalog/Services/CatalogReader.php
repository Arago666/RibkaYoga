<?php

namespace App\Modules\Catalog\Services;

use App\Modules\Access\PublicApi\CatalogWorkspace;
use App\Modules\Catalog\Models\Asana;
use App\Modules\Catalog\PublicApi\AsanaReader;
use App\Modules\Collections\PublicApi\CollectionMembership;
use App\Modules\Media\PublicApi\AssetStore;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CatalogReader implements AsanaReader
{
    /** Summary readers never fetch the potentially large editable drawing JSON. */
    public const SUMMARY_COLUMNS = ['id', 'workspace_id', 'name', 'alternate_name', 'description', 'current_image_asset_id', 'revision', 'archived_at', 'created_at', 'updated_at', 'sanskrit_cyrillic', 'sanskrit_latin', 'has_bind', 'classification_status', 'superseded_starter'];

    public function __construct(private CatalogWorkspace $workspace, private AssetStore $assets) {}

    public function findMany(array $ids, bool $includeArchived = false, ?string $workspaceId = null): array
    {
        foreach ($ids as $id) {
            if (! is_string($id) || ! Str::isUuid($id)) {
                throw ValidationException::withMessages(['asana_ids' => 'Некорректная ссылка на асану.']);
            }
        }
        $ids = array_values(array_unique(array_map('strtolower', $ids)));
        $workspaces = $this->workspace->ids();
        abort_if($workspaceId !== null && ! in_array($workspaceId, $workspaces, true), 404);
        $query = Asana::query()->select(self::SUMMARY_COLUMNS)->whereIn('workspace_id', $workspaceId !== null ? [$workspaceId] : $workspaces)->whereIn('id', $ids);
        if ($this->workspace->commonId() !== null) {
            $query->where('superseded_starter', false);
        }
        if (! $includeArchived) {
            $query->whereNull('archived_at');
        }
        // Snapshot creation and collection updates must see a card that stays
        // active until their surrounding transaction has committed.
        if (DB::transactionLevel() > 0) {
            $query->sharedLock();
        }
        $asanas = $query->orderBy('id')->get();
        if ($asanas->count() !== count($ids)) {
            throw ValidationException::withMessages(['asana_ids' => 'Одна из выбранных асан недоступна или находится в архиве.']);
        }

        return $this->serialize($asanas);
    }

    public function findAvailableForHistory(array $ids): array
    {
        $query = Asana::query()->select(self::SUMMARY_COLUMNS)->whereIn('workspace_id', $this->workspace->ids())
            ->whereIn('id', array_values(array_filter($ids, fn ($id) => is_string($id) && Str::isUuid($id))));
        if (DB::transactionLevel() > 0) {
            $query->sharedLock();
        }

        return $this->serialize($query->orderBy('id')->get());
    }

    public function activeIdsByName(array $names): array
    {
        $normalized = array_combine($names, array_map(Names::normalize(...), $names));
        $query = Asana::query()->whereIn('workspace_id', $this->workspace->ids())->whereNull('archived_at')
            ->whereIn('normalized_name', $normalized)->orderBy('created_at')->orderBy('id');
        if ($this->workspace->commonId() !== null) {
            $query->where('superseded_starter', false);
        }
        if (DB::transactionLevel() > 0) {
            $query->sharedLock();
        }
        $matches = $query->get(['id', 'normalized_name'])->unique('normalized_name')->pluck('id', 'normalized_name');

        return array_filter(array_map(fn ($name) => $matches[$name] ?? null, $normalized));
    }

    public function serialize(Collection $asanas, bool $includeDrawingSource = false): array
    {
        if ($asanas->isEmpty()) {
            return [];
        }
        $asanas->loadMissing(['aliases', 'categories']);
        $images = $this->assets->getMany($asanas->pluck('current_image_asset_id')->unique()->all());
        $memberships = [];
        foreach ($asanas->groupBy('workspace_id') as $workspaceId => $workspaceCards) {
            $memberships += app(CollectionMembership::class)->collectionIdsForAsanas($workspaceCards->pluck('id')->all(), $workspaceId);
        }
        $links = DB::table('catalog_asana_relations')->whereIn('asana_id', $asanas->modelKeys())->get();
        $related = Asana::query()->select(self::SUMMARY_COLUMNS)->whereIn('workspace_id', $this->workspace->ids())->whereIn('id', $links->pluck('related_asana_id')->unique())->get()->keyBy('id');
        $relatedImages = $this->assets->getMany($related->pluck('current_image_asset_id')->unique()->all());

        $preferences = DB::table('catalog_asana_preferences')->where('workspace_id', $this->workspace->privateWorkspaceId())->where('user_id', $this->workspace->userId())->whereIn('asana_id', $asanas->modelKeys())->get()->keyBy('asana_id');
        $commonId = $this->workspace->commonId();
        $admin = $commonId !== null && $this->workspace->isAdmin();

        return $asanas->mapWithKeys(fn (Asana $asana) => [$asana->id => [
            'id' => $asana->id, 'name' => $asana->name, 'alternate_name' => $asana->alternate_name, 'description' => $asana->description,
            'workspace_id' => $asana->workspace_id, 'library' => $asana->workspace_id === $commonId ? 'common' : 'personal',
            'can_edit' => ($asana->workspace_id !== $commonId || $admin) && ($commonId === null || ! $asana->superseded_starter),
            'superseded_starter' => $commonId !== null && (bool) $asana->superseded_starter,
            ...($includeDrawingSource ? ['pose_source' => $asana->pose_source, 'drawing_source' => $asana->drawing_source, 'information_description' => $asana->information_description, 'benefits' => $asana->benefits ?? [], 'steps' => $asana->steps ?? [], 'teacher_cues' => $asana->teacher_cues ?? [], 'equipment' => $asana->equipment ?? [], 'precautions' => $asana->precautions ?? [], 'adaptations' => $asana->adaptations ?? [], 'editorial' => $asana->editorial ?? []] : []),
            'sanskrit_cyrillic' => $asana->sanskrit_cyrillic, 'sanskrit_latin' => $asana->sanskrit_latin,
            'has_bind' => $asana->has_bind, 'classification_status' => $asana->classification_status,
            'favorite' => (bool) ($preferences[$asana->id]->favorite ?? false),
            'facet_assignments' => collect(Facets::DIMENSIONS)->mapWithKeys(fn ($dimension) => [$dimension => $asana->categories->where('dimension', $dimension)->pluck('id')->values()->all()])->all(),
            'facet_values' => $asana->categories->whereNotNull('dimension')->map->only(['id', 'name', 'dimension', 'system_key', 'revision'])->values()->all(),
            'aliases' => $asana->aliases->pluck('name')->all(),
            'collection_ids' => $memberships[$asana->id] ?? [],
            'relations' => $links->where('asana_id', $asana->id)->filter(fn ($link) => isset($related[$link->related_asana_id]))->map(fn ($link) => [
                'kind' => $link->kind, 'asana_id' => $link->related_asana_id,
                'name' => $related[$link->related_asana_id]->name,
                'image_url' => $relatedImages[$related[$link->related_asana_id]->current_image_asset_id]['thumbnail_url'],
                'archived_at' => $related[$link->related_asana_id]->archived_at?->toISOString(),
            ])->values()->all(),
            'categories' => $asana->categories->whereNull('dimension')->map->only(['id', 'name', 'revision'])->all(),
            'image_asset_id' => $asana->current_image_asset_id,
            'image_url' => $images[$asana->current_image_asset_id]['image_url'],
            'thumbnail_url' => $images[$asana->current_image_asset_id]['thumbnail_url'],
            'revision' => $asana->revision, 'archived_at' => $asana->archived_at?->toISOString(),
            'created_at' => $asana->created_at?->toISOString(), 'updated_at' => $asana->updated_at?->toISOString(),
        ]])->all();
    }
}
