@extends('layouts.contentNavbarLayout')

@section('title', 'Admin Dashboard')

@section('content')
    <div class="page-heading">
        <div>
            <h1>Admin Dashboard</h1>
            <p>Welcome, {{ auth()->user()->name }}.</p>
        </div>
    </div>

    @if(($mode ?? 'basic') === 'admin')
        <form method="GET" action="{{ route('dashboard') }}" class="dash-filters" aria-label="Dashboard filters">
            <div class="dash-filter-box">
                <label for="filter-range">Date Range</label>
                <select id="filter-range" name="range" onchange="this.form.submit()">
                    <option value="today" @selected($filters['range'] === 'today')>Today ({{ $todayLabel }})</option>
                    <option value="7d" @selected($filters['range'] === '7d')>Last 7 Days</option>
                    <option value="30d" @selected($filters['range'] === '30d')>Last 30 Days</option>
                    <option value="all" @selected($filters['range'] === 'all')>All Time</option>
                </select>
            </div>
            <div class="dash-filter-box">
                <label for="filter-stand">Auto Stand</label>
                <select id="filter-stand" name="stand_id" onchange="this.form.submit()">
                    <option value="">All Auto Stands</option>
                    @foreach($filterOptions['stands'] as $stand)
                        <option value="{{ $stand->id }}" @selected($filters['stand_id'] === $stand->id)>{{ $stand->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="dash-filter-box">
                <label for="filter-salesperson">Salesperson</label>
                <select id="filter-salesperson" name="salesperson_id" onchange="this.form.submit()">
                    <option value="">All Salespersons</option>
                    @foreach($filterOptions['salespeople'] as $person)
                        <option value="{{ $person->id }}" @selected($filters['salesperson_id'] === $person->id)>{{ $person->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="dash-filter-box">
                <label for="filter-classification">Lead classification</label>
                <select id="filter-classification" name="classification" onchange="this.form.submit()">
                    <option value="">All classifications</option>
                    @foreach(\App\Enums\LeadClassification::cases() as $classification)
                        <option value="{{ $classification->value }}" @selected($filters['classification'] === $classification->value)>{{ $classification->label() }}</option>
                    @endforeach
                </select>
            </div>
        </form>

        @can('manage-test-drives')
            @include('master.test_drives.filters', ['listScope' => $leadDrilldownFilters])
        @endcan
        <div class="kpi-grid" aria-label="Key metrics">
            <a class="kpi-card kpi-card--blue" href="{{ route('admin.leads.index', $leadDrilldownFilters) }}">
                <span class="kpi-icon"><x-ui.icon name="users" /></span>
                <div class="kpi-body">
                    <span class="kpi-label">Total Enquiries</span>
                    <span class="kpi-value">{{ number_format($stats['total_leads']) }}</span>
                    <span class="kpi-delta">Selected period</span>
                </div>
            </a>

            <a class="kpi-card kpi-card--green" href="{{ route('admin.leads.index', $todayLeadDrilldownFilters) }}">
                <span class="kpi-icon"><x-ui.icon name="check" /></span>
                <div class="kpi-body">
                    <span class="kpi-label">Today's Leads</span>
                    <span class="kpi-value">{{ number_format($stats['today_leads']) }}</span>
                    <span class="kpi-delta">
                        {{ $stats['today_delta'] >= 0 ? '+'.$stats['today_delta'] : $stats['today_delta'] }} vs yesterday
                    </span>
                </div>
            </a>

            <a class="kpi-card kpi-card--purple" href="{{ route('admin.leads.index', ['test_drive_stage' => 'requested', 'drive_period' => 1, ...$leadDrilldownFilters]) }}">
                <span class="kpi-icon"><x-ui.icon name="stand" /></span>
                <div class="kpi-body">
                    <span class="kpi-label">Test Drive Requests</span>
                    <span class="kpi-value">{{ number_format($stats['test_drives_booked']) }}</span>
                    <span class="kpi-delta">Today: {{ $stats['today_test_drives'] }}</span>
                </div>
            </a>

            <a class="kpi-card kpi-card--amber" href="{{ route('admin.leads.index', ['dashboard_metric' => 'retail_conversions', ...$leadDrilldownFilters]) }}">
                <span class="kpi-icon"><x-ui.icon name="building" /></span>
                <div class="kpi-body">
                    <span class="kpi-label">Retail Conversions</span>
                    <span class="kpi-value">{{ number_format($stats['purchased_count']) }}</span>
                    <span class="kpi-delta">Verified UDO sales</span>
                </div>
            </a>

            <a class="kpi-card kpi-card--rose" href="{{ route('admin.leads.index', ['dashboard_metric' => 'referral_leads', ...$leadDrilldownFilters]) }}">
                <span class="kpi-icon"><x-ui.icon name="users" /></span>
                <div class="kpi-body">
                    <span class="kpi-label">Referral Leads</span>
                    <span class="kpi-value">{{ number_format($stats['total_referrals']) }}</span>
                    <span class="kpi-delta">Accepted referrals</span>
                </div>
            </a>
            @foreach([
                ['test_drives_confirmed', 'Test Drives Confirmed', route('admin.leads.index', ['test_drive_stage' => 'confirmed', 'drive_period' => 1, ...$leadDrilldownFilters])],
                ['test_drives_scheduled', 'Test Drives Scheduled', route('admin.leads.index', ['test_drive_stage' => 'scheduled', 'drive_period' => 1, ...$leadDrilldownFilters])],
                ['vehicle_bookings', 'Total Bookings', route('admin.leads.index', ['dashboard_metric' => 'vehicle_bookings', ...$leadDrilldownFilters])],
                ['pending_tasks', 'Pending Follow-up Tasks', route('admin.tasks.index', ['status' => 'open', ...$leadDrilldownFilters])],
                ['d1_tasks', 'D+1 Follow-ups', route('admin.tasks.index', ['status' => 'd1', ...$leadDrilldownFilters])],
                ['d2_tasks', 'D+2 Escalations', route('admin.tasks.index', ['status' => 'd2', ...$leadDrilldownFilters])],
                ['referral_conversions', 'Successful Referral Conversions', route('admin.leads.index', ['dashboard_metric' => 'referral_conversions', ...$leadDrilldownFilters])],
            ] as [$stat, $label, $link])
                <a class="kpi-card kpi-card--blue" href="{{ $link }}">
                    <span class="kpi-icon"><x-ui.icon name="check" /></span>
                    <div class="kpi-body">
                        <span class="kpi-label">{{ $label }}</span>
                        <span class="kpi-value">{{ number_format($stats[$stat]) }}</span>
                    </div>
                </a>
            @endforeach
        </div>

        <section class="card" aria-labelledby="field-coverage-heading" style="margin-block: var(--s4);">
            <div class="section-head">
                <div>
                    <h2 id="field-coverage-heading">Field Coverage Status</h2>
                    <p class="muted coverage-summary-subtitle">
                        Today ({{ $todayLabel }}){{ $fieldCoverage['team_scoped'] ? ' · Your team' : '' }}. Month figures run from the 1st.
                    </p>
                </div>
                <div class="coverage-summary-links">
                    <a href="{{ route('admin.settings.targets.show') }}">Targets &amp; rules</a>
                    <a href="{{ route('admin.field-coverage', array_filter(['salesperson_id' => $fieldCoverage['salesperson_filter']])) }}">Full report &rarr;</a>
                </div>
            </div>

            @if($fieldCoverage['rows'] !== [] && $fieldCoverage['headings'] !== [])
                <div class="coverage-summary-grid" aria-label="Field coverage totals">
                    @foreach($fieldCoverage['totals'] as $total)
                        <div class="coverage-summary-tile">
                            <span class="coverage-summary-tile__label">{{ $total['label'] }}</span>
                            <span class="coverage-summary-tile__value">
                                <strong>{{ number_format($total['value']) }}</strong>@if($total['target'] !== null) <span class="muted">of {{ number_format($total['target']) }}</span>@endif
                            </span>
                        </div>
                    @endforeach
                </div>

                <div class="table-responsive">
                    <table class="resource-table" aria-label="Field coverage summary by salesperson">
                        <thead>
                            <tr>
                                <th scope="col">Salesperson</th>
                                @foreach($fieldCoverage['headings'] as $label)
                                    <th scope="col">{{ $label }}</th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($fieldCoverage['rows'] as $row)
                                <tr>
                                    <td data-label="Salesperson">{{ $row['name'] }}</td>
                                    @foreach($fieldCoverage['headings'] as $key => $label)
                                        <td data-label="{{ $label }}">
                                            @if(isset($row['figures'][$key]))
                                                @php $figure = $row['figures'][$key]; @endphp
                                                <span><strong>{{ number_format($figure['value']) }}</strong>@if($figure['target'] !== null) of {{ number_format($figure['target']) }}@endif</span>
                                            @else
                                                —
                                            @endif
                                        </td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                @if($fieldCoverage['total_salespeople'] > count($fieldCoverage['rows']))
                    <p class="muted coverage-summary-more">
                        Showing {{ count($fieldCoverage['rows']) }} of {{ number_format($fieldCoverage['total_salespeople']) }} active salespeople.
                        <a href="{{ route('admin.field-coverage') }}">View full Field Coverage Status &rarr;</a>
                    </p>
                @endif
            @else
                <x-ui.empty-state>No active salespeople in this scope.</x-ui.empty-state>
            @endif
        </section>

        <section class="card ratings-card" aria-labelledby="ratings-heading">
            <div class="ratings-card__head">
                <div>
                    <h2 id="ratings-heading">Customer Ratings and Feedback</h2>
                    <p class="muted ratings-card__subtitle">Post-test-drive customer satisfaction and comments</p>
                </div>
                @if($ratings['recent']->isNotEmpty() && $ratings['count'])
                    @php
                        $avgRounded = (int) round((float) $ratings['average']);
                        $avgTone = $ratings['average'] >= 4 ? 'high' : ($ratings['average'] >= 3 ? 'mid' : 'low');
                    @endphp
                    <div class="ratings-summary ratings-summary--{{ $avgTone }}">
                        <span class="ratings-stars" aria-hidden="true">
                            @for($star = 1; $star <= 5; $star++)
                                <span @class(['ratings-star', 'ratings-star--filled' => $star <= $avgRounded])>&#9733;</span>
                            @endfor
                        </span>
                        <span class="ratings-summary__text">{{ number_format($ratings['average'], 1) }} / 5 from {{ $ratings['count'] }} ratings</span>
                    </div>
                @endif
            </div>

            @if($ratings['recent']->isNotEmpty())
                <div class="ratings-list" role="list">
                    @foreach($ratings['recent'] as $item)
                        @php
                            $drive = $item['drive'];
                            $score = $item['rating'];
                            $tone = $score === null ? 'neutral' : ($score >= 4 ? 'high' : ($score === 3 ? 'mid' : 'low'));
                            $initial = mb_strtoupper(mb_substr(trim((string) $drive->lead->name), 0, 1)) ?: '?';
                        @endphp
                        <article class="rating-item rating-item--{{ $tone }}" role="listitem">
                            <div class="rating-item__top">
                                <div class="rating-item__customer">
                                    <span class="rating-item__avatar" aria-hidden="true">{{ $initial }}</span>
                                    <div class="rating-item__identity">
                                        <a class="rating-item__name" href="{{ route('admin.leads.show', $drive->lead) }}">{{ $drive->lead->name }}</a>
                                        @if($drive->showroom?->name)
                                            <span class="rating-item__sub muted">{{ $drive->showroom->name }}</span>
                                        @endif
                                    </div>
                                </div>
                                <div class="rating-item__score rating-item__score--{{ $tone }}">
                                    @if($score !== null)
                                        <span class="rating-item__stars" aria-hidden="true">
                                            @for($star = 1; $star <= 5; $star++)
                                                <span @class(['ratings-star', 'ratings-star--filled' => $star <= $score])>&#9733;</span>
                                            @endfor
                                        </span>
                                        <span class="rating-item__value">{{ $score }} / 5</span>
                                    @else
                                        <span class="rating-item__value">Feedback</span>
                                    @endif
                                </div>
                            </div>

                            @if($item['comment'])
                                <p class="rating-item__comment">&ldquo;{{ $item['comment'] }}&rdquo;</p>
                            @endif

                            <div class="rating-item__meta">
                                <span class="rating-item__time">
                                    <svg class="rating-item__clock" viewBox="0 0 16 16" fill="none" aria-hidden="true">
                                        <circle cx="8" cy="8" r="6.25" stroke="currentColor" stroke-width="1.4" />
                                        <path d="M8 4.6V8l2.3 1.4" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round" />
                                    </svg>
                                    <span>{{ $item['timestamp_known'] ? \App\Support\DisplayTime::format($item['feedback_at']) : 'Recorded time unavailable' }}@if(! $item['timestamp_known'] && $item['recorded_at'] !== null) · Processed {{ \App\Support\DisplayTime::format($item['recorded_at']) }}@endif</span>
                                </span>
                                <a class="rating-item__link" href="{{ route('admin.leads.show', $drive->lead) }}">View lead &rarr;</a>
                            </div>
                        </article>
                    @endforeach
                </div>
            @else
                <x-ui.empty-state>No feedback in this period.</x-ui.empty-state>
            @endif
        </section>

        @php
            $pointCount = count($trendSeries);
            $chartWidth = 560;
            $chartHeight = 200;
            $padLeft = 36;
            $padRight = 16;
            $padTop = 18;
            $padBottom = 28;
            $plotW = $chartWidth - $padLeft - $padRight;
            $plotH = $chartHeight - $padTop - $padBottom;
            $maxVal = max(1, collect($trendSeries)->flatMap(fn ($p) => [$p['leads'], $p['drives']])->max());

            $leadPts = [];
            $drivePts = [];
            foreach ($trendSeries as $idx => $pt) {
                $x = $pointCount > 1 ? $padLeft + ($idx / ($pointCount - 1)) * $plotW : $padLeft + ($plotW / 2);
                $yLead = $padTop + $plotH - (($pt['leads'] / $maxVal) * $plotH);
                $yDrive = $padTop + $plotH - (($pt['drives'] / $maxVal) * $plotH);
                $leadPts[] = ['x' => round($x, 1), 'y' => round($yLead, 1), 'val' => $pt['leads'], 'label' => $pt['label']];
                $drivePts[] = ['x' => round($x, 1), 'y' => round($yDrive, 1), 'val' => $pt['drives'], 'label' => $pt['label']];
            }

            $leadLine = collect($leadPts)->map(fn ($p) => "{$p['x']},{$p['y']}")->implode(' ');
            $driveLine = collect($drivePts)->map(fn ($p) => "{$p['x']},{$p['y']}")->implode(' ');
            $baseY = $padTop + $plotH;
            $leadArea = $pointCount > 1 ? "{$padLeft},{$baseY} {$leadLine} ".end($leadPts)['x'].",{$baseY}" : '';
            $driveArea = $pointCount > 1 ? "{$padLeft},{$baseY} {$driveLine} ".end($drivePts)['x'].",{$baseY}" : '';
            $labelStep = max(1, (int) ceil($pointCount / 7));
        @endphp

        <div class="analytics-grid">
            <section class="card" aria-labelledby="trend-heading">
                <div class="section-head">
                    <h2 id="trend-heading">Leads Trend</h2>
                    <div class="chart-legend">
                        <span><span class="chart-dot" style="background:#1d72f3;"></span>Leads ({{ collect($trendSeries)->sum('leads') }})</span>
                        <span><span class="chart-dot" style="background:#8b5cf6;"></span>Test Drive Requests ({{ collect($trendSeries)->sum('drives') }})</span>
                    </div>
                </div>
                <svg class="trend-svg" viewBox="0 0 {{ $chartWidth }} {{ $chartHeight }}" role="img" aria-label="Leads and test drives trend">
                    <defs>
                        <linearGradient id="leadFill" x1="0" y1="0" x2="0" y2="1">
                            <stop offset="0%" stop-color="#1d72f3" stop-opacity="0.22" />
                            <stop offset="100%" stop-color="#1d72f3" stop-opacity="0.01" />
                        </linearGradient>
                        <linearGradient id="driveFill" x1="0" y1="0" x2="0" y2="1">
                            <stop offset="0%" stop-color="#8b5cf6" stop-opacity="0.18" />
                            <stop offset="100%" stop-color="#8b5cf6" stop-opacity="0.01" />
                        </linearGradient>
                    </defs>
                    @for($g = 0; $g <= 4; $g++)
                        @php
                            $gy = round($padTop + ($g / 4) * $plotH, 1);
                            $gVal = (int) round($maxVal * (1 - ($g / 4)));
                        @endphp
                        <line x1="{{ $padLeft }}" y1="{{ $gy }}" x2="{{ $chartWidth - $padRight }}" y2="{{ $gy }}" stroke="#e6e8ee" stroke-width="1" />
                        <text x="{{ $padLeft - 6 }}" y="{{ $gy + 4 }}" text-anchor="end" font-size="10" fill="#6b7280">{{ $gVal }}</text>
                    @endfor

                    @if($leadArea !== '')
                        <polygon points="{{ $leadArea }}" fill="url(#leadFill)" />
                        <polyline points="{{ $leadLine }}" fill="none" stroke="#1d72f3" stroke-width="2.5" stroke-linejoin="round" stroke-linecap="round" />
                    @endif
                    @if($driveArea !== '')
                        <polygon points="{{ $driveArea }}" fill="url(#driveFill)" />
                        <polyline points="{{ $driveLine }}" fill="none" stroke="#8b5cf6" stroke-width="2.2" stroke-linejoin="round" stroke-linecap="round" />
                    @endif

                    @foreach($leadPts as $idx => $p)
                        @if($idx % $labelStep === 0 || $idx === $pointCount - 1)
                            <text x="{{ $p['x'] }}" y="{{ $chartHeight - 6 }}" text-anchor="middle" font-size="10" fill="#6b7280">{{ $p['label'] }}</text>
                        @endif
                        <circle cx="{{ $p['x'] }}" cy="{{ $p['y'] }}" r="3.5" fill="#ffffff" stroke="#1d72f3" stroke-width="2">
                            <title>{{ $p['label'] }}: {{ $p['val'] }} leads</title>
                        </circle>
                    @endforeach
                    @foreach($drivePts as $p)
                        <circle cx="{{ $p['x'] }}" cy="{{ $p['y'] }}" r="3" fill="#ffffff" stroke="#8b5cf6" stroke-width="2">
                            <title>{{ $p['label'] }}: {{ $p['val'] }} test drive requests</title>
                        </circle>
                    @endforeach
                </svg>
            </section>

            <section class="card" aria-labelledby="leaderboard-heading">
                <div class="section-head">
                    <h2 id="leaderboard-heading">Salesperson Performance</h2>
                    <a href="{{ route('admin.analytics', $leadDrilldownFilters).'#salesperson-performance' }}">View All &rarr;</a>
                </div>
                <div class="table-responsive">
                    <table class="resource-table" aria-label="Top salespeople">
                        <thead>
                            <tr>
                                <th scope="col">#</th>
                                <th scope="col">Salesperson</th>
                                <th scope="col">Leads</th>
                                <th scope="col">Test Drives Booked</th>
                                <th scope="col">Referrals</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($topSalespeople as $index => $person)
                                @php $rank = $index + 1; @endphp
                                <tr>
                                    <td data-label="#">
                                        <span class="rank-pill {{ $rank <= 3 ? 'rank-pill--'.$rank : '' }}">{{ $rank }}</span>
                                    </td>
                                    <td data-label="Salesperson">{{ $person->name }}</td>
                                    <td data-label="Leads">{{ $person->leads_count }}</td>
                                    <td data-label="Test Drives Booked">{{ $person->booked_count }}</td>
                                    <td data-label="Referrals">{{ $person->referred_count }}</td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="5" class="empty-cell">No salesperson activity yet.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </section>
        </div>

        <div class="analytics-grid analytics-grid--bottom">
            <section class="card" aria-labelledby="stands-bar-heading">
                <div class="section-head">
                    <h2 id="stands-bar-heading">Leads by Auto Stand</h2>
                    <a href="{{ route('admin.stands.index') }}">View All &rarr;</a>
                </div>
                @php $maxStandLeads = max(1, (int) ($topStands->max('leads_count') ?? 1)); @endphp
                <div class="stand-bars">
                    @forelse($topStands as $stand)
                        @php $pct = (int) round(($stand->leads_count / $maxStandLeads) * 100); @endphp
                        <div class="stand-bar-row">
                            <span class="stand-bar-name" title="{{ $stand->name }}">{{ $stand->name }}</span>
                            <div class="stand-bar-track" aria-hidden="true">
                                <div class="stand-bar-fill" style="width: {{ $pct }}%;"></div>
                            </div>
                            <span class="stand-bar-count">{{ number_format($stand->leads_count) }}</span>
                        </div>
                    @empty
                        <p class="muted">No active auto stands found.</p>
                    @endforelse
                </div>
            </section>

            <section class="card" aria-labelledby="status-donut-heading">
                <div class="section-head">
                    <h2 id="status-donut-heading">Lead Status Overview</h2>
                    <a href="{{ route('admin.analytics').'#lead-funnel' }}">Lead Status &rarr;</a>
                </div>
                @php
                    $radius = 56;
                    $circumference = 2 * pi() * $radius;
                    $donutTotal = max(1, $stats['total_leads']);
                    $offset = 0.0;
                @endphp
                <div class="donut-wrap">
                    <svg class="donut-svg" viewBox="0 0 150 150" role="img" aria-label="Lead status distribution">
                        <circle cx="75" cy="75" r="{{ $radius }}" fill="none" stroke="#eef0f4" stroke-width="22" />
                        @if($stats['total_leads'] > 0)
                            @foreach($statusSlices as $slice)
                                @if($slice['count'] > 0)
                                    @php
                                        $segLen = ($slice['count'] / $donutTotal) * $circumference;
                                    @endphp
                                    <circle
                                        cx="75"
                                        cy="75"
                                        r="{{ $radius }}"
                                        fill="none"
                                        stroke="{{ $slice['color'] }}"
                                        stroke-width="22"
                                        stroke-dasharray="{{ round($segLen, 2) }} {{ round($circumference, 2) }}"
                                        stroke-dashoffset="{{ round(-$offset, 2) }}"
                                        transform="rotate(-90 75 75)"
                                    />
                                    @php $offset += $segLen; @endphp
                                @endif
                            @endforeach
                        @endif
                        <text x="75" y="72" text-anchor="middle" font-size="22" font-weight="800" fill="#222327">{{ number_format($stats['total_leads']) }}</text>
                        <text x="75" y="90" text-anchor="middle" font-size="11" font-weight="600" fill="#5b5e66">Total Leads</text>
                    </svg>

                    <div class="donut-legend">
                        @foreach($statusSlices as $slice)
                            @php
                                $slicePct = $stats['total_leads'] > 0 ? number_format(($slice['count'] / $stats['total_leads']) * 100, 1) : '0.0';
                            @endphp
                            <div class="donut-legend-row">
                                <span class="donut-legend-left">
                                    <span class="donut-swatch" style="background: {{ $slice['color'] }};"></span>
                                    {{ $slice['label'] }}
                                </span>
                                <span>
                                    <span class="donut-legend-val">{{ number_format($slice['count']) }}</span>
                                    <span class="donut-legend-pct">({{ $slicePct }}%)</span>
                                </span>
                            </div>
                        @endforeach
                    </div>
                </div>
            </section>
        </div>
    @elseif(($mode ?? 'basic') === 'showroom')
        <div class="kpi-grid" aria-label="Showroom test drive metrics">
            <a class="kpi-card kpi-card--blue" href="{{ route('admin.test-drives.index') }}">
                <span class="kpi-icon"><x-ui.icon name="stand" /></span>
                <div class="kpi-body">
                    <span class="kpi-label">Scheduled Test Drives</span>
                    <span class="kpi-value">{{ $showroomStats['total'] }}</span>
                    <span class="kpi-delta">Your showroom</span>
                </div>
            </a>
            <a class="kpi-card kpi-card--amber" href="{{ route('admin.test-drives.index') }}">
                <span class="kpi-icon"><x-ui.icon name="tune" /></span>
                <div class="kpi-body">
                    <span class="kpi-label">Pending Attendance</span>
                    <span class="kpi-value">{{ $showroomStats['pending'] }}</span>
                    <span class="kpi-delta">Awaiting confirmation</span>
                </div>
            </a>
            <a class="kpi-card kpi-card--green" href="{{ route('admin.test-drives.index') }}">
                <span class="kpi-icon"><x-ui.icon name="check" /></span>
                <div class="kpi-body">
                    <span class="kpi-label">Attended</span>
                    <span class="kpi-value">{{ $showroomStats['attended'] }}</span>
                    <span class="kpi-delta">No-show: {{ $showroomStats['no_show'] }}</span>
                </div>
            </a>
        </div>
    @endif
@endsection
