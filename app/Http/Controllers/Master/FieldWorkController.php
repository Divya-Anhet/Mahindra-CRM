<?php

namespace App\Http\Controllers\Master;

use App\Enums\StaffRole;
use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\User;
use App\Models\WorkActivity;
use App\Services\FieldWork;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\View\View;

class FieldWorkController extends Controller
{
    public function __invoke(Request $request, FieldWork $fieldWork): View
    {
        $timezone = (string) config('udo.display_timezone', 'Asia/Kolkata');
        $filters = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
            'salesperson_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $date = isset($filters['date']) ? CarbonImmutable::createFromFormat('!Y-m-d', $filters['date'], $timezone) : CarbonImmutable::today($timezone);
        $salespeople = User::where('role', StaffRole::Salesperson)->where('active', true)->with('showroom:id,name')
            ->when($request->user()->role === StaffRole::Manager, fn ($query) => $query->where('manager_id', $request->user()->id))
            ->orderBy('name')->get(['id', 'name', 'showroom_id']);
        $people = isset($filters['salesperson_id']) ? $salespeople->where('id', (int) $filters['salesperson_id'])->values() : $salespeople;

        $dailyKm = collect($fieldWork->dailyKilometresFor($people->modelKeys(), $date));
        $activities = WorkActivity::whereIn('salesperson_id', $people->modelKeys())
            ->where('happened_at', '>=', $date->utc())->where('happened_at', '<', $date->addDay()->utc())
            ->with(['salesperson:id,name', 'customer:id,name', 'claim'])->orderBy('happened_at')->orderBy('id')->paginate(50)->withQueryString();
        $activityKm = $fieldWork->preloadKilometres($activities->getCollection());

        return view('master.field-work.index', [
            'date' => $date,
            'filters' => $filters,
            'salespeople' => $salespeople,
            'people' => $people,
            'attendance' => Attendance::whereIn('salesperson_id', $people->modelKeys())->where('work_date', $date->toDateString())->with('showroom:id,name')->get()->keyBy('salesperson_id'),
            'dailyKm' => $dailyKm,
            'activities' => $activities,
            'activityKm' => $activityKm,
            'fieldWork' => $fieldWork,
        ]);
    }
}
