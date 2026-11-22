<?php

namespace App\Modules\Media\PublicApi;

use Illuminate\Http\UploadedFile;

interface AssetStore
{
    public function store(UploadedFile $file): array;

    public function storeCatalogImage(UploadedFile $file, string $workspaceId): array;

    public function get(string $id): array;

    /** @return array<string, array> */
    public function getMany(array $ids): array;

    public function workspaceId(string $id): string;

    /** An authorized original, encoded for portable JSON jobs. */
    public function originalData(string $id): array;

    /** Authorizes a concrete practice and asset, including a granted viewer. */
    public function forDocument(string $id, string $documentId): array;

    /** Authorizes a private analysis and its pinned source image. */
    public function forReview(string $id, string $reviewId): array;

    public function discardUnattached(string $id): void;
}
