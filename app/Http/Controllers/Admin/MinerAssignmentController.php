<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AssignMinerRequest;
use App\Http\Resources\MinerResource;
use App\Services\MinerService;
use Illuminate\Http\Request;

/**
 * Give miners to customers and take them back. Both actions are audited.
 */
class MinerAssignmentController extends Controller
{
    /**
     * @param  MinerService  $minerService  assignment logic
     */
    public function __construct(private readonly MinerService $minerService) {}

    /**
     * PATCH /miners/{miner}/assign — set the owner (customer_id).
     */
    public function assign(AssignMinerRequest $request, int $miner): MinerResource
    {
        $customerId = $request->validated('customer_id');
        $admin = $request->user();
        $clientIp = $request->ip();

        $assignedMiner = $this->minerService->assign($miner, $customerId, $admin, $clientIp);

        return new MinerResource($assignedMiner);
    }

    /**
     * PATCH /miners/{miner}/unassign — remove the owner.
     */
    public function unassign(Request $request, int $miner): MinerResource
    {
        $admin = $request->user();
        $clientIp = $request->ip();

        $unassignedMiner = $this->minerService->unassign($miner, $admin, $clientIp);

        return new MinerResource($unassignedMiner);
    }
}
