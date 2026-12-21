<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Access\PublicApi\CatalogWorkspace;
use App\Modules\Catalog\Models\Asana;
use App\Modules\Catalog\Services\DrawingSource;
use App\Modules\Catalog\Services\Names;
use App\Modules\Collections\PublicApi\CollectionMembership;
use App\Modules\Media\PublicApi\AssetStore;
use App\Modules\Practices\PublicApi\NativeImages;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

umask(0077);
$project = realpath($argv[1] ?? '');
$path = realpath($argv[2] ?? '');
$apply = ($argv[3] ?? null) === '--apply';
if (PHP_SAPI !== 'cli' || ! $project || ! $path || count($argv) !== ($apply ? 4 : 3)) {
    fwrite(STDERR, "Usage: php scripts/deploy/apply-pravki.php PROJECT MANIFEST [--apply]\n");
    exit(2);
}
chdir($project);
require $project.'/vendor/autoload.php';
$app = require $project.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

function check(bool $valid, string $reason): void
{
    if (! $valid) {
        throw new RuntimeException($reason);
    }
}

function sameGeometry(array $first, array $second): bool
{
    foreach ([$first, $second] as $index => $drawing) {
        foreach ($drawing['elements'] as &$element) {
            unset($element['group_id']);
        }
        unset($element);
        $bare[$index] = $drawing;
    }

    return $bare[0] == $bare[1];
}

function originalPng(AssetStore $assets, string $id, string $expectedHash): string
{
    $image = $assets->originalData($id);
    $encoded = explode(',', $image['data_url'], 2)[1] ?? '';
    $bytes = base64_decode($encoded, true);
    check(is_string($bytes) && hash_equals($expectedHash, hash('sha256', $bytes)), "PNG content changed for asset {$id}.");
    $info = getimagesizefromstring($bytes);
    check($info && $info[0] === 1024 && $info[1] === 1024 && $info['mime'] === 'image/png', "Unexpected PNG type for asset {$id}.");

    return $bytes;
}

function cyclePlan(array $target): array
{
    $folder = DB::table('practice_program_folders')->where('id', $target['folder']['id'])->lockForUpdate()->first();
    check($folder && $folder->workspace_id === $target['workspace_id'] && $folder->archived_at === null
        && $folder->name === $target['folder']['name'] && (int) $folder->user_id === (int) $target['folder']['user_id'],
        'The cycle folder has changed.');
    check(DB::table('workspace_members')->where('workspace_id', $target['workspace_id'])->where('user_id', $folder->user_id)
        ->whereIn('role', ['owner', 'editor'])->exists(), 'The folder owner no longer has write access.');

    $positions = array_column($target['weeks'], 'position');
    $documentIds = array_column($target['weeks'], 'document_id');
    check($positions === range(0, 4) && count(array_unique($documentIds)) === 5, 'The planned cycle has an invalid week list.');
    $documents = DB::table('practice_documents')->whereIn('id', $documentIds)->orderBy('id')->lockForUpdate()->get();
    check($documents->count() === 5 && $documents->every(fn ($d) => $d->workspace_id === $target['workspace_id']
        && $d->kind === 'practice' && $d->archived_at === null), 'At least one original practice changed identity or status.');

    $existing = DB::table('practice_mesocycles')->where('id', $target['id'])->lockForUpdate()->first();
    $attached = DB::table('practice_mesocycle_weeks')->whereIn('document_id', $documentIds)->pluck('mesocycle_id')->unique();
    check($attached->every(fn ($id) => $id === $target['id']), 'An original practice is already assigned to another cycle.');
    if ($existing) {
        check($existing->workspace_id === $target['workspace_id'] && $existing->kind === 'cycle' && $existing->archived_at === null
            && $existing->title === $target['title'], 'The cycle identifier is already in use.');
        $weeks = DB::table('practice_mesocycle_weeks')->where('mesocycle_id', $target['id'])
            ->orderBy('position')->pluck('document_id')->all();
        check($weeks === $documentIds, 'The existing cycle has a different week list.');
    } else {
        check(! DB::table('practice_mesocycles')->where('workspace_id', $target['workspace_id'])->where('kind', 'cycle')
            ->where('title', $target['title'])->exists(), 'A cycle with the same title already exists.');
    }

    $folders = DB::table('practice_program_folder_cycles as linked')->join('practice_program_folders as folder', 'folder.id', '=', 'linked.folder_id')
        ->where('linked.cycle_id', $target['id'])->where('folder.workspace_id', $target['workspace_id'])
        ->where('folder.user_id', $folder->user_id)->whereNull('folder.archived_at')->pluck('folder.id');
    check($folders->every(fn ($id) => $id === $folder->id), 'The cycle is assigned to a different folder.');

    return ['create' => ! $existing, 'link' => $folders->isEmpty(), 'document_ids' => $documentIds];
}

