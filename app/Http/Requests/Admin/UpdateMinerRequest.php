<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Input for PUT /api/admin/miners/{miner}.
 *
 * Only ip/port. Ownership changes go through assign/unassign (audited),
 * pool/worker only through the owner's confirmed flow.
 */
class UpdateMinerRequest extends FormRequest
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
        $minerId = (int) $this->route('miner');
        $port = $this->integer('port');

        // ip + port must stay unique; the miner being updated is ignored.
        $uniqueAddress = Rule::unique('miners')->where('port', $port)->ignore($minerId);

        return [
            'ip' => ['required', 'ip', $uniqueAddress],
            'port' => ['required', 'integer', 'between:1,65535'],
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
