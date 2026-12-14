<?php

namespace Tests\Feature;

use App\Livewire\LivewireUser;
use App\Models\Enrollment;
use App\Models\Offering;
use App\Models\Student;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * LivewireUser is rendered on /profile (auth-only), so its actions are
 * POST-invokable by any logged-in user — including a student. Every
 * state-changing method must reject non-staff, not rely on page middleware.
 */
class LivewireUserAuthTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_student_cannot_update_a_profile(): void
    {
        $this->actingAs($this->student);

        Livewire::test(LivewireUser::class, ['user' => $this->student, 'method' => ''])
            ->set('firstName', 'Hacked')
            ->set('lastName', 'Name')
            ->call('updateProfile')
            ->assertForbidden();

        $this->assertNotSame('Hacked', $this->student->fresh()->first_name);
    }

    #[Test]
    public function a_student_cannot_self_enrol_or_enter_edit_mode(): void
    {
        $this->actingAs($this->student);

        Livewire::test(LivewireUser::class, ['user' => $this->student, 'method' => ''])
            ->call('makeProfileEditable')
            ->assertForbidden();

        Livewire::test(LivewireUser::class, ['user' => $this->student, 'method' => ''])
            ->call('enrollStudent')
            ->assertForbidden();
    }

    #[Test]
    public function staff_can_still_update_a_profile(): void
    {
        $pupil = Student::factory()->create(['first_name' => 'Old', 'last_name' => 'Name']);

        $this->actingAs($this->headmaster);

        Livewire::test(LivewireUser::class, ['user' => $pupil, 'method' => ''])
            ->set('firstName', 'Updated')
            ->set('lastName', 'Pupil')
            ->call('updateProfile')
            ->assertHasNoErrors();

        $this->assertSame('Updated', $pupil->fresh()->first_name);
    }

    private function enrolledPupil(): Student
    {
        $pupil = Student::factory()->create(['first_name' => 'Old', 'last_name' => 'Name']);
        $class = Offering::factory()->create(['schoolyear_id' => $this->schoolyear->id]);
        Enrollment::create(['user_id' => $pupil->id, 'offering_id' => $class->id]);

        return $pupil;
    }

    #[Test]
    public function a_teacher_reads_a_pupils_details_but_cannot_change_them(): void
    {
        $pupil = $this->enrolledPupil();

        $this->actingAs($this->teacher);

        Livewire::test(LivewireUser::class, ['user' => $pupil, 'method' => ''])
            ->assertSee('Old')
            ->assertDontSee('Edit details')
            ->call('makeProfileEditable')
            ->assertForbidden();

        Livewire::test(LivewireUser::class, ['user' => $pupil, 'method' => ''])
            ->set('firstName', 'Changed')
            ->call('updateProfile')
            ->assertForbidden();

        $this->assertSame('Old', $pupil->fresh()->first_name);
    }

    #[Test]
    public function the_admin_and_the_headmaster_change_a_pupils_details(): void
    {
        foreach ([$this->admin, $this->headmaster] as $i => $office) {
            $pupil = $this->enrolledPupil();
            $this->actingAs($office);

            Livewire::test(LivewireUser::class, ['user' => $pupil, 'method' => ''])
                ->assertSee('Edit details')
                ->call('makeProfileEditable')
                ->set('gender', 'F')
                ->set('birthDate', '2019-05-01')
                ->call('updateProfile')
                ->assertHasNoErrors();

            $this->assertSame('F', $pupil->fresh()->profile->gender);
        }
    }

    #[Test]
    public function a_pupil_with_the_student_role_counts_as_a_pupil_without_a_class(): void
    {
        $this->actingAs($this->teacher);

        Livewire::test(LivewireUser::class, ['user' => $this->student, 'method' => ''])
            ->call('makeProfileEditable')
            ->assertForbidden();
    }

    #[Test]
    public function a_teacher_still_changes_their_own_details(): void
    {
        $this->actingAs($this->teacher);

        Livewire::test(LivewireUser::class, ['user' => $this->teacher, 'method' => ''])
            ->assertSee('Edit details')
            ->set('firstName', 'Myself')
            ->call('updateProfile')
            ->assertHasNoErrors();

        $this->assertSame('Myself', $this->teacher->fresh()->first_name);
    }

    #[Test]
    public function a_teacher_cannot_add_a_pupil(): void
    {
        $this->actingAs($this->teacher);

        Livewire::test(LivewireUser::class, ['user' => null, 'method' => 'newStudent'])
            ->call('enrollStudent')
            ->assertForbidden();
    }
}
