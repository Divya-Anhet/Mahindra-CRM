@extends('layouts.contentNavbarLayout')

@section('title', $lead->name)

@section('content')
    <a class="back-link" href="{{ auth()->user()->can('view-all-leads-reports') ? route('admin.leads.index') : route('admin.test-drives.index') }}">
        <x-ui.icon name="left" /> {{ auth()->user()->can('view-all-leads-reports') ? 'Back to leads' : 'Back to test drives' }}
    </a>
    <div class="page-heading">
        <div>
            <h1>{{ $lead->name }}</h1>
            <p>
                Status: <x-ui.badge :tone="$lead->status->value === 'purchased' ? 'positive' : ($lead->status->value === 'lost' ? 'hot' : 'neutral')">{{ $lead->status->label() }}</x-ui.badge>
                · Model: {{ $lead->model?->display_name ?? 'Unselected' }}
            </p>
        </div>
    </div>

    <div class="lead-detail">
        <section class="card" aria-labelledby="lead-details-heading">
            <h2 id="lead-details-heading">Lead &amp; consent</h2>
            <dl class="profile lead-detail__profile">
                <div><dt>WhatsApp number</dt><dd>{{ $lead->visibleWhatsAppNumber(auth()->user()) }}</dd></div>
                <div><dt>Source</dt><dd>{{ $lead->sourceLabel() }}</dd></div>
                <div><dt>Classification</dt><dd>{{ $lead->classification->label() }}</dd></div>
                @foreach ($lead->driver_vehicle_details ?? [] as $field => $value)
                    <div><dt>{{ \App\Support\LeadIntakeFields::LABELS[$field] }}</dt><dd>{{ \App\Support\LeadIntakeFields::OPTIONS[$field][$value] ?? $value }}</dd></div>
                @endforeach
                @if($lead->exchange_follow_up)
                    <div><dt>Follow-up</dt><dd>Exchange enquiry</dd></div>
                @endif
                @if($lead->location_description)<div><dt>Location</dt><dd>{{ $lead->location_description }}</dd></div>@endif
                @if($lead->latitude !== null)<div><dt>Coordinates</dt><dd>{{ $lead->latitude }}, {{ $lead->longitude }}</dd></div>@endif
                @foreach(['purchase_interest' => 'Purchase interest', 'test_drive_response' => 'Test-drive response', 'finance_assistance' => 'Finance assistance', 'booking_response' => 'Booking response'] as $field => $label)
                    @if($lead->$field !== null)
                        <div><dt>{{ $label }}</dt><dd>{{ $lead->$field ? 'Yes' : 'No' }}</dd></div>
                    @endif
                @endforeach
                @if($lead->phone_follow_up_status)
                    <div><dt>Phone follow-up</dt><dd>{{ ucfirst(str_replace('_', ' ', $lead->phone_follow_up_status)) }}</dd></div>
                @endif
                <div><dt>Created</dt><dd>{{ \App\Support\DisplayTime::format($lead->created_at) }}</dd></div>
                <div><dt>Source stand</dt><dd>{{ $lead->stand?->name ?? '—' }}</dd></div>
                <div><dt>Salesperson</dt><dd>{{ $lead->salesperson?->name ?? '—' }}</dd></div>
                <div><dt>Last activity</dt><dd>{{ \App\Support\DisplayTime::format($lead->last_activity_at) }}</dd></div>
                @foreach($lead->consents as $consent)
                    <div>
                        <dt>Consent ({{ $consent->text_version }} · {{ $consent->channel }})</dt>
                        <dd>
                            Granted {{ \App\Support\DisplayTime::format($consent->granted_at) }}
                            @if($consent->withdrawn_at)
                                <br>Withdrawn {{ \App\Support\DisplayTime::format($consent->withdrawn_at) }} ({{ $consent->withdraw_reason }})
                            @endif
                        </dd>
                    </div>
                @endforeach
            </dl>

            @can('view-all-leads-reports')
                @if($lead->anonymized_at === null)
                    <form class="lead-detail__classification" method="POST" action="{{ route('admin.leads.classification', $lead) }}">
                        @csrf
                        @method('PATCH')
                        <x-ui.select name="classification" label="Lead classification" required>
                            @foreach(\App\Enums\LeadClassification::cases() as $classification)
                                <option value="{{ $classification->value }}" @selected($lead->classification === $classification)>{{ $classification->label() }}</option>
                            @endforeach
                        </x-ui.select>
                        <button class="btn btn-outline" type="submit">Save classification</button>
                    </form>
                @endif
            @endcan

            @can('view-all-leads-reports')
                @if(config('udo.order_status_source') === 'staff' && $lead->anonymized_at === null)
                    <h2>Order status</h2>
                    <form method="POST" action="{{ route('admin.leads.order-status', $lead) }}">
                        @csrf
                        @if($lead->advance_payment_received_at)
                            <p>Advance received {{ \App\Support\DisplayTime::format($lead->advance_payment_received_at) }}</p>
                        @else
                            <button class="btn btn-outline" type="submit" name="event" value="advance_payment_received">Record advance received</button>
                        @endif
                        @if($lead->order_confirmed_at)
                            <p>Order confirmed {{ \App\Support\DisplayTime::format($lead->order_confirmed_at) }}</p>
                        @else
                            <button class="btn btn-outline" type="submit" name="event" value="order_confirmed">Record order confirmation</button>
                        @endif
                    </form>
                @endif
            @endcan

            @if($plateMatches->isNotEmpty())
                <section aria-labelledby="plate-review-heading">
                    <h2 id="plate-review-heading">Matching vehicle registration</h2>
                    <ul>
                        @foreach($plateMatches as $match)
                            <li><a href="{{ route('admin.leads.show', $match) }}">{{ $match->name }}</a></li>
                        @endforeach
                    </ul>
                </section>
            @endif

            @if($lead->purchase)
                <x-ui.feedback type="success" style="margin-top: var(--s4);">
                    <strong>Verified purchase recorded</strong> on {{ \App\Support\DisplayTime::format($lead->purchase->verified_at) }}
                    by {{ $lead->purchase->verifiedBy?->name ?? 'Staff' }}.
                </x-ui.feedback>
            @elseif($lead->status === \App\Enums\LeadStatus::TestDriveCompleted
                && (auth()->user()->can('manage-master-data') || $lead->testDrives->contains('attendance', 'attended')))
                <form method="POST" action="{{ route('admin.leads.purchase', $lead) }}" style="margin-top: var(--s4);" data-busy-label="Recording…">
                    @csrf
                    <x-ui.input name="notes" label="Purchase verification notes (optional)" maxlength="2000" />
                    <button class="btn" type="submit">Record verified purchase</button>
                </form>
            @endif

            @can('view-team-leads-reports')
                @if($lead->salesperson && $lead->anonymized_at === null)
                    <h2 style="margin-block-start: var(--s5);">Assign follow-up task</h2>
                    <form method="POST" action="{{ route('admin.leads.tasks.store', $lead) }}">
                        @csrf
                        <x-ui.input name="subject" label="Task" maxlength="120" required />
                        <x-ui.input name="due_at" label="Due date and time (IST)" type="datetime-local" required />
                        <x-ui.select name="test_drive_id" label="Test drive">
                            <option value="">General follow-up</option>
                            @foreach($lead->testDrives as $drive)
                                <option value="{{ $drive->id }}">{{ $drive->date?->format('d M Y') ?? 'Requested' }} · #{{ $drive->id }}</option>
                            @endforeach
                        </x-ui.select>
                        <x-ui.select name="manager_id" label="Escalation recipient">
                            <option value="">Unassigned</option>
                            @foreach($taskManagers as $manager)
                                <option value="{{ $manager->id }}">{{ $manager->name }}</option>
                            @endforeach
                        </x-ui.select>
                        <button class="btn btn-outline" type="submit">Assign task</button>
                    </form>
                @endif

                @if($lead->followUpTasks->isNotEmpty() || $lead->whatsappFollowUpTasks->isNotEmpty())
                    <h2 style="margin-block-start: var(--s5);">Follow-up tasks</h2>
                    <ul>
                        @foreach($lead->followUpTasks as $task)
                            <li>
                                {{ $task->subject }} — {{ ucfirst($task->status) }}
                                (Due {{ \App\Support\DisplayTime::format($task->due_at) }} · {{ $task->salesperson?->name ?? 'Unassigned' }})
                            </li>
                        @endforeach
                        @foreach($lead->whatsappFollowUpTasks as $waTask)
                            <li>
                                WhatsApp: {{ $waTask->purposeLabel() }} — {{ ucfirst($waTask->status) }}
                                ({{ $waTask->assignedStaff?->name ?? 'Unassigned' }})
                                @if($waTask->status === 'pending' && $lead->anonymized_at === null)
                                    <form method="POST" action="{{ route('admin.whatsapp-follow-ups.complete', $waTask->id) }}" style="display:inline-block; margin-inline-start: 8px;" data-busy-label="Completing…">
                                        @csrf
                                        <button class="btn btn-outline" type="submit">Mark complete</button>
                                    </form>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif
            @endcan

            @can('manage-master-data')
                <h2 style="margin-block-start: var(--s5);">Referral and personal data</h2>
                @if($lead->referrer)
                    <p>Referred by <a href="{{ route('admin.leads.show', $lead->referrer) }}">{{ $lead->referrer->name }}</a></p>
                @endif
                <p><a href="{{ route('admin.referrals.tree', ['lead_id' => $lead->id]) }}">View referrals from this lead</a></p>
                <p><a href="{{ route('admin.leads.export', $lead) }}">Download lead data</a></p>
                @if($lead->anonymized_at === null)
                    <form method="POST" action="{{ route('admin.leads.correct', $lead) }}">
                        @csrf
                        @method('PATCH')
                        <x-ui.input name="name" label="Correct driver name" :value="$lead->name" maxlength="150" required />
                        <button class="btn btn-outline" type="submit">Save corrected name</button>
                    </form>
                    <form method="POST" action="{{ route('admin.leads.anonymize', $lead) }}" style="margin-block-start: var(--s4);">
                        @csrf
                        <label class="checkbox-row">
                            <input type="checkbox" name="confirmed" value="1" required>
                            I verified the erasure request and understand the driver’s contact details will be removed.
                        </label>
                        <button class="btn btn-outline" type="submit">Anonymize lead</button>
                    </form>
                @endif
                @if($lead->consents->whereNull('withdrawn_at')->isNotEmpty())
                    <form method="POST" action="{{ route('admin.leads.withdraw-consent', $lead) }}" style="margin-top: var(--s5);" data-busy-label="Withdrawing…">
                        @csrf
                        <x-ui.input name="reason" label="Consent withdrawal reason" placeholder="admin_opt_out" maxlength="150" required />
                        <button class="btn btn-outline" type="submit">Withdraw consent &amp; suppress</button>
                    </form>
                @endif
            @endcan
        </section>

        @canany(['view-all-leads-reports', 'manage-master-data'])
            <div class="lead-detail__actions">
                @can('view-all-leads-reports')
                    @if($lead->salesperson && $lead->anonymized_at === null)
                        <section class="card" aria-labelledby="lead-task-heading">
                            <h2 id="lead-task-heading">Assign follow-up task</h2>
                            <p class="lead-detail__assignee">Assigned salesperson: {{ $lead->salesperson->name }}</p>
                            <form class="form-grid lead-detail__task-form" method="POST" action="{{ route('admin.leads.tasks.store', $lead) }}">
                                @csrf
                                <x-ui.input name="subject" label="Task" maxlength="120" required />
                                <x-ui.input name="due_at" label="Due date and time (IST)" type="datetime-local" required />
                                <x-ui.select name="test_drive_id" label="Test drive">
                                    <option value="">General follow-up</option>
                                    @foreach($lead->testDrives as $drive)
                                        <option value="{{ $drive->id }}">{{ $drive->date?->format('d M Y') ?? 'Requested' }} · #{{ $drive->id }}</option>
                                    @endforeach
                                </x-ui.select>
                                <x-ui.select name="manager_id" label="Escalation recipient">
                                    <option value="">Unassigned</option>
                                    @foreach($taskManagers as $manager)
                                        <option value="{{ $manager->id }}">{{ $manager->name }}</option>
                                    @endforeach
                                </x-ui.select>
                                <div class="span-all lead-detail__submit">
                                    <button class="btn" type="submit">Assign task</button>
                                </div>
                            </form>
                        </section>
                    @endif
                @endcan

                @can('manage-master-data')
                    <section class="card lead-detail__data" aria-labelledby="lead-data-heading">
                        <h2 id="lead-data-heading">Referral and personal data</h2>
                        @if($lead->referrer)
                            <p>Referred by <a href="{{ route('admin.leads.show', $lead->referrer) }}">{{ $lead->referrer->name }}</a></p>
                        @endif
                        <ul class="workspace-links">
                            <li><a href="{{ route('admin.referrals.tree', ['lead_id' => $lead->id]) }}"><span>View referrals from this lead</span> <x-ui.icon name="right" /></a></li>
                            <li><a href="{{ route('admin.leads.export', $lead) }}"><span>Download lead data</span> <x-ui.icon name="right" /></a></li>
                        </ul>
                        @if($lead->anonymized_at === null)
                            <form method="POST" action="{{ route('admin.leads.correct', $lead) }}">
                                @csrf
                                @method('PATCH')
                                <x-ui.input name="name" label="Correct driver name" :value="$lead->name" maxlength="150" required />
                                <button class="btn btn-outline" type="submit">Save corrected name</button>
                            </form>
                            <form method="POST" action="{{ route('admin.leads.anonymize', $lead) }}" style="margin-block-start: var(--s4);">
                                @csrf
                                <label class="checkbox-row">
                                    <input type="checkbox" name="confirmed" value="1" required>
                                    I verified the erasure request and understand the driver’s contact details will be removed.
                                </label>
                                <button class="btn btn-outline" type="submit">Anonymize lead</button>
                            </form>
                        @endif
                        @if($lead->consents->whereNull('withdrawn_at')->isNotEmpty())
                            <form method="POST" action="{{ route('admin.leads.withdraw-consent', $lead) }}" style="margin-top: var(--s5);" data-busy-label="Withdrawing…">
                                @csrf
                                <x-ui.input name="reason" label="Consent withdrawal reason" placeholder="admin_opt_out" maxlength="150" required />
                                <button class="btn btn-outline" type="submit">Withdraw consent &amp; suppress</button>
                            </form>
                        @endif
                    </section>
                @endcan
            </div>
        @endcanany

        <section class="card" aria-labelledby="history-heading">
            <h2 id="history-heading">Status transition history</h2>
            @if($lead->statusHistory->isNotEmpty())
                <div class="table-responsive" style="margin-top: var(--s3);">
                    <table class="resource-table" role="table" aria-label="Status transition history">
                        <thead role="rowgroup">
                            <tr role="row">
                                <th scope="col">Time (IST)</th>
                                <th scope="col">Transition</th>
                                <th scope="col">Actor</th>
                            </tr>
                        </thead>
                        <tbody role="rowgroup">
                            @foreach($lead->statusHistory as $entry)
                                <tr role="row">
                                    <td data-label="Time (IST)">{{ \App\Support\DisplayTime::format($entry->created_at) }}</td>
                                    <td data-label="Transition">{{ $entry->before_json['classification'] ?? $entry->before_json['status'] ?? '—' }} → {{ $entry->after_json['classification'] ?? $entry->after_json['status'] ?? '—' }}</td>
                                    <td data-label="Actor">{{ $entry->actor?->name ?? 'System' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <p class="lead-detail__empty">No status transitions recorded yet.</p>
            @endif

            <h2 id="test-drive-history" style="margin-block: var(--s5) var(--s3);">Test-drive history</h2>
            <div class="table-responsive">
                <table class="resource-table" aria-labelledby="test-drive-history">
                    <thead><tr><th scope="col">Showroom and slot</th><th scope="col">Assigned staff</th><th scope="col">Attendance</th><th scope="col">Recorder</th></tr></thead>
                    <tbody>
                        @forelse($lead->testDrives as $drive)
                            <tr>
                                <td data-label="Showroom and slot">
                                    <div>
                                        {{ $drive->showroom?->name ?? 'Pending showroom' }}
                                        <br><small>{{ $drive->date ? $drive->date->format('d M Y').' · '.$drive->time_slot : 'Pending slot' }}</small>
                                    </div>
                                </td>
                                <td data-label="Assigned staff">{{ $drive->assignedStaff?->name ?? 'Unassigned' }}</td>
                                <td data-label="Attendance">{{ match ($drive->attendance) {
                                    'attended' => 'Attended',
                                    'no_show' => 'No show',
                                    default => 'Pending',
                                } }}</td>
                                <td data-label="Recorder">
                                    {{ $drive->recordedBy?->name ?? '—' }}
                                    @if(($driveFeedback = $feedbackByDrive[$drive->id] ?? null) !== null)
                                        @if($driveFeedback['rating'] !== null)
                                            <p>Customer rating {{ $driveFeedback['rating'] }} / 5</p>
                                        @endif
                                        @if($driveFeedback['comment'])
                                            <p>{{ $driveFeedback['comment'] }}</p>
                                        @endif
                                        <p><small>{{ $driveFeedback['timestamp_known'] ? \App\Support\DisplayTime::format($driveFeedback['feedback_at']) : 'Recorded time unavailable' }}@if(! $driveFeedback['timestamp_known'] && $driveFeedback['recorded_at'] !== null) · Processed {{ \App\Support\DisplayTime::format($driveFeedback['recorded_at']) }}@endif</small></p>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="empty-cell"><x-ui.empty-state>No test drives yet.</x-ui.empty-state></td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            <h2 style="margin-block: var(--s5) var(--s3);">Message log</h2>
            @if($lead->messageLogs->isNotEmpty())
                <div class="table-responsive">
                    <table class="resource-table" role="table" aria-label="WhatsApp message logs">
                        <thead role="rowgroup">
                            <tr role="row">
                                <th scope="col">Direction</th>
                                <th scope="col">Template / type</th>
                                <th scope="col">Status</th>
                                <th scope="col">Time (IST)</th>
                            </tr>
                        </thead>
                        <tbody role="rowgroup">
                            @foreach($lead->messageLogs as $msg)
                                <tr role="row">
                                    <td data-label="Direction">{{ strtoupper($msg->direction) }}</td>
                                    <td data-label="Template / type">{{ $msg->template_name ?? $msg->message_type }}</td>
                                    <td data-label="Status">{{ $msg->status }}@if($msg->error_code) ({{ $msg->error_code }})@endif</td>
                                    <td data-label="Time (IST)">{{ \App\Support\DisplayTime::format($msg->sent_at ?? $msg->created_at) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <p class="lead-detail__empty">No messages logged yet.</p>
            @endif
        </section>
    </div>
@endsection
