<?php

namespace App\Modules\Catalog\Http;

use App\Modules\Access\PublicApi\CatalogWorkspace;
use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Services\Facets;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CategoryController
{
    public function __construct(private CatalogWorkspace $workspace) {}

    public function index(Request $request): JsonResponse
    {
        $ids = $this->workspace->ids($this->workspace->library());
        $exact = $request->query('workspace_id');
        if ($exact !== null) {
            abort_unless(in_array($exact, $ids, true), 404);
            $ids = [$exact];
        }
        foreach ($ids as $id) {
            app(Facets::class)->ensure($id);
        }
        $facets = Category::whereIn('workspace_id', $ids)->whereNotNull('system_key')->orderBy('sort_order')->orderBy('id')->get()
            ->unique('system_key')->groupBy('dimension')->map(fn ($values) => $values->values());

        return response()->json(['facets' => $facets, 'data' => Category::whereIn('workspace_id', $ids)
            ->whereNull('dimension')->orderBy('name')->orderBy('id')->get()->map->only(['id', 'name', 'revision', 'workspace_id'])]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validate($request, false);
        $id = $request->query('workspace_id') ?? $this->workspace->id($this->workspace->library() === 'common' ? 'common' : 'personal');
        abort_unless(is_string($id) && in_array($id, $this->workspace->ids(), true), 404);
        $this->workspace->assertWritable($id);
        $category = DB::transaction(function () use ($data, $id) {
            unset($data['expected_revision']);

            return Category::create([...$data, 'workspace_id' => $id, 'parent_id' => null, 'revision' => 1]);
        }, 3);

        return response()->json(['data' => $category->only(['id', 'name', 'revision', 'workspace_id'])], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $data = $this->validate($request, true);
        $category = DB::transaction(function () use ($data, $id) {
            $category = Category::whereIn('workspace_id', $this->workspace->ids())->lockForUpdate()->findOrFail($id);
            $this->workspace->assertWritable($category->workspace_id);
            abort_if($category->system_key !== null, 422, 'Системные признаки нельзя изменять или удалять как личную категорию.');
            $this->checkRevision($category, $data['expected_revision']);
            unset($data['expected_revision']);
            $category->fill([...$data, 'parent_id' => null, 'revision' => $category->revision + 1])->save();

            return $category;
        }, 3);

        return response()->json(['data' => $category->only(['id', 'name', 'revision', 'workspace_id'])]);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['expected_revision' => ['required', 'integer', 'min:1']]);
        DB::transaction(function () use ($id, $data) {
            $category = Category::whereIn('workspace_id', $this->workspace->ids())->lockForUpdate()->findOrFail($id);
            $this->workspace->assertWritable($category->workspace_id);
            abort_if($category->system_key !== null, 422, 'Системные признаки нельзя изменять или удалять как личную категорию.');
            $this->checkRevision($category, $data['expected_revision']);
            if (DB::table('catalog_asana_category')->where('category_id', $id)->exists()) {
                throw ValidationException::withMessages(['category' => 'Сначала снимите эту категорию с асан.']);
            }
            $category->delete();
        }, 3);

        return response()->json(['message' => 'Категория удалена.']);
    }

    private function validate(Request $request, bool $update): array
    {
        if ($request->filled('parent_id')) {
            throw ValidationException::withMessages(['parent_id' => 'Подкатегории больше не поддерживаются. Используйте обычную категорию.']);
        }

        return $request->validate([
            'name' => [$update ? 'sometimes' : 'required', 'required', 'string', 'max:100'],
            'expected_revision' => [$update ? 'required' : 'sometimes', 'integer', 'min:1'],
        ]);
    }

    private function checkRevision(Category $category, int $revision): void
    {
        abort_unless($category->revision === $revision, 409, 'Категория уже изменена. Обновите список.');
    }
}
