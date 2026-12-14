<?php

namespace Tests\Feature;

use App\Models\School;
use App\Models\Schoolyear;
use App\Models\Term;
use App\Operations\SchoolPhoto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** The login page as the school's front door: its name, its day, its people, its photo. */
class SchoolDoorTest extends TestCase
{
    use RefreshDatabase;

    private array $made = [];

    protected function tearDown(): void
    {
        foreach ($this->made as $path) {
            @unlink(public_path($path));
        }
        parent::tearDown();
    }

    #[Test]
    public function the_door_shows_the_day_as_the_school_counts_it(): void
    {
        $this->travelTo('2026-12-14 08:30:00');
        $year = Schoolyear::create(['name' => '2026-2027', 'start' => '2026-09-01', 'end' => '2027-07-31']);
        Term::create(['schoolyear_id' => $year->id, 'name' => 'Term 1', 'start' => '2026-09-01', 'end' => '2026-12-22']);

        $this->get(route('login'))
            ->assertOk()
            ->assertSee('Good morning.')
            ->assertSee('Monday 14 December. Term 1, week 15.');
    }

    #[Test]
    public function the_door_puts_the_staff_on_it_with_their_role(): void
    {
        $this->get(route('login'))
            ->assertOk()
            ->assertSee($this->headmaster->first_name)
            ->assertSee('Headmaster');
    }

    #[Test]
    public function a_photo_can_be_set_and_removed_by_command_with_a_receipt(): void
    {
        School::factory()->create();
        $upload = UploadedFile::fake()->image('school.jpg', 800, 500); // kept: the file goes when the object does
        $file = $upload->getRealPath();

        Artisan::call('kubo:school-photo', ['file' => $file, '--json' => true]);
        $preview = json_decode(Artisan::output(), true);
        $this->assertTrue($preview['preview']['changes']);
        $this->assertNull(School::first()->photo_path, 'a preview writes nothing');

        $this->assertSame(0, Artisan::call('kubo:school-photo', ['file' => $file, '--apply' => true, '--digest' => $preview['preview']['digest'], '--json' => true]));
        $path = School::first()->photo_path;
        $this->made[] = $path;
        $this->assertStringStartsWith(SchoolPhoto::DIRECTORY.'/', $path);
        $this->assertFileExists(public_path($path));
        $this->assertDatabaseHas('operation_receipts', ['operation' => SchoolPhoto::OPERATION]);

        $this->get(route('login'))->assertSee(asset($path), false);

        $digest = (new SchoolPhoto(School::first()))->preview(null)['digest'];
        $this->assertSame(0, Artisan::call('kubo:school-photo', ['--remove' => true, '--apply' => true, '--digest' => $digest]));
        $this->assertNull(School::first()->photo_path);
        $this->assertFileDoesNotExist(public_path($path));
    }

    #[Test]
    public function apply_refuses_a_digest_that_is_not_the_preview(): void
    {
        School::factory()->create();
        $upload = UploadedFile::fake()->image('school.jpg', 800, 500); // kept: the file goes when the object does
        $file = $upload->getRealPath();

        $this->assertSame(1, Artisan::call('kubo:school-photo', ['file' => $file, '--apply' => true, '--digest' => 'nope']));
        $this->assertNull(School::first()->photo_path);
    }

    #[Test]
    public function the_headmaster_uploads_the_photo_in_settings(): void
    {
        School::factory()->create();

        $this->actingAs($this->headmaster)
            ->post(route('settings.update-photo'), ['photo' => UploadedFile::fake()->image('school.jpg', 2400, 1500)])
            ->assertRedirect();

        $path = School::first()->photo_path;
        $this->made[] = $path;
        $this->assertFileExists(public_path($path));
        // Cut down for phones on the school wifi.
        $this->assertLessThanOrEqual(SchoolPhoto::MAX_WIDTH, getimagesize(public_path($path))[0]);
    }

    #[Test]
    public function a_file_that_is_not_a_photo_is_refused(): void
    {
        School::factory()->create();

        $this->actingAs($this->headmaster)
            ->post(route('settings.update-photo'), ['photo' => UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf')])
            ->assertSessionHasErrors('photo');

        $this->assertNull(School::first()->photo_path);
    }
}
