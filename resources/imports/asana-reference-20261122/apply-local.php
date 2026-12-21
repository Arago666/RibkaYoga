<?php

use App\Models\User;
use App\Modules\Access\PublicApi\WorkspaceContext;
use App\Modules\Catalog\Http\AsanaController;
use App\Modules\Catalog\Models\Asana;
use App\Modules\Catalog\Services\DrawingSource;
use App\Modules\Collections\PublicApi\CollectionMembership;
use App\Modules\Media\PublicApi\AssetStore;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

$project = dirname(__DIR__, 3);
$local = $project.'/.runtime/asana-reference-rework';
$database = realpath($local.'/catalog.sqlite');
if (PHP_SAPI !== 'cli' || ! $database || getenv('APP_ENV') !== 'local'
    || getenv('DB_CONNECTION') !== 'sqlite' || realpath((string) getenv('DB_DATABASE')) !== $database
    || getenv('LARAVEL_STORAGE_PATH') !== $local.'/storage') {
    throw new RuntimeException('Set the environment explicitly to the isolated local catalog and storage.');
}

require $project.'/vendor/autoload.php';
$app = require $project.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (DB::getDriverName() !== 'sqlite' || realpath(DB::connection()->getDatabaseName()) !== $database
    || $app->storagePath() !== $local.'/storage') {
    throw new RuntimeException('The application did not select the isolated database and storage.');
}

$workspaceId = Asana::query()->distinct()->pluck('workspace_id')->sole();
$ownerId = DB::table('workspace_members')->where('workspace_id', $workspaceId)->where('role', 'owner')->sole()->user_id;
$owner = User::findOrFail($ownerId);
Auth::setUser($owner);
if (app(WorkspaceContext::class)->id() !== $workspaceId) {
    throw new RuntimeException('The catalog owner does not resolve to the expected workspace.');
}

$artwork = $local.'/artwork';
$records = json_decode(file_get_contents($artwork.'/manifest.json'), true, flags: JSON_THROW_ON_ERROR);
$cards = Asana::query()->where('workspace_id', $workspaceId)->get()->keyBy('id');
$ids = array_column($records, 'id');
if (count($ids) !== $cards->count() || count($ids) !== count(array_unique($ids))) {
    throw new RuntimeException('The manifest must cover the local catalog exactly once.');
}

$sources = app(DrawingSource::class);
$memberships = app(CollectionMembership::class)->collectionIdsForAsanas($ids);
foreach ($records as $record) {
    $id = $record['id'];
    $card = $cards->get($id);
    if (! $card || $card->revision !== $record['expected_revision'] || $card->current_image_asset_id !== $record['expected_asset']) {
        throw new RuntimeException('Catalog changed since artwork preparation: '.$id);
    }
    if (empty($memberships[$id])) {
        throw new RuntimeException('The card has no active collection: '.$id);
    }
    $dimensions = getimagesize($artwork.'/'.$id.'.png');
    if (! $dimensions || $dimensions['mime'] !== 'image/png' || $dimensions[0] !== 1024 || $dimensions[1] !== 1024
        || ! $sources->validate(file_get_contents($artwork.'/'.$id.'.json'))) {
        throw new RuntimeException('Invalid artwork or drawing source: '.$id);
    }
}

$controller = app(AsanaController::class);
$assets = app(AssetStore::class);
$replacements = [];
try {
    DB::transaction(function () use ($records, $artwork, $controller, $owner, &$replacements) {
        foreach ($records as $record) {
            $id = $record['id'];
            $request = Request::create('/api/asanas/'.$id, 'PATCH', [
                ...$record['fields'],
                'expected_revision' => $record['expected_revision'],
                'drawing_source' => file_get_contents($artwork.'/'.$id.'.json'),
            ], [], [
                'image' => new UploadedFile($artwork.'/'.$id.'.png', 'asana-'.$id.'.png', 'image/png', UPLOAD_ERR_OK, true),
            ]);
            $request->setUserResolver(fn () => $owner);
            $controller->update($request, $id);
            $replacements[$id] = Asana::query()->findOrFail($id)->current_image_asset_id;
        }
    });
} catch (Throwable $error) {
    foreach ($replacements as $assetId) {
        $assets->discardUnattached($assetId);
    }
    throw $error;
}

file_put_contents($local.'/applied-catalog.json', json_encode($replacements, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL);
echo 'Updated '.count($replacements).' catalog drawings in the local copy.'.PHP_EOL;
