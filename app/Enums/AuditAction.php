<?php

namespace App\Enums;

/**
 * What happened to a miner, stored in miner_audit_logs.action.
 */
enum AuditAction: string
{
    /** The owner confirmed a new pool URL / worker name. */
    case PoolChanged = 'pool_changed';

    /** An admin gave the miner to a customer (or to a different customer). */
    case MinerAssigned = 'miner_assigned';

    /** An admin took the miner away from its customer. */
    case MinerUnassigned = 'miner_unassigned';
}
