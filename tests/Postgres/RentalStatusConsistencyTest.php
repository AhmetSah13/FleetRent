<?php

namespace Tests\Postgres;

use App\Features\Rentals\Services\RentalService;
use App\Models\Rental;
use App\Shared\Enums\CarStatus;
use App\Shared\Enums\RentalStatus;
use App\Shared\Exceptions\BusinessException;

/**
 * Rental <-> vehicle status invariant on PostgreSQL:
 *   a car is `rented` if and only if it has an active rental.
 */
class RentalStatusConsistencyTest extends PostgresTestCase
{
    private function rent(int $carId, int $customerId, array $extra = []): Rental
    {
        return app(RentalService::class)->create(array_merge([
            'car_id' => $carId, 'customer_id' => $customerId,
            'start_date' => '2026-12-10', 'end_date' => '2026-12-12',
        ], $extra));
    }

    public function test_active_lifecycle_keeps_car_and_rental_status_in_sync(): void
    {
        $car = $this->createCar();
        $customer = $this->createCustomer();
        $service = app(RentalService::class);

        $rental = $this->rent($car->id, $customer->id);
        $this->assertSame(CarStatus::RENTED, $car->fresh()->status);

        $service->update($rental, ['status' => RentalStatus::COMPLETED->value]);
        $this->assertSame(CarStatus::AVAILABLE, $car->fresh()->status);

        $second = $this->rent($car->id, $customer->id);
        $service->update($second, ['status' => RentalStatus::CANCELLED->value]);
        $this->assertSame(CarStatus::AVAILABLE, $car->fresh()->status);
    }

    public function test_rental_created_as_completed_does_not_leave_car_rented(): void
    {
        $car = $this->createCar();

        $this->rent($car->id, $this->createCustomer()->id, ['status' => RentalStatus::COMPLETED->value]);

        $this->assertSame(CarStatus::AVAILABLE, $car->fresh()->status);
    }

    public function test_reactivating_a_rental_of_a_car_rented_by_someone_else_is_rejected(): void
    {
        $car = $this->createCar();
        $service = app(RentalService::class);

        $first = $this->rent($car->id, $this->createCustomer()->id);
        $service->update($first, ['status' => RentalStatus::CANCELLED->value]);
        $this->rent($car->id, $this->createCustomer()->id); // car is rented again

        try {
            $service->update($first, ['status' => RentalStatus::ACTIVE->value]);
            $this->fail('expected BusinessException');
        } catch (BusinessException) {
        }

        $this->assertSame(1, Rental::where('car_id', $car->id)->where('status', RentalStatus::ACTIVE->value)->count());
        $this->assertSame(RentalStatus::CANCELLED, $first->fresh()->status);
    }

    public function test_closing_an_old_rental_does_not_free_a_car_that_is_actively_rented(): void
    {
        $car = $this->createCar();
        $service = app(RentalService::class);

        $old = $this->rent($car->id, $this->createCustomer()->id);
        $service->update($old, ['status' => RentalStatus::CANCELLED->value]);
        $this->rent($car->id, $this->createCustomer()->id); // active rental of the same car

        $service->update($old, ['status' => RentalStatus::COMPLETED->value]); // cancelled -> completed

        $this->assertSame(CarStatus::RENTED, $car->fresh()->status);
    }

    public function test_deleting_an_old_rental_does_not_free_a_car_that_is_actively_rented(): void
    {
        $car = $this->createCar();
        $service = app(RentalService::class);

        $old = $this->rent($car->id, $this->createCustomer()->id);
        $service->update($old, ['status' => RentalStatus::COMPLETED->value]);
        $this->rent($car->id, $this->createCustomer()->id);

        $service->delete($old);

        $this->assertSame(CarStatus::RENTED, $car->fresh()->status);
    }

    public function test_deleting_the_active_rental_frees_the_car(): void
    {
        $car = $this->createCar();
        $rental = $this->rent($car->id, $this->createCustomer()->id);

        app(RentalService::class)->delete($rental);

        $this->assertSame(CarStatus::AVAILABLE, $car->fresh()->status);
    }
}
