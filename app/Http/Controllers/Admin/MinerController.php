<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\IndexMinersRequest;
use App\Http\Requests\Admin\StoreMinerRequest;
use App\Http\Requests\Admin\UpdateMinerRequest;
use App\Http\Resources\MinerResource;
use App\Services\MinerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

/**
 * Admin miner management: /api/admin/miners.
 * Admins never set pool_url / worker_name; only the owner can.
 */
class MinerController extends Controller
{
    /**
     * @param  MinerService  $minerService  miner management logic
     */
    public function __construct(private readonly MinerService $minerService) {}

    /**
     * GET /miners?status=&customer_id=&unassigned= — cursor-paginated list with owners.
     */
    public function index(IndexMinersRequest $request): AnonymousResourceCollection
    {
        $filters = $request->validated();

        $miners = $this->minerService->paginateAll($filters);

        return MinerResource::collection($miners);
    }

    /**
     * POST /miners — register a miner (ip, port, optional owner). 201 Created.
     */
    public function store(StoreMinerRequest $request): JsonResponse
    {
        $data = $request->validated();
        $admin = $request->user();
        $clientIp = $request->ip();

        $miner = $this->minerService->register($data, $admin, $clientIp);
        $minerResource = new MinerResource($miner);

        return $minerResource->response()->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * GET /miners/{miner} — one miner with its owner.
     */
    public function show(int $miner): MinerResource
    {
        $foundMiner = $this->minerService->find($miner);

        return new MinerResource($foundMiner);
    }

    /**
     * PUT /miners/{miner} — change ip/port only.
     */
    public function update(UpdateMinerRequest $request, int $miner): MinerResource
    {
        $data = $request->validated();

        $updatedMiner = $this->minerService->update($miner, $data);

        return new MinerResource($updatedMiner);
    }

    /**
     * DELETE /miners/{miner} — 204. Audit rows are kept.
     */
    public function destroy(int $miner): Response
    {
        $this->minerService->delete($miner);

        return response()->noContent();
    }
}
