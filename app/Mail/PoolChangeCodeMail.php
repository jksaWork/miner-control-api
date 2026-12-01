<?php

namespace App\Mail;

use App\Models\Customer;
use App\Models\Miner;
use App\Models\PendingPoolChange;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * The email with the 6-digit pool-change confirmation code (step 1 of 2).
 *
 * Queued: a slow or failing mail server never blocks the API request, and
 * failed sends are retried. Encrypted: the plain code inside the queued job
 * is not readable in the jobs table.
 * Locally the `log` mailer writes it to storage/logs/laravel.log (sent by the queue worker).
 */
class PoolChangeCodeMail extends Mailable implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable, SerializesModels;

    /**
     * Send attempts before the job is marked failed.
     */
    public int $tries = 3;

    /**
     * Seconds to wait before retry 1 and retry 2.
     *
     * @var list<int>
     */
    public array $backoff = [10, 30];

    /**
     * Seconds before a hanging send is killed.
     */
    public int $timeout = 30;

    /**
     * @param  Customer  $customer  the owner who receives the code
     * @param  Miner  $miner  the miner the change is for
     * @param  PendingPoolChange  $pending  the requested values (shown in the email)
     * @param  string  $code  the plain code; it exists only in this email, the DB keeps a hash
     */
    public function __construct(
        public Customer $customer,
        public Miner $miner,
        public PendingPoolChange $pending,
        public string $code,
    ) {
        $this->onQueue('mail');
    }

    /**
     * Email subject.
     */
    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Confirm your miner pool change');
    }

    /**
     * Plain-text body: resources/views/mail/pool-change-code.blade.php.
     */
    public function content(): Content
    {
        return new Content(text: 'mail.pool-change-code');
    }
}
