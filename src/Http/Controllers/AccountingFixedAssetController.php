<?php

namespace Abdiaziizaweis\Accounting\Http\Controllers;

use Abdiaziizaweis\Accounting\Enums\DepreciationMethod;
use Abdiaziizaweis\Accounting\Enums\FixedAssetStatus;
use Abdiaziizaweis\Accounting\Http\Controllers\BaseController;
use Abdiaziizaweis\Accounting\Models\AccountingFixedAsset;
use Abdiaziizaweis\Accounting\Services\FixedAssetService;
use Abdiaziizaweis\Accounting\Support\TenantAccountRules;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AccountingFixedAssetController extends BaseController
{
    protected $model = AccountingFixedAsset::class;

    protected $searchableFields = ['name', 'code', 'notes'];

    protected $sortableFields = [
        'id', 'name', 'code', 'cost', 'placed_in_service_date', 'status', 'created_at', 'updated_at',
    ];

    protected $filterableFields = [
        'id', 'name', 'code', 'status', 'method', 'placed_in_service_date', 'cost',
    ];

    protected $defaultSortField = 'placed_in_service_date';

    protected $relationships = [
        'assetAccount:id,name,number,key_name',
        'accumulatedDepreciationAccount:id,name,number,key_name',
        'depreciationExpenseAccount:id,name,number,key_name',
        'scheduleLines',
        'acquisitionJournalEntry:id,number,journal_date',
        'disposalJournalEntry:id,number,journal_date',
    ];

    public function __construct(
        protected FixedAssetService $assets,
    ) {}

    public function store(Request $request)
    {
        $accountRule = TenantAccountRules::exists();
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'code' => ['nullable', 'string', 'max:80'],
            'notes' => ['nullable', 'string'],
            'cost' => ['required', 'numeric', 'min:0.01'],
            'salvage_value' => ['nullable', 'numeric', 'min:0'],
            'method' => ['required', Rule::enum(DepreciationMethod::class)],
            'useful_life_months' => ['nullable', 'integer', 'min:1', 'max:1200'],
            'useful_life_units' => ['nullable', 'numeric', 'min:0.0001'],
            'declining_rate' => ['nullable', 'numeric', 'min:0.000001', 'max:1'],
            'placed_in_service_date' => ['required', 'date'],
            'asset_account_id' => ['nullable', 'integer', $accountRule],
            'accumulated_depreciation_account_id' => ['nullable', 'integer', $accountRule],
            'depreciation_expense_account_id' => ['nullable', 'integer', $accountRule],
            'capitalize' => ['sometimes', 'boolean'],
            'payment_account_id' => ['nullable', 'integer', $accountRule],
        ]);

        try {
            $asset = $this->assets->create($validated);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->errorResponse(
                collect($e->errors())->flatten()->first() ?: 'Could not create fixed asset.',
                $e->errors(),
                422
            );
        }

        return $this->createdResponse($asset->load($this->relationships));
    }

    public function show($id)
    {
        $asset = $this->applyOwnershipScope($this->model::query())->with($this->relationships)->find($id);
        if (! $asset) {
            return $this->notFoundResponse();
        }

        $payload = $asset->toArray();
        $payload['book_value'] = $asset->bookValue();
        $payload['remaining_depreciable'] = $asset->remainingDepreciable();

        return $this->successResponse($payload);
    }

    public function run(Request $request)
    {
        $validated = $request->validate([
            'period' => ['required', 'string', 'regex:/^\d{4}-\d{2}$/'],
        ]);

        try {
            $result = $this->assets->runPeriod($validated['period']);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->errorResponse(
                collect($e->errors())->flatten()->first() ?: 'Depreciation run failed.',
                $e->errors(),
                422
            );
        }

        return $this->successResponse($result, 'Depreciation run completed');
    }

    public function depreciateUnits(Request $request, $id)
    {
        $asset = $this->applyOwnershipScope($this->model::query())->find($id);
        if (! $asset) {
            return $this->notFoundResponse();
        }

        $validated = $request->validate([
            'period' => ['required', 'string', 'regex:/^\d{4}-\d{2}$/'],
            'units' => ['required', 'numeric', 'min:0.0001'],
        ]);

        try {
            $line = $this->assets->depreciateUnits($asset, $validated['period'], (float) $validated['units']);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->errorResponse(
                collect($e->errors())->flatten()->first() ?: 'Units depreciation failed.',
                $e->errors(),
                422
            );
        }

        return $this->successResponse([
            'line' => $line,
            'asset' => $asset->fresh($this->relationships),
        ], 'Units depreciation posted');
    }

    public function dispose(Request $request, $id)
    {
        $asset = $this->applyOwnershipScope($this->model::query())->find($id);
        if (! $asset) {
            return $this->notFoundResponse();
        }

        $accountRule = TenantAccountRules::exists();
        $validated = $request->validate([
            'disposal_date' => ['required', 'date'],
            'proceeds' => ['nullable', 'numeric', 'min:0'],
            'cash_account_id' => ['nullable', 'integer', $accountRule],
        ]);

        try {
            $asset = $this->assets->dispose($asset, $validated);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->errorResponse(
                collect($e->errors())->flatten()->first() ?: 'Disposal failed.',
                $e->errors(),
                422
            );
        }

        return $this->successResponse($asset->load($this->relationships), 'Fixed asset disposed');
    }

    public function index(Request $request)
    {
        $query = $this->applyOwnershipScope($this->model::query());

        $query = $this->applyApiFilters(
            $query,
            $request,
            $this->searchableFields,
            $this->sortableFields,
            $this->defaultSortField,
            $this->defaultSortDirection
        );

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }
        if ($request->filled('method')) {
            $query->where('method', $request->input('method'));
        }

        $query->with([
            'assetAccount:id,name,number,key_name',
            'accumulatedDepreciationAccount:id,name,number,key_name',
            'depreciationExpenseAccount:id,name,number,key_name',
        ]);

        return $this->paginateResponse($query, $request);
    }
}
