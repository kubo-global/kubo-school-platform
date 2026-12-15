<?php

namespace Tests\Feature;

use App\Models\Enrollment;
use App\Models\Grade;
use App\Models\Offering;
use App\Models\OperationReceipt;
use App\Models\School;
use App\Models\Schoolyear;
use App\Models\Subject;
use App\Models\Term;
use App\Models\User;
use App\Operations\SchoolRollover;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SchoolRolloverCommandTest extends TestCase
{
    use RefreshDatabase;

    private string $file;

    /** label => Offering, for 2024-2025 */
    private array $classes = [];

    /** label => list<User> */
    private array $pupils = [];

    private User $gone;

    public function setUp(): void
    {
        parent::setUp();
        School::factory()->create();
        $this->file = tempnam(sys_get_temp_dir(), 'rollover');

        // Created out of school order on purpose: the order comes from the names.
        foreach (['Grade 3', 'Grade 1', 'Grade 2'] as $name) {
            $grades[$name] = Grade::create(['name' => $name]);
        }
        foreach ([['Grade 1', 'A'], ['Grade 1', 'B'], ['Grade 2', ''], ['Grade 3', '']] as [$grade, $name]) {
            $label = trim("{$grade} {$name}");
            $this->classes[$label] = Offering::create(['schoolyear_id' => $this->schoolyear->id, 'grade_id' => $grades[$grade]->id, 'name' => $name, 'activated' => true]);
            foreach (range(1, 2) as $i) {
                $pupil = User::create(['first_name' => "Pupil{$i}", 'last_name' => str_replace(' ', '', $label).'Name', 'password' => bcrypt('x')]);
                $pupil->assignRole('student');
                Enrollment::create(['user_id' => $pupil->id, 'offering_id' => $this->classes[$label]->id]);
                $this->pupils[$label][] = $pupil;
            }
        }
        Term::create(['name' => 'Term 2', 'start' => '2025-01-06', 'end' => '2025-04-11', 'schoolyear_id' => $this->schoolyear->id]);

        $maths = Subject::create(['name' => 'Mathematics']);
        DB::table('subject_term_offering')->insert(['subject_id' => $maths->id, 'term_id' => $this->term->id, 'offering_id' => $this->classes['Grade 1 A']->id, 'counts_toward_total' => null]);
        DB::table('teacher_offering')->insert(['user_id' => $this->teacher->id, 'offering_id' => $this->classes['Grade 1 A']->id, 'principal' => true]);
        DB::table('teacher_assignments')->insert(['user_id' => $this->teacher->id, 'offering_id' => $this->classes['Grade 1 A']->id, 'subject_id' => $maths->id, 'is_class_teacher' => false, 'created_at' => now(), 'updated_at' => now()]);

        $this->gone = User::create(['first_name' => 'Old', 'last_name' => 'Teacher', 'password' => bcrypt('x')]);
        $this->gone->assignRole('teacher');
        $this->gone->archived = true;
        $this->gone->save();
        DB::table('teacher_offering')->insert(['user_id' => $this->gone->id, 'offering_id' => $this->classes['Grade 2']->id, 'principal' => true]);
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        parent::tearDown();
    }

    private function export(): array
    {
        Artisan::call('kubo:rollover');

        return json_decode(Artisan::output(), true);
    }

    private function preview(array $file): array
    {
        file_put_contents($this->file, json_encode($file));
        $code = Artisan::call('kubo:rollover', ['file' => $this->file, '--json' => true]);

        return ['code' => $code] + json_decode(Artisan::output(), true);
    }

    private function apply(array $file, ?string $digest = null): array
    {
        $digest ??= $this->preview($file)['preview']['digest'];
        $code = Artisan::call('kubo:rollover', ['file' => $this->file, '--apply' => true, '--digest' => $digest, '--by' => 'agent', '--approval' => 'ask-1', '--json' => true]);

        return ['code' => $code] + json_decode(Artisan::output(), true);
    }

    private function classIn(string $year, string $label): ?Offering
    {
        $id = Schoolyear::where('name', $year)->value('id');

        return Offering::where('schoolyear_id', $id)->with('grade')->get()->first(fn ($o) => trim($o->grade->name.' '.$o->name) === $label);
    }

    #[Test]
    public function the_export_proposes_the_next_year_with_every_class_one_grade_up(): void
    {
        $file = $this->export();

        $this->assertSame('2024-2025', $file['from']);
        $this->assertSame(['name' => '2025-2026', 'start' => '2025-09-01', 'end' => '2026-08-31'], $file['year']);
        $this->assertSame([
            ['name' => 'Term 1', 'start' => '2025-09-01', 'end' => '2025-12-31'],
            ['name' => 'Term 2', 'start' => '2026-01-06', 'end' => '2026-04-11'],
        ], $file['terms']);
        // Grade 2 has one class, so both Grade 1 classes go there; the top grade leaves.
        $this->assertSame(['Grade 1 A' => 'Grade 2', 'Grade 1 B' => 'Grade 2', 'Grade 2' => 'Grade 3', 'Grade 3' => 'leaves'], $file['classes']);
        $this->assertSame([], $file['pupils']);
    }

    #[Test]
    public function the_preview_counts_per_class_and_never_names_a_pupil(): void
    {
        file_put_contents($this->file, json_encode($this->export()));
        $code = Artisan::call('kubo:rollover', ['file' => $this->file]);
        $out = Artisan::output();

        $this->assertSame(0, $code);
        $this->assertStringContainsString('New school year 2025-2026, 1 Sep 2025 to 31 Aug 2026', $out);
        $this->assertStringContainsString('Classes for 2025-2026: 4 copied from 2024-2025 with their subjects and teachers', $out);
        $this->assertStringContainsString('Grade 1 A (2 pupils): 2 to Grade 2', $out);
        $this->assertStringContainsString('Grade 3 (2 pupils): 2 leave the school', $out);
        $this->assertStringContainsString('Class Grade 2: Old Teacher #'.$this->gone->id.' is archived and is not carried over', $out);
        $this->assertStringContainsString('In all: 6 move up, 0 repeat, 2 leave the school', $out);
        $this->assertMatchesRegularExpression('/digest: [0-9a-f]{64}/', $out);
        $this->assertStringNotContainsString('Pupil1', $out);
        $this->assertStringNotContainsString('Name', $out);
        $this->assertNull(Schoolyear::where('name', '2025-2026')->first(), 'a preview writes nothing');
    }

    #[Test]
    public function apply_makes_the_year_copies_the_classes_and_moves_the_pupils(): void
    {
        $file = $this->export();
        [$repeater, $other] = $this->pupils['Grade 1 A'];
        $leaver = $this->pupils['Grade 2'][0];
        $file['pupils'] = [(string) $repeater->id => 'repeats', (string) $leaver->id => 'leaves', (string) $other->id => 'Grade 2 B'];

        $result = $this->apply($file);

        $this->assertSame(0, $result['code'], json_encode($result));
        $this->assertSame(['move' => 4, 'repeat' => 1, 'leave' => 3, 'already' => 0], $result['counts']);
        $year = Schoolyear::where('name', '2025-2026')->firstOrFail();
        $this->assertSame(['Term 1', 'Term 2'], Term::where('schoolyear_id', $year->id)->orderBy('start')->pluck('name')->all());

        // The classes of last year, plus the one a move named.
        $this->assertSame(['Grade 1 A', 'Grade 1 B', 'Grade 2', 'Grade 2 B', 'Grade 3'],
            Offering::where('schoolyear_id', $year->id)->with('grade')->get()->map(fn ($o) => trim($o->grade->name.' '.$o->name))->sort()->values()->all());
        $copy = $this->classIn('2025-2026', 'Grade 1 A');
        $this->assertSame(2, DB::table('subject_term_offering')->where('offering_id', $copy->id)->count(), 'Mathematics in both terms');
        $this->assertTrue((bool) DB::table('teacher_offering')->where(['offering_id' => $copy->id, 'user_id' => $this->teacher->id])->value('principal'));
        $this->assertSame(1, DB::table('teacher_assignments')->where('offering_id', $copy->id)->count());
        $this->assertSame(0, DB::table('teacher_offering')->where('offering_id', $this->classIn('2025-2026', 'Grade 2')->id)->count(), 'an archived teacher stays behind');

        $this->assertTrue(Enrollment::where(['user_id' => $repeater->id, 'offering_id' => $copy->id])->exists());
        $this->assertTrue(Enrollment::where(['user_id' => $other->id, 'offering_id' => $this->classIn('2025-2026', 'Grade 2 B')->id])->exists());
        $this->assertSame(2, Enrollment::where('offering_id', $this->classIn('2025-2026', 'Grade 2')->id)->count(), 'Grade 1 B moved up');
        $this->assertSame(1, Enrollment::where('offering_id', $this->classIn('2025-2026', 'Grade 3')->id)->count());
        $this->assertTrue((bool) $leaver->fresh()->archived);
        $this->assertTrue((bool) $this->pupils['Grade 3'][0]->fresh()->archived);
        $this->assertTrue(Enrollment::where(['user_id' => $repeater->id, 'offering_id' => $this->classes['Grade 1 A']->id])->exists(), 'last year stays as it was');

        $receipt = OperationReceipt::findOrFail($result['receipt']);
        $this->assertSame(SchoolRollover::OPERATION, $receipt->operation);
        $this->assertSame(['agent', 'ask-1'], [$receipt->actor, $receipt->approval]);
        $this->assertStringNotContainsString('Pupil', json_encode($receipt->effect));

        // The same file again: nothing left to do.
        $again = $this->preview($file);
        $this->assertSame([], $again['preview']['changes']);
    }

    #[Test]
    public function a_year_made_on_the_rollover_screen_is_used_as_it_is(): void
    {
        $next = Schoolyear::create(['name' => '2025-2026', 'start' => '2025-09-02', 'end' => '2026-07-17']);
        Term::create(['name' => 'Term 1', 'start' => '2025-09-02', 'end' => '2025-12-19', 'schoolyear_id' => $next->id]);
        Offering::create(['schoolyear_id' => $next->id, 'grade_id' => Grade::where('name', 'Grade 2')->value('id'), 'name' => '', 'activated' => true]);

        $file = $this->export();
        $this->assertSame('2024-2025', $file['from']);
        $this->assertSame(['name' => '2025-2026', 'start' => '2025-09-02', 'end' => '2026-07-17'], $file['year']);

        $preview = $this->preview($file);
        $this->assertContains('The school year 2025-2026 exists already; its dates and terms stay as they are', $preview['preview']['changes']);
        $this->assertSame(0, $this->apply($file)['code']);
        $this->assertSame(1, Schoolyear::where('name', '2025-2026')->count());
        $this->assertSame(1, Term::where('schoolyear_id', $next->id)->count());
        $this->assertSame(4, Offering::where('schoolyear_id', $next->id)->count(), 'Grade 2 was there; three more');

        // The screen's class has name "", a copied one null: both read back as no change.
        Artisan::call('kubo:structure', ['--year' => '2025-2026']);
        file_put_contents($this->file, Artisan::output());
        Artisan::call('kubo:structure', ['file' => $this->file, '--json' => true]);
        $this->assertSame([], json_decode(Artisan::output(), true)['preview']['changes']);

        // Other dates for a year that exists: refused, not silently ignored.
        $file['year']['end'] = '2026-07-31';
        $refused = $this->preview($file);
        $this->assertSame(1, $refused['code']);
        $this->assertStringContainsString('exists already and ends on 2026-07-17', $refused['error']);
    }

    #[Test]
    public function a_next_year_that_has_not_started_is_the_target_even_with_new_pupils_in_it(): void
    {
        $start = now()->addMonth();
        $next = Schoolyear::create(['name' => 'Next', 'start' => $start, 'end' => $start->copy()->addMonths(10)]);
        $class = Offering::create(['schoolyear_id' => $next->id, 'grade_id' => Grade::where('name', 'Grade 1')->value('id'), 'name' => 'A', 'activated' => true]);
        $newcomer = User::create(['first_name' => 'New', 'last_name' => 'Comer', 'password' => bcrypt('x')]);
        $newcomer->assignRole('student');
        Enrollment::create(['user_id' => $newcomer->id, 'offering_id' => $class->id]);

        $file = $this->export();

        $this->assertSame('2024-2025', $file['from']);
        $this->assertSame('Next', $file['year']['name']);
    }

    #[Test]
    public function a_class_left_out_or_a_stranger_in_pupils_is_refused(): void
    {
        $file = $this->export();
        unset($file['classes']['Grade 2']);
        $refused = $this->preview($file);
        $this->assertSame(1, $refused['code']);
        $this->assertStringContainsString('Say in "classes" where the pupils of Grade 2 go', $refused['error']);

        $file = $this->export();
        $file['pupils'] = [(string) $this->teacher->id => 'repeats'];
        $this->assertStringContainsString("Pupil #{$this->teacher->id} is not a pupil in a class", $this->preview($file)['error']);

        $file = $this->export();
        $file['classes']['Grade 3'] = 'Grade 4';
        $this->assertStringContainsString('no grade in "Grade 4"', $this->preview($file)['error']);

        $this->assertNull(Schoolyear::where('name', '2025-2026')->first());
    }

    #[Test]
    public function apply_is_refused_when_the_school_changed_since_the_preview(): void
    {
        $file = $this->export();
        $digest = $this->preview($file)['preview']['digest'];
        $late = User::create(['first_name' => 'Late', 'last_name' => 'Comer', 'password' => bcrypt('x')]);
        $late->assignRole('student');
        Enrollment::create(['user_id' => $late->id, 'offering_id' => $this->classes['Grade 2']->id]);

        $result = $this->apply($file, $digest);

        $this->assertSame(1, $result['code']);
        $this->assertStringContainsString('digest differs', $result['error']);
        $this->assertNull(Schoolyear::where('name', '2025-2026')->first());
    }

    #[Test]
    public function import_and_structure_work_on_the_new_year_by_name(): void
    {
        $this->apply($this->export());

        Artisan::call('kubo:import', ['--year' => '2025-2026']);
        $this->assertStringContainsString('Grade 1 A', Artisan::output());
        $csv = tempnam(sys_get_temp_dir(), 'csv');
        file_put_contents($csv, "First,Last\nNew,Starter\n");
        $code = Artisan::call('kubo:import', ['file' => $csv, '--grade' => 'Grade 1', '--class' => 'A', '--year' => '2025-2026']);
        $out = Artisan::output();
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('1 to add', $out);
        @unlink($csv);

        Artisan::call('kubo:structure', ['--year' => '2025-2026']);
        $structure = json_decode(Artisan::output(), true);
        $this->assertSame('2025-2026', $structure['year']);
        $this->assertCount(4, $structure['classes']);

        // The file names its year, so it previews against that year without --year.
        file_put_contents($this->file, json_encode($structure));
        Artisan::call('kubo:structure', ['file' => $this->file]);
        $this->assertStringContainsString('The structure of 2025-2026', Artisan::output());
    }

    #[Test]
    public function the_next_name_follows_the_years_in_the_name(): void
    {
        $this->assertSame('2026-2027', SchoolRollover::nextName('2025-2026'));
        $this->assertSame('2026/27', SchoolRollover::nextName('2025/26'));
        $this->assertSame('2000/00', SchoolRollover::nextName('1999/99'));
        $this->assertSame('Year 2027', SchoolRollover::nextName('Year 2026'));
        $this->assertSame('This year (next)', SchoolRollover::nextName('This year'));
    }
}
