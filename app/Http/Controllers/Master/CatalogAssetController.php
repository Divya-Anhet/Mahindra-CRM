<?php

namespace App\Http\Controllers\Master;

use App\Http\Controllers\Controller;
use App\Http\Requests\CatalogAssetRequest;
use App\Http\Resources\CatalogAssetResource;
use App\Models\AuditLog;
use App\Models\CatalogAsset;
use App\Models\VehicleModel;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class CatalogAssetController extends Controller
{
    public function store(CatalogAssetRequest $request, VehicleModel $model)
    {
        $file = $request->file('file');
        $disk = (string) config('udo.catalog_disk', 'local');
        $extension = $file->getClientOriginalExtension() ?: ($request->validated('file_type') === 'pdf' ? 'pdf' : 'png');
        $storageKey = "catalog-assets/{$model->id}/".Str::ulid().'.'.strtolower($extension);

        Storage::disk($disk)->putFileAs(
            dirname($storageKey),
            $file,
            basename($storageKey),
        );

        $asset = DB::transaction(function () use ($request, $model, $file, $storageKey): CatalogAsset {
            $asset = CatalogAsset::create([
                'model_id' => $model->id,
                'file_type' => $request->validated('file_type'),
                'storage_key' => $storageKey,
                'language' => $request->validated('language'),
                'version' => $request->validated('version'),
                'approved' => true,
                'approved_by' => $request->user()->id,
                'approved_at' => CarbonImmutable::now('UTC'),
                'original_name' => $file->getClientOriginalName(),
                'mime' => $file->getMimeType() ?? $file->getClientMimeType(),
                'size' => (int) $file->getSize(),
            ]);

            AuditLog::record(
                actor: $request->user(),
                record: $asset,
                before: null,
                after: [
                    'model_id' => $asset->model_id,
                    'file_type' => $asset->file_type,
                    'language' => $asset->language,
                    'version' => $asset->version,
                    'approved' => true,
                ],
                action: 'catalog_asset.uploaded',
            );

            return $asset;
        }, 3);

        return $request->routeIs('api.*')
            ? (new CatalogAssetResource($asset))->response()->setStatusCode(201)
            : redirect()->route('admin.models.index')->with('success', 'Catalog asset uploaded.');
    }

    public function update(Request $request, CatalogAsset $asset)
    {
        $validated = $request->validate([
            'approved' => ['required', 'boolean'],
        ]);

        $approved = (bool) $validated['approved'];

        $updated = DB::transaction(function () use ($request, $asset, $approved): CatalogAsset {
            $locked = CatalogAsset::lockForUpdate()->findOrFail($asset->id);
            $before = ['approved' => $locked->approved, 'approved_by' => $locked->approved_by];

            $locked->approved = $approved;
            if ($approved) {
                $locked->approved_by = $request->user()->id;
                $locked->approved_at = CarbonImmutable::now('UTC');
            } else {
                $locked->approved_by = null;
                $locked->approved_at = null;
            }
            $locked->save();

            AuditLog::record(
                actor: $request->user(),
                record: $locked,
                before: $before,
                after: ['approved' => $locked->approved, 'approved_by' => $locked->approved_by],
                action: 'catalog_asset.approval',
            );

            return $locked->refresh();
        }, 3);

        return $request->routeIs('api.*')
            ? new CatalogAssetResource($updated)
            : redirect()->route('admin.models.index')->with('success', $approved ? 'Catalog asset approved.' : 'Catalog asset unapproved.');
    }

    public function preview(CatalogAsset $asset)
    {
        $disk = (string) config('udo.catalog_disk', 'local');
        abort_unless(Storage::disk($disk)->exists($asset->storage_key), 404);

        $safeName = str_replace(['"', "\r", "\n"], '', $asset->original_name ?: basename($asset->storage_key));

        return Storage::disk($disk)->response(
            $asset->storage_key,
            $safeName,
            [
                'Content-Type' => $asset->mime ?: 'application/octet-stream',
                'Content-Disposition' => 'inline; filename="'.$safeName.'"',
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
    }

    public function destroy(Request $request, CatalogAsset $asset)
    {
        $disk = (string) config('udo.catalog_disk', 'local');
        $storageKey = null;

        DB::transaction(function () use ($request, $asset, &$storageKey): void {
            $locked = CatalogAsset::lockForUpdate()->findOrFail($asset->id);
            $storageKey = $locked->storage_key;

            AuditLog::record(
                actor: $request->user(),
                record: $locked,
                before: [
                    'model_id' => $locked->model_id,
                    'file_type' => $locked->file_type,
                    'language' => $locked->language,
                    'version' => $locked->version,
                    'approved' => $locked->approved,
                ],
                after: ['deleted' => true],
                action: 'catalog_asset.deleted',
            );

            $locked->delete();
        }, 3);

        if ($storageKey !== null && Storage::disk($disk)->exists($storageKey)) {
            Storage::disk($disk)->delete($storageKey);
        }

        return $request->routeIs('api.*')
            ? response()->noContent()
            : redirect()->route('admin.models.index')->with('success', 'Catalog asset deleted.');
    }
}
