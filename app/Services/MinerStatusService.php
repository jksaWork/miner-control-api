<?php

namespace App\Services;

use App\Enums\MinerStatus;
use App\Models\Miner;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Asks one miner's device API for its status and saves it.
 *
 * Device data is saved only when it is valid. On any failure (timeout,
 * HTTP error, broken JSON, unknown status) the miner gets our own
 * "unreachable" value. Every poll writes one line to the `miners` log:
 * "Miner poll succeeded" (info, with the status) or "Miner poll failed"
 * (warning, with the reason).
 * Device errors are expected, so they are handled here and never thrown.
 */
class MinerStatusService
{
    /**
     * Max seconds to OPEN the connection to the device (config miners.polling.connect_timeout).
     */
    private readonly float $connectTimeoutSeconds;

    /**
     * Max seconds for the WHOLE request, connect included (config miners.polling.timeout).
     * Short, so a dead device can't hold a queue worker.
     */
    private readonly float $timeoutSeconds;

    /**
     * Read the polling timeouts once from config/miners.php (values come from .env).
     */
    public function __construct()
    {
        $this->connectTimeoutSeconds = config('miners.polling.connect_timeout');
        $this->timeoutSeconds = config('miners.polling.timeout');
    }

    /**
     * Call GET http://{ip}:{port}/status and save the result.
     *
     * @param  Miner  $miner  the miner to poll
     */
    public function poll(Miner $miner): void
    {
        $url = $this->statusUrl($miner);

        try {
            $response = Http::connectTimeout($this->connectTimeoutSeconds)
                ->timeout($this->timeoutSeconds)
                ->withoutRedirecting() // a device must answer itself, never send us to another host
                ->acceptJson()
                ->get($url);
        } catch (ConnectionException $exception) {
            $this->markUnreachable($miner, $url, 'connection failed or timed out', $exception->getMessage());

            return;
        } catch (InvalidArgumentException $exception) {
            // e.g. a URL the HTTP client can't build: the job must not crash every round.
            $this->markUnreachable($miner, $url, 'invalid device address', $exception->getMessage());

            return;
        }

        // Only 2xx counts: a redirect (3xx) or an error (4xx/5xx) is a failed poll.
        if (! $response->successful()) {
            $reason = "HTTP {$response->status()}";
            $this->markUnreachable($miner, $url, $reason);

            return;
        }

        $status = $this->reportedStatus($response);

        if ($status === null) {
            $this->markUnreachable($miner, $url, 'invalid response body');

            return;
        }

        $this->markReported($miner, $url, $status);
    }

    /**
     * Save the status the device reported and log the successful poll.
     *
     * @param  Miner  $miner  the miner that answered
     * @param  string  $url  the URL that was called
     * @param  MinerStatus  $status  the valid status it reported (online or offline)
     */
    private function markReported(Miner $miner, string $url, MinerStatus $status): void
    {
        $this->saveStatus($miner, $status);

        Log::channel('miners')->info('Miner poll succeeded', [
            'miner_id' => $miner->id,
            'url' => $url,
            'status' => $status->value,
        ]);
    }

    /**
     * The status the device reported, or null when the answer is broken.
     *
     * json() returns null for invalid JSON. Anything that is not exactly
     * "online" or "offline" (missing, not a string, unknown, or our own
     * "unreachable") is treated as broken, so it never reaches the database.
     *
     * @param  Response  $response  the device's 2xx answer
     */
    private function reportedStatus(Response $response): ?MinerStatus
    {
        $reportedValue = $response->json('status');

        if (! is_string($reportedValue)) {
            return null;
        }

        $status = MinerStatus::tryFrom($reportedValue);
        $isAllowed = in_array($status, MinerStatus::reportable(), true);

        return $isAllowed ? $status : null;
    }

    /**
     * The device's status URL. An IPv6 address must be wrapped in brackets
     * in a URL (http://[2001:db8::1]:4028/status), otherwise it is not a valid host.
     *
     * @param  Miner  $miner  the miner to poll
     */
    private function statusUrl(Miner $miner): string
    {
        $isIpv6 = filter_var($miner->ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        $host = $isIpv6 ? "[{$miner->ip}]" : $miner->ip;

        return "http://{$host}:{$miner->port}/status";
    }

    /**
     * Save our own "unreachable" status and log why the poll failed.
     *
     * @param  Miner  $miner  the miner that failed
     * @param  string  $url  the URL that was called
     * @param  string  $reason  short reason (timeout, HTTP code, bad body)
     * @param  string|null  $detail  technical detail, e.g. the exception message
     */
    private function markUnreachable(Miner $miner, string $url, string $reason, ?string $detail = null): void
    {
        $this->saveStatus($miner, MinerStatus::Unreachable);

        Log::channel('miners')->warning('Miner poll failed', [
            'miner_id' => $miner->id,
            'url' => $url,
            'reason' => $reason,
            'detail' => $detail,
        ]);
    }

    /**
     * Write only the status column, so a pool change saved at the same moment
     * is never overwritten.
     *
     * @param  Miner  $miner  the miner to update
     * @param  MinerStatus  $status  the new status
     */
    private function saveStatus(Miner $miner, MinerStatus $status): void
    {
        $miner->status = $status;
        $miner->save();
    }
}
