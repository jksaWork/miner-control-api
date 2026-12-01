<?php

namespace App\Http\Requests\Admin;

use App\Enums\MinerStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Query string for GET /api/admin/miners.
 */
class IndexMinersRequest extends FormRequest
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
            'customer_id' => ['nullable', 'integer'],
            'status' => ['nullable', Rule::enum(MinerStatus::class)],
            'unassigned' => ['nullable', 'boolean'],
        ];
    }
}
