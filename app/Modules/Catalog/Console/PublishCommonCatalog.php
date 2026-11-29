<?php

namespace App\Modules\Catalog\Console;

use App\Models\User;
use App\Modules\Access\PublicApi\CatalogWorkspace;
use App\Modules\Catalog\Http\AsanaController;
use App\Modules\Catalog\Models\Asana;
use App\Modules\Catalog\Services\DrawingSource;
use App\Modules\Collections\PublicApi\CollectionMembership;
use App\Modules\Media\PublicApi\AssetStore;
use App\Modules\Practices\PublicApi\NativeImages;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class PublishCommonCatalog extends Command
{
    protected $signature = 'ribka:publish-common-catalog-20261129
        {--apply : Обновить существующие карточки общего каталога}
        {--verify : Сверить опубликованный каталог с пакетом}';

    protected $description = 'Проверить или опубликовать 353 утверждённых рисунка общего каталога от 29 ноября 2026';

    public function handle(
        CatalogWorkspace $catalog,
        AssetStore $assets,
        CollectionMembership $collections,
        NativeImages $native,
        DrawingSource $sources,
        AsanaController $controller,
    ): int {
        $apply = $this->option('apply');
        $verify = $this->option('verify');
        if ($apply && ($verify || (app()->isProduction() && ! app()->isDownForMaintenance()))) {
            $this->error('Для применения на сервере включите режим обслуживания. Проверка выполняется отдельной командой.');

            return self::FAILURE;
        }

        $guard = Auth::guard();
        $previousUser = $guard->user();
        $newAssets = [];
        try {
            $configuration = DB::table('access_common_catalog')->where('id', 1)->first();
            if (! $configuration) {
                throw new RuntimeException('Общий каталог ещё не настроен.');
            }
            $workspaceId = $configuration->workspace_id;
            $manager = User::findOrFail($configuration->manager_user_id);
            $guard->setUser($manager);
            if (! $catalog->isAdmin() || $catalog->commonId() !== $workspaceId) {
                throw new RuntimeException('Требуется действующий администратор общего каталога.');
            }
            $pack = $this->readPack($sources);
            $operation = function () use ($workspaceId, $pack, $manager, $apply, $verify, $assets, $collections, $native, $controller, &$newAssets) {
                if ($apply) {
                    $collections->lockWorkspace($workspaceId);
                }
                $query = Asana::query()->where('workspace_id', $workspaceId)
                    ->whereIn('import_key', array_keys($pack))->where('superseded_starter', false)
                    ->whereNull('archived_at')->orderBy('id');
                $cards = ($apply ? $query->lockForUpdate() : $query)->get()->keyBy('import_key');
                $memberships = $collections->collectionIdsForAsanas($cards->modelKeys(), $workspaceId);
                $pending = [];
                foreach ($pack as $key => $item) {
                    $card = $cards->get($key);
                    if (! $card || empty($memberships[$card->id])) {
                        throw new RuntimeException('Карточка отсутствует в активной подборке общего каталога: '.$key);
                    }
                    $checksum = $this->imageHash($assets, $card);
                    if (hash_equals($item['png_sha256'], $checksum)) {
                        if (! $this->matchesRelease($card, $item, $native)) {
                            throw new RuntimeException('Опубликованный рисунок отличается по исходнику или сведениям: '.$key);
                        }

                        continue;
                    }
                    if ($card->name !== $item['old_name'] || $card->revision !== $item['old_revision']
                        || ! hash_equals($item['old_sha256'], $checksum)) {
                        throw new RuntimeException('Карточка изменилась после сверки. Публикация прервана: '.$key);
                    }
                    $pending[$key] = $item;
                }
                if ($verify && $pending) {
                    throw new RuntimeException('Ожидают публикации: '.count($pending).' из '.count($pack).' карточек.');
                }
                if ($apply) {
                    foreach ($pending as $key => $item) {
                        $card = $cards->get($key);
                        $request = Request::create('/api/asanas/'.$card->id, 'PATCH', [
                            ...$item['fields'], 'expected_revision' => $card->revision, 'drawing_source' => $item['source_json'],
                        ], [], ['image' => new UploadedFile($item['png'], basename($item['png']), 'image/png', UPLOAD_ERR_OK, true)]);
                        $request->setUserResolver(fn () => $manager);
                        try {
                            $controller->update($request, $card->id);
                        } finally {
                            $saved = $card->fresh();
                            if ($saved && $saved->current_image_asset_id !== $card->current_image_asset_id) {
                                $newAssets[] = $saved->current_image_asset_id;
                            }
                        }
                        if (! $saved || $saved->revision !== $card->revision + 1
                            || $saved->current_image_asset_id === $card->current_image_asset_id
                            || ! hash_equals($item['png_sha256'], $this->imageHash($assets, $saved))
                            || ! $this->matchesRelease($saved, $item, $native)) {
                            throw new RuntimeException('Сохранённая карточка не совпала с пакетом: '.$key);
                        }
                    }
                }

                return count($pending);
            };
            $pending = $apply ? DB::transaction($operation) : $operation();
            $this->line(json_encode([
                'cards' => count($pack),
                'pending' => $apply ? 0 : $pending,
                'updated' => $apply ? $pending : 0,
                'already_current' => count($pack) - $pending,
            ], JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (Throwable $error) {
            foreach ($newAssets as $assetId) {
                $assets->discardUnattached($assetId);
            }
            $this->error($error->getMessage());

            return self::FAILURE;
        } finally {
            if ($previousUser) {
                $guard->setUser($previousUser);
            } else {
                $guard->forgetUser();
            }
        }
    }

    private function readPack(DrawingSource $sources): array
    {
        $folder = resource_path('imports/common-catalog-20261129');
        $manifest = json_decode(file_get_contents($folder.'/manifest.json'), true, flags: JSON_THROW_ON_ERROR);
        if ($manifest['format'] !== 'ribka-common-artwork-v1' || count($manifest['items']) !== 353
            || count(array_unique(array_column($manifest['items'], 'file'))) !== 353
            || count(array_unique(array_column($manifest['items'], 'import_key'))) !== 353) {
            throw new RuntimeException('Неверный манифест общего каталога.');
        }

        $pack = [];
        foreach ($manifest['items'] as $item) {
            $key = $item['import_key'];
            if (! preg_match('/^[0-9]{4}$/D', $item['file']) || ! isset($item['fields']['name'])
                || array_diff(array_keys($item['fields']), ['name', 'information_description', 'aliases'])) {
                throw new RuntimeException('Неверная запись манифеста: '.$key);
            }
            $stem = $folder.'/artwork/'.$item['file'];
            $png = $stem.'.png';
            $source = file_get_contents($stem.'.json');
            $size = is_readable($png) ? getimagesize($png) : false;
            if (! $size || $size[0] !== 1024 || $size[1] !== 1024 || $size['mime'] !== 'image/png'
                || ! hash_equals($item['png_sha256'], hash_file('sha256', $png))
                || ! is_string($source) || ! hash_equals($item['source_sha256'], hash('sha256', $source))) {
                throw new RuntimeException('Файлы рисунка не совпали с манифестом: '.$key);
            }
            $pack[$key] = [...$item, 'png' => $png, 'source_json' => $source, 'drawing' => $sources->validate($source)];
        }

        return $pack;
    }

    private function imageHash(AssetStore $assets, Asana $card): string
    {
        $assetId = $card->current_image_asset_id;
        if ($assets->workspaceId($assetId) !== $card->workspace_id) {
            throw new RuntimeException('Рисунок принадлежит другому пространству: '.$card->import_key);
        }
        $data = $assets->originalData($assetId)['data_url'];
        $bytes = base64_decode(explode(',', $data, 2)[1] ?? '', true);
        if (! $bytes) {
            throw new RuntimeException('Не удалось прочитать рисунок: '.$card->import_key);
        }

        return hash('sha256', $bytes);
    }

    private function matchesRelease(Asana $card, array $item, NativeImages $native): bool
    {
        foreach ($item['fields'] as $field => $expected) {
            $actual = $field === 'aliases' ? $card->aliases()->orderBy('id')->pluck('name')->all() : $card->{$field};
            if ($actual !== $expected) {
                return false;
            }
        }

        return $card->drawing_source == $item['drawing'] && $native->source($card->current_image_asset_id) == $item['drawing'];
    }
}
