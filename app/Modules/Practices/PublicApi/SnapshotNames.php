<?php

namespace App\Modules\Practices\PublicApi;

use App\Modules\Access\PublicApi\WorkspaceContext;
use Illuminate\Support\Facades\DB;

class SnapshotNames
{
    public function __construct(private WorkspaceContext $workspace) {}

    /** Titles a user can see in the editor even after the linked catalog card is renamed. */
    public function inCurrentWorkspace(): iterable
    {
        return DB::table('practice_card_snapshots')->where('workspace_id', $this->workspace->id())
            ->whereNotNull('source_asana_id')->select(['source_asana_id', 'name'])->distinct()->cursor();
    }
}
