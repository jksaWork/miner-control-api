<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\IndexAuditLogsRequest;
use App\Http\Resources\AuditLogResource;
use App\Services\AuditLogService;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Read the audit trail: /api/admin/audit-logs.
 */
class AuditLogController extends Controller
{
    /**
     * @param  AuditLogService  $auditLogService  audit trail queries
     */
    public function __construct(private readonly AuditLogService $auditLogService) {}

    /**
     * GET /audit-logs?miner_id=&action= — cursor-paginated, newest first.
     */
    public function index(IndexAuditLogsRequest $request): AnonymousResourceCollection
    {
        $filters = $request->validated();

        $auditLogs = $this->auditLogService->paginate($filters);

        return AuditLogResource::collection($auditLogs);
    }
}
