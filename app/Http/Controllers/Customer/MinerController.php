<?php

namespace App\Http\Controllers\Customer;

use App\Http\Controllers\Controller;
use App\Http\Resources\MinerResource;
use App\Services\MinerService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * The customer's own miners: /api/customer/miners.
 */
class MinerController extends Controller
{
    /**
     * @param  MinerService  $minerService  miner queries scoped to the customer
     */
    public function __construct(private readonly MinerService $minerService) {}

    /**
     * GET /miners — only the logged-in customer's miners.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $customer = $request->user();

        $miners = $this->minerService->paginateForCustomer($customer);

        return MinerResource::collection($miners);
    }

    /**
     * GET /miners/{miner} — 404 if the miner is not theirs.
     */
    public function show(Request $request, int $miner): MinerResource
    {
        $customer = $request->user();

        $foundMiner = $this->minerService->findForCustomer($customer, $miner);

        return new MinerResource($foundMiner);
    }
}
