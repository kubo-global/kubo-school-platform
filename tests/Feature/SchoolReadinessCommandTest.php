<?php

namespace Tests\Feature;

use App\Models\Enrollment;
use App\Models\Offering;
use App\Models\OperationReceipt;
use App\Models\Profile;
use App\Models\Student;
use App\Models\User;
use App\Operations\SchoolInstall;
use App\Operations\SchoolReadiness;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SchoolReadinessCommandTest extends TestCase
{
    use RefreshDatabase;

    public function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-10-01');
        // A fresh install, the way kubo setup makes one.
        DB::table('model_has_roles')->delete();
        $spec = [
            'school' => ['name' => 'Example Lower Basic School', 'country' => 'GM'],
            'year' => ['name' => '2026-2027', 'start' => '2026-09-14', 'end' => '2027-07-16'],
            'classes' => ['Grade 1' => 2],
            'subjects' => ['English language', 'Mathematics'],
            'admin' => ['first_name' => 'KUBO', 'last_name' => 'Admin'],
            'unknown' => ['year.dates' => 'Guessed; ask the head teacher.'],
        ];
        SchoolInstall::apply($spec, SchoolInstall::preview($spec)['digest'], 'tester');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function items(): array
    {
        return collect(SchoolReadiness::check())->keyBy('key')->all();
    }

    private function classA(): Offering
    {
        return Offering::where('name', 'A')->whereHas('schoolyear', fn ($q) => $q->where('name', '2026-2027'))->firstOrFail();
    }

    public function test_a_fresh_install_lists_what_is_still_missing(): void
    {
        $i = $this->items();

        $this->assertTrue($i['year']['ok']);
        $this->assertTrue($i['subjects']['ok']);
        $this->assertFalse($i['class-teachers']['ok']);
        $this->assertStringContainsString('2 of 2 classes have no class teacher: Grade 1 A, Grade 1 B.', $i['class-teachers']['says']);
        $this->assertFalse($i['pupils']['ok']);
        $this->assertFalse($i['teachers']['ok']);
        $this->assertFalse($i['first-passwords']['ok']);
        $this->assertSame('year.dates: Guessed; ask the head teacher.', $i['year.dates']['says']);
        $this->assertSame('When it is settled: --confirm=year.dates', $i['year.dates']['todo']);
    }

    public function test_the_command_prints_done_and_to_do_without_pupil_names(): void
    {
        $pupil = Student::create(['first_name' => 'Awa', 'last_name' => 'Testone', 'password' => 'x', 'archived' => false]);
        Enrollment::create(['user_id' => $pupil->id, 'offering_id' => $this->classA()->id]);

        Artisan::call('kubo:readiness');
        $out = Artisan::output();

        $this->assertStringContainsString('  ok    School year 2026-2027 runs today', $out);
        $this->assertStringContainsString('  todo  1 of 2 classes have no pupils: Grade 1 B.', $out);
        $this->assertStringContainsString('Of 1 pupil, 1 has no sex and 1 has no birth date recorded.', $out);
        $this->assertStringContainsString('still to do.', $out);
        $this->assertStringNotContainsString('Awa', $out);
        $this->assertStringNotContainsString('Testone', $out);
    }

    public function test_a_class_with_teacher_pupils_and_details_is_ready(): void
    {
        foreach (Offering::whereHas('schoolyear', fn ($q) => $q->where('name', '2026-2027'))->get() as $class) {
            $teacher = User::factory()->create(['archived' => false]);
            $teacher->assignRole('teacher');
            DB::table('teacher_offering')->insert(['offering_id' => $class->id, 'user_id' => $teacher->id, 'principal' => true]);
            $pupil = Student::create(['first_name' => 'P', 'last_name' => (string) $class->id, 'password' => 'x', 'archived' => false]);
            Profile::create(['user_id' => $pupil->id, 'gender' => 'f', 'birth_date' => '2020-01-01']);
            Enrollment::create(['user_id' => $pupil->id, 'offering_id' => $class->id]);
        }
        User::role('admin')->update(['must_change_password' => false]);

        $i = $this->items();
        foreach (['class-teachers', 'pupils', 'pupil-details', 'teachers', 'first-passwords'] as $key) {
            $this->assertTrue($i[$key]['ok'], "{$key}: {$i[$key]['says']}");
        }
    }

    public function test_a_gap_can_be_opened_and_confirmed_with_receipts(): void
    {
        $this->artisan('kubo:readiness', ['--open' => 'pupils.held-back', '--note' => '10 rows wait for the school.', '--by' => 'tester'])
            ->expectsOutputToContain('Written down: pupils.held-back.')
            ->expectsOutputToContain('  todo  pupils.held-back: 10 rows wait for the school.')
            ->assertSuccessful();

        $this->artisan('kubo:readiness', ['--confirm' => 'year.dates'])
            ->expectsOutputToContain('Settled: year.dates.')
            ->assertSuccessful();

        $gaps = SchoolReadiness::openGaps();
        $this->assertSame(['pupils.held-back'], array_keys($gaps));
        $this->assertSame(2, OperationReceipt::whereIn('operation', ['readiness.open', 'readiness.confirm'])->count());
    }

    public function test_confirming_what_is_not_open_is_refused(): void
    {
        $this->artisan('kubo:readiness', ['--confirm' => 'nothing.here'])
            ->expectsOutputToContain("'nothing.here' is not an open gap. Open: year.dates.")
            ->assertFailed();
        $this->artisan('kubo:readiness', ['--open' => 'Bad Key', '--note' => 'x'])->assertFailed();
    }

    public function test_the_install_asks_for_a_new_password_at_first_sign_in(): void
    {
        $this->assertTrue((bool) User::role('admin')->where('first_name', 'KUBO')->sole()->must_change_password);
    }

    public function test_without_a_school_it_says_to_run_the_setup(): void
    {
        DB::table('schools')->delete();

        $this->artisan('kubo:readiness')->expectsOutputToContain('No school is set up yet.')->assertSuccessful();
    }
}
