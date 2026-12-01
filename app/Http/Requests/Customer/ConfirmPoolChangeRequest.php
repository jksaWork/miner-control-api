<?php

namespace App\Http\Requests\Customer;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Input for POST /api/customer/pool-changes/{pendingChange}/confirm (step 2).
 */
class ConfirmPoolChangeRequest extends FormRequest
{
    /**
     * Who may send this request. Access is already checked by the route
     * middleware (auth:sanctum + token ability), so this always allows.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Validation rules. Failing input gets a 422 with field errors; only these
     * fields reach the service, through validated().
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'digits:6'],
        ];
    }
}
