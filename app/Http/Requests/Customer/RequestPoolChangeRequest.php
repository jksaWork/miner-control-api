<?php

namespace App\Http\Requests\Customer;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Input for POST /api/customer/miners/{miner}/pool-change (step 1).
 */
class RequestPoolChangeRequest extends FormRequest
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
            // stratum+tcp://host:port, e.g. stratum+tcp://btc.pool.example.com:3333
            'pool_url' => ['required', 'string', 'max:255', 'regex:/^stratum\+tcp:\/\/[A-Za-z0-9.-]+:\d{1,5}$/'],
            'worker_name' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9._-]+$/'],
        ];
    }

    /**
     * Clearer error messages for the rules that need them.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'pool_url.regex' => 'The pool URL must look like stratum+tcp://host:port.',
            'worker_name.regex' => 'The worker name may only contain letters, numbers, dots, underscores and dashes.',
        ];
    }
}
