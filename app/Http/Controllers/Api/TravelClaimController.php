<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\TravelClaimRequest;
use App\Http\Resources\TravelClaimResource;
use App\Models\WorkActivity;
use App\Services\TravelClaims;
use Illuminate\Http\JsonResponse;

class TravelClaimController extends Controller
{
    public function store(TravelClaimRequest $request, int $activity, TravelClaims $claims): JsonResponse
    {
        $trip = WorkActivity::where('salesperson_id', $request->user()->id)->findOrFail($activity);
        $files = array_filter([
            'odometer_photo' => $request->file('odometer_photo'),
            'receipt' => $request->file('receipt'),
        ]);
        $claim = $claims->submit($trip, $request->user(), $request->validated('vehicle_type'), $files);

        return (new TravelClaimResource($claim))->response()->setStatusCode(201);
    }
}
