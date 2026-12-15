<?php

namespace App\Http\Controllers\Master;

use App\Http\Controllers\Controller;
use App\Http\Requests\OperationsReportRequest;
use App\Models\AuditLog;
use App\Services\OperationsReport;
use App\Support\DisplayTime;
use App\Support\MobileNumber;
use Illuminate\Support\Arr;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportExportController extends Controller
{
    public function leads(OperationsReportRequest $request, OperationsReport $reports): StreamedResponse
    {
        $filters = $request->validated();
        $actor = $request->user();
        AuditLog::record($actor, $actor, null, Arr::except($filters, ['query']), action: 'report.leads_exported');
        $leads = $reports->leads($filters)->with(['stand:id,name', 'salesperson:id,name'])->lazyById(250);
        $fullNumber = config('udo.lead_number_visibility') === 'full';

        return $this->csv('leads.csv', ['Lead ID', 'Driver', 'Mobile', 'Classification', 'Status', 'Source', 'Auto stand', 'Salesperson', 'Created (IST)'],
            function () use ($leads, $fullNumber): iterable {
                foreach ($leads as $lead) {
                    yield [
                        $lead->id, $lead->name, $fullNumber ? $lead->wa_number : MobileNumber::mask($lead->wa_number),
                        $lead->classification->label(), $lead->status->label(), $lead->sourceLabel(),
                        $lead->stand?->name, $lead->salesperson?->name, DisplayTime::format($lead->created_at),
                    ];
                }
            });
    }

    public function performance(OperationsReportRequest $request, OperationsReport $reports): StreamedResponse
    {
        $filters = $request->safe()->only(['from', 'to', 'salesperson_id', 'stand_id', 'classification']);
        $actor = $request->user();
        AuditLog::record($actor, $actor, null, $filters, action: 'report.performance_exported');
        $staff = $reports->performance($filters)->orderBy('name')->orderBy('id')->cursor();

        return $this->csv('salesperson-performance.csv', ['Salesperson', 'Visits', 'Leads', 'Scheduled test drives', 'Attended', 'Purchased', 'Referral leads'],
            function () use ($staff): iterable {
                foreach ($staff as $person) {
                    yield [$person->name, $person->visits_count, $person->leads_count, $person->booked_count,
                        $person->attended_count, $person->purchased_count, $person->referred_count];
                }
            });
    }

    private function csv(string $filename, array $headings, callable $rows): StreamedResponse
    {
        return response()->streamDownload(function () use ($headings, $rows): void {
            $output = fopen('php://output', 'wb');
            try {
                fwrite($output, "\xEF\xBB\xBF");
                fputcsv($output, $headings, escape: '');
                foreach ($rows() as $row) {
                    $safe = array_map(function ($value) {
                        return is_string($value) && preg_match('/\A[\p{Z}\x00-\x20]*[=+\-@]/u', $value)
                            ? "'".$value : $value;
                    }, $row);
                    fputcsv($output, $safe, escape: '');
                }
            } finally {
                fclose($output);
            }
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }
}
