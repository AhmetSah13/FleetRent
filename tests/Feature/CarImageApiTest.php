<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Car;
use App\Shared\Enums\CarStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesUsers;
use Tests\TestCase;

class CarImageApiTest extends TestCase
{
    use CreatesUsers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('vehicle_images');
    }

    private function car(): Car
    {
        $brand = Brand::create(['name' => 'Ford', 'country' => 'USA']);

        return Car::create([
            'brand_id' => $brand->id, 'plate_number' => '34I'.uniqid(), 'model' => 'Focus',
            'year' => 2022, 'daily_price' => 100, 'status' => CarStatus::AVAILABLE,
        ]);
    }

    /** Builds a real, valid PNG without the GD extension (CI/Docker images do not ship GD). */
    private function pngBytes(int $w, int $h): string
    {
        $chunk = fn (string $type, string $data) => pack('N', strlen($data)).$type.$data
            .pack('N', crc32($type.$data));
        $row = chr(0).str_repeat(chr(128), $w); // filter byte + grayscale pixels
        $raw = str_repeat($row, $h);

        return chr(137).'PNG'.chr(13).chr(10).chr(26).chr(10)
            .$chunk('IHDR', pack('NNCCCCC', $w, $h, 8, 0, 0, 0, 0))
            .$chunk('IDAT', gzcompress($raw))
            .$chunk('IEND', '');
    }

    private function png(string $name = 'photo.png', int $w = 400, int $h = 300): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $this->pngBytes($w, $h));
    }

    public function test_admin_uploads_image_and_key_is_generated_and_stored(): void
    {
        $car = $this->car();
        $this->actingAsAdmin();

        $res = $this->post("/api/cars/{$car->id}/image", ['image' => $this->png('../../evil name.png')], ['Accept' => 'application/json']);

        $res->assertOk()->assertJsonPath('data.id', $car->id);
        $key = $car->fresh()->image_path;
        $this->assertMatchesRegularExpression('#^cars/'.$car->id.'/[0-9a-f-]{36}\.png$#', $key);
        Storage::disk('vehicle_images')->assertExists($key);
        $this->assertNotNull($res->json('data.image_url'));
    }

    public function test_replacing_image_deletes_old_object(): void
    {
        $car = $this->car();
        $this->actingAsAdmin();
        $this->post("/api/cars/{$car->id}/image", ['image' => $this->png()], ['Accept' => 'application/json'])->assertOk();
        $old = $car->fresh()->image_path;

        $this->post("/api/cars/{$car->id}/image", ['image' => $this->png('b.png')], ['Accept' => 'application/json'])->assertOk();

        $new = $car->fresh()->image_path;
        $this->assertNotSame($old, $new);
        Storage::disk('vehicle_images')->assertMissing($old);
        Storage::disk('vehicle_images')->assertExists($new);
    }

    public function test_non_admin_and_guest_cannot_upload(): void
    {
        $car = $this->car();

        $this->postJson("/api/cars/{$car->id}/image", [])->assertUnauthorized();

        $this->actingAsUser();
        $this->post("/api/cars/{$car->id}/image", ['image' => $this->png()], ['Accept' => 'application/json'])->assertForbidden();
        $this->assertNull($car->fresh()->image_path);
    }

    public function test_rejects_non_image_oversize_svg_and_disguised_files(): void
    {
        $car = $this->car();
        $this->actingAsAdmin();
        $h = ['Accept' => 'application/json'];

        $php = UploadedFile::fake()->createWithContent('shell.png', '<?php echo 1;');
        $svg = UploadedFile::fake()->createWithContent('a.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>');
        $big = UploadedFile::fake()->createWithContent('big.png', $this->pngBytes(400, 300).str_repeat('0', 3 * 1024 * 1024));
        $huge = $this->png('huge.png', 4100, 150);

        foreach ([$php, $svg, $big, $huge] as $file) {
            $this->post("/api/cars/{$car->id}/image", ['image' => $file], $h)->assertStatus(422);
        }
        $this->post("/api/cars/{$car->id}/image", [], $h)->assertStatus(422);
        $this->assertNull($car->fresh()->image_path);
        $this->assertSame([], Storage::disk('vehicle_images')->allFiles());
    }

    public function test_failed_database_update_keeps_existing_image_and_cleans_new_object(): void
    {
        $car = $this->car();
        $this->actingAsAdmin();
        $this->post("/api/cars/{$car->id}/image", ['image' => $this->png()], ['Accept' => 'application/json'])->assertOk();
        $old = $car->fresh()->image_path;

        // Make the save fail after the new object was uploaded.
        Car::saving(fn () => throw new \RuntimeException('db down'));
        $this->withoutExceptionHandling();

        try {
            $this->post("/api/cars/{$car->id}/image", ['image' => $this->png('n.png')], ['Accept' => 'application/json']);
            $this->fail('expected exception');
        } catch (\RuntimeException) {
        }

        Car::flushEventListeners();
        $this->assertSame($old, $car->fresh()->image_path);
        Storage::disk('vehicle_images')->assertExists($old);
        $this->assertCount(1, Storage::disk('vehicle_images')->allFiles());
    }

    public function test_image_is_streamed_publicly_and_404_without_image(): void
    {
        $car = $this->car();
        $this->getJson("/api/cars/{$car->id}/image")->assertNotFound();

        $this->actingAsAdmin();
        $this->post("/api/cars/{$car->id}/image", ['image' => $this->png()], ['Accept' => 'application/json'])->assertOk();

        $res = $this->get("/api/cars/{$car->id}/image");
        $res->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringStartsWith('image/png', $res->headers->get('Content-Type'));
    }

    public function test_delete_image_and_delete_car_remove_objects(): void
    {
        $car = $this->car();
        $this->actingAsAdmin();
        $h = ['Accept' => 'application/json'];
        $this->post("/api/cars/{$car->id}/image", ['image' => $this->png()], $h)->assertOk();
        $key = $car->fresh()->image_path;

        $this->deleteJson("/api/cars/{$car->id}/image")->assertOk()->assertJsonPath('data.image_url', null);
        Storage::disk('vehicle_images')->assertMissing($key);

        $this->post("/api/cars/{$car->id}/image", ['image' => $this->png()], $h)->assertOk();
        $key2 = $car->fresh()->image_path;
        $this->deleteJson("/api/cars/{$car->id}")->assertOk();
        Storage::disk('vehicle_images')->assertMissing($key2);
    }

    public function test_storage_outage_returns_503_and_keeps_state(): void
    {
        $car = $this->car();
        $this->actingAsAdmin();
        config(['filesystems.vehicle_image_disk' => 'unreachable_s3']);
        config(['filesystems.disks.unreachable_s3' => [
            'driver' => 's3', 'key' => 'x', 'secret' => 'y', 'region' => 'us-east-1', 'bucket' => 'b',
            'endpoint' => 'http://127.0.0.1:1', 'use_path_style_endpoint' => true, 'throw' => true,
            'http' => ['connect_timeout' => 1, 'timeout' => 1],
        ]]);

        $this->post("/api/cars/{$car->id}/image", ['image' => $this->png()], ['Accept' => 'application/json'])
            ->assertStatus(503);
        $this->assertNull($car->fresh()->image_path);
    }
}
