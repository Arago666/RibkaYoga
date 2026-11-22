<?php

namespace App\Modules\Media\Services;

use App\Modules\Access\PublicApi\CatalogWorkspace;
use App\Modules\Access\PublicApi\WorkspaceContext;
use App\Modules\Catalog\PublicApi\CatalogMedia;
use App\Modules\Media\Models\Asset;
use App\Modules\Media\PublicApi\AssetStore;
use App\Modules\Practices\PublicApi\DocumentMediaAccess;
use App\Modules\Practices\PublicApi\ReviewMediaAccess;
use App\Modules\Sketchbook\PublicApi\SketchImages;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PrivateAssetStore implements AssetStore
{
    /** Only fresh assets made by this operation may be discarded. */
    private array $pending = [];

    public function __construct(private WorkspaceContext $workspace, private CatalogWorkspace $catalog) {}

    public function store(UploadedFile $file): array
    {
        return $this->storeIn($file, $this->workspace->id());
    }

    public function storeCatalogImage(UploadedFile $file, string $workspaceId): array
    {
        $this->catalog->assertWritable($workspaceId);

        return $this->storeIn($file, $workspaceId);
    }

    private function storeIn(UploadedFile $file, string $workspaceId): array
    {
        $maxBytes = (int) config('ribka.upload_max_kb', 10240) * 1024;
        if (! $file->isValid() || $file->getSize() > $maxBytes) {
            throw ValidationException::withMessages(['image' => 'Изображение должно быть не больше 10 МБ.']);
        }
        $contents = @file_get_contents($file->getRealPath());
        if (! is_string($contents) || $contents === '') {
            throw ValidationException::withMessages(['image' => 'Не удалось прочитать загруженный файл. Повторите загрузку.']);
        }
        $info = @getimagesizefromstring($contents);
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($contents);
        if (! $info || ! in_array($mime, ['image/png', 'image/jpeg', 'image/webp'], true) || $info['mime'] !== $mime) {
            throw ValidationException::withMessages(['image' => 'Поддерживаются только изображения PNG, JPEG и WebP.']);
        }
        if ((int) config('ribka.upload_max_pixels', 25000000) < $info[0] * $info[1]) {
            throw ValidationException::withMessages(['image' => 'Изображение превышает 25 мегапикселей.']);
        }
        $source = function_exists('imagecreatefromstring') ? @imagecreatefromstring($contents) : null;
        if (function_exists('imagecreatefromstring') && ! $source) {
            throw ValidationException::withMessages(['image' => 'Не удалось прочитать изображение.']);
        }
        $id = (string) Str::uuid();
        $extension = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'][$mime];
        $originalPath = 'media/'.$workspaceId.'/'.$id.'.'.$extension;
        $thumbnailPath = $source ? 'media/'.$workspaceId.'/'.$id.'-thumb.webp' : $originalPath;
        $thumbnail = $contents;
        if ($source) {
            $ratio = min(1, 360 / max($info[0], $info[1]));
            $thumb = imagecreatetruecolor(max(1, (int) round($info[0] * $ratio)), max(1, (int) round($info[1] * $ratio)));
            imagealphablending($thumb, false);
            imagesavealpha($thumb, true);
            imagefill($thumb, 0, 0, imagecolorallocatealpha($thumb, 255, 255, 255, 127));
            imagecopyresampled($thumb, $source, 0, 0, 0, 0, imagesx($thumb), imagesy($thumb), $info[0], $info[1]);
            ob_start();
            imagewebp($thumb, null, 85);
            $thumbnail = ob_get_clean();
            imagedestroy($thumb);
            imagedestroy($source);
        }
        if (! is_string($thumbnail) || $thumbnail === '') {
            throw ValidationException::withMessages(['image' => 'Не удалось создать миниатюру изображения.']);
        }
        $disk = Storage::disk('local');
        try {
            if (! $disk->put($originalPath, $contents) || ! $disk->put($thumbnailPath, $thumbnail)) {
                throw new \RuntimeException('Не удалось сохранить изображение.');
            }
            $asset = Asset::create([
                'id' => $id, 'workspace_id' => $workspaceId, 'uploaded_by' => $this->workspace->userId(),
                'disk' => 'local', 'original_path' => $originalPath, 'thumbnail_path' => $thumbnailPath,
                'mime' => $mime, 'bytes' => strlen($contents), 'width' => $info[0], 'height' => $info[1],
                'original_filename' => mb_substr(basename($file->getClientOriginalName()), 0, 255),
            ]);
            $this->pending[$id] = ['workspace_id' => $asset->workspace_id, 'user_id' => $this->workspace->userId(), 'disk' => $asset->disk, 'paths' => [$originalPath, $thumbnailPath]];

            return $this->data($asset);
        } catch (\Throwable $error) {
            $disk->delete([$originalPath, $thumbnailPath]);
            throw $error;
        }
    }

    public function get(string $id): array
    {
        return $this->data($this->find($id));
    }

    public function getMany(array $ids): array
    {
        foreach ($ids as $id) {
            abort_unless(is_string($id) && Str::isUuid($id), 404);
        }
        $ids = array_values(array_unique(array_map('strtolower', $ids)));
        $assets = $this->authorizedAssets($ids);

        return $assets->mapWithKeys(fn (Asset $asset) => [$asset->id => $this->data($asset)])->all();
    }

    public function workspaceId(string $id): string
    {
        return $this->find($id)->workspace_id;
    }

    public function discardUnattached(string $id): void
    {
        if (! isset($this->pending[$id])) {
            return;
        }
        $pending = $this->pending[$id];
        abort_unless($pending['user_id'] === $this->workspace->userId(), 404);
        $asset = Asset::where('workspace_id', $pending['workspace_id'])->find($id);
        try {
            // Restrictive foreign keys protect attached catalog and practice images.
            $asset?->delete();
        } catch (QueryException $error) {
            if (in_array((string) $error->getCode(), ['23503', '23000'], true)) {
                return;
            }
            throw $error;
        }
        // A rollback may already have removed the row, while its files still exist.
        Storage::disk($pending['disk'])->delete($pending['paths']);
        unset($this->pending[$id]);
    }

    public function originalData(string $id): array
    {
        $asset = $this->find($id);
        $contents = Storage::disk($asset->disk)->get($asset->original_path);

        return [...$this->data($asset), 'data_url' => 'data:'.$asset->mime.';base64,'.base64_encode($contents)];
    }

    public function forDocument(string $id, string $documentId): array
    {
        abort_unless(Str::isUuid($id) && Str::isUuid($documentId), 404);
        app(DocumentMediaAccess::class)->authorize($documentId, $id);
        $asset = Asset::findOrFail($id);
        $disk = Storage::disk($asset->disk);
        abort_unless($disk->exists($asset->original_path), 404);

        return ['path' => $disk->path($asset->original_path), 'mime' => $asset->mime];
    }

    public function forReview(string $id, string $reviewId): array
    {
        app(ReviewMediaAccess::class)->authorize($reviewId, $id);
        $asset = Asset::findOrFail(strtolower($id));
        $disk = Storage::disk($asset->disk);
        abort_unless($disk->exists($asset->original_path), 404);

        return ['path' => $disk->path($asset->original_path), 'mime' => $asset->mime];
    }

    public function find(string $id): Asset
    {
        abort_unless(Str::isUuid($id), 404);

        return $this->authorizedAssets([strtolower($id)])->first();
    }

    private function authorizedAssets(array $ids): Collection
    {
        app(SketchImages::class)->authorize($ids);
        $owned = Asset::where('workspace_id', $this->workspace->id())->whereIn('id', $ids);
        if (! $this->workspace->isOwner()) {
            $owned->where('uploaded_by', $this->workspace->userId());
        }
        $assets = $owned->get();
        $missing = array_values(array_diff($ids, $assets->modelKeys()));
        if ($missing) {
            $catalogImages = app(CatalogMedia::class)->currentImageIds($missing);
            $practiceImages = app(DocumentMediaAccess::class)->pinnedImageIds($missing);
            $accessible = Asset::where(function ($query) use ($catalogImages, $practiceImages) {
                $query->whereIn('id', $practiceImages)->orWhere(fn ($catalog) => $catalog
                    ->whereIn('id', $catalogImages)->whereIn('workspace_id', $this->catalog->ids()));
            })->get();
            $assets = $assets->merge($accessible);
        }
        abort_unless($assets->count() === count($ids), 404);

        return $assets;
    }

    private function data(Asset $asset): array
    {
        return [
            'id' => $asset->id, 'image_url' => '/media/'.$asset->id, 'thumbnail_url' => '/media/'.$asset->id.'?variant=thumbnail',
            'mime' => $asset->mime, 'width' => $asset->width, 'height' => $asset->height,
            'bytes' => $asset->bytes, 'original_filename' => $asset->original_filename,
        ];
    }
}
