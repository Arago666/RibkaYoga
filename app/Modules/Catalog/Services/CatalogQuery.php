<?php

namespace App\Modules\Catalog\Services;

use App\Modules\Access\PublicApi\CatalogWorkspace;
use App\Modules\Catalog\Models\Asana;
use App\Modules\Catalog\Models\Category;
use App\Modules\Collections\PublicApi\CollectionMembership;
use App\Modules\Practices\PublicApi\SnapshotNames;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CatalogQuery
{
    private const SOURCE_SHEET_PREFIX = 'spinal-five-v1:';

    private const REFERENCE_PREFIX = 'ribka-icons-200-20261110:';

    public function __construct(private CatalogWorkspace $workspace, private CatalogReader $reader, private Facets $facets, private CollectionMembership $collections, private SnapshotNames $snapshotNames) {}

    public function input(Request $request): array
    {
        $workspaces = $this->workspace->ids();
        foreach ($workspaces as $workspaceId) {
            $this->facets->ensure($workspaceId);
        }
        $rules = [
            'library' => ['nullable', Rule::in(['common', 'personal', 'all'])],
            'q' => ['nullable', 'string', 'max:200'], 'category' => ['nullable', 'uuid'], 'collection' => ['nullable', 'uuid'],
            'categories' => ['sometimes', 'array', 'list', 'max:100'], 'categories.*' => ['required', 'uuid', 'distinct:ignore_case'],
            'archive' => ['nullable', Rule::in(['active', 'archived', 'all'])],
            'image_style' => ['nullable', Rule::in(['original', 'volume'])],
            'sort' => ['nullable', Rule::in(['name_asc', 'name_desc', 'recent', 'used_recently'])],
            'favorite' => ['nullable', 'boolean'], 'unclassified' => ['nullable', 'boolean'],
            'has_bind' => ['nullable', Rule::in(['yes', 'no', 'unknown'])], 'equipment' => ['nullable', 'string', 'max:80'],
            'page' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:96'],
        ];
        foreach (Facets::DIMENSIONS as $dimension) {
            $rules[$dimension] = ['sometimes', 'array', 'list', 'max:'.($dimension === 'difficulty' ? 1 : count(Facets::VALUES[$dimension]))];
            $rules[$dimension.'.*'] = ['required', 'uuid', 'distinct:ignore_case'];
        }
        $input = $request->validate($rules);
        $input['library'] = $input['library'] ?? $this->workspace->library();
        $input['q'] = $this->poseTitle($input['q'] ?? '');
        if ($input['q'] !== '') {
            $history = [];
            foreach ($this->snapshotNames->inCurrentWorkspace() as $snapshot) {
                if (str_contains($this->poseTitle($snapshot->name), $input['q'])) {
                    $history[$snapshot->source_asana_id] = true;
                }
            }
            $ids = array_keys($history);
            $common = $this->workspace->commonId();
            if ($ids && $common && $input['library'] !== 'personal') {
                // Older sheets can still point to the owner's retired starter copy. Match by
                // import key, never by an approximate title. The archive filter still applies.
                $starterKeys = Asana::query()->where('workspace_id', $this->workspace->privateWorkspaceId())
                    ->whereIn('id', $ids)->where('superseded_starter', true)
                    ->whereNotNull('import_key')->select('import_key');
                $shared = Asana::query()->where('workspace_id', $common)
                    ->whereIn('import_key', $starterKeys)->pluck('id')->all();
                $ids = array_unique([...$ids, ...$shared]);
            }
            $input['_history_ids'] = array_values($ids);
        }
        foreach (Facets::DIMENSIONS as $dimension) {
            if (empty($input[$dimension])) {
                continue;
            }
            $ids = array_map('strtolower', $input[$dimension]);
            $keys = Category::whereIn('workspace_id', $workspaces)->where('dimension', $dimension)
                ->whereNotNull('system_key')->whereIn('id', $ids)->pluck('system_key');
            if ($keys->count() !== count($ids)) {
                throw ValidationException::withMessages([$dimension => 'Признак недоступен или принадлежит другой группе.']);
            }
            $input[$dimension] = $keys->unique()->values()->all();
        }
        if (! empty($input['category']) && ! Category::whereIn('workspace_id', $workspaces)->where('id', $input['category'])->exists()) {
            throw ValidationException::withMessages(['category' => 'Категория недоступна.']);
        }
        if (! empty($input['categories']) && Category::whereIn('workspace_id', $workspaces)->whereIn('id', $input['categories'])->count() !== count($input['categories'])) {
            throw ValidationException::withMessages(['categories' => 'Категории недоступны.']);
        }
        if (! empty($input['collection'])) {
            $input['_source_ids'] = $this->collections->asanaIdsForSource($input['collection']);
        }

        return $input;
    }

    public function query(array $input, ?string $ignoreDimension = null): Builder
    {
        $query = Asana::query()->whereIn('workspace_id', $this->workspace->ids($input['library'] ?? 'all'));
        if ($this->workspace->commonId() !== null) {
            $query->where('superseded_starter', false);
        }
        match ($input['archive'] ?? 'active') {
            'archived' => $query->whereNotNull('archived_at'), 'all' => null, default => $query->whereNull('archived_at'),
        };
        if (! empty($input['q'])) {
            $query->where(function (Builder $search) use ($input) {
                $search->where('normalized_search_text', 'like', Names::like($input['q']));
                if (! empty($input['_history_ids'])) {
                    $search->orWhereIn('id', $input['_history_ids']);
                }
            });
        }
        if (isset($input['_source_ids'])) {
            $query->whereIn('id', $input['_source_ids']);
        }
        if (! empty($input['category'])) {
            $query->whereHas('categories', fn ($categories) => $categories->where('catalog_categories.id', $input['category']));
        }
        if (! empty($input['categories'])) {
            $query->whereHas('categories', fn ($categories) => $categories->whereIn('catalog_categories.id', $input['categories']));
        }
        foreach (Facets::DIMENSIONS as $dimension) {
            if ($dimension !== $ignoreDimension && ! empty($input[$dimension])) {
                $query->whereHas('categories', fn ($categories) => $categories->where('dimension', $dimension)->whereIn('system_key', $input[$dimension]));
            }
        }
        if (! empty($input['favorite']) || ($input['sort'] ?? '') === 'used_recently') {
            $query->whereExists(function ($preferences) use ($input) {
                $preferences->selectRaw('1')->from('catalog_asana_preferences')->whereColumn('asana_id', 'catalog_asanas.id')
                    ->where('catalog_asana_preferences.workspace_id', $this->workspace->privateWorkspaceId())->where('user_id', $this->workspace->userId());
                if (! empty($input['favorite'])) {
                    $preferences->where('favorite', true);
                }
                if (($input['sort'] ?? '') === 'used_recently') {
                    $preferences->whereNotNull('last_used_at');
                }
            });
        }
        if (! empty($input['unclassified'])) {
            $query->where(function ($missing) {
                $missing->where('classification_status', '!=', 'reviewed');
                foreach (Facets::DIMENSIONS as $dimension) {
                    $missing->orWhereDoesntHave('categories', fn ($categories) => $categories->where('dimension', $dimension));
                }
            });
        }
        if (! empty($input['has_bind'])) {
            match ($input['has_bind']) {
                'yes' => $query->where('has_bind', true), 'no' => $query->where('has_bind', false), default => $query->whereNull('has_bind'),
            };
        }
        if (! empty($input['equipment'])) {
            $query->whereJsonContains('equipment', $input['equipment']);
        }

        return $query;
    }

    public function response(array $input): array
    {
        $query = $this->query($input)->select([...CatalogReader::SUMMARY_COLUMNS, 'normalized_name', 'import_key']);
        $sort = $input['sort'] ?? 'name_asc';
        if ($sort === 'used_recently') {
            $lastUsed = DB::table('catalog_asana_preferences')->select('last_used_at')->whereColumn('asana_id', 'catalog_asanas.id')
                ->where('workspace_id', $this->workspace->privateWorkspaceId())->where('user_id', $this->workspace->userId())->limit(1);
            $query->orderByDesc($lastUsed);
        } elseif ($sort === 'recent') {
            $query->orderByDesc('created_at');
        } elseif (DB::getDriverName() === 'pgsql') {
            $query->orderByRaw('normalized_name COLLATE ribka_ru '.($sort === 'name_desc' ? 'desc' : 'asc'));
        } else {
            $query->orderBy('normalized_name', $sort === 'name_desc' ? 'desc' : 'asc');
        }
        $page = $query->orderBy('id')->paginate($input['per_page'] ?? 48);
        $asanas = $page->getCollection();
        $cards = $this->reader->serialize($asanas);
        $names = $asanas
            ->filter(fn (Asana $asana) => $this->variantSource($asana) !== null)
            ->pluck('normalized_name')->unique()->values();
        if ($names->isNotEmpty()) {
            $crossSourceNames = $this->query(['archive' => $input['archive'] ?? 'active', 'library' => $input['library'] ?? 'all'])
                ->whereIn('normalized_name', $names)
                ->where(function (Builder $query) {
                    $query->where('import_key', 'like', self::SOURCE_SHEET_PREFIX.'%')
                        ->orWhere('import_key', 'like', self::REFERENCE_PREFIX.'%');
                })
                ->groupBy('normalized_name')
                ->havingRaw('COUNT(DISTINCT CASE WHEN import_key LIKE ? THEN 1 ELSE 2 END) = 2', [self::SOURCE_SHEET_PREFIX.'%'])
                ->pluck('normalized_name')->flip();

            foreach ($asanas as $asana) {
                if ($crossSourceNames->has($asana->normalized_name) && ($source = $this->variantSource($asana))) {
                    $cards[$asana->id]['variant_source'] = $source;
                }
            }
        }

        $archiveLibrary = null;
        if ($page->total() === 0 && ($input['q'] ?? '') !== '' && ($input['archive'] ?? 'active') === 'active') {
            $archived = $this->query(array_replace($input, ['archive' => 'archived']))
                ->orderBy('id')->value('workspace_id');
            if ($archived !== null) {
                $archiveLibrary = $archived === $this->workspace->commonId() ? 'common' : 'personal';
            }
        }

        return ['data' => array_values($cards), 'archive_library' => $archiveLibrary, 'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(), 'total' => $page->total(), 'facets' => $this->counts($input)];
    }

    private function variantSource(Asana $asana): ?string
    {
        return match (true) {
            str_starts_with($asana->import_key ?? '', self::SOURCE_SHEET_PREFIX) => 'source-sheet',
            str_starts_with($asana->import_key ?? '', self::REFERENCE_PREFIX) => 'reference',
            default => null,
        };
    }

    private function poseTitle(string $name): string
    {
        $normalized = Names::normalize($name);
        return str_ends_with($normalized, ' (уточнить)')
            ? trim(substr($normalized, 0, -strlen(' (уточнить)')))
            : $normalized;
    }

    public function counts(array $input): array
    {
        $dictionary = Category::whereIn('workspace_id', $this->workspace->ids($input['library'] ?? 'all'))->whereNotNull('system_key')
            ->orderBy('sort_order')->orderBy('id')->get();
        $groups = [];
        foreach (Facets::DIMENSIONS as $dimension) {
            $ids = $this->query($input, $dimension)->select('catalog_asanas.id');
            $counts = DB::table('catalog_asana_category')->select('category_id')->selectRaw('COUNT(DISTINCT asana_id) AS total')
                ->whereIn('asana_id', $ids)->groupBy('category_id')->pluck('total', 'category_id');
            $groups[$dimension] = $dictionary->where('dimension', $dimension)->groupBy('system_key')
                ->map(fn ($values) => [
                    ...$values->first()->only(['id', 'name', 'dimension', 'system_key', 'sort_order', 'revision']),
                    'count' => $values->sum(fn ($value) => (int) ($counts[$value->id] ?? 0)),
                ])->values()->all();
        }

        return $groups;
    }
}
