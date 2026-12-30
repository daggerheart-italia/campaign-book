<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\CampaignMap;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class MapImageOptimizationTest extends TestCase
{
    use RefreshDatabase;

    private Campaign $campaign;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('local');
        $gm = User::factory()->create();
        $this->campaign = Campaign::factory()->create(['owner_id' => $gm->id]);
        $this->campaign->users()->attach($gm, ['role' => 'gm']);
        $this->actingAs($gm);
    }

    public function test_large_maps_are_shrunk_and_converted_to_webp_keeping_transparency(): void
    {
        config(['maps.max_dimension' => 200]);
        $image = imagecreatetruecolor(400, 300);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));

        $this->upload($this->encode($image, 'imagepng'))->assertSessionHasNoErrors();

        $map = $this->campaign->maps()->sole();
        $this->assertStringEndsWith('.webp', $map->image_path);
        $this->assertSame([200, 150], [$map->width, $map->height]);
        $stored = $this->storedImage($map);
        $this->assertSame([200, 150], [imagesx($stored), imagesy($stored)]);
        $this->assertSame(127, imagecolorsforindex($stored, imagecolorat($stored, 100, 75))['alpha']);
    }

    public function test_photos_keep_their_exif_orientation(): void
    {
        config(['maps.max_dimension' => 200]);
        $image = imagecreatetruecolor(400, 300);
        imagefilledrectangle($image, 0, 0, 199, 299, 0xFF0000);
        $jpeg = $this->encode($image, 'imagejpeg');
        $exif = "Exif\0\0MM\0*".pack('N', 8).pack('n', 1).pack('nnNnn', 0x0112, 3, 1, 6, 0).pack('N', 0);
        $jpeg = substr($jpeg, 0, 2)."\xFF\xE1".pack('n', strlen($exif) + 2).$exif.substr($jpeg, 2);

        $this->upload($jpeg)->assertSessionHasNoErrors();

        $map = $this->campaign->maps()->sole();
        $this->assertSame([150, 200], [$map->width, $map->height]);
        // Rotated clockwise, the left half becomes the top half
        $stored = $this->storedImage($map);
        $this->assertGreaterThan(200, imagecolorat($stored, 75, 20) >> 16 & 0xFF);
        $this->assertLessThan(50, imagecolorat($stored, 75, 180) >> 16 & 0xFF);
    }

    public function test_gif_maps_are_stored_unchanged(): void
    {
        $gif = $this->encode(imagecreatetruecolor(50, 50), 'imagegif');

        $this->upload($gif)->assertSessionHasNoErrors();

        $this->assertSame($gif, Storage::disk('public')->get($this->campaign->maps()->sole()->image_path));
    }

    public function test_images_with_too_many_pixels_are_rejected_before_decoding(): void
    {
        $png = $this->encode(imagecreatetruecolor(10, 10), 'imagepng');
        $png = substr_replace($png, pack('NN', 10000, 10000), 16, 8);

        $this->upload($png)->assertSessionHasErrors('image');

        $this->assertDatabaseCount('campaign_maps', 0);
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    private function upload(string $contents): TestResponse
    {
        $uploadId = (string) Str::uuid();
        $this->postJson(route('maps.storeChunk', $this->campaign), [
            'upload_id' => $uploadId,
            'index' => 0,
            'chunk' => UploadedFile::fake()->createWithContent('chunk', $contents),
        ])->assertOk();

        return $this->post(route('maps.store', $this->campaign), [
            'title' => 'Mappa',
            'upload_id' => $uploadId,
            'total_chunks' => 1,
        ]);
    }

    private function encode(\GdImage $image, callable $encoder): string
    {
        ob_start();
        $encoder($image);

        return (string) ob_get_clean();
    }

    private function storedImage(CampaignMap $map): \GdImage
    {
        return imagecreatefromstring(Storage::disk('public')->get($map->image_path));
    }
}
