<?php

namespace Tests\Feature;

use App\Models\Assessment;
use App\Models\Enrollment;
use App\Models\Grade;
use App\Models\Offering;
use App\Models\OperationReceipt;
use App\Models\Period;
use App\Models\School;
use App\Models\Schoolyear;
use App\Models\Subject;
use App\Models\Term;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SchoolStructureCommandTest extends TestCase
{
    use RefreshDatabase;

    private string $file;

    private Offering $classA;

    private User $aji;

    public function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-14 09:00');
        $school = School::factory()->create();
        $year = Schoolyear::factory()->create(['name' => '2026-2027', 'start' => '2026-09-01', 'end' => '2027-07-31']);
        $t1 = Term::factory()->create(['schoolyear_id' => $year->id, 'name' => 'Term 1', 'start' => '2026-09-01', 'end' => '2026-12-20']);
        Term::factory()->create(['schoolyear_id' => $year->id, 'name' => 'Term 2', 'start' => '2027-01-05', 'end' => '2027-04-01']);
        $grade = Grade::factory()->create(['name' => 'Grade 1']);
        Grade::factory()->create(['name' => 'Grade 2']);
        $maths = Subject::factory()->create(['name' => 'Mathematics']);
        Subject::factory()->create(['name' => 'English']);
        $this->classA = Offering::factory()->create(['schoolyear_id' => $year->id, 'grade_id' => $grade->id, 'name' => 'A']);
        DB::table('subject_term_offering')->insert(['subject_id' => $maths->id, 'term_id' => $t1->id, 'offering_id' => $this->classA->id]);
        $this->aji = User::create(['first_name' => 'Aji', 'last_name' => 'Jabang', 'email' => 'aji@example.test', 'password' => bcrypt('x')]);
        $this->aji->assignRole('teacher');
        Period::create(['school_id' => $school->id, 'label' => 'Period 1', 'start_time' => '08:00', 'end_time' => '08:40', 'display_order' => 1]);
        $this->file = tempnam(sys_get_temp_dir(), 'structure');
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        parent::tearDown();
    }

    private function export(): array
    {
        Artisan::call('kubo:structure');

        return json_decode(Artisan::output(), true);
    }

    /** @return array{0: int, 1: string} */
    private function preview(array $structure): array
    {
        file_put_contents($this->file, json_encode($structure));
        $code = Artisan::call('kubo:structure', ['file' => $this->file]);

        return [$code, Artisan::output()];
    }

    private function apply(array $structure): int
    {
        [, $out] = $this->preview($structure);
        preg_match('/^digest: (\S+)/m', $out, $m);

        return Artisan::call('kubo:structure', ['file' => $this->file, '--apply' => true, '--digest' => $m[1], '--by' => 'agent']);
    }

    #[Test]
    public function the_export_previews_as_no_change(): void
    {
        $s = $this->export();
        $this->assertSame('2026-2027', $s['year']);
        $this->assertSame(['Grade 1', 'Grade 2'], array_column($s['grades'], 'name'));
        $this->assertSame('A', $s['classes'][0]['name']);

        [$code, $out] = $this->preview($s);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('applying changes nothing', $out);
    }

    #[Test]
    public function a_changed_file_is_applied_with_one_receipt_and_exports_back_the_same(): void
    {
        $s = $this->export();
        $s['classes'][0]['subjects'][] = ['name' => 'English', 'counts' => false];
        $s['classes'][0]['teachers'] = [['name' => 'Aji Jabang', 'principal' => true]];
        $s['classes'][0]['subject_teachers'] = ['English' => ['Aji Jabang']];
        $s['classes'][] = ['grade' => 'Grade 2', 'name' => null, 'subjects' => [['name' => 'Mathematics']], 'teachers' => []];
        $s['terms'][0]['locked'] = true;
        $s['periods'][] = ['label' => 'Break', 'start' => '10:00', 'end' => '10:20', 'break' => true];

        [$code, $out] = $this->preview($s);
        $this->assertSame(0, $code, $out);
        foreach (['Grade 1 - A: add English', 'Grade 1 - A: teacher Aji Jabang, principal', 'Grade 1 - A: English taught by Aji Jabang',
            'Add class Grade 2', 'Term 1: closed', 'Add period Break, 10:00 to 10:20, a break'] as $line) {
            $this->assertStringContainsString($line, $out);
        }
        $this->assertSame(1, Offering::count(), 'a preview writes nothing');

        $this->assertSame(0, $this->apply($s));
        $this->assertSame(2, Offering::count());
        $this->assertTrue((bool) DB::table('teacher_offering')->where('offering_id', $this->classA->id)->value('principal'));
        $this->assertSame(2, DB::table('subject_term_offering')->where('offering_id', $this->classA->id)->where('subject_id', Subject::where('name', 'English')->value('id'))->count(), 'every term of the year');
        $this->assertNotNull(Term::where('start', '>=', '2026-09-01')->orderBy('start')->value('locked_at'));
        $receipt = OperationReceipt::sole();
        $this->assertSame(['school.structure', 'agent'], [$receipt->operation, $receipt->actor]);

        [, $out] = $this->preview($this->export());
        $this->assertStringContainsString('applying changes nothing', $out);
    }

    #[Test]
    public function an_archived_teacher_still_on_a_class_exports_by_id_and_reads_back(): void
    {
        DB::table('teacher_offering')->insert(['offering_id' => $this->classA->id, 'user_id' => $this->aji->id, 'principal' => true]);
        $this->aji->archived = true;
        $this->aji->save();

        $s = $this->export();
        $this->assertSame("Aji Jabang #{$this->aji->id}", $s['classes'][0]['teachers'][0]['name']);
        [$code, $out] = $this->preview($s);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('applying changes nothing', $out);

        // A name alone does not pick an archived account.
        $s['classes'][0]['teachers'] = [['name' => 'Aji Jabang', 'principal' => true]];
        [$code, $out] = $this->preview($s);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('No staff member called Aji Jabang', $out);
    }

    #[Test]
    public function a_class_with_pupils_is_not_removed(): void
    {
        Enrollment::factory()->create(['offering_id' => $this->classA->id]);
        $s = $this->export();
        $s['classes'] = [];

        [$code, $out] = $this->preview($s);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Grade 1 - A has 1 pupil, so it stays.', $out);
    }

    #[Test]
    public function a_subject_with_marks_is_not_removed(): void
    {
        Assessment::factory()->create(['subject_id' => Subject::where('name', 'English')->value('id'), 'offering_id' => $this->classA->id]);
        $s = $this->export();
        $s['subjects'] = array_values(array_filter($s['subjects'], fn ($x) => $x['name'] !== 'English'));

        [$code, $out] = $this->preview($s);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Subject English has marks, so it stays.', $out);
    }

    #[Test]
    public function a_grade_with_classes_is_not_removed_and_an_empty_one_is(): void
    {
        $s = $this->export();
        $s['grades'] = [['name' => 'Grade 1']];
        $this->assertSame(0, $this->apply($s));
        $this->assertSame(['Grade 1'], Grade::pluck('name')->all());

        $s['grades'] = [];
        [$code, $out] = $this->preview($s);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Grade 1 has classes', $out);
    }

    #[Test]
    public function a_class_is_renamed_with_was_and_keeps_its_pupils(): void
    {
        Enrollment::factory()->create(['offering_id' => $this->classA->id]);
        $s = $this->export();
        $s['classes'][0]['was'] = 'A';
        $s['classes'][0]['name'] = 'Blue';

        [, $out] = $this->preview($s);
        $this->assertStringContainsString('Rename class Grade 1 A to Grade 1 - Blue', $out);
        $this->assertSame(0, $this->apply($s));
        $this->assertSame('Blue', $this->classA->refresh()->name);
        $this->assertSame(1, $this->classA->enrollments()->count());
    }

    #[Test]
    public function unknown_names_and_a_stale_digest_are_refused(): void
    {
        $s = $this->export();
        $s['classes'][0]['teachers'] = [['name' => 'Nobody Here']];
        [$code, $out] = $this->preview($s);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('No staff member called Nobody Here', $out);

        $s = $this->export();
        $s['terms'] = [$s['terms'][0]];
        [$code, $out] = $this->preview($s);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('not which terms there are', $out);

        $s = $this->export();
        $s['periods'][0]['start'] = '07:45';
        [, $out] = $this->preview($s);
        preg_match('/^digest: (\S+)/m', $out, $m);
        Period::query()->update(['end_time' => '08:50']);
        $this->assertSame(1, Artisan::call('kubo:structure', ['file' => $this->file, '--apply' => true, '--digest' => $m[1]]));
        $this->assertStringContainsString('Preview again', Artisan::output());
        $this->assertSame('08:00', substr(Period::first()->start_time, 0, 5));
    }

    #[Test]
    public function a_section_left_out_stays_as_it_is(): void
    {
        $this->assertSame(0, $this->apply(['modules' => ['health' => true]]));
        $this->assertSame(1, Offering::count());
        $this->assertSame(2, Grade::count());
    }
}
