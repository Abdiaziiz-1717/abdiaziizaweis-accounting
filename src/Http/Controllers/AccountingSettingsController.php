<?php

namespace Abdiaziizaweis\Accounting\Http\Controllers;

use Abdiaziizaweis\Accounting\Contracts\AccountingAuditInterface;
use Abdiaziizaweis\Accounting\Contracts\AccountingAuthInterface;
use Abdiaziizaweis\Accounting\Contracts\AccountingContextInterface;
use Abdiaziizaweis\Accounting\Database\Migration\TenancySchemaHelper;
use Abdiaziizaweis\Accounting\Http\Controllers\BaseController;
use Abdiaziizaweis\Accounting\Models\AccountingBranchSetting;
use Illuminate\Http\Request;

class AccountingSettingsController extends BaseController
{
    protected $model = AccountingBranchSetting::class;

    protected $ownershipEnabled = false;

    public function show($id = null)
    {
        $settings = $this->firstOrCreateSettings();

        return $this->successResponse($settings);
    }

    public function update(Request $request, $id = null)
    {
        $validated = $request->validate([
            'first_month_financial_year' => 'sometimes|required|integer|min:1|max:12',
            'accounting_method' => 'sometimes|required|in:accrual,cash',
            'close_the_books' => 'sometimes|boolean',
            'closing_date' => 'nullable|date',
            'enable_account_numbers' => 'sometimes|boolean',
        ]);

        $settings = $this->firstOrCreateSettings();
        $settings->update($validated);

        return $this->successResponse($settings->fresh(), 'Accounting settings updated');
    }

    public function closePeriod(Request $request)
    {
        $validated = $request->validate([
            'closing_date' => 'required|date',
        ]);

        $settings = $this->firstOrCreateSettings([
            'first_month_financial_year' => 1,
            'accounting_method' => 'accrual',
        ]);

        $settings->update([
            'close_the_books' => true,
            'closing_date' => $validated['closing_date'],
        ]);

        $this->audit('period.closed', $settings, [
            'closing_date' => $validated['closing_date'],
        ]);

        return $this->successResponse($settings->fresh(), 'Accounting period closed');
    }

    public function reopenPeriod()
    {
        $settings = $this->firstOrCreateSettings();

        $settings->update([
            'close_the_books' => false,
        ]);

        $this->audit('period.reopened', $settings);

        return $this->successResponse($settings->fresh(), 'Accounting period reopened');
    }

    /**
     * @param  array<string, mixed>  $defaults
     */
    protected function firstOrCreateSettings(array $defaults = []): AccountingBranchSetting
    {
        $context = app(AccountingContextInterface::class);
        $attrs = TenancySchemaHelper::filterTenantAttributes(array_merge([
            'organization_id' => $context->getOrganizationId(),
            'branch_id' => $context->getBranchId(),
            'first_month_financial_year' => 1,
            'accounting_method' => 'accrual',
            'close_the_books' => false,
            'enable_account_numbers' => false,
        ], $defaults));

        if (TenancySchemaHelper::isSingleTenant()) {
            $existing = AccountingBranchSetting::query()->orderBy('id')->first();

            return $existing ?? AccountingBranchSetting::query()->create($attrs);
        }

        $match = TenancySchemaHelper::filterTenantAttributes([
            'organization_id' => $context->getOrganizationId(),
            'branch_id' => $context->getBranchId(),
        ]);

        return AccountingBranchSetting::query()->firstOrCreate($match, $attrs);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    protected function audit(string $event, AccountingBranchSetting $settings, array $extra = []): void
    {
        app(AccountingAuditInterface::class)->log(
            $event,
            'AccountingBranchSetting',
            (int) $settings->id,
            $extra,
            app(AccountingAuthInterface::class)->userOrNull()?->getAuthIdentifier()
                ? (int) app(AccountingAuthInterface::class)->userOrNull()->getAuthIdentifier()
                : null,
        );
    }
}
