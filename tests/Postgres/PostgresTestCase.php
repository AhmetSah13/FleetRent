<?php

namespace Tests\Postgres;

use App\Models\Brand;
use App\Models\Car;
use App\Models\Customer;
use App\Shared\Enums\CarStatus;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Base class for tests that need a real PostgreSQL database.
 *
 * RefreshDatabase is NOT used: it wraps each test in a transaction, which would
 * hide the data from the independent worker processes. Instead the schema is
 * rebuilt before every test, guarded so it can never touch a non-test database.
 */
abstract class PostgresTestCase extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $connection = DB::connection();
        $database = $connection->getDatabaseName();

        if ($connection->getDriverName() !== 'pgsql' || ! str_ends_with($database, '_test')) {
            $this->fail("Refusing to run: '{$database}' is not a PostgreSQL *_test database.");
        }

        Artisan::call('migrate:fresh', ['--force' => true]);
    }

    protected function createCar(CarStatus $status = CarStatus::AVAILABLE): Car
    {
        $brand = Brand::firstOrCreate(['name' => 'Ford'], ['country' => 'USA']);

        return Car::create([
            'brand_id' => $brand->id,
            'plate_number' => 'PG'.strtoupper(bin2hex(random_bytes(5))),
            'model' => 'Focus',
            'year' => 2022,
            'daily_price' => 100,
            'status' => $status,
        ]);
    }

    protected function createCustomer(): Customer
    {
        return Customer::create(['full_name' => 'Synthetic Customer', 'email' => uniqid().'@example.test']);
    }

    /**
     * Starts a worker process (own PHP process, own DB connection).
     */
    protected function startRentWorker(int $carId, int $customerId, float $startAt): Process
    {
        $process = new Process(
            [PHP_BINARY, __DIR__.'/Support/rent_worker.php', (string) $carId, (string) $customerId, (string) $startAt],
            base_path(),
            $this->workerEnvironment(),
        );
        $process->setTimeout(60);
        $process->start();

        return $process;
    }

    /** @return array<string, string> */
    private function workerEnvironment(): array
    {
        $env = ['APP_ENV' => 'testing', 'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync',
            'BROADCAST_CONNECTION' => 'null', 'MAIL_MAILER' => 'array', 'LOG_CHANNEL' => 'null'];

        // Explicit values from the active connection config (authoritative for the test run).
        $cfg = config('database.connections.pgsql');
        $env['DB_CONNECTION'] = 'pgsql';
        $env['DB_HOST'] = (string) $cfg['host'];
        $env['DB_PORT'] = (string) $cfg['port'];
        $env['DB_DATABASE'] = (string) $cfg['database'];
        $env['DB_USERNAME'] = (string) $cfg['username'];
        $env['DB_PASSWORD'] = (string) $cfg['password'];
        $env['APP_KEY'] = (string) config('app.key');

        return $env;
    }

    /** @return array<string, mixed> */
    protected function finishWorker(Process $process): array
    {
        $process->wait();
        $decoded = json_decode(trim($process->getOutput()), true);

        $this->assertIsArray($decoded, 'Worker produced no JSON. stderr: '.$process->getErrorOutput().' stdout: '.$process->getOutput());

        return $decoded;
    }
}
