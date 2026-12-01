<?php

namespace Tests\Feature\Customer;

use App\Mail\PoolChangeCodeMail;
use App\Models\Customer;
use App\Models\Miner;
use App\Models\MinerAuditLog;
use App\Models\PendingPoolChange;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The owner's two-step pool change (scenarios P1–P12): request → emailed code → confirm.
 *
 * Proves that nothing changes before the code is confirmed, that a confirmed
 * change writes a complete audit row, and that a code can't be guessed,
 * reused, used late or used after it was cancelled.
 */
class PoolChangeConfirmationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * The pool URL every test requests.
     */
    private const NEW_POOL = 'stratum+tcp://new.example.com:3333';

    /**
     * The pool URL the miner has before any change.
     */
    private const CURRENT_POOL = 'stratum+tcp://pool.example.com:3333';

    /**
     * Logged-in customer who owns $miner.
     */
    private Customer $owner;

    /**
     * The owner's miner, currently mining to CURRENT_POOL as rig01.
     */
    private Miner $miner;

    /**
     * Every test runs as the owner, with mail faked so the code can be read from the email.
     */
    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->owner = Customer::factory()->create();
        $this->miner = Miner::factory()->assignedTo($this->owner)->withPool()->create();
        Sanctum::actingAs($this->owner, ['customer']);
    }

    /**
     * P1 — Step 1 answers 202 and emails exactly one code to the owner,
     * but the miner itself is not changed yet and nothing is audited.
     */
    public function test_request_sends_code_and_changes_nothing_yet(): void
    {
        $response = $this->sendPoolChangeRequest();

        $response->assertAccepted();
        $response->assertJsonStructure(['data' => ['id', 'expires_at']]);

        Mail::assertQueued(PoolChangeCodeMail::class, 1);
        Mail::assertQueued(PoolChangeCodeMail::class, function (PoolChangeCodeMail $mail) {
            return $mail->hasTo($this->owner->email);
        });

        $this->assertDatabaseHas('miners', ['id' => $this->miner->id, 'pool_url' => self::CURRENT_POOL]);
        $this->assertDatabaseCount('miner_audit_logs', 0);
    }

    /**
     * P2 — A pool URL that isn't stratum+tcp://host:port and a worker name with
     * invalid characters are rejected (422). No pending change, no email.
     */
    public function test_invalid_pool_url_or_worker_name_returns_422(): void
    {
        $invalidPayload = ['pool_url' => 'http://not-stratum.example.com', 'worker_name' => 'bad name!'];

        $response = $this->postJson("/api/customer/miners/{$this->miner->id}/pool-change", $invalidPayload);

        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['pool_url', 'worker_name']);
        $this->assertDatabaseCount('pending_pool_changes', 0);
        Mail::assertNothingOutgoing();
    }

    /**
     * P3 — The correct code applies the change and writes one audit row with
     * everything the task asks for: who, which miner, old value, new value, IP and time.
     */
    public function test_correct_code_applies_change_and_writes_full_audit_row(): void
    {
        [$pendingId, $code] = $this->requestChange();

        $response = $this->confirm($pendingId, $code);

        $response->assertOk();
        $response->assertJsonPath('data.pool_url', self::NEW_POOL);
        $response->assertJsonPath('data.worker_name', 'rig2');
        $this->assertDatabaseHas('miners', ['id' => $this->miner->id, 'pool_url' => self::NEW_POOL, 'worker_name' => 'rig2']);

        $auditLog = MinerAuditLog::query()->sole();
        $expectedOldValues = ['pool_url' => self::CURRENT_POOL, 'worker_name' => 'rig01'];
        $expectedNewValues = ['pool_url' => self::NEW_POOL, 'worker_name' => 'rig2'];

        $this->assertSame('pool_changed', $auditLog->action->value);
        $this->assertSame('customer', $auditLog->actor_type);        // who
        $this->assertSame($this->owner->id, $auditLog->actor_id);
        $this->assertSame($this->miner->id, $auditLog->miner_id);    // which miner
        $this->assertSame($expectedOldValues, $auditLog->old_values); // old value
        $this->assertSame($expectedNewValues, $auditLog->new_values); // new value
        $this->assertSame('127.0.0.1', $auditLog->ip);               // from where
        $this->assertNotNull($auditLog->created_at);                 // when
    }

    /**
     * P4 — A wrong code is rejected (422); the miner is unchanged and nothing is audited.
     */
    public function test_wrong_code_returns_422_and_changes_nothing(): void
    {
        [$pendingId, $code] = $this->requestChange();
        $wrongCode = $this->wrongCodeFor($code);

        $response = $this->confirm($pendingId, $wrongCode);

        $response->assertUnprocessable();
        $this->assertDatabaseHas('miners', ['id' => $this->miner->id, 'pool_url' => self::CURRENT_POOL]);
        $this->assertDatabaseCount('miner_audit_logs', 0);
    }

    /**
     * P5 — A code is valid for 10 minutes only. After 11 minutes the right code is refused.
     */
    public function test_code_expires_after_10_minutes(): void
    {
        [$pendingId, $code] = $this->requestChange();

        $this->travel(11)->minutes();
        $response = $this->confirm($pendingId, $code);

        $response->assertUnprocessable();
        $this->assertDatabaseCount('miner_audit_logs', 0);
    }

    /**
     * P6 — A code works once. The second confirm is refused and there is still exactly one audit row.
     */
    public function test_code_works_only_once(): void
    {
        [$pendingId, $code] = $this->requestChange();

        $firstConfirm = $this->confirm($pendingId, $code);
        $secondConfirm = $this->confirm($pendingId, $code);

        $firstConfirm->assertOk();
        $secondConfirm->assertUnprocessable();
        $this->assertDatabaseCount('miner_audit_logs', 1);
    }

    /**
     * P7 — A cancelled pending change (e.g. after the miner was reassigned)
     * can't be confirmed, even with the right code.
     */
    public function test_cancelled_pending_change_cannot_be_confirmed(): void
    {
        [$pendingId, $code] = $this->requestChange();
        PendingPoolChange::query()->whereKey($pendingId)->update(['cancelled_at' => now()]);

        $response = $this->confirm($pendingId, $code);

        $response->assertUnprocessable();
        $this->assertDatabaseCount('miner_audit_logs', 0);
    }

    /**
     * P7 (newest code only) — A second request for the same miner cancels the
     * first one, so only the newest code works.
     */
    public function test_new_request_cancels_the_previous_code(): void
    {
        [$firstPendingId, $firstCode] = $this->requestChange();
        $this->requestChange();

        $response = $this->confirm($firstPendingId, $firstCode);

        $response->assertUnprocessable();
    }

    /**
     * P8 — One pool-change call over the per-minute limit (config/rate_limits.php,
     * 8 a minute per customer) is blocked (429),
     * so a stolen token can't spam codes or guess them quickly.
     */
    public function test_pool_change_is_rate_limited_per_minute(): void
    {
        $limit = config('rate_limits.pool_change.per_customer_per_minute');

        for ($request = 1; $request <= $limit; $request++) {
            $response = $this->sendPoolChangeRequest();
            $response->assertAccepted();
        }

        $responseOverLimit = $this->sendPoolChangeRequest();

        $responseOverLimit->assertTooManyRequests();
    }

    /**
     * P9 — The database stores only a hash of the code, never the code itself,
     * so reading the table doesn't give working codes.
     */
    public function test_plain_code_is_never_stored(): void
    {
        [$pendingId, $code] = $this->requestChange();

        $pending = PendingPoolChange::query()->findOrFail($pendingId);

        $this->assertNotSame($code, $pending->code_hash);
        $this->assertTrue(Hash::check($code, $pending->code_hash));
    }

    /**
     * P10 — Guessing protection: after 5 wrong codes the pending change is
     * cancelled, so even the RIGHT code is refused afterwards (422).
     * Each guess is a minute apart so only this rule is tested, not the 5/min rate limit.
     */
    public function test_pending_change_is_cancelled_after_5_wrong_codes(): void
    {
        [$pendingId, $code] = $this->requestChange();
        $wrongCode = $this->wrongCodeFor($code);

        for ($guess = 1; $guess <= 5; $guess++) {
            $this->travel(61)->seconds();

            $wrongGuess = $this->confirm($pendingId, $wrongCode);
            $wrongGuess->assertUnprocessable();
        }

        $pending = PendingPoolChange::query()->findOrFail($pendingId);
        $this->assertSame(5, $pending->attempts);
        $this->assertNotNull($pending->cancelled_at);

        $this->travel(61)->seconds();
        $rightCodeAfterLockout = $this->confirm($pendingId, $code);

        $rightCodeAfterLockout->assertUnprocessable();
        $this->assertDatabaseCount('miner_audit_logs', 0);
    }

    /**
     * P10 (still usable) — 4 wrong codes don't kill the change: the right code still works.
     */
    public function test_right_code_still_works_after_4_wrong_codes(): void
    {
        [$pendingId, $code] = $this->requestChange();
        $wrongCode = $this->wrongCodeFor($code);

        for ($guess = 1; $guess <= 4; $guess++) {
            $this->travel(61)->seconds();

            $wrongGuess = $this->confirm($pendingId, $wrongCode);
            $wrongGuess->assertUnprocessable();
        }

        $this->travel(61)->seconds();
        $rightCode = $this->confirm($pendingId, $code);

        $rightCode->assertOk();
    }

    /**
     * P11 — New codes are capped per hour per customer (config/rate_limits.php,
     * 8 an hour): one request over it is refused (429), even when spread over several minutes.
     * With the 5-wrong-tries rule this limits a stolen token to a few guesses per hour.
     */
    public function test_new_codes_are_limited_per_hour(): void
    {
        $limit = config('rate_limits.pool_change_request.per_customer_per_hour');

        for ($request = 1; $request <= $limit; $request++) {
            $response = $this->sendPoolChangeRequest();
            $response->assertAccepted();

            $this->travel(2)->minutes(); // stay under the per-minute limit
        }

        $responseOverLimit = $this->sendPoolChangeRequest();

        $responseOverLimit->assertTooManyRequests();
    }

    /**
     * P12 — The code email is queued on the "mail" queue and encrypted, so the
     * request never waits for the mail server and the plain code isn't readable in the jobs table.
     */
    public function test_code_email_is_queued_encrypted_on_the_mail_queue(): void
    {
        $this->requestChange();

        Mail::assertQueued(PoolChangeCodeMail::class, function (PoolChangeCodeMail $mail) {
            $isOnMailQueue = $mail->queue === 'mail';
            $isEncrypted = $mail instanceof ShouldBeEncrypted;

            return $isOnMailQueue && $isEncrypted;
        });
    }

    /**
     * Send step 1 (request a change to NEW_POOL / rig2) for $miner.
     */
    private function sendPoolChangeRequest(): TestResponse
    {
        $payload = ['pool_url' => self::NEW_POOL, 'worker_name' => 'rig2'];

        return $this->postJson("/api/customer/miners/{$this->miner->id}/pool-change", $payload);
    }

    /**
     * Send step 2 (confirm) for a pending change with the given code.
     */
    private function confirm(int $pendingId, string $code): TestResponse
    {
        $payload = ['code' => $code];

        return $this->postJson("/api/customer/pool-changes/{$pendingId}/confirm", $payload);
    }

    /**
     * Do step 1 for $miner and return the pending change id and the code from its email.
     *
     * @return array{0: int, 1: string}
     */
    private function requestChange(): array
    {
        $response = $this->sendPoolChangeRequest();
        $response->assertAccepted();

        $pendingId = $response->json('data.id');
        $code = $this->codeSentFor($pendingId);

        return [$pendingId, $code];
    }

    /**
     * Read the code from the queued email of one pending change.
     */
    private function codeSentFor(int $pendingId): string
    {
        $code = null;

        Mail::assertQueued(PoolChangeCodeMail::class, function (PoolChangeCodeMail $mail) use ($pendingId, &$code) {
            if ($mail->pending->id === $pendingId) {
                $code = $mail->code;
            }

            return true;
        });

        return $code;
    }

    /**
     * Any 6-digit code that is NOT the given one.
     */
    private function wrongCodeFor(string $code): string
    {
        return $code === '000000' ? '111111' : '000000';
    }
}
