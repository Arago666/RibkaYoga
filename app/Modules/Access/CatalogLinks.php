<?php

namespace App\Modules\Access;

use App\Models\User;
use App\Modules\Access\Models\TelegramIdentity;
use App\Modules\Access\Models\Workspace;
use App\Modules\Access\Models\WorkspaceMember;
use App\Modules\Access\PublicApi\WorkspaceContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CatalogLinks
{
    public function __construct(private WorkspaceContext $workspace) {}

    public function describe(User $user, bool $miniApp): array
    {
        $context = $this->workspace->details();
        $mode = $context['role'] === 'owner' ? $this->mode($user, $miniApp) : null;
        $link = $mode ? $this->ownLink($user->id, $context['id'])->first() : null;
        if (! $link) {
            return ['mode' => $mode, 'link' => null];
        }

        return [
            'mode' => $mode,
            'link' => [
                'id' => $link->id,
                'partner' => $mode === 'telegram'
                    ? Workspace::whereKey($link->source_workspace_id)->value('name')
                    : User::whereKey($link->recipient_user_id)->value('name'),
            ],
        ];
    }

    public function issue(User $user, bool $miniApp): string
    {
        $recipient = $this->workspace->details();
        abort_unless($recipient['role'] === 'owner' && $this->mode($user, $miniApp) === 'telegram', 403);

        return DB::transaction(function () use ($user, $recipient) {
            $this->lockWorkspaces([$recipient['id']]);
            $this->ensureOwner($user->id, $recipient['id']);
            $this->ensureAvailable([$recipient['id']]);

            $code = Str::random(24);
            DB::table('access_catalog_link_codes')->updateOrInsert(['recipient_user_id' => $user->id], [
                'recipient_workspace_id' => $recipient['id'],
                'code_hash' => hash('sha256', $code),
                'expires_at' => now()->addMinutes(10),
            ]);

            return $code;
        });
    }

    public function redeem(User $owner, string $code, bool $miniApp): void
    {
        $source = $this->workspace->details();
        abort_unless($source['role'] === 'owner' && $this->mode($owner, $miniApp) === 'website', 403);
        $hash = hash('sha256', $code);
        $codes = DB::table('access_catalog_link_codes')->where('code_hash', $hash)->where('expires_at', '>', now());
        $pending = (clone $codes)->first();
        abort_unless($pending, 422, 'Получите новый код в Mini App.');
        abort_if($source['id'] === $pending->recipient_workspace_id, 422, 'Откройте на сайте другой кабинет.');

        DB::transaction(function () use ($owner, $source, $pending, $hash) {
            $workspaces = [$source['id'], $pending->recipient_workspace_id];
            $this->lockWorkspaces($workspaces);
            $codes = DB::table('access_catalog_link_codes')->where('recipient_user_id', $pending->recipient_user_id)
                ->where('recipient_workspace_id', $pending->recipient_workspace_id)->where('code_hash', $hash);
            $current = (clone $codes)->where('expires_at', '>', now())->lockForUpdate()->first();
            abort_unless($current, 422, 'Получите новый код в Mini App.');

            $recipient = User::findOrFail($current->recipient_user_id);
            abort_unless($this->mode($recipient, true) === 'telegram', 403);
            $this->ensureOwner($owner->id, $source['id']);
            $this->ensureOwner($recipient->id, $current->recipient_workspace_id);
            $this->ensureAvailable($workspaces);

            DB::table('access_catalog_links')->insert([
                'source_workspace_id' => $source['id'],
                'source_owner_id' => $owner->id,
                'recipient_workspace_id' => $current->recipient_workspace_id,
                'recipient_user_id' => $recipient->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $codes->delete();
        });
    }

    public function revoke(User $user, int $id): void
    {
        $context = $this->workspace->details();
        abort_unless($context['role'] === 'owner', 403);
        $removed = $this->ownLink($user->id, $context['id'])->where('id', $id)->delete();
        abort_unless($removed, 404, 'Подключение уже отключено.');
    }

    private function mode(User $user, bool $miniApp): ?string
    {
        if (! $miniApp && $user->password_login_enabled) {
            return 'website';
        }

        if ($miniApp && ! $user->password_login_enabled && TelegramIdentity::where('user_id', $user->id)
            ->where('bot_id', config('services.telegram.bot_id'))->exists()) {
            return 'telegram';
        }

        return null;
    }

    private function ownLink(int $userId, string $workspaceId): Builder
    {
        return DB::table('access_catalog_links')->where(function (Builder $query) use ($userId, $workspaceId) {
            $query->where(fn (Builder $side) => $side->where('recipient_user_id', $userId)->where('recipient_workspace_id', $workspaceId))
                ->orWhere(fn (Builder $side) => $side->where('source_owner_id', $userId)->where('source_workspace_id', $workspaceId));
        });
    }

    private function lockWorkspaces(array $ids): void
    {
        $workspaces = Workspace::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get(['id']);
        abort_unless($workspaces->count() === count($ids), 404);
    }

    private function ensureOwner(int $userId, string $workspaceId): void
    {
        $member = WorkspaceMember::where('user_id', $userId)->where('workspace_id', $workspaceId)
            ->where('role', 'owner')->sharedLock()->first(['id']);
        abort_unless($member, 403);
    }

    private function ensureAvailable(array $ids): void
    {
        $paired = DB::table('access_catalog_links')->whereIn('source_workspace_id', $ids)
            ->orWhereIn('recipient_workspace_id', $ids)->exists();
        abort_if($paired, 409, 'Сначала отключите текущее подключение каталога.');
    }
}
