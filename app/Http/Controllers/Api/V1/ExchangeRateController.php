<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ExchangeRate;
use Illuminate\Http\Request;

class ExchangeRateController extends Controller
{
    public function publicIndex()
    {
        return response()->json([
            'success' => true,
            'data' => ExchangeRate::where('is_active', true)
                ->get(['from_currency', 'to_currency', 'sell_rate', 'updated_at']),
        ]);
    }

    public function index()
    {
        return response()->json([
            'success' => true,
            'data' => ExchangeRate::where('is_active', true)
                ->get(['from_currency', 'to_currency', 'buy_rate', 'sell_rate', 'fee'])
        ]);
    }
}
