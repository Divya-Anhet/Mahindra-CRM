<?php

namespace App\Http\Controllers\Master;

use App\Http\Controllers\Controller;
use App\Http\Requests\AppSettingsRequest;
use App\Http\Resources\AppSettingResource;
use App\Models\AppSetting;
use App\Models\AuditLog;
use App\Services\TemplateRegistry;
use App\Support\UdoLanguage;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AppSettingsController extends Controller
{
    public function show(Request $request)
    {
        $settings = AppSetting::singleton()->load('updatedBy:id,name');

        return $request->routeIs('api.*')
            ? new AppSettingResource($settings)
            : view('master.settings.show', ['settings' => $settings]);
    }

    public function showMessageTemplates(): View
    {
        return view('master.settings.message-templates', [
            'templateMap' => AppSetting::singleton()->template_map ?? [],
            'logicalTemplates' => TemplateRegistry::logicalNames(),
            'languages' => UdoLanguage::NAMES,
        ]);
    }

    public function update(AppSettingsRequest $request)
    {
        $validated = $request->validated();

        $settings = DB::transaction(function () use ($request, $validated): AppSetting {
            $settings = AppSetting::lockForUpdate()->firstOrCreate(['id' => AppSetting::ID]);
            $fields = ['whatsapp_waba_ids', 'template_map', 'bonus_test_drive_amount', 'bonus_purchase_amount', 'retention_days', 'vehicle_brands'];
            $before = $settings->only($fields);
            $settings->fill($validated)->fill(['updated_by' => $request->user()->id])->save();

            AuditLog::record(
                actor: $request->user(),
                record: $settings,
                before: $before,
                after: $settings->only($fields),
                action: 'app_settings.updated',
            );

            return $settings->refresh();
        }, 3);

        return $request->routeIs('api.*')
            ? new AppSettingResource($settings)
            : redirect()->route('admin.settings.show')->with('success', 'Workspace settings updated.');
    }
}
