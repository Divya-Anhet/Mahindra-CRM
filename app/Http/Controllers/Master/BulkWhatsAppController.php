<?php

namespace App\Http\Controllers\Master;

use App\Http\Controllers\Controller;
use App\Http\Requests\BulkWhatsAppRequest;
use App\Jobs\SendWhatsAppMessageJob;
use App\Models\AuditLog;
use App\Models\Lead;
use App\Models\MessageLog;
use App\Models\WhatsAppCampaign;
use App\Services\OutboundMessageService;
use App\Services\TemplateRegistry;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

class BulkWhatsAppController extends Controller
{
    public function index(Request $request): View
    {
        abort_unless($request->user()?->active && $request->user()->can('view-all-leads-reports'), 403);

        $campaigns = WhatsAppCampaign::with('creator:id,name')
            ->latest('id')
            ->paginate(25)
            ->withQueryString();

        return view('master.campaigns.index', [
            'campaigns' => $campaigns,
            'stats' => $this->campaignSummaries($campaigns->pluck('id')->all()),
        ]);
    }

    public function show(Request $request, WhatsAppCampaign $campaign): View
    {
        abort_unless($request->user()?->active && $request->user()->can('view-all-leads-reports'), 403);

        $campaign->loadMissing('creator:id,name');

        $logs = MessageLog::with(['lead:id,name,wa_number,stand_id,salesperson_id', 'lead.stand:id,name', 'lead.salesperson:id,name'])
            ->where('direction', 'out')
            ->where('transition_key', "campaign:{$campaign->id}")
            ->orderBy('id')
            ->paginate(25)
            ->withQueryString();

        $summary = $this->campaignSummaries([$campaign->id])[$campaign->id]
            ?? ['mode' => null, 'total' => 0, 'queued' => 0, 'sent' => 0, 'delivered' => 0, 'read' => 0, 'failed' => 0];

        return view('master.campaigns.show', [
            'campaign' => $campaign,
            'logs' => $logs,
            'summary' => $summary,
        ]);
    }

    public function store(BulkWhatsAppRequest $request, OutboundMessageService $outbound, TemplateRegistry $templates): RedirectResponse
    {
        $input = $request->validated();
        $file = $request->file('attachment');
        $mode = $input['mode'];
        if ($mode === 'session' && blank($input['message'] ?? null) && $file === null) {
            throw ValidationException::withMessages(['message' => 'Enter a message or select an attachment.']);
        }

        $approvedByLanguage = [];
        if ($mode === 'template') {
            $approvals = [];
            foreach (Lead::whereKey($input['lead_ids'])->distinct()->pluck('language') as $language) {
                $template = $templates->resolve('bulk_campaign', $language);
                if ($template === null) {
                    continue;
                }
                $key = $template['name'].':'.$template['language'];
                $approved = $approvals[$key] ??= config('udo.whatsapp_driver') !== 'cloud'
                    || $templates->templateApproved($template, refresh: true);
                if ($approved) {
                    $approvedByLanguage[$language] = $template;
                }
            }
        }

        $path = null;
        $type = null;
        if ($file !== null) {
            $type = $file->getMimeType() === 'application/pdf' ? 'pdf' : 'image';
            $path = $file->store('whatsapp-campaigns', 'local');
            abort_unless(is_string($path), 503, 'Attachment storage is unavailable.');
        }

        try {
            [$queued, $skipped, $replay] = DB::transaction(function () use ($request, $outbound, $approvedByLanguage, $input, $mode, $path, $type): array {
                $actor = $request->user()->newQuery()->lockForUpdate()->findOrFail($request->user()->id);
                abort_unless($actor->active && $actor->can('view-all-leads-reports'), 403);
                $campaign = WhatsAppCampaign::firstOrCreate(['submission_key' => $input['submission_key']], [
                    'created_by' => $actor->id,
                    'body' => $input['message'] ?? null,
                    'attachment_path' => $path,
                    'attachment_type' => $type,
                ]);
                abort_unless($campaign->created_by === $actor->id, 409);
                if (! $campaign->wasRecentlyCreated) {
                    return [0, 0, true];
                }

                $queued = 0;
                $leads = Lead::whereKey($input['lead_ids'])->orderBy('id')->lockForUpdate()->get();
                foreach ($leads as $lead) {
                    if (! $outbound->canSendBulk($lead)) {
                        continue;
                    }
                    $meta = ['campaign_id' => $campaign->id];
                    if ($mode === 'template') {
                        $template = $approvedByLanguage[$lead->language] ?? null;
                        if ($template === null) {
                            continue;
                        }
                        $name = $template['name'];
                        $messageType = 'template';
                        $meta += ['logical_template' => 'bulk_campaign', 'language' => $template['language']];
                    } else {
                        if (! $outbound->hasOpenCustomerWindow($lead)) {
                            continue;
                        }
                        $name = 'bulk_campaign';
                        $messageType = 'campaign_session';
                    }

                    $log = $lead->messageLogs()->create([
                        'direction' => 'out', 'template_name' => $name, 'message_type' => $messageType,
                        'status' => 'queued', 'payload_redacted' => $meta, 'transition_key' => "campaign:{$campaign->id}",
                    ]);
                    SendWhatsAppMessageJob::dispatch($log->id, isBulkCampaign: true)->afterCommit();
                    $queued++;
                }

                $skipped = count($input['lead_ids']) - $queued;
                if ($queued === 0) {
                    throw ValidationException::withMessages(['lead_ids' => 'No selected leads were eligible for this message.']);
                }
                AuditLog::record($actor, $campaign, null, ['queued' => $queued, 'skipped' => $skipped, 'mode' => $mode], action: 'whatsapp.campaign_queued');

                return [$queued, $skipped, false];
            }, 3);
        } catch (Throwable $exception) {
            if ($path !== null && ! WhatsAppCampaign::where('attachment_path', $path)->exists()) {
                Storage::disk('local')->delete($path);
            }
            throw $exception;
        }

        if ($replay && $path !== null) {
            Storage::disk('local')->delete($path);
        }

        return redirect()->route('admin.leads.index')->with('success', $replay
            ? 'This message was already submitted.'
            : "Queued for {$queued} leads. Skipped {$skipped} ineligible leads.");
    }

    /**
     * @param  list<int>  $campaignIds
     * @return array<int, array{mode: ?string, total: int, queued: int, sent: int, delivered: int, read: int, failed: int}>
     */
    private function campaignSummaries(array $campaignIds): array
    {
        if ($campaignIds === []) {
            return [];
        }

        $keys = array_map(static fn (int $id): string => "campaign:{$id}", $campaignIds);
        $rows = MessageLog::where('direction', 'out')
            ->whereIn('transition_key', $keys)
            ->selectRaw('transition_key, status, MAX(message_type) as message_type, COUNT(*) as total')
            ->groupBy('transition_key', 'status')
            ->get();

        $grouped = [];
        foreach ($rows as $row) {
            $id = (int) substr((string) $row->transition_key, strlen('campaign:'));
            $grouped[$id] ??= ['mode' => null, 'total' => 0, 'queued' => 0, 'sent' => 0, 'delivered' => 0, 'read' => 0, 'failed' => 0];
            $count = (int) $row->total;
            $grouped[$id]['total'] += $count;

            if ($row->message_type === 'campaign_session' || $row->message_type === 'template') {
                $grouped[$id]['mode'] ??= $row->message_type === 'campaign_session'
                    ? 'Custom message'
                    : 'Approved bulk template';
            }

            if (isset($grouped[$id][$row->status])) {
                $grouped[$id][$row->status] += $count;
            }
        }

        return $grouped;
    }
}
