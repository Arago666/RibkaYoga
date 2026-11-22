<?php

namespace App\Modules\Access\PublicApi;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/** Catalog membership never changes the workspace used for practices or account data. */
class CatalogWorkspace
{
    public function __construct(private WorkspaceContext $workspace) {}

    public function userId(): int
    {
        return $this->workspace->userId();
    }

    public function privateWorkspaceId(): string
    {
        return $this->workspace->id();
    }

    public function isAdmin(): bool
    {
        $user = Auth::user();

        return $user && ($user->is_admin || DB::table('access_common_catalog')->where('id', 1)
            ->where('manager_user_id', $user->id)->exists());
    }

    public function commonId(): ?string
    {
        return DB::table('access_common_catalog')->where('id', 1)->value('workspace_id');
    }

    public function personalId(): string
    {
        return $this->personalIds()[0] ?? abort(403, 'Личный каталог доступен владельцу.');
    }

    /** The web workspace is first so new personal cards from either login go there. */
    public function personalIds(): array
    {
        if (! $this->workspace->isOwner()) {
            return [];
        }
        $actual = $this->privateWorkspaceId();
        $user = $this->userId();
        $link = DB::table('access_catalog_links as link')
            ->join('workspace_members as website', function ($join) {
                $join->on('website.user_id', '=', 'link.source_owner_id')
                    ->on('website.workspace_id', '=', 'link.source_workspace_id')->where('website.role', 'owner');
            })
            ->join('workspace_members as telegram', function ($join) {
                $join->on('telegram.user_id', '=', 'link.recipient_user_id')
                    ->on('telegram.workspace_id', '=', 'link.recipient_workspace_id')->where('telegram.role', 'owner');
            })
            ->join('access_telegram_identities as identity', 'identity.user_id', '=', 'telegram.user_id')
            ->where('identity.bot_id', (string) config('services.telegram.bot_id'))
            ->where(function ($query) use ($actual, $user) {
                $query->where(fn ($owner) => $owner->where('link.source_owner_id', $user)->where('link.source_workspace_id', $actual))
                    ->orWhere(fn ($recipient) => $recipient->where('link.recipient_user_id', $user)->where('link.recipient_workspace_id', $actual));
            })
            ->first(['link.source_workspace_id', 'link.recipient_workspace_id']);

        return $link ? [$link->source_workspace_id, $link->recipient_workspace_id] : [$actual];
    }

    public function library(): string
    {
        return match (request()->query('library')) {
            'common' => 'common',
            'personal' => 'personal',
            default => 'all',
        };
    }

    public function ids(string $library = 'all'): array
    {
        if ($library === 'personal') {
            return $this->personalIds();
        }
        $common = $this->commonId();
        if ($library === 'common') {
            return $common ? [$common] : [];
        }

        $personal = $this->personalIds();

        return $common ? [$common, ...$personal] : $personal;
    }

    public function id(string $library = 'personal'): string
    {
        if ($library === 'common') {
            return $this->commonId() ?? abort(404, 'Общий каталог пока недоступен.');
        }

        return $this->personalId();
    }

    public function assertWritable(string $workspaceId): void
    {
        if ($workspaceId === $this->commonId()) {
            abort_unless($this->isAdmin(), 403, 'Общие асаны редактирует администратор.');

            return;
        }

        abort_unless(in_array($workspaceId, $this->personalIds(), true), 403);
    }
}