function applyCycle(array $target, array $plan): void
{
    $folder = $target['folder'];
    if ($plan['create']) {
        $now = now();
        DB::table('practice_mesocycles')->insert([
            'id' => $target['id'], 'workspace_id' => $target['workspace_id'], 'title' => $target['title'],
            'cloud_asana_ids' => '[]', 'revision' => 1, 'created_by' => $folder['user_id'], 'updated_by' => $folder['user_id'],
            'created_at' => $now, 'updated_at' => $now, 'kind' => 'cycle',
        ]);
        DB::table('practice_mesocycle_weeks')->insert(array_map(fn ($week) => [
            ...$week, 'mesocycle_id' => $target['id'],
        ], $target['weeks']));
    }
    if ($plan['link']) {
        DB::table('practice_program_folder_cycles')->insert(['folder_id' => $folder['id'], 'cycle_id' => $target['id']]);
        DB::table('practice_program_folders')->where('id', $folder['id'])->increment('revision', 1, ['updated_at' => now()]);
    }
}

$freshAssets = [];
$assets = app(AssetStore::class);
try {
    check(! $apply || ! $app->isProduction() || $app->isDownForMaintenance(), 'Enable maintenance mode before writing to production.');
    $plan = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    check(($plan['version'] ?? null) === 1 && count($plan['cards']) === 353 && count($plan['snapshots']) === 376, 'Unexpected release manifest.');
    $configuration = DB::table('access_common_catalog')->where('id', 1)->sole();
    $workspaceId = $configuration->workspace_id;
    check($plan['workspace_id'] === $workspaceId, 'The package belongs to another common catalog.');
    $manager = User::findOrFail($configuration->manager_user_id);
    Auth::setUser($manager);
    check(app(CatalogWorkspace::class)->isAdmin(), 'The common catalog administrator is unavailable.');
    $validator = app(DrawingSource::class);
    $native = app(NativeImages::class);
    $collections = app(CollectionMembership::class);
    $result = DB::transaction(function () use ($plan, $workspaceId, $manager, $validator, $assets, $collections, $native, $apply, &$freshAssets) {
        if ($apply) {
            $collections->lockWorkspace($workspaceId);
        }
        $ids = array_column($plan['cards'], 'id');
        $cards = Asana::query()->where('workspace_id', $workspaceId)->whereIn('id', $ids)->with('aliases')
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        check($cards->count() === count($ids), 'A common catalog card is missing.');
        $cycle = cyclePlan($plan['cycle']);
        $snapshotUpdates = [];
        $snapshotIds = array_column($plan['snapshots'], 'id');
        $attached = DB::table('practice_cells as c')->join('practice_rows as r', 'r.id', '=', 'c.row_id')
            ->join('practice_blocks as b', 'b.id', '=', 'r.block_id')
            ->whereIn('b.document_id', $cycle['document_ids'])->whereIn('c.card_snapshot_id', $snapshotIds)
            ->distinct()->pluck('c.card_snapshot_id')->all();
        check(count($attached) === count($snapshotIds), 'An original practice now has different snapshots.');
        $snapshots = DB::table('practice_card_snapshots')->whereIn('id', $snapshotIds)->orderBy('id')
            ->lockForUpdate()->get()->keyBy('id');
        foreach ($plan['snapshots'] as $entry) {
            $snapshot = $snapshots->get($entry['id']);
            check($snapshot && $snapshot->workspace_id === $entry['workspace_id'] && $snapshot->image_asset_id === $entry['image_asset_id']
                && $cards->has($entry['new_source_asana_id']), 'A snapshot no longer matches the original practice.');
            if ($snapshot->source_asana_id === $entry['new_source_asana_id']) {
                continue;
            }
            check($snapshot->source_asana_id === $entry['source_asana_id'], 'A snapshot source has already been replaced.');
            $snapshotUpdates[] = $entry;
        }

        $work = [];
        $counts = ['card_updates' => 0, 'grouped_drawings' => 0, 'aliases_added' => 0, 'renames' => 0, 'archives' => 0, 'snapshot_links' => count($snapshotUpdates),
            'cycle_created' => (int) $cycle['create'], 'cycle_linked' => (int) $cycle['link']];
        foreach ($plan['cards'] as $entry) {
            $card = $cards[$entry['id']];
            check($card->import_key === $entry['import_key'] && ! $card->superseded_starter, "Unexpected catalog identity for {$card->id}.");
            $target = $validator->validate($entry['drawing_source']);
            $current = $validator->validate($card->drawing_source);
            check($target && $current && sameGeometry($current, $target) && $card->pose_source === null, "Drawing geometry changed for {$card->id}.");
            originalPng($assets, $card->current_image_asset_id, $entry['image_sha256']);
            $newDrawing = $current != $target;
            if ($newDrawing) {
                check(! array_filter($current['elements'], fn ($elem) => isset($elem['group_id'])), "Group assignment changed for {$card->id}.");
            } else {
                check($native->source($card->current_image_asset_id) == $target, "Pinned drawing source differs for {$card->id}.");
            }
            $labels = $card->only(['name', 'alternate_name']);
            $rename = $labels !== $entry['after'];
            check(! $rename || $labels === $entry['before'], "Title changed for {$card->id}.");
            $archived = $card->archived_at !== null;
            check(! $archived || $entry['archive'], "Archive status changed for {$card->id}.");
            $archive = ! $archived && $entry['archive'];
            $existingAliases = $card->aliases->pluck('normalized_name')->flip();
            $aliases = [];
            foreach ($entry['aliases_to_add'] as $alias) {
                $normalized = Names::normalize($alias);
                if (! $existingAliases->has($normalized)) {
                    $aliases[] = ['name' => $alias, 'normalized_name' => $normalized];
                    $existingAliases->put($normalized, true);
                }
            }
            if ($newDrawing || $rename || $archive || $aliases) {
                // Latest independent edits require an explicit review. Already applied rows are accepted.
                check(! $newDrawing || $card->revision === $entry['expected_revision'], "A newer revision exists for {$card->id}.");
                $work[] = [$card, $entry, $target, $newDrawing, $rename, $archive, $aliases];
                $counts['card_updates']++;
                $counts['grouped_drawings'] += (int) $newDrawing;
                $counts['aliases_added'] += count($aliases);
                $counts['renames'] += (int) $rename;
                $counts['archives'] += (int) $archive;
            }
        }

        if ($apply) {
            foreach ($work as [$card, $entry, $target, $newDrawing, $rename, $archive, $aliases]) {
                if ($newDrawing) {
                    $temp = tmpfile();
                    check(is_resource($temp), 'Cannot create a temporary image.');
                    try {
                        $bytes = originalPng($assets, $card->current_image_asset_id, $entry['image_sha256']);
                        check(fwrite($temp, $bytes) === strlen($bytes), 'Cannot stage original image bytes.');
                        $file = new UploadedFile(stream_get_meta_data($temp)['uri'], 'asana.png', 'image/png', UPLOAD_ERR_OK, true);
                        $asset = $assets->storeCatalogImage($file, $workspaceId);
                        $freshAssets[] = $asset['id'];
                    } finally {
                        fclose($temp);
                    }
                    $card->current_image_asset_id = $asset['id'];
                    $card->drawing_source = $target;
                }
                if ($rename) {
                    $card->fill($entry['after']);
                    $card->normalized_name = Names::normalize($card->name);
                }
                if ($archive) {
                    $card->archived_at = now();
                }
                if ($aliases) {
                    $card->aliases()->createMany($aliases);
                }
                if ($rename || $aliases) {
                    $card->normalized_search_text = Names::normalize(implode(' ', [
                        $card->name, $card->alternate_name, $card->sanskrit_cyrillic, $card->sanskrit_latin,
                        ...$card->aliases()->pluck('name')->all(),
                    ]));
                }
                $card->updated_by = $manager->id;
                $card->revision++;
                $card->save();
                if ($newDrawing) {
                    $native->remember($card->current_image_asset_id, $target);
                }
            }
            applyCycle($plan['cycle'], $cycle);
            foreach ($snapshotUpdates as $row) {
                DB::table('practice_card_snapshots')->where('id', $row['id'])->update(['source_asana_id' => $row['new_source_asana_id']]);
            }
        }

        return $counts;
    });
    echo json_encode(['applied' => $apply, ...$result], JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $error) {
    foreach ($freshAssets as $id) {
        $assets->discardUnattached($id);
    }
    // Never print raw SQL or connection details.
    fwrite(STDERR, ($error::class === RuntimeException::class ? $error->getMessage() : $error::class).PHP_EOL);
    exit(1);
}
