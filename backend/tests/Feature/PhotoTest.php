<?php

namespace Tests\Feature;

use App\Models\Photo;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PhotoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
    }

    /** A real JPEG with an EXIF APP1 segment carrying a GPS IFD. */
    private function jpegWithGps(int $w = 2000, int $h = 1500): UploadedFile
    {
        $img = imagecreatetruecolor($w, $h);
        imagefill($img, 0, 0, imagecolorallocate($img, 200, 60, 90));
        ob_start();
        imagejpeg($img);
        $jpeg = ob_get_clean();

        // TIFF (little endian): IFD0 → GPSInfo pointer → GPS IFD with GPSLatitudeRef "N".
        $tiff = 'II'.pack('v', 42).pack('V', 8)
            .pack('v', 1).pack('vvVV', 0x8825, 4, 1, 26).pack('V', 0)
            .pack('v', 1).pack('vvV', 0x0001, 2, 2).'N'."\0\0\0".pack('V', 0);
        $app1 = "Exif\0\0".$tiff;
        $segment = "\xFF\xE1".pack('n', strlen($app1) + 2).$app1;

        $path = tempnam(sys_get_temp_dir(), 'gps').'.jpg';
        file_put_contents($path, substr($jpeg, 0, 2).$segment.substr($jpeg, 2));

        return new UploadedFile($path, 'beach.jpg', 'image/jpeg', null, true);
    }

    public function test_uploads_are_reencoded_without_gps_and_resized(): void
    {
        $file = $this->jpegWithGps();
        $this->assertArrayHasKey('GPSLatitudeRef', exif_read_data($file->getRealPath()) ?: []);

        $me = $this->man();
        Sanctum::actingAs($me);

        $this->post('/api/profile/photos', ['image' => $file], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.photo_items.0.status', 'pending');

        $photo = $me->photos()->first();
        $this->assertSame(1440, $photo->width);
        $this->assertNotNull($photo->placeholder_color);

        foreach (['path', 'medium_path', 'thumb_path'] as $column) {
            $stored = Storage::disk('public')->path($photo->{$column});
            $this->assertFileExists($stored);
            $exif = @exif_read_data($stored) ?: [];
            $this->assertArrayNotHasKey('GPSLatitudeRef', $exif);
        }

        [$w] = getimagesize(Storage::disk('public')->path($photo->thumb_path));
        $this->assertSame(320, $w);
    }

    public function test_invalid_and_oversized_files_are_rejected(): void
    {
        Sanctum::actingAs($this->man());

        $this->post('/api/profile/photos', ['image' => UploadedFile::fake()->create('doc.pdf', 10, 'application/pdf')], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('image');

        $this->post('/api/profile/photos', ['image' => UploadedFile::fake()->image('big.jpg')->size(11 * 1024)], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('image');
    }

    public function test_six_photo_limit(): void
    {
        $me = $this->man();
        foreach (range(1, Photo::MAX_PER_USER) as $i) {
            $me->photos()->create(['url' => "https://example.com/{$i}.jpg", 'position' => $i]);
        }
        Sanctum::actingAs($me);

        $this->post('/api/profile/photos', ['image' => UploadedFile::fake()->image('x.jpg', 800, 800)], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('image');
    }

    public function test_pending_photos_are_only_visible_to_the_owner(): void
    {
        $her = $this->woman();
        $her->photos()->create(['url' => 'https://example.com/ok.jpg', 'position' => 1, 'status' => 'approved']);
        $her->photos()->create(['url' => 'https://example.com/pending.jpg', 'position' => 2, 'status' => 'pending']);

        Sanctum::actingAs($this->man());
        $this->getJson("/api/users/{$her->id}")
            ->assertOk()
            ->assertJsonPath('data.photos', ['https://example.com/ok.jpg'])
            ->assertJsonMissingPath('data.photo_items.0.status');

        Sanctum::actingAs($her);
        $this->getJson('/api/profile')->assertOk()->assertJsonCount(2, 'data.photos');
    }

    public function test_reorder_and_delete(): void
    {
        $me = $this->man();
        $a = $me->photos()->create(['url' => 'https://example.com/a.jpg', 'position' => 1]);
        $b = $me->photos()->create(['url' => 'https://example.com/b.jpg', 'position' => 2]);
        $c = $me->photos()->create(['url' => 'https://example.com/c.jpg', 'position' => 3]);
        Sanctum::actingAs($me);

        $this->postJson('/api/profile/photos/reorder', ['ids' => [$c->id, $a->id, $b->id]])
            ->assertOk()
            ->assertJsonPath('data.photo_url', 'https://example.com/c.jpg');

        $this->deleteJson("/api/profile/photos/{$a->id}")->assertOk()->assertJsonCount(2, 'data.photos');

        $other = $this->woman()->photos()->create(['url' => 'https://example.com/z.jpg', 'position' => 1]);
        $this->deleteJson("/api/profile/photos/{$other->id}")->assertForbidden();
    }

    public function test_uploaded_photos_are_served_only_through_signed_urls(): void
    {
        $me = $this->man();
        Sanctum::actingAs($me);
        $this->post('/api/profile/photos', ['image' => UploadedFile::fake()->image('x.jpg', 900, 1200)], ['Accept' => 'application/json'])->assertOk();

        $photo = $me->photos()->first();
        $this->get($photo->urlFor('thumb'))->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->get("/media/photos/{$photo->id}/thumb")->assertForbidden();
    }

    public function test_admin_review_queue(): void
    {
        $owner = $this->woman();
        $photo = $owner->photos()->create(['url' => 'https://example.com/p.jpg', 'position' => 1, 'status' => 'pending']);
        $admin = User::factory()->create(['is_admin' => false]);
        Sanctum::actingAs($admin);
        $this->getJson('/api/admin/photos')->assertForbidden();

        $admin->forceFill(['is_admin' => true])->save();
        $this->getJson('/api/admin/photos')->assertOk()->assertJsonPath('meta.total', 1);
        $this->postJson("/api/admin/photos/{$photo->id}/review", ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'approved');
        $this->assertDatabaseHas('moderation_actions', ['actor_id' => $admin->id, 'action' => 'photo:approve']);
    }
}
