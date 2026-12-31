<?php

namespace App\Http\Controllers\Master;

use App\Http\Controllers\Controller;
use App\Http\Requests\WhatsAppTemplateRequest;
use App\Models\AppSetting;
use App\Services\MetaTemplateManager;
use App\Services\OutboundMessageService;
use App\Services\TemplateRegistry;
use App\Support\UdoLanguage;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class WhatsAppTemplateController extends Controller
{
    public function index(MetaTemplateManager $manager): View
    {
        $templateMap = AppSetting::singleton()->template_map ?? [];
        $metaConfigured = $manager->isConfigured();
        $result = $metaConfigured ? $manager->listTemplates() : ['templates' => [], 'error' => null];
        $templates = $result['templates'];
        $mappedByTemplate = $manager->mappedPurposesByTemplate($templateMap);

        $counts = [
            'total' => count($templates),
            'approved' => 0,
            'pending' => 0,
            'rejected' => 0,
        ];
        foreach ($templates as $tpl) {
            if ($tpl['status'] === 'APPROVED') {
                $counts['approved']++;
            } elseif ($tpl['status'] === 'PENDING') {
                $counts['pending']++;
            } elseif (in_array($tpl['status'], ['REJECTED', 'PAUSED', 'DISABLED'], true)) {
                $counts['rejected']++;
            }
        }

        return view('master.settings.message-templates', [
            'templateMap' => $templateMap,
            'logicalTemplates' => TemplateRegistry::logicalNames(),
            'languages' => UdoLanguage::SELECTABLE,
            'metaLanguages' => MetaTemplateManager::SELECTABLE_META_LANGUAGES,
            'purposeSpecs' => MetaTemplateManager::purposeSpecs(),
            'metaConfigured' => $metaConfigured,
            'metaTemplates' => $templates,
            'metaError' => $result['error'],
            'mappedByTemplate' => $mappedByTemplate,
            'counts' => $counts,
        ]);
    }

    public function sync(MetaTemplateManager $manager, OutboundMessageService $outbound, TemplateRegistry $registry): RedirectResponse
    {
        $result = $manager->listTemplates(refresh: true);
        if ($result['error'] !== null) {
            return redirect()
                ->route('admin.settings.message-templates')
                ->withErrors(['meta' => $result['error']]);
        }

        if ($manager->isConfigured()) {
            foreach (AppSetting::singleton()->template_map ?? [] as $entry) {
                if (! is_array($entry)) {
                    continue;
                }
                $name = trim((string) ($entry['name'] ?? ''));
                $lang = trim((string) ($entry['language'] ?? '')) ?: 'en';
                if ($name !== '' && ($approvalKey = $registry->approvalCacheKey($name, $lang)) !== null) {
                    Cache::forget($approvalKey);
                }
            }
            $outbound->resumeApprovedFirstContacts();
            $outbound->resumeApprovedMessages();
        }

        return redirect()
            ->route('admin.settings.message-templates')
            ->with('success', 'Synced '.count($result['templates']).' templates from Meta.');
    }

    public function store(WhatsAppTemplateRequest $request, MetaTemplateManager $manager): RedirectResponse
    {
        $created = $manager->createTemplate($request->validated(), $request->user());
        $message = $created['assigned']
            ? "Template \"{$created['name']}\" submitted to Meta ({$created['status']}) and assigned to the selected step."
            : "Template \"{$created['name']}\" submitted to Meta ({$created['status']}). Existing live templates stay active until you switch.";

        return redirect()
            ->route('admin.settings.message-templates')
            ->with('success', $message);
    }

    public function update(WhatsAppTemplateRequest $request, string $templateId, MetaTemplateManager $manager): RedirectResponse
    {
        $updated = $manager->updateTemplate($templateId, $request->validated(), $request->user());
        $message = $updated['mode'] === 'new_version'
            ? "New version \"{$updated['name']}\" submitted to Meta ({$updated['status']}). Your previous template stays live until you switch."
            : "Template \"{$updated['name']}\" updated in Meta and sent for review.";

        return redirect()
            ->route('admin.settings.message-templates')
            ->with('success', $message);
    }

    public function assign(Request $request, MetaTemplateManager $manager): RedirectResponse
    {
        $validated = $request->validate([
            'purpose' => ['required', 'string'],
            'locale' => ['required', 'string'],
            'template_name' => ['required', 'string', 'max:120'],
            'meta_language' => ['required', 'string', 'max:16'],
        ]);

        $manager->assignTemplate(
            $validated['purpose'],
            $validated['locale'],
            $validated['template_name'],
            $validated['meta_language'],
            $request->user(),
        );

        $spec = MetaTemplateManager::purposeSpecs()[$validated['purpose']]['label'] ?? $validated['purpose'];

        return redirect()
            ->route('admin.settings.message-templates')
            ->with('success', "Assigned \"{$validated['template_name']}\" to {$spec}.");
    }

    public function destroy(Request $request, string $templateId, MetaTemplateManager $manager): RedirectResponse
    {
        $deleted = $manager->deleteTemplate($templateId, $request->user());

        return redirect()
            ->route('admin.settings.message-templates')
            ->with('success', "Deleted template \"{$deleted['name']}\" ({$deleted['language']}) from Meta.");
    }
}
