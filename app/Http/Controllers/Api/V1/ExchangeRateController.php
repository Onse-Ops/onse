<?php

namespace App\Http\Controllers\Api\V1;

use App\Ledger\Fx\ManualRates;
use App\Support\BatchRunner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Manual exchange rates, quoted per 1 EUR; never overwritten by the daily feeds. */
class ExchangeRateController extends ApiController
{
    public function store(Request $request): JsonResponse
    {
        $user = $this->actor($request);
        $data = $request->validate([
            'atomic' => ['nullable', 'boolean'],
            'rates' => ['required', 'array', 'list', 'min:1', 'max:500'],
            'rates.*' => ['array'],
        ]);
        $rates = app(ManualRates::class);
        $result = BatchRunner::run(array_values((array) $request->input('rates')), fn (array $item) => $rates->save($item, $user), false, (bool) ($data['atomic'] ?? false));

        return response()->json($result, $result['failed'] > 0 && $result['ok'] === 0 ? 422 : 200);
    }
}
