<?php

namespace App\Http\Controllers\Master;

use App\Http\Controllers\Controller;
use App\Http\Requests\ShowroomRequest;
use App\Http\Resources\ShowroomResource;
use App\Models\Showroom;
use App\Services\MasterData;
use App\Services\TargetRules;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ShowroomController extends Controller
{
    public function index(Request $request, TargetRules $rules)
    {
        $showrooms = Showroom::orderBy('name')->orderBy('id')->paginate(20);
        $attendanceRadius = $rules->value('attendance_radius_metres');

        return $request->routeIs('api.*')
            ? ShowroomResource::collection($showrooms)
            : view('master.showrooms.index', compact('showrooms', 'attendanceRadius'));
    }

    public function show(Showroom $showroom): ShowroomResource
    {
        return new ShowroomResource($showroom);
    }

    public function create(TargetRules $rules): View
    {
        return $this->edit(new Showroom(['active' => true]), $rules);
    }

    public function edit(Showroom $showroom, TargetRules $rules): View
    {
        $attendanceRadius = $rules->value('attendance_radius_metres');

        return view('master.showrooms.form', compact('showroom', 'attendanceRadius'));
    }

    public function store(ShowroomRequest $request, MasterData $masterData)
    {
        $showroom = $masterData->save(new Showroom, $request->validated(), $request->user());

        return $request->routeIs('api.*')
            ? (new ShowroomResource($showroom))->response()->setStatusCode(201)
            : redirect()->route('admin.showrooms.index')->with('success', 'Showroom created.');
    }

    public function update(ShowroomRequest $request, Showroom $showroom, MasterData $masterData)
    {
        $showroom = $masterData->save($showroom, $request->validated(), $request->user());

        return $request->routeIs('api.*')
            ? new ShowroomResource($showroom)
            : redirect()->route('admin.showrooms.index')->with('success', 'Showroom updated.');
    }
}
