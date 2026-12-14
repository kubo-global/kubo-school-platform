<?php

namespace Tests\Feature;

use App\Livewire\Students;
use App\Models\Enrollment;
use App\Models\Offering;
use App\Models\Profile;
use App\Models\Student;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

// The pupil list can show only the pupils whose sex or birth date is not
// recorded: the ones the readiness list counts, without opening every pupil.
class PupilDetailsMissingTest extends TestCase
{
    use RefreshDatabase;

    private Offering $class;

    public function setUp(): void
    {
        parent::setUp();
        $this->class = Offering::factory()->create(['schoolyear_id' => $this->schoolyear->id]);
    }

    private function pupil(string $first, ?array $profile, ?Offering $in = null): Student
    {
        $pupil = Student::create(['first_name' => $first, 'last_name' => 'Pupil', 'password' => 'x', 'archived' => false]);
        Enrollment::create(['user_id' => $pupil->id, 'offering_id' => ($in ?? $this->class)->id]);
        if ($profile !== null) {
            Profile::factory()->create(array_merge(['user_id' => $pupil->id], $profile));
        }

        return $pupil;
    }

    public function test_only_pupils_without_sex_or_birth_date_are_listed_with_the_filter(): void
    {
        $this->pupil('Complete', ['gender' => 'F', 'birth_date' => '2019-03-01']);
        $this->pupil('Nosex', ['gender' => null, 'birth_date' => '2019-03-01']);
        $this->pupil('Emptysex', ['gender' => '', 'birth_date' => '2019-03-01']);
        $this->pupil('Nobirth', ['gender' => 'M', 'birth_date' => null]);
        $this->pupil('Noprofile', null);

        $this->actingAs($this->headmaster);

        Livewire::test(Students::class)
            ->assertSee('Details missing (4)')
            ->assertSee('Complete')
            ->set('missing', true)
            ->assertSee('4 pupils have no sex or no birth date recorded.')
            ->assertSee('Show all pupils')
            ->assertSee('Nosex')
            ->assertSee('Emptysex')
            ->assertSee('Nobirth')
            ->assertSee('Noprofile')
            ->assertDontSee('Complete')
            ->set('missing', false)
            ->assertSee('Complete');
    }

    public function test_the_filter_is_not_offered_when_every_pupil_has_both(): void
    {
        $this->pupil('Complete', ['gender' => 'F', 'birth_date' => '2019-03-01']);

        $this->actingAs($this->headmaster);

        Livewire::test(Students::class)->assertDontSee('Details missing');
    }

    public function test_the_page_opens_on_the_filter_from_its_address(): void
    {
        $this->pupil('Complete', ['gender' => 'F', 'birth_date' => '2019-03-01']);
        $this->pupil('Nobirth', ['gender' => 'M', 'birth_date' => null]);

        $this->actingAs($this->headmaster);

        Livewire::withQueryParams(['missing' => '1'])->test(Students::class)
            ->assertSee('Nobirth')
            ->assertDontSee('Complete');
    }

    public function test_a_teacher_has_no_filter_and_their_list_stays_whole(): void
    {
        $this->class->teachers()->attach($this->teacher->id, ['principal' => true]);
        $this->pupil('Complete', ['gender' => 'F', 'birth_date' => '2019-03-01']);
        $this->pupil('Nosex', ['gender' => null, 'birth_date' => '2019-03-01']);

        $this->actingAs($this->teacher);

        Livewire::test(Students::class)->assertDontSee('Details missing');
        Livewire::withQueryParams(['missing' => '1'])->test(Students::class)
            ->assertSee('Complete')
            ->assertSee('Nosex')
            ->assertDontSee('Show all pupils');
    }

    public function test_the_admin_has_the_filter_too(): void
    {
        $this->pupil('Nosex', ['gender' => null, 'birth_date' => '2019-03-01']);

        $this->actingAs($this->admin);

        Livewire::test(Students::class)->assertSee('Details missing (1)');
    }

    public function test_a_missing_sex_or_birth_date_reads_not_recorded_in_the_list(): void
    {
        $this->pupil('Nobirth', ['gender' => 'M', 'birth_date' => null]);

        $this->actingAs($this->headmaster);

        Livewire::test(Students::class)->assertSee('not recorded');
    }
}
