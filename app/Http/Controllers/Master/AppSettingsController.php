<?php

namespace App\Http\Controllers\Master;

use App\Http\Controllers\Controller;
use App\Http\Requests\AppSettingsRequest;
use App\Http\Resources\AppSettingResource;
use App\Models\AppSetting;
use App\Models\AuditLog;
use App\Services\MetaTemplateManager;
use App\Support\UdoLanguage;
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

    public function update(AppSettingsRequest $request, MetaTemplateManager $templates)
    {
        $validated = $request->validated();

        $beforeTemplateMap = [];
        $settings = DB::transaction(function () use ($request, $validated, &$beforeTemplateMap): AppSetting {
            $settings = AppSetting::lockForUpdate()->firstOrCreate(['id' => AppSetting::ID]);
            $beforeTemplateMap = is_array($settings->template_map) ? $settings->template_map : [];
            $fields = ['whatsapp_waba_ids', 'template_map', 'bonus_test_drive_amount', 'bonus_purchase_amount', 'retention_days', 'vehicle_brands', 'closing_message_ta'];
            $before = $settings->only($fields);
            $updates = $validated;
            if ($request->has('templates') && array_key_exists('template_map', $updates)) {
                $legacy = array_filter($settings->template_map ?? [], function (string $key): bool {
                    $locale = explode(':', $key, 2)[1] ?? null;

                    return $locale !== null && ! isset(UdoLanguage::SELECTABLE[$locale]);
                }, ARRAY_FILTER_USE_KEY);
                $updates['template_map'] = ($updates['template_map'] ?? []) + $legacy;
            }
            $settings->fill($updates)->fill(['updated_by' => $request->user()->id])->save();

            AuditLog::record(
                actor: $request->user(),
                record: $settings,
                before: $before,
                after: $settings->only($fields),
                action: 'app_settings.updated',
            );

            return $settings->refresh();
        }, 3);

        if (array_key_exists('template_map', $validated)) {
            $templates->forgetCaches();
            foreach ([...$beforeTemplateMap, ...(is_array($settings->template_map) ? $settings->template_map : [])] as $entry) {
                if (is_array($entry) && is_string($entry['name'] ?? null) && trim($entry['name']) !== '') {
                    $templates->forgetCaches(trim($entry['name']), trim((string) ($entry['language'] ?? 'en')) ?: 'en');
                }
            }
        }

        return $request->routeIs('api.*')
            ? new AppSettingResource($settings)
            : redirect()->route('admin.settings.show')->with('success', 'Workspace settings updated.');
    }
}
