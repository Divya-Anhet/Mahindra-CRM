<?php

namespace App\Http\Controllers\Master;

use App\Http\Controllers\Controller;
use App\Http\Requests\VehicleModelRequest;
use App\Http\Resources\VehicleModelResource;
use App\Models\VehicleModel;
use App\Services\MasterData;
use Illuminate\Http\Request;
use Illuminate\View\View;

class VehicleModelController extends Controller
{
    public function index(Request $request)
    {
        $models = VehicleModel::with(['catalogAssets' => fn ($query) => $query->orderByDesc('id')])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        return $request->routeIs('api.*')
            ? VehicleModelResource::collection($models)
            : view('master.models.index', compact('models'));
    }

    public function create(): View
    {
        return view('master.models.form', ['model' => new VehicleModel(['active' => true, 'sort_order' => 0])]);
    }

    public function store(VehicleModelRequest $request, MasterData $masterData)
    {
        $data = $request->validated();
        $data['sort_order'] = $data['sort_order'] ?? 0;

        $model = $masterData->save(new VehicleModel, $data, $request->user());
        $model->load('catalogAssets');

        return $request->routeIs('api.*')
            ? (new VehicleModelResource($model))->response()->setStatusCode(201)
            : redirect()->route('admin.models.index')->with('success', 'Vehicle model created.');
    }
}
