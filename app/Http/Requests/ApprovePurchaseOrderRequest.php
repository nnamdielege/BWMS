<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Approving a PO. The overrides and their reasons only matter when it's over budget, or below the
 * supplier's pallet minimum; the service decides that, and who may override the minimum. Authorization is done by route `can:` middleware.
 */
class ApprovePurchaseOrderRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'override' => ['boolean'],
            'override_reason' => ['nullable', 'required_if_accepted:override', 'string', 'max:500'],
            ...self::palletRules(),
        ];
    }

    public function messages(): array
    {
        return ['override_reason.required_if_accepted' => 'Give a reason for approving over budget.'] + self::palletMessages();
    }

    /** Shared with sending and emailing, which check a PO approved before its supplier had a minimum. */
    public static function palletRules(): array
    {
        return [
            'pallet_override' => ['boolean'],
            'pallet_override_reason' => ['nullable', 'required_if_accepted:pallet_override', 'string', 'max:500'],
        ];
    }

    public static function palletMessages(): array
    {
        return ['pallet_override_reason.required_if_accepted' => 'Give a reason for going below the pallet minimum.'];
    }
}
