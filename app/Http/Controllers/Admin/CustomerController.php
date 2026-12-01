<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\IndexCustomersRequest;
use App\Http\Requests\Admin\StoreCustomerRequest;
use App\Http\Requests\Admin\UpdateCustomerRequest;
use App\Http\Resources\CustomerResource;
use App\Services\CustomerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

/**
 * Admin customer management: /api/admin/customers.
 */
class CustomerController extends Controller
{
    /**
     * @param  CustomerService  $customerService  customer management logic
     */
    public function __construct(private readonly CustomerService $customerService) {}

    /**
     * GET /customers?search= — paginated list with miners_count.
     */
    public function index(IndexCustomersRequest $request): AnonymousResourceCollection
    {
        $search = $request->validated('search');

        $customers = $this->customerService->paginate($search);

        return CustomerResource::collection($customers);
    }

    /**
     * POST /customers — create a customer. 201 Created.
     */
    public function store(StoreCustomerRequest $request): JsonResponse
    {
        $data = $request->validated();

        $customer = $this->customerService->create($data);
        $customerResource = new CustomerResource($customer);

        return $customerResource->response()->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * GET /customers/{customer} — one customer.
     */
    public function show(int $customer): CustomerResource
    {
        $foundCustomer = $this->customerService->find($customer);

        return new CustomerResource($foundCustomer);
    }

    /**
     * PUT /customers/{customer} — update name/email, and the password if sent.
     */
    public function update(UpdateCustomerRequest $request, int $customer): CustomerResource
    {
        $data = $request->validated();

        $updatedCustomer = $this->customerService->update($customer, $data);

        return new CustomerResource($updatedCustomer);
    }

    /**
     * DELETE /customers/{customer} — 204, or 409 while the customer still owns miners.
     */
    public function destroy(int $customer): Response
    {
        $this->customerService->delete($customer);

        return response()->noContent();
    }
}
