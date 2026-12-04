<?php

namespace App\Http\Controllers\Master;

use App\Http\Controllers\Controller;
use App\Http\Requests\AppSettingsRequest;
use App\Http\Resources\AppSettingResource;
use App\Models\AppSetting;
use App\Models\AuditLog;
use App\Services\TemplateRegistry;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AppSettingsController extends Controller
{
    public function show(Request $request)
    {
        $settings = AppSetting::singleton()->load('updatedBy:id,name');

        return $request->routeIs('api.*')
            ? new AppSettingResource($settings)
            : view('master.settings.show', [
                'settings' => $settings,
                'logicalTemplates' => TemplateRegistry::logicalNames(),
            ]);
    }

    public function update(AppSettingsRequest $request)
    {
        $validated = $request->validated();

        $settings = DB::transaction(function () use ($request, $validated): AppSetting {
            $settings = AppSetting::lockForUpdate()->firstOrCreate(['id' => AppSetting::ID]);
            $before = [
                'whatsapp_waba_ids' => $settings->whatsapp_waba_ids,
                'template_map' => $settings->template_map,
            ];

            if (array_key_exists('whatsapp_waba_ids', $validated)) {
                $settings->whatsapp_waba_ids = $validated['whatsapp_waba_ids'];
            }
            if (array_key_exists('template_map', $validated)) {
                $settings->template_map = $validated['template_map'];
            }
            $settings->updated_by = $request->user()->id;
            $settings->save();

            AuditLog::record(
                actor: $request->user(),
                record: $settings,
                before: $before,
                after: [
                    'whatsapp_waba_ids' => $settings->whatsapp_waba_ids,
                    'template_map' => $settings->template_map,
                ],
                action: 'app_settings.updated',
            );

            return $settings->refresh();
        }, 3);

        return $request->routeIs('api.*')
            ? new AppSettingResource($settings)
            : redirect()->route('admin.settings.show')->with('success', 'WhatsApp settings updated.');
    }
}
