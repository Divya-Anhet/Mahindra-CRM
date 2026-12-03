<?php

namespace App\Http\Controllers\Master;

use App\Http\Controllers\Controller;
use App\Http\Requests\ShowroomRequest;
use App\Http\Resources\ShowroomResource;
use App\Models\Showroom;
use App\Services\MasterData;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ShowroomController extends Controller
{
    public function index(Request $request)
    {
        $showrooms = Showroom::orderBy('name')->orderBy('id')->paginate(20);

        return $request->routeIs('api.*')
            ? ShowroomResource::collection($showrooms)
            : view('master.showrooms.index', compact('showrooms'));
    }

    public function show(Showroom $showroom): ShowroomResource
    {
        return new ShowroomResource($showroom);
    }

    public function create(): View
    {
        return $this->edit(new Showroom(['active' => true]));
    }

    public function edit(Showroom $showroom): View
    {
        return view('master.showrooms.form', compact('showroom'));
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
