<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Car;
use App\Models\Customer;
use App\Models\Rental;
use App\Shared\Enums\CarStatus;
use App\Shared\Enums\RentalStatus;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class CheckOverdueRentalsCommandTest extends TestCase
{
    use RefreshDatabase;

    private function rental(string $endDate, RentalStatus $status): Rental
    {
        $brand = Brand::firstOrCreate(['name' => 'Ford'], ['country' => 'USA']);
        $car = Car::create([
            'brand_id' => $brand->id, 'plate_number' => '34O'.uniqid(), 'model' => 'Focus',
            'year' => 2022, 'daily_price' => 100, 'status' => CarStatus::RENTED,
        ]);
        $customer = Customer::create(['full_name' => 'Synthetic', 'email' => uniqid().'@example.test']);

        return Rental::create([
            'car_id' => $car->id, 'customer_id' => $customer->id,
            'start_date' => '2020-01-01', 'end_date' => $endDate, 'total_price' => 100, 'status' => $status,
        ]);
    }

    public function test_reports_only_active_overdue_rentals_and_changes_nothing(): void
    {
        $overdue = $this->rental(now()->subDays(3)->toDateString(), RentalStatus::ACTIVE);
        $this->rental(now()->addDays(2)->toDateString(), RentalStatus::ACTIVE);
        $this->rental(now()->toDateString(), RentalStatus::ACTIVE); // due today is not overdue
        $this->rental(now()->subDays(9)->toDateString(), RentalStatus::COMPLETED);

        Log::shouldReceive('info')->once()->with('Overdue rentals check', \Mockery::on(
            fn ($c) => $c['overdue_count'] === 1 && $c['rental_ids'] === [$overdue->id] && $c['max_days_overdue'] === 3
        ));

        $this->artisan('rentals:check-overdue')->expectsOutput('Overdue active rentals: 1')->assertSuccessful();

        $this->assertSame(RentalStatus::ACTIVE, $overdue->fresh()->status);
        $this->assertSame('100.00', $overdue->fresh()->total_price);
        $this->assertSame(4, Rental::count());
    }

    public function test_repeated_execution_is_idempotent(): void
    {
        $this->rental(now()->subDay()->toDateString(), RentalStatus::ACTIVE);

        $this->artisan('rentals:check-overdue')->expectsOutput('Overdue active rentals: 1')->assertSuccessful();
        $this->artisan('rentals:check-overdue')->expectsOutput('Overdue active rentals: 1')->assertSuccessful();
    }

    public function test_command_is_scheduled_with_configured_cron(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($e) => str_contains($e->command, 'rentals:check-overdue'));

        $this->assertNotNull($event);
        $this->assertSame(config('rental.overdue_check_cron'), $event->expression);
        $this->assertTrue($event->withoutOverlapping);
    }
}
