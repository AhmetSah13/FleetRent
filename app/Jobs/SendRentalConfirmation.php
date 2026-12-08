<?php

namespace App\Jobs;

use App\Mail\RentalConfirmationMail;
use App\Models\Rental;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Sends the rental confirmation e-mail to the customer.
 *
 * Only the rental id is queued (not the model) so the job never carries
 * customer data in the Redis payload and always renders fresh data.
 */
class SendRentalConfirmation implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    public bool $failOnTimeout = true;

    /** @var list<int> Seconds to wait between retries. */
    public array $backoff = [10, 60];

    public function __construct(public readonly int $rentalId)
    {
        // Never run before the rental transaction has committed.
        $this->afterCommit();
    }

    public function handle(): void
    {
        $rental = Rental::with(['car.brand', 'customer'])->find($this->rentalId);

        if (! $rental || ! $rental->customer?->email) {
            Log::warning('Rental confirmation skipped: rental or customer e-mail missing', [
                'rental_id' => $this->rentalId,
            ]);

            return;
        }

        Mail::to($rental->customer->email)->send(new RentalConfirmationMail($rental));

        Log::info('Rental confirmation e-mail sent', ['rental_id' => $rental->id]);
    }

    /** Called once all retries are exhausted. The job is then stored in failed_jobs. */
    public function failed(Throwable $exception): void
    {
        // Rental id only: no customer e-mail or other personal data in logs.
        Log::error('Rental confirmation e-mail failed permanently', [
            'rental_id' => $this->rentalId,
            'exception' => $exception::class,
        ]);
    }
}
