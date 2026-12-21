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
    public function show(Request $request, TemplateRegistry $templates)
    {
        $settings = AppSetting::singleton()->load('updatedBy:id,name');
        if ($request->routeIs('api.*')) {
            return new AppSettingResource($settings);
        }

        $languages = ['en' => 'English', 'ta' => 'Tamil', 'kn' => 'Kannada', 'hi' => 'Hindi'];
        $templateMap = $settings->template_map ?? [];
        $welcomes = [];
        foreach (array_keys($languages) as $locale) {
            $welcomes[$locale] = $templates->resolve(TemplateRegistry::FIRST_CONTACT, $locale, map: $templateMap);
        }
        $welcomes = array_filter($welcomes);
        $testMode = config('udo.whatsapp_driver') === 'fake';
        $senderConfigured = $templates->canCheckTemplateReview() && ctype_digit((string) config('udo.whatsapp_phone_number_id'));
        $checked = $senderConfigured && $welcomes !== [] && $request->boolean('check_whatsapp');

        return view('master.settings.show', [
            'settings' => $settings,
            'logicalTemplates' => TemplateRegistry::logicalNames(),
            'languages' => $languages,
            'welcomes' => $welcomes,
            'testMode' => $testMode,
            'senderConfigured' => $senderConfigured,
            'reviewStatuses' => $checked ? $templates->reviewStatuses($welcomes) : [],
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
