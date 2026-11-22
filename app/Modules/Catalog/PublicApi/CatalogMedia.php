<?php

namespace App\Modules\Catalog\PublicApi;

use App\Modules\Access\PublicApi\CatalogWorkspace;
use App\Modules\Catalog\Models\Asana;

/** Grants access to files referenced by visible catalog rows, including historical catalog sources. */
class CatalogMedia
{
    public function __construct(private CatalogWorkspace $workspace) {}

    public function currentImageIds(array $assetIds): array
    {
        if (! $assetIds) {
            return [];
        }

        return Asana::whereIn('workspace_id', $this->workspace->ids())->whereIn('current_image_asset_id', $assetIds)
            ->distinct()->pluck('current_image_asset_id')->all();
    }
}
