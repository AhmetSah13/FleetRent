<?php

namespace App\Features\Rentals\Requests;

use App\Shared\Enums\RentalStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Kiralama güncelleme validasyon kuralları.
 */
class UpdateRentalRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // Vehicle and dates are immutable after creation: changing them would require
            // releasing the old car and recomputing the price. Cancel and re-create instead.
            'car_id' => ['prohibited'],
            'customer_id' => ['sometimes', 'required', 'exists:customers,id'],
            'start_date' => ['prohibited'],
            'end_date' => ['prohibited'],
            'status' => ['sometimes', Rule::in(RentalStatus::values())],
        ];
    }
}
