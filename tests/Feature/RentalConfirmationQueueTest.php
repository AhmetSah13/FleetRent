<?php

namespace Tests\Feature;

use App\Jobs\SendRentalConfirmation;
use App\Mail\RentalConfirmationMail;
use App\Models\Brand;
use App\Models\Car;
use App\Models\Customer;
use App\Models\Rental;
use App\Shared\Enums\CarStatus;
use App\Shared\Enums\RentalStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\CreatesUsers;
use Tests\TestCase;

class RentalConfirmationQueueTest extends TestCase
{
    use CreatesUsers, RefreshDatabase;

    /** @return array{0: Car, 1: Customer} */
    private function fixtures(): array
    {
        $brand = Brand::create(['name' => 'Ford', 'country' => 'USA']);
        $car = Car::create([
            'brand_id' => $brand->id, 'plate_number' => '34Q'.uniqid(), 'model' => 'Focus',
            'year' => 2022, 'daily_price' => 100, 'status' => CarStatus::AVAILABLE,
        ]);
        $customer = Customer::create(['full_name' => 'Synthetic Customer', 'email' => 'synthetic@example.test']);

        return [$car, $customer];
    }

    private function payload(Car $car, Customer $customer): array
    {
        return [
            'car_id' => $car->id, 'customer_id' => $customer->id,
            'start_date' => '2026-07-01', 'end_date' => '2026-07-03',
        ];
    }

    public function test_successful_rental_dispatches_confirmation_job(): void
    {
        Queue::fake();
        [$car, $customer] = $this->fixtures();
        $this->actingAsAdmin();

        $this->postJson('/api/rentals', $this->payload($car, $customer))->assertCreated();

        Queue::assertPushed(SendRentalConfirmation::class, 1);
    }

    public function test_failed_rental_does_not_dispatch_job(): void
    {
        Queue::fake();
        [$car, $customer] = $this->fixtures();
        $car->update(['status' => CarStatus::MAINTENANCE]);
        $this->actingAsAdmin();

        $this->postJson('/api/rentals', $this->payload($car, $customer))->assertStatus(400);

        Queue::assertNothingPushed();
    }

    public function test_dispatch_failure_does_not_break_committed_rental(): void
    {
        [$car, $customer] = $this->fixtures();
        $this->actingAsAdmin();
        // Simulate an unreachable queue backend.
        config(['queue.default' => 'broken']);
        config(['queue.connections.broken' => ['driver' => 'redis', 'connection' => 'unreachable']]);
        config(['database.redis.unreachable' => ['host' => '127.0.0.1', 'port' => 1, 'timeout' => 0.1]]);

        $this->postJson('/api/rentals', $this->payload($car, $customer))->assertCreated();

        $this->assertDatabaseHas('rentals', ['car_id' => $car->id, 'status' => RentalStatus::ACTIVE->value]);
        $this->assertSame(CarStatus::RENTED, $car->fresh()->status);
    }

    public function test_job_sends_confirmation_mail_to_customer(): void
    {
        Mail::fake();
        [$car, $customer] = $this->fixtures();
        $rental = Rental::create([
            'car_id' => $car->id, 'customer_id' => $customer->id, 'start_date' => '2026-07-01',
            'end_date' => '2026-07-03', 'total_price' => 300, 'status' => RentalStatus::ACTIVE,
        ]);

        (new SendRentalConfirmation($rental->id))->handle();

        Mail::assertSent(RentalConfirmationMail::class, fn ($m) => $m->hasTo('synthetic@example.test'));
    }

    public function test_job_skips_missing_rental(): void
    {
        Mail::fake();

        (new SendRentalConfirmation(999999))->handle();

        Mail::assertNothingSent();
    }

    public function test_job_has_retry_timeout_and_after_commit_settings(): void
    {
        $job = new SendRentalConfirmation(1);

        $this->assertSame(3, $job->tries);
        $this->assertSame(30, $job->timeout);
        $this->assertTrue($job->afterCommit);
    }
}
