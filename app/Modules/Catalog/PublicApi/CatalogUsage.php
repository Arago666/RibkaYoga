<?php

namespace App\Modules\Catalog\PublicApi;

use App\Modules\Access\PublicApi\CatalogWorkspace;
use App\Modules\Catalog\Models\Asana;
use Illuminate\Support\Facades\DB;

class CatalogUsage
{
    public function __construct(private CatalogWorkspace $workspace) {}

    public function ownActiveCards(): int
    {
        $workspaceId = $this->workspace->privateWorkspaceId();

        return in_array($workspaceId, $this->workspace->personalIds(), true)
            ? Asana::countedForQuota($workspaceId)->count()
            : 0;
    }

    /** Call only after successful insertion, inside the caller's transaction. */
    public function record(array $asanaIds): void
    {
        $ids = Asana::whereIn('workspace_id', $this->workspace->ids())->whereNull('archived_at')->whereIn('id', $asanaIds)->pluck('id');
        foreach ($ids as $id) {
            DB::table('catalog_asana_preferences')->upsert([
                ['workspace_id' => $this->workspace->privateWorkspaceId(), 'user_id' => $this->workspace->userId(), 'asana_id' => $id, 'favorite' => false, 'last_used_at' => now()],
            ], ['workspace_id', 'user_id', 'asana_id'], ['last_used_at']);
        }
    }
}
