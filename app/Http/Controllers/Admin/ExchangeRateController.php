<?php

namespace App\Http\Controllers\Admin;

use App\Models\Country;
use App\Models\ExchangeRate;
use App\Services\Admin\ExchangeRateService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class ExchangeRateController extends AdminController
{
    public function __construct(private ExchangeRateService $service) {}

    private function authorizeAction(string $action): void
    {
        Gate::authorize($action.' exchange rates');
    }

    private function data(Request $request): array
    {
        return $request->validate([
            'from_country_id' => ['required', 'integer', 'different:to_country_id'],
            'to_country_id' => ['required', 'integer'],
            'from_currency' => ['required', 'regex:/^[A-Z]{3}$/', 'different:to_currency'],
            'to_currency' => ['required', 'regex:/^[A-Z]{3}$/'],
            'buy_rate' => ['required', 'numeric', 'regex:/^\d{1,12}(\.\d{1,6})?$/', 'gt:0'],
            'sell_rate' => ['required', 'numeric', 'regex:/^\d{1,12}(\.\d{1,6})?$/', 'gt:0'],
            'fee' => ['required', 'regex:/^\d{1,16}(\.\d{1,2})?$/'],
            'minimum_amount' => ['required', 'regex:/^\d{1,16}(\.\d{1,2})?$/'],
            'maximum_amount' => ['required', 'numeric', 'regex:/^\d{1,16}(\.\d{1,2})?$/', 'gte:minimum_amount'],
            'is_active' => ['required', 'boolean'],
        ]);
    }

    public function index(Request $request)
    {
        $this->authorizeAction('view');
        $filters = $request->validate([
            'from_currency' => ['nullable', 'regex:/^[A-Z]{3}$/'],
            'to_currency' => ['nullable', 'regex:/^[A-Z]{3}$/'],
            'from_country_id' => ['nullable', 'integer'], 'to_country_id' => ['nullable', 'integer'],
            'is_active' => ['nullable', 'boolean'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        return response()->json($this->service->index($filters));
    }

    public function options()
    {
        $this->authorizeAction('view');
        return $this->success(Country::where('is_active', true)->orderBy('name')->get(['id', 'name', 'currency']));
    }

    public function store(Request $request)
    {
        $this->authorizeAction('create');
        return $this->success($this->service->save($this->data($request), $request->user()->id), 'Rate created.', 201);
    }

    public function show(ExchangeRate $exchangeRate)
    {
        $this->authorizeAction('view');
        return $this->success($exchangeRate);
    }

    public function update(Request $request, ExchangeRate $exchangeRate)
    {
        $this->authorizeAction('update');
        return $this->success($this->service->save($this->data($request), $request->user()->id, $exchangeRate));
    }

    public function destroy(Request $request, ExchangeRate $exchangeRate)
    {
        $this->authorizeAction('update');
        return $this->success($this->service->deactivate($exchangeRate, $request->user()->id));
    }

    public function history(ExchangeRate $exchangeRate)
    {
        $this->authorizeAction('view');
        return response()->json($this->service->history($exchangeRate));
    }

    public function statistics()
    {
        $this->authorizeAction('view');
        return $this->success(['total' => ExchangeRate::count(), 'active' => ExchangeRate::where('is_active', true)->count()]);
    }

    public function sync()
    {
        $this->authorizeAction('update');
        return response()->json(['success' => false, 'message' => 'Automatic rate synchronization is not configured.'], 422);
    }
}
