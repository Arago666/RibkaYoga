<?php

namespace App\Modules\Collections\PublicApi;

use App\Modules\Access\PublicApi\CatalogWorkspace;
use App\Modules\Catalog\PublicApi\AsanaReader;
use App\Modules\Collections\FolderTree;
use App\Modules\Collections\Models\AsanaCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CollectionMembership
{
    public function __construct(private CatalogWorkspace $workspace, private AsanaReader $asanas, private FolderTree $tree) {}

    /** Acquire inside the transaction before locking a card when its membership or active state changes. */
    public function lockWorkspace(?string $workspaceId = null): void
    {
        $this->tree->lock($workspaceId);
    }

    /** Complete source membership for the catalog query; never a partially loaded UI page. */
    public function asanaIdsForSource(string $collectionId): array
    {
        $collection = AsanaCollection::whereIn('workspace_id', $this->workspace->ids())
            ->whereNull('archived_at')->whereKey(strtolower($collectionId))->first();
        abort_unless($collection, 404);

        return $collection->items()->orderBy('position')->pluck('asana_id')->all();
    }

    /** The starter catalog has a usable active collection before its first card is created. */
    public function starterCollection(?string $workspaceId = null): string
    {
        $workspaceId ??= $this->workspace->personalId();

        return DB::transaction(function () use ($workspaceId) {
            $this->tree->lock($workspaceId);
            $collection = AsanaCollection::where('workspace_id', $workspaceId)->whereNull('archived_at')
                ->where('name', 'Базовая библиотека')->orderBy('id')->lockForUpdate()->first();
            if (! $collection) {
                $collection = AsanaCollection::create([
                    'workspace_id' => $workspaceId, 'name' => 'Базовая библиотека',
                    'description' => null, 'folder_id' => null, 'revision' => 1,
                    'created_by' => $this->workspace->userId(), 'updated_by' => $this->workspace->userId(),
                ]);
            }

            return $collection->id;
        });
    }

    /** Administrative additive imports keep their cards separate from the user's existing collections. */
    public function importCollection(string $name, ?string $workspaceId = null): string
    {
        $name = trim($name);
        abort_if($name === '' || mb_strlen($name) > 160, 422, 'Укажите название подборки до 160 символов.');
        $workspaceId ??= $this->workspace->personalId();

        return DB::transaction(function () use ($name, $workspaceId) {
            $this->tree->lock($workspaceId);
            $collection = AsanaCollection::where('workspace_id', $workspaceId)
                ->whereNull('archived_at')->where('name', $name)->orderBy('id')->lockForUpdate()->first();
            if (! $collection) {
                $collection = AsanaCollection::create([
                    'workspace_id' => $workspaceId, 'name' => $name,
                    'description' => null, 'folder_id' => null, 'revision' => 1,
                    'created_by' => $this->workspace->userId(), 'updated_by' => $this->workspace->userId(),
                ]);
            }

            return $collection->id;
        });
    }

    /** Append without overwriting existing items; lock in stable order for parallel uploads. */
    public function addAsana(string $asanaId, array $collectionIds, ?string $workspaceId = null): void
    {
        if (! $collectionIds) {
            return;
        }
        $workspaceId ??= $this->workspace->personalId();
        DB::transaction(function () use ($asanaId, $collectionIds, $workspaceId) {
            $this->tree->lock($workspaceId);
            $this->asanas->findMany([$asanaId], false, $workspaceId);
            $collections = AsanaCollection::where('workspace_id', $workspaceId)
                ->whereNull('archived_at')->whereIn('id', $collectionIds)->orderBy('id')->lockForUpdate()->get();
            if ($collections->count() !== count($collectionIds)) {
                throw ValidationException::withMessages(['collection_ids' => 'Одна из выбранных подборок недоступна. Обновите список подборок.']);
            }
            foreach ($collections as $collection) {
                if ($collection->items()->where('asana_id', $asanaId)->exists()) {
                    continue;
                }
                if ($collection->items()->count() >= 500) {
                    throw ValidationException::withMessages(['collection_ids' => 'В выбранной подборке уже 500 карточек. Выберите другую подборку.']);
                }
                $position = $collection->items()->max('position');
                $collection->items()->create(['asana_id' => $asanaId, 'position' => $position === null ? 0 : $position + 1]);
                $collection->forceFill(['revision' => $collection->revision + 1, 'updated_by' => $this->workspace->userId()])->save();
            }
        });
    }

    /** Active membership for each requested card, including empty lists for legacy cards. */
    public function collectionIdsForAsanas(array $asanaIds, ?string $workspaceId = null): array
    {
        $result = array_fill_keys($asanaIds, []);
        if (! $asanaIds) {
            return $result;
        }
        $scopes = $this->workspace->ids();
        abort_if($workspaceId !== null && ! in_array($workspaceId, $scopes, true), 404);
        $items = DB::table('asana_collection_items as items')->join('asana_collections as collections', 'collections.id', '=', 'items.collection_id')
            ->whereIn('collections.workspace_id', $workspaceId === null ? $scopes : [$workspaceId])->whereNull('collections.archived_at')
            ->whereIn('items.asana_id', $asanaIds)->orderBy('collections.name')->orderBy('collections.id')
            ->get(['items.asana_id', 'items.collection_id']);
        foreach ($items as $item) {
            $result[$item->asana_id][] = $item->collection_id;
        }

        return $result;
    }

    /** Replace active memberships atomically; historical archived collections keep their contents. */
    public function syncAsana(string $asanaId, array $collectionIds, ?string $workspaceId = null): void
    {
        if (! $collectionIds) {
            throw ValidationException::withMessages(['collection_ids' => 'Выберите хотя бы одну активную подборку для асаны.']);
        }
        if (count(array_unique($collectionIds)) !== count($collectionIds)) {
            throw ValidationException::withMessages(['collection_ids' => 'Подборки не должны повторяться.']);
        }
        $workspaceId ??= $this->workspace->personalId();
        DB::transaction(function () use ($asanaId, $collectionIds, $workspaceId) {
            $this->tree->lock($workspaceId);
            $this->asanas->findMany([$asanaId], true, $workspaceId);
            $collections = AsanaCollection::where('workspace_id', $workspaceId)->whereNull('archived_at')
                ->where(fn ($query) => $query->whereIn('id', $collectionIds)->orWhereHas('items', fn ($items) => $items->where('asana_id', $asanaId)))
                ->orderBy('id')->lockForUpdate()->get();
            $selected = $collections->whereIn('id', $collectionIds);
            if ($selected->count() !== count($collectionIds)) {
                throw ValidationException::withMessages(['collection_ids' => 'Одна из выбранных подборок недоступна. Обновите список подборок.']);
            }
            foreach ($collections as $collection) {
                $hasCard = $collection->items()->where('asana_id', $asanaId)->exists();
                $keepCard = in_array($collection->id, $collectionIds, true);
                if ($hasCard === $keepCard) {
                    continue;
                }
                if ($keepCard) {
                    if ($collection->items()->count() >= 500) {
                        throw ValidationException::withMessages(['collection_ids' => 'В выбранной подборке уже 500 карточек. Выберите другую подборку.']);
                    }
                    $position = $collection->items()->max('position');
                    $collection->items()->create(['asana_id' => $asanaId, 'position' => $position === null ? 0 : $position + 1]);
                } else {
                    $collection->items()->where('asana_id', $asanaId)->delete();
                }
                $collection->forceFill(['revision' => $collection->revision + 1, 'updated_by' => $this->workspace->userId()])->save();
            }
        });
    }

    /** Caller holds the workspace collection lock before removing items or archiving a collection. */
    public function assertCanRemove(string $collectionId, array $asanaIds, ?string $workspaceId = null): void
    {
        if (! $asanaIds) {
            return;
        }
        $workspaceId ??= $this->workspace->personalId();
        $cards = $this->asanas->findAvailableForHistory($asanaIds);
        $remaining = DB::table('asana_collection_items as items')->join('asana_collections as collections', 'collections.id', '=', 'items.collection_id')
            ->where('collections.workspace_id', $workspaceId)->whereNull('collections.archived_at')
            ->where('collections.id', '!=', $collectionId)->whereIn('items.asana_id', $asanaIds)->pluck('items.asana_id')->all();
        $missing = array_filter($cards, fn ($card) => $card['workspace_id'] === $workspaceId && ! $card['archived_at'] && ! $card['superseded_starter'] && ! in_array($card['id'], $remaining, true));
        if ($missing) {
            $names = implode(', ', array_slice(array_column($missing, 'name'), 0, 3));
            throw ValidationException::withMessages([
                'asana_ids' => 'Асана должна оставаться хотя бы в одной активной подборке. Сначала добавьте в другую подборку: '.$names.'.',
            ]);
        }
    }
}
