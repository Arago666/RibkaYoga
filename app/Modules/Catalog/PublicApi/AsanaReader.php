<?php

namespace App\Modules\Catalog\PublicApi;

interface AsanaReader
{
    /** Returns selectable cards keyed by ID; inaccessible or missing IDs are rejected. */
    public function findMany(array $ids, bool $includeArchived = false, ?string $workspaceId = null): array;

    /** Returns readable source cards for existing practice snapshots, including retired copies. */
    public function findAvailableForHistory(array $ids): array;

    /** Returns the IDs of exact active name matches in this workspace, keyed by the requested names. */
    public function activeIdsByName(array $names): array;
}
