<?php

namespace Tests\Feature;

use App\Models\OperationReceipt;
use App\Models\School;
use App\Operations\SchoolLogo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The school's photo and crest set without a browser: `kubo:school-logo`, and
 * `school.photo` / `school.logo` in the school file for `kubo:install`.
 */
class SchoolImagesTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    public function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/kubo-images-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (School::all() as $school) {
            foreach ([$school->photo_path, $school->logo_path] as $path) {
                if ($path) {
                    @unlink(public_path($path));
                }
            }
        }
        array_map('unlink', glob($this->dir.'/*'));
        @rmdir($this->dir);
        parent::tearDown();
    }

    /** A plain image file of this size, as a camera or a scan would give. */
    private function image(string $name, int $width, int $height, string $colour = 'ffcd31'): string
    {
        $img = imagecreatetruecolor($width, $height);
        imagefill($img, 0, 0, hexdec($colour));
        $path = "{$this->dir}/{$name}";
        match (pathinfo($name, PATHINFO_EXTENSION)) {
            'png' => imagepng($img, $path),
            'webp' => imagewebp($img, $path),
            default => imagejpeg($img, $path),
        };

        return $path;
    }

    private function run_(string $command, array $args): array
    {
        $code = Artisan::call($command, $args);

        return [$code, Artisan::output()];
    }

    #[Test]
    public function the_crest_is_set_by_command_as_a_png_with_a_receipt(): void
    {
        School::factory()->create(['logo_path' => null]);
        $file = $this->image('crest.webp', 900, 900);

        [$code, $out] = $this->run_('kubo:school-logo', ['file' => $file]);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('The crest would go from none to sha256:', $out);
        $this->assertNull(School::first()->logo_path, 'a preview writes nothing');
        preg_match('/^digest: (\S+)/m', $out, $m);

        [$code] = $this->run_('kubo:school-logo', ['file' => $file, '--apply' => true, '--digest' => $m[1], '--by' => 'agent', '--json' => true]);
        $this->assertSame(0, $code);

        $path = School::first()->logo_path;
        $this->assertMatchesRegularExpression('#^logos/school-\d+-[0-9a-f]{12}\.png$#', $path);
        $this->assertSame(SchoolLogo::MAX_WIDTH, getimagesize(public_path($path))[0], 'scaled to what a report needs');
        $receipt = OperationReceipt::where('operation', 'school.logo')->sole();
        $this->assertSame('agent', $receipt->actor);
        $this->assertSame($path, $receipt->effect['path']);
    }

    #[Test]
    public function the_crest_command_refuses_a_digest_that_is_not_the_preview(): void
    {
        School::factory()->create(['logo_path' => null]);

        [$code, $out] = $this->run_('kubo:school-logo', ['file' => $this->image('crest.png', 200, 200), '--apply' => true, '--digest' => 'nope', '--json' => true]);

        $this->assertSame(1, $code);
        $this->assertFalse(json_decode($out, true)['ok']);
        $this->assertNull(School::first()->logo_path);
    }

    #[Test]
    public function removing_nothing_says_it_changes_nothing(): void
    {
        School::factory()->create(['logo_path' => null]);

        [$code, $out] = $this->run_('kubo:school-logo', ['--remove' => true]);

        $this->assertSame(0, $code);
        $this->assertStringContainsString('applying changes nothing', $out);
    }

    #[Test]
    public function the_crest_uploaded_in_settings_goes_through_the_same_operation(): void
    {
        School::factory()->create(['logo_path' => null]);

        $this->actingAs($this->headmaster)
            ->post(route('settings.update-logo'), ['logo' => UploadedFile::fake()->image('crest.png', 300, 300)])
            ->assertRedirect();

        $this->assertStringStartsWith('logos/', School::first()->logo_path);
        $this->assertSame('school.logo', OperationReceipt::sole()->operation);
    }

    #[Test]
    public function an_svg_crest_is_refused(): void
    {
        School::factory()->create(['logo_path' => null]);
        $svg = UploadedFile::fake()->createWithContent('crest.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');

        $this->actingAs($this->headmaster)
            ->post(route('settings.update-logo'), ['logo' => $svg])
            ->assertSessionHasErrors('logo');

        $this->assertNull(School::first()->logo_path);
    }

    /** The school file, next to its images, the way `kubo setup` copies them to the server. */
    private function schoolFile(array $school): string
    {
        DB::table('model_has_roles')->delete();
        $file = "{$this->dir}/school.json";
        file_put_contents($file, json_encode([
            'school' => ['name' => 'The Swallow', 'country' => 'GM'] + $school,
            'year' => ['name' => '2026-2027', 'start' => '2026-09-14', 'end' => '2027-07-16'],
            'classes' => ['Grade 1' => 1],
            'admin' => ['first_name' => 'KUBO', 'last_name' => 'Admin'],
        ]));

        return $file;
    }

    #[Test]
    public function the_school_file_sets_the_photo_and_crest_on_install(): void
    {
        $this->image('photo.jpg', 2400, 1600);
        $this->image('crest.png', 400, 400, '4a76b9');
        $file = $this->schoolFile(['photo' => 'photo.jpg', 'logo' => 'crest.png']);

        [$code, $out] = $this->run_('kubo:install', ['file' => $file]);
        $this->assertSame(0, $code, $out);
        $this->assertMatchesRegularExpression('/^Photo:    photo\.jpg \(sha256:[0-9a-f]{64}\)$/m', $out);
        $this->assertMatchesRegularExpression('/^Crest:    crest\.png \(sha256:[0-9a-f]{64}\)$/m', $out);
        $this->assertSame(0, School::count());
        preg_match('/^digest: (\S+)/m', $out, $m);

        [$code, $out] = $this->run_('kubo:install', ['file' => $file, '--apply' => true, '--digest' => $m[1], '--by' => 'agent']);
        $this->assertSame(0, $code, $out);

        $school = School::sole();
        $this->assertFileExists(public_path($school->photo_path));
        $this->assertSame(1600, getimagesize(public_path($school->photo_path))[0]);
        $this->assertFileExists(public_path($school->logo_path));
        $this->assertSame(['school.photo', 'school.logo', 'school.install'], OperationReceipt::orderBy('id')->pluck('operation')->all());
        $this->assertSame(['agent'], OperationReceipt::distinct()->pluck('actor')->all());
        $this->assertArrayNotHasKey('photo', OperationReceipt::where('operation', 'school.install')->sole()->effect['school']);
    }

    #[Test]
    public function an_image_changed_after_the_preview_is_refused(): void
    {
        $this->image('photo.jpg', 800, 600);
        $file = $this->schoolFile(['photo' => 'photo.jpg']);
        Artisan::call('kubo:install', ['file' => $file]);
        preg_match('/^digest: (\S+)/m', Artisan::output(), $m);

        $this->image('photo.jpg', 800, 600, '8fceac');
        [$code, $out] = $this->run_('kubo:install', ['file' => $file, '--apply' => true, '--digest' => $m[1]]);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Preview again', $out);
        $this->assertSame(0, School::count());
    }

    #[Test]
    public function a_missing_image_is_refused_at_the_preview(): void
    {
        [$code, $out] = $this->run_('kubo:install', ['file' => $this->schoolFile(['logo' => 'nowhere.png'])]);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('There is no file at', $out);
    }
}
