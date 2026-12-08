<?php

namespace Tests\Postgres;

use App\Features\Rentals\Services\RentalService;
use App\Models\Car;
use App\Models\Rental;
use App\Shared\Enums\CarStatus;
use App\Shared\Enums\RentalStatus;
use App\Shared\Exceptions\BusinessException;
use Illuminate\Support\Facades\DB;

/**
 * Real concurrency: every worker is a separate PHP process with its own
 * PostgreSQL connection. Sequential HTTP requests would not prove locking.
 */
class RentalConcurrencyTest extends PostgresTestCase
{
    public function test_only_one_of_many_simultaneous_rentals_of_the_same_car_succeeds(): void
    {
        $car = $this->createCar();
        $customers = array_map(fn () => $this->createCustomer(), range(1, 6));

        $startAt = microtime(true) + 3.0; // all workers boot, connect, then fire together
        $workers = array_map(
            fn ($customer) => $this->startRentWorker($car->id, $customer->id, $startAt),
            $customers
        );
        $results = array_map(fn ($w) => $this->finishWorker($w), $workers);

        $outcomes = array_count_values(array_column($results, 'outcome'));
        $this->assertSame(1, $outcomes['created'] ?? 0, json_encode($results));
        $this->assertSame(5, $outcomes['rejected'] ?? 0, json_encode($results));
        $this->assertCount(2, $outcomes, 'no unexpected worker outcome (e.g. error)');
        $this->assertCount(6, array_unique(array_column($results, 'pid')), 'workers must be distinct processes');

        $this->assertSame(1, Rental::where('car_id', $car->id)->where('status', RentalStatus::ACTIVE->value)->count());
        $this->assertSame(CarStatus::RENTED, $car->fresh()->status);
    }

    public function test_rental_waits_for_row_lock_and_sees_committed_state(): void
    {
        $car = $this->createCar();
        $customer = $this->createCustomer();

        // This connection holds the row lock inside an open transaction...
        DB::beginTransaction();
        Car::lockForUpdate()->findOrFail($car->id);

        // ...while an independent process tries to rent the same car. The worker boots
        // first and fires at $fireAt, so the lock is certainly contended when it runs.
        $fireAt = microtime(true) + 5.0;
        $worker = $this->startRentWorker($car->id, $customer->id, $fireAt);
        while (microtime(true) < $fireAt + 1.5) {
            usleep(50_000);
        }
        $this->assertTrue($worker->isRunning(), 'worker must be blocked on the row lock, not finished');

        // The lock holder takes the car out of service and commits.
        Car::whereKey($car->id)->update(['status' => CarStatus::MAINTENANCE->value]);
        DB::commit();

        $result = $this->finishWorker($worker);

        // The blocked worker re-reads the committed row, so the rental is rejected.
        $this->assertSame('rejected', $result['outcome'], json_encode($result));
        $this->assertSame(0, Rental::count());
        $this->assertSame(CarStatus::MAINTENANCE, $car->fresh()->status);
    }

    public function test_failure_inside_transaction_rolls_back_rental_and_car_status(): void
    {
        $car = $this->createCar();
        $customer = $this->createCustomer();

        // Fail after the rental row was inserted, when the car is being marked as rented.
        Car::updating(fn () => throw new \RuntimeException('simulated failure'));

        try {
            app(RentalService::class)->create([
                'car_id' => $car->id, 'customer_id' => $customer->id,
                'start_date' => '2026-12-10', 'end_date' => '2026-12-12',
            ]);
            $this->fail('expected exception');
        } catch (\RuntimeException $e) {
            $this->assertSame('simulated failure', $e->getMessage());
        } finally {
            Car::flushEventListeners();
        }

        $this->assertSame(0, Rental::count(), 'rental insert must be rolled back');
        $this->assertSame(CarStatus::AVAILABLE, $car->fresh()->status);
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_unavailable_car_is_rejected_without_side_effects(): void
    {
        $car = $this->createCar(CarStatus::MAINTENANCE);
        $customer = $this->createCustomer();

        $this->expectException(BusinessException::class);

        try {
            app(RentalService::class)->create([
                'car_id' => $car->id, 'customer_id' => $customer->id,
                'start_date' => '2026-12-10', 'end_date' => '2026-12-12',
            ]);
        } finally {
            $this->assertSame(0, Rental::count());
            $this->assertSame(CarStatus::MAINTENANCE, $car->fresh()->status);
        }
    }
}
