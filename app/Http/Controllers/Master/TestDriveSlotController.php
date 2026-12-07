<?php

namespace App\Http\Controllers\Master;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Showroom;
use App\Models\TestDriveSlot;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class TestDriveSlotController extends Controller
{
    public function index()
    {
        return view('master.test_drives.slots', [
            'showrooms' => Showroom::where('active', true)->orderBy('name')->get(),
            'slots' => TestDriveSlot::with('showroom')->where('date', '>=', now('Asia/Kolkata')->toDateString())
                ->orderBy('date')->orderBy('time_slot')->paginate(25),
            'today' => now('Asia/Kolkata')->toDateString(),
        ]);
    }

    public function store(Request $request)
    {
        $fields = $request->validate([
            'showroom_id' => ['required', Rule::exists('showrooms', 'id')->where('active', true)],
            'date' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.now('Asia/Kolkata')->toDateString()],
            'time_slot' => ['required', 'date_format:H:i'],
        ]);
        DB::transaction(function () use ($request, $fields): void {
            $slot = TestDriveSlot::firstOrCreate($fields);
            if ($slot->wasRecentlyCreated) {
                AuditLog::record($request->user(), $slot, null, $fields, action: 'test_drive_slot.created');
            }
        }, 3);

        return redirect()->route('admin.test-drive-slots.index')->with('success', 'Test-drive slot saved.');
    }

    public function update(Request $request, TestDriveSlot $slot)
    {
        $request->validate(['active' => ['required', 'boolean']]);
        DB::transaction(function () use ($request, $slot): void {
            $locked = TestDriveSlot::lockForUpdate()->findOrFail($slot->id);
            $before = ['active' => $locked->active];
            $locked->update(['active' => $request->boolean('active')]);
            AuditLog::record($request->user(), $locked, $before, ['active' => $locked->active], action: 'test_drive_slot.updated');
        }, 3);

        return redirect()->route('admin.test-drive-slots.index')->with('success', 'Slot availability updated.');
    }
}
