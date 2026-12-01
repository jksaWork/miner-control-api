<?php

namespace App\Services;

use App\Enums\AuditAction;
use App\Exceptions\InvalidConfirmationCodeException;
use App\Mail\PoolChangeCodeMail;
use App\Models\Customer;
use App\Models\Miner;
use App\Models\PendingPoolChange;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;

/**
 * The owner changes a miner's pool URL and worker name in two steps:
 * 1. request: a 6-digit code is emailed, nothing changes yet;
 * 2. confirm: with the right code the change is applied and audited.
 *
 * Guessing protection: a code dies after MAX_ATTEMPTS wrong tries, and new
 * codes are capped per hour and per day (rate limiter "pool-change-request"),
 * so a stolen token can only make (codes per day x 5) guesses a day against
 * 1,000,000 codes (75 with the current config/rate_limits.php).
 */
class PoolChangeService
{
    /**
     * How long an emailed code stays valid.
     */
    private const CODE_TTL_MINUTES = 10;

    /**
     * Wrong codes allowed per pending change before it is cancelled.
     */
    public const MAX_ATTEMPTS = 5;

    /**
     * @param  AuditLogService  $auditLogService  writes the pool_changed audit row
     */
    public function __construct(private readonly AuditLogService $auditLogService) {}

    /**
     * Step 1: save the requested change and email a code to the owner.
     *
     * The miner is not touched yet. The email repeats the requested values,
     * so an owner can spot a request they did not make. A new request
     * cancels any older open request for the same miner (only the newest code works).
     *
     * @param  Customer  $customer  the logged-in customer
     * @param  int  $minerId  miner id from the URL (another customer's miner gives 404)
     * @param  array{pool_url: string, worker_name: string}  $data  validated input
     */
    public function requestChange(Customer $customer, int $minerId, array $data): PendingPoolChange
    {
        $code = $this->generateCode();
        $codeHash = Hash::make($code); // only the hash is stored
        $expiresAt = now()->addMinutes(self::CODE_TTL_MINUTES);

        $pending = DB::transaction(function () use ($customer, $minerId, $data, $codeHash, $expiresAt) {
            // Lock order everywhere: miner row first, then its pending changes
            // (same as confirmChange and MinerService). Locking the miner also
            // serialises two parallel requests, so only one code stays open,
            // and checks ownership under the lock.
            /** @var Miner $miner */
            $miner = $customer->miners()->lockForUpdate()->findOrFail($minerId);

            // Only the newest request for a miner is valid.
            $miner->pendingPoolChanges()->open()->update(['cancelled_at' => now()]);

            $newPending = $miner->pendingPoolChanges()->create([
                'customer_id' => $customer->id,
                'new_pool_url' => $data['pool_url'],
                'new_worker_name' => $data['worker_name'],
                'code_hash' => $codeHash,
                'expires_at' => $expiresAt,
            ]);

            $newPending->setRelation('miner', $miner);

            return $newPending;
        });

        // Queued (and encrypted in the queue), so a slow mail server never blocks this request.
        $codeMail = new PoolChangeCodeMail($customer, $pending->miner, $pending, $code);
        Mail::to($customer)->send($codeMail);

        return $pending;
    }

    /**
     * Step 2: if the code is right, apply the change and write the audit row,
     * in one transaction.
     *
     * @param  Customer  $customer  the logged-in customer
     * @param  int  $pendingId  pending change id from the URL (someone else's gives 404)
     * @param  string  $code  the 6-digit code from the email
     * @param  string|null  $ip  client IP (for the audit row)
     * @return Miner the miner with its new pool/worker
     *
     * @throws InvalidConfirmationCodeException when the code is wrong, expired, used or cancelled (HTTP 422)
     */
    public function confirmChange(Customer $customer, int $pendingId, string $code, ?string $ip): Miner
    {
        $pending = PendingPoolChange::query()->where('customer_id', $customer->id)->findOrFail($pendingId);

        // A dead code (expired, used, cancelled, too many wrong tries) fails without counting.
        if (! $pending->isUsable()) {
            throw new InvalidConfirmationCodeException;
        }

        // Checked before the transaction: bcrypt is slow and must not hold row locks.
        $codeMatches = Hash::check($code, $pending->code_hash);
        if (! $codeMatches) {
            $this->registerWrongAttempt($pending);

            throw new InvalidConfirmationCodeException;
        }

        $updatedMiner = DB::transaction(function () use ($customer, $pending, $ip) {
            // Ownership is checked again, because the miner may have been
            // reassigned after the code was sent.
            // Lock order: miner first, then the pending change (same as requestChange / MinerService).
            /** @var Miner $miner */
            $miner = $customer->miners()->lockForUpdate()->findOrFail($pending->miner_id);
            $lockedPending = PendingPoolChange::query()->lockForUpdate()->findOrFail($pending->id);

            // Checked again under the lock, so two parallel requests can't both use one code.
            if (! $lockedPending->isUsable()) {
                throw new InvalidConfirmationCodeException;
            }

            $oldValues = ['pool_url' => $miner->pool_url, 'worker_name' => $miner->worker_name];
            $newValues = ['pool_url' => $lockedPending->new_pool_url, 'worker_name' => $lockedPending->new_worker_name];

            $miner->pool_url = $lockedPending->new_pool_url;
            $miner->worker_name = $lockedPending->new_worker_name;
            $miner->save();

            $lockedPending->confirmed_at = now();
            $lockedPending->save();

            $this->auditLogService->record(AuditAction::PoolChanged, $customer, $miner, $oldValues, $newValues, $ip);

            return $miner;
        });

        return $updatedMiner;
    }

    /**
     * A random 6-digit code, zero-padded (e.g. "004217"), from a cryptographically secure source.
     */
    private function generateCode(): string
    {
        $number = random_int(0, 999_999);

        return str_pad((string) $number, 6, '0', STR_PAD_LEFT);
    }

    /**
     * Count one wrong code and cancel the pending change once MAX_ATTEMPTS is reached.
     * Both statements are single atomic UPDATEs, so parallel wrong guesses are all counted.
     *
     * @param  PendingPoolChange  $pending  the change the wrong code was tried on
     */
    private function registerWrongAttempt(PendingPoolChange $pending): void
    {
        PendingPoolChange::query()->whereKey($pending->id)->increment('attempts');

        PendingPoolChange::query()
            ->whereKey($pending->id)
            ->where('attempts', '>=', self::MAX_ATTEMPTS)
            ->whereNull('cancelled_at')
            ->update(['cancelled_at' => now()]);
    }
}
