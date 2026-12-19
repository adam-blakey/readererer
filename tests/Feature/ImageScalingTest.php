<?php

use App\Enums\UserRole;
use App\Models\Ensemble;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('public');
});

function stored_image_size(Ensemble $ensemble): array
{
    return array_slice(getimagesizefromstring(Storage::disk('public')->get($ensemble->image)), 0, 2);
}

test('the default upload limit is 10 MB', function () {
    expect(config('app.readererer_image_max_kilobytes'))->toBe(10240);
});

test('a large image is scaled down', function () {
    $ensemble = Ensemble::factory()->create(['image' => null]);

    $ensemble->applyImageInput(UploadedFile::fake()->image('big.png', 3200, 1600));

    expect(stored_image_size($ensemble))->toBe([1600, 800]);
});

test('a small image is not resized and a replaced scaled image is deleted', function () {
    $ensemble = Ensemble::factory()->create(['image' => null]);
    $ensemble->applyImageInput(UploadedFile::fake()->image('small.png', 400, 300));
    $ensemble->save();
    $old = $ensemble->image;

    expect(stored_image_size($ensemble))->toBe([400, 300]);

    $ensemble->applyImageInput(UploadedFile::fake()->image('big.png', 2000, 3000));
    $ensemble->save();

    Storage::disk('public')->assertMissing($old);
    expect(stored_image_size($ensemble))->toBe([1067, 1600]);
});

test('photo metadata such as GPS location is stripped from small jpegs', function () {
    $ensemble = Ensemble::factory()->create(['image' => null]);
    $path = tempnam(sys_get_temp_dir(), 'exif').'.jpg';
    $jpeg = imagecreatetruecolor(100, 80);
    ob_start();
    imagejpeg($jpeg);
    $data = ob_get_clean();
    $exif = "Exif\0\0MM\0\x2A\0\0\0\x08\0\x01\x88\x25\0\x04\0\0\0\x01\0\0\0\x1A\0\0\0\0";
    file_put_contents($path, substr($data, 0, 2)."\xFF\xE1".pack('n', strlen($exif) + 2).$exif.substr($data, 2));
    expect(file_get_contents($path))->toContain('Exif');

    $ensemble->applyImageInput(new UploadedFile($path, 'photo.jpg', 'image/jpeg', null, true));

    expect(Storage::disk('public')->get($ensemble->image))->not->toContain('Exif');
});

test('an image with huge dimensions is refused', function () {
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $ensemble = Ensemble::factory()->create();

    $this->actingAs($admin)
        ->put(route('ensembles.update', $ensemble), ['name' => $ensemble->name, 'slug' => $ensemble->slug, 'image' => UploadedFile::fake()->image('huge.png', 6001, 10)])
        ->assertSessionHasErrors('image')->assertSessionDoesntHaveErrors(['name', 'slug']);
});
