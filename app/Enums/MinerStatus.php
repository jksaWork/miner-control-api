<?php

namespace App\Enums;

/**
 * Last known state of a miner, written by the polling job (miners.status).
 */
enum MinerStatus: string
{
    /** The device reported it is mining. */
    case Online = 'online';

    /** The device answered and reported it is not mining. */
    case Offline = 'offline';

    /**
     * Our own value: the device did not answer in time or answered with broken data.
     * A device can never set it.
     */
    case Unreachable = 'unreachable';

    /**
     * Statuses a device is allowed to report. Any other value from a device
     * is treated as broken data and is never saved.
     *
     * @return list<self>
     */
    public static function reportable(): array
    {
        return [self::Online, self::Offline];
    }
}
