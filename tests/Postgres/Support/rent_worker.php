<?php

/**
 * Child process used by the PostgreSQL concurrency tests.
 *
 * Each process boots the app with its own database connection, waits for a
 * shared start time (so all workers fire together) and then calls
 * RentalService::create(). It prints a single JSON line with the outcome.
 *
 * Usage: php rent_worker.php <car_id> <customer_id> <start_at_unix_float>
 */

use App\Features\Rentals\Services\RentalService;
use App\Shared\Exceptions\BusinessException;

require __DIR__.'/../../../vendor/autoload.php';

$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

[, $carId, $customerId, $startAt] = $argv;

// Connect before the barrier so connection setup time is not part of the race.
Illuminate\Support\Facades\DB::connection()->getPdo();

while (microtime(true) < (float) $startAt) {
    usleep(500);
}

try {
    $rental = $app->make(RentalService::class)->create([
        'car_id' => (int) $carId,
        'customer_id' => (int) $customerId,
        'start_date' => '2026-12-10',
        'end_date' => '2026-12-12',
    ]);
    echo json_encode(['outcome' => 'created', 'rental_id' => $rental->id, 'pid' => getmypid()]);
} catch (BusinessException $e) {
    echo json_encode(['outcome' => 'rejected', 'status' => $e->getStatusCode(), 'pid' => getmypid()]);
} catch (Throwable $e) {
    echo json_encode(['outcome' => 'error', 'class' => $e::class, 'message' => $e->getMessage()]);
}
