<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Input for POST /api/admin/miners.
 *
 * pool_url / worker_name are deliberately not accepted: admins never set them.
 * Anything not listed here is dropped by validated().
 */
class StoreMinerRequest extends FormRequest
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
        $port = $this->integer('port');

        // ip + port together identify one device (also a unique index in the DB).
        $uniqueAddress = Rule::unique('miners')->where('port', $port);

        return [
            'ip' => ['required', 'ip', $uniqueAddress],
            'port' => ['required', 'integer', 'between:1,65535'],
            'customer_id' => ['nullable', 'integer', 'exists:customers,id'],
        ];
    }

    /**
     * Clearer error messages for the rules that need them.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['ip.unique' => 'A miner with this IP and port is already registered.'];
    }
}
