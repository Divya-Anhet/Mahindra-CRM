<?php

namespace App\Http\Controllers\Master;

use App\Http\Controllers\Controller;
use App\Http\Requests\StandThresholdRequest;
use App\Models\StandThreshold;
use App\Services\MasterData;
use Illuminate\Http\Request;

class StandThresholdController extends Controller
{
    public function show(Request $request)
    {
        $thresholds = StandThreshold::with('updatedBy')->find(StandThreshold::ID) ?? new StandThreshold;

        return $request->routeIs('api.*')
            ? response()->json(['data' => $this->fields($thresholds)])
            : view('master.stands.thresholds', compact('thresholds'));
    }

    public function update(StandThresholdRequest $request, MasterData $masterData)
    {
        $thresholds = StandThreshold::firstOrCreate(['id' => StandThreshold::ID]);

        $thresholds = $masterData->save($thresholds, [
            ...$request->validated(),
            'warm_max' => config('udo.warm_category_enabled') ? $request->validated('warm_max') : null,
            'updated_by' => $request->user()->id,
        ], $request->user());

        return $request->routeIs('api.*')
            ? response()->json(['data' => $this->fields($thresholds)])
            : redirect()->route('admin.stand-thresholds.show')->with('success', 'Stand thresholds updated.');
    }

    private function fields(StandThreshold $thresholds): array
    {
        return [
            'weak_max' => $thresholds->weak_max,
            'warm_max' => config('udo.warm_category_enabled') ? $thresholds->warm_max : null,
            'hot_min' => $thresholds->hot_min,
        ];
    }
}
