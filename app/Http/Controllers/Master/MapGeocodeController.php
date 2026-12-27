<?php

namespace App\Http\Controllers\Master;

use App\Http\Controllers\Controller;
use App\Services\MapGeocoder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MapGeocodeController extends Controller
{
    public function search(Request $request, MapGeocoder $geocoder): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['required', 'string', 'min:2', 'max:150'],
        ]);

        $outcome = $geocoder->search($validated['q']);

        return response()->json([
            'data' => $outcome['results'],
            'cached' => $outcome['cached'],
        ]);
    }
}
