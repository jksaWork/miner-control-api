<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Input for PUT /api/admin/customers/{customer}.
 */
class UpdateCustomerRequest extends FormRequest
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
        $customerId = (int) $this->route('customer');

        // The email must stay unique; the customer being updated is ignored.
        $uniqueEmail = Rule::unique('customers', 'email')->ignore($customerId);

        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', $uniqueEmail],
            'password' => ['nullable', 'string', 'min:8', 'max:255'], // empty = keep current
        ];
    }
}
