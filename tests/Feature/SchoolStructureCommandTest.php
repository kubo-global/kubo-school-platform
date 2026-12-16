<?php

namespace Tests\Feature;

use App\Models\Assessment;
use App\Models\AssessmentType;
use App\Models\Enrollment;
use App\Models\Grade;
use App\Models\GradingScale;
use App\Models\Lesson;
use App\Models\Offering;
use App\Models\OperationReceipt;
use App\Models\Period;
use App\Models\School;
use App\Models\SchoolConfig;
use App\Models\Schoolyear;
use App\Models\StaffProfile;
use App\Models\StaffStatus;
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

    /** The grade key, the assessment weights and the staff statuses, as a school has them. */
    private function grading(): array
    {
        $school = School::first();
        foreach ([['A', 80, 100, 'Excellent', null], ['B', 60, 79.99, null, null], ['C', 0, 59.99, 'Work harder', null], ['P', 50, 100, null, [1, 3]]] as $i => [$label, $min, $max, $remark, $grades]) {
            GradingScale::create(['school_id' => $school->id, 'label' => $label, 'min_score' => $min, 'max_score' => $max, 'remark' => $remark,
                'grade_min' => $grades[0] ?? null, 'grade_max' => $grades[1] ?? null, 'display_order' => $i + 1]);
        }
        GradingScale::create(['school_id' => $school->id, 'purpose' => 'nat', 'label' => 'Pass', 'min_score' => 50, 'max_score' => 100]);
        AssessmentType::create(['school_id' => $school->id, 'name' => 'Continuous assessment', 'weight' => 0.4, 'display_order' => 1]);
        AssessmentType::create(['school_id' => $school->id, 'name' => 'Exam', 'weight' => 0.6, 'default_max_score' => 100, 'display_order' => 2]);
        $contract = StaffStatus::create(['school_id' => $school->id, 'label' => 'Contract', 'description' => 'On a yearly contract', 'display_order' => 1]);
        StaffStatus::create(['school_id' => $school->id, 'label' => 'Volunteer', 'display_order' => 2]);
        StaffProfile::create(['user_id' => $this->aji->id, 'staff_status_id' => $contract->id]);

        return ['contract' => $contract];
    }

    #[Test]
    public function grade_bands_weights_and_staff_statuses_export_and_read_back(): void
    {
        $this->grading();
        $file = $this->export();

        $this->assertSame([
            ['label' => 'A', 'min' => 80, 'max' => 100, 'remark' => 'Excellent', 'grades' => null],
            ['label' => 'B', 'min' => 60, 'max' => 79.99, 'remark' => null, 'grades' => null],
            ['label' => 'C', 'min' => 0, 'max' => 59.99, 'remark' => 'Work harder', 'grades' => null],
            ['label' => 'P', 'min' => 50, 'max' => 100, 'remark' => null, 'grades' => [1, 3]],
        ], $file['grade_bands'], 'the NAT band is not part of the grade key');
        $this->assertSame([['name' => 'Continuous assessment', 'weight' => 40, 'max_score' => null], ['name' => 'Exam', 'weight' => 60, 'max_score' => 100]], $file['assessment_types']);
        $this->assertSame([['label' => 'Contract', 'description' => 'On a yearly contract'], ['label' => 'Volunteer', 'description' => null]], $file['staff_statuses']);

        [$code, $out] = $this->preview($file);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('applying changes nothing', $out);
    }

    #[Test]
    public function grade_bands_weights_and_staff_statuses_change_with_a_receipt(): void
    {
        ['contract' => $contract] = $this->grading();
        $file = ['grade_bands' => [
            ['label' => 'A', 'min' => 75, 'max' => 100, 'remark' => 'Excellent', 'grades' => null],
            ['label' => 'B', 'min' => 50, 'max' => 74.99, 'remark' => 'Good', 'grades' => null],
            ['label' => 'F', 'min' => 0, 'max' => 49.99, 'remark' => null, 'grades' => null],
            ['label' => 'P', 'min' => 50, 'max' => 100, 'remark' => null, 'grades' => [1, 3]],
        ], 'assessment_types' => [
            ['name' => 'Exam', 'weight' => 70, 'max_score' => 50],
            ['name' => 'Continuous assessment', 'weight' => 30, 'max_score' => null],
        ], 'staff_statuses' => [
            ['label' => 'Temporary', 'was' => 'Contract', 'description' => null],
            ['label' => 'Permanent', 'description' => 'Appointed by the ministry'],
        ]];

        [, $out] = $this->preview($file);
        $this->assertStringContainsString('Grade band A for every grade: 80 to 100, Excellent becomes 75 to 100, Excellent', $out);
        $this->assertStringContainsString('Add grade band F for every grade: 0 to 49.99', $out);
        $this->assertStringContainsString('Remove grade band C for every grade: 0 to 59.99, Work harder', $out);
        $this->assertStringContainsString('Exam: weight 60% becomes 70%', $out);
        $this->assertStringContainsString('Exam: highest mark 100 becomes 50', $out);
        $this->assertStringContainsString('The assessment types in a new order: Exam, Continuous assessment', $out);
        $this->assertStringContainsString('Rename staff status Contract to Temporary', $out);
        $this->assertStringContainsString('Remove staff status Volunteer', $out);
        $this->assertStringContainsString('Add staff status Permanent: Appointed by the ministry', $out);

        $this->assertSame(0, $this->apply($file));
        $school = School::first();
        $this->assertSame('B', GradingScale::resolve($school, 60.0)->label);
        $this->assertSame('F', GradingScale::resolve($school, 40.0)->label);
        $this->assertSame('P', GradingScale::resolve($school, 60.0, 2)->label);
        $this->assertSame(1, GradingScale::where('purpose', 'nat')->count(), 'the NAT band stays');
        $this->assertEqualsWithDelta(0.7, (float) AssessmentType::where('name', 'Exam')->value('weight'), 0.0001);
        $this->assertSame($contract->id, StaffProfile::where('user_id', $this->aji->id)->value('staff_status_id'), 'a rename keeps the staff on it');
        $this->assertSame('Temporary', $contract->fresh()->label);
        $this->assertSame(['Temporary', 'Permanent'], StaffStatus::orderBy('display_order')->pluck('label')->all());
        $this->assertSame(1, OperationReceipt::where('operation', 'school.structure')->count());

        $again = $this->export();
        $this->assertSame($file['assessment_types'], $again['assessment_types']);
        [, $out] = $this->preview($again);
        $this->assertStringContainsString('applying changes nothing', $out);
    }

    #[Test]
    public function overlapping_bands_and_weights_that_miss_100_are_refused(): void
    {
        $this->grading();
        $bands = $this->export()['grade_bands'];

        $overlap = $bands;
        $overlap[1]['max'] = 85;
        [$code, $out] = $this->preview(['grade_bands' => $overlap]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Grade bands A (80-100) and B (60-85) overlap for every grade', $out);

        $ranges = $bands;
        $ranges[] = ['label' => 'Q', 'min' => 0, 'max' => 49, 'remark' => null, 'grades' => [3, 6]];
        $this->assertStringContainsString('Grades 1-3 and 3-6 overlap', $this->preview(['grade_bands' => $ranges])[1]);

        $this->assertStringContainsString('add up to 90%', $this->preview(['assessment_types' => [
            ['name' => 'Exam', 'weight' => 50, 'max_score' => 100], ['name' => 'Continuous assessment', 'weight' => 40, 'max_score' => null]]])[1]);
        $this->assertStringContainsString('not which types there are', $this->preview(['assessment_types' => [
            ['name' => 'Exam', 'weight' => 100, 'max_score' => 100]]])[1]);
        $this->assertStringContainsString('no staff status Retired to rename', $this->preview(['staff_statuses' => [['label' => 'Gone', 'was' => 'Retired']]])[1]);
        $this->assertSame(4, GradingScale::whereNull('purpose')->count());
    }

    /** Periods 1 and 2, a break, period 3; Aji on Grade 1 A, which has Mathematics. */
    private function week(): void
    {
        $school = School::first();
        Period::create(['school_id' => $school->id, 'label' => 'Period 2', 'start_time' => '08:40', 'end_time' => '09:20', 'display_order' => 2]);
        Period::create(['school_id' => $school->id, 'label' => 'Break', 'start_time' => '09:20', 'end_time' => '09:40', 'is_break' => true, 'display_order' => 3]);
        Period::create(['school_id' => $school->id, 'label' => 'Period 3', 'start_time' => '09:40', 'end_time' => '10:20', 'display_order' => 4]);
        DB::table('teacher_offering')->insert(['user_id' => $this->aji->id, 'offering_id' => $this->classA->id, 'principal' => true]);
    }

    #[Test]
    public function the_timetable_and_expected_hours_are_set_and_changed_with_a_receipt(): void
    {
        $this->week();
        $file = $this->export();
        $this->assertSame(['Grade 1 A' => []], $file['timetable']);
        $this->assertSame(['Monday' => null, 'Tuesday' => null, 'Wednesday' => null, 'Thursday' => null, 'Friday' => null], $file['expected_hours']);

        $set = ['timetable' => ['Grade 1 A' => [
            ['day' => 'Tue', 'period' => 'Period 3', 'subject' => 'mathematics'],
            ['day' => 'Monday', 'period' => 'Period 1', 'subject' => 'Mathematics', 'teacher' => 'Aji Jabang', 'length' => 2],
        ]], 'expected_hours' => ['Monday' => 6, 'Fri' => 4.5]];
        [, $out] = $this->preview($set);
        $this->assertStringContainsString('Timetable of Grade 1 A: 2 lessons a week', $out);
        $this->assertStringContainsString('Expected teaching hours on Monday: from the timetable becomes 6 hours', $out);
        $this->assertStringContainsString('Expected teaching hours on Friday: from the timetable becomes 4.5 hours', $out);
        $this->assertSame(0, $this->apply($set));

        $this->assertSame(2, Lesson::where('offering_id', $this->classA->id)->count());
        $double = Lesson::where(['offering_id' => $this->classA->id, 'day' => 1])->firstOrFail();
        $this->assertSame([2, $this->aji->id], [$double->length, $double->teacher_id]);
        $this->assertSame(['1' => 6, '5' => 4.5], json_decode(School::first()->config(SchoolConfig::EXPECTED_INSTRUCTIONAL_HOURS), true));

        $file = $this->export();
        $this->assertSame([
            ['day' => 'Monday', 'period' => 'Period 1', 'subject' => 'Mathematics', 'teacher' => 'Aji Jabang', 'length' => 2],
            ['day' => 'Tuesday', 'period' => 'Period 3', 'subject' => 'Mathematics', 'teacher' => null, 'length' => 1],
        ], $file['timetable']['Grade 1 A']);
        $this->assertStringContainsString('applying changes nothing', $this->preview($file)[1]);

        $file['timetable']['Grade 1 A'][0]['length'] = 1;
        unset($file['timetable']['Grade 1 A'][1]);
        $file['timetable']['Grade 1 A'] = array_values($file['timetable']['Grade 1 A']);
        $file['expected_hours']['Friday'] = null;
        [, $out] = $this->preview($file);
        $this->assertStringContainsString('Grade 1 A, Monday Period 1: Mathematics, Aji Jabang, 2 periods becomes Mathematics, Aji Jabang', $out);
        $this->assertStringContainsString('Grade 1 A, Tuesday Period 3: no lesson any more (was Mathematics)', $out);
        $this->assertStringContainsString('Expected teaching hours on Friday: 4.5 hours becomes from the timetable', $out);
        $this->assertSame(0, $this->apply($file));
        $this->assertSame(1, Lesson::where('offering_id', $this->classA->id)->count());
    }

    #[Test]
    public function a_lesson_the_screen_would_not_allow_is_refused(): void
    {
        $this->week();
        $try = fn (array $lesson) => $this->preview(['timetable' => ['Grade 1 A' => [$lesson]]])[1];

        $this->assertStringContainsString('Grade 1 A, Monday Break is a break', $try(['day' => 'Mon', 'period' => 'Break', 'subject' => 'Mathematics']));
        $this->assertStringContainsString('lasts 1 to 2 periods, up to the next break', $try(['day' => 'Mon', 'period' => 'Period 1', 'subject' => 'Mathematics', 'length' => 3]));
        $this->assertStringContainsString('"English" is not a subject of Grade 1 A', $try(['day' => 'Mon', 'period' => 'Period 1', 'subject' => 'English']));
        $this->assertStringContainsString('No school day "Saturday"', $try(['day' => 'Saturday', 'period' => 'Period 1', 'subject' => 'Mathematics']));
        $this->assertStringContainsString('overlaps another lesson in Period 2', $this->preview(['timetable' => ['Grade 1 A' => [
            ['day' => 'Mon', 'period' => 'Period 1', 'subject' => 'Mathematics', 'length' => 2],
            ['day' => 'Mon', 'period' => 'Period 2', 'subject' => 'Mathematics'],
        ]]])[1]);
        $this->assertStringContainsString('a class "Grade 9 Z" this school year does not have', $this->preview(['timetable' => ['Grade 9 Z' => []]])[1]);

        $other = User::create(['first_name' => 'Musa', 'last_name' => 'Ceesay', 'password' => bcrypt('x')]);
        $other->assignRole('teacher');
        $this->assertStringContainsString('Musa Ceesay does not teach Grade 1 A', $try(['day' => 'Mon', 'period' => 'Period 1', 'subject' => 'Mathematics', 'teacher' => 'Musa Ceesay']));
        $this->assertSame(0, Lesson::count());
    }

    #[Test]
    public function lessons_made_before_the_rules_changed_read_back_and_follow_renames_and_removals(): void
    {
        $this->week();
        $english = Subject::where('name', 'English')->firstOrFail();
        $p2 = Period::where('label', 'Period 2')->firstOrFail();
        // English is not a subject of the class (any more): the screen would not offer it now.
        Lesson::create(['offering_id' => $this->classA->id, 'period_id' => $p2->id, 'day' => 3, 'length' => 1, 'subject_id' => $english->id]);
        Enrollment::factory()->create(['offering_id' => $this->classA->id]);

        $file = $this->export();
        $this->assertStringContainsString('applying changes nothing', $this->preview($file)[1]);

        $file['classes'][0]['was'] = 'A';
        $file['classes'][0]['name'] = 'Blue';
        [, $out] = $this->preview($file);
        $this->assertStringContainsString('Rename class Grade 1 A to Grade 1 - Blue', $out);
        $this->assertStringNotContainsString('Timetable of', $out);
        $this->assertSame(0, $this->apply($file));
        $this->assertSame(1, Lesson::where('offering_id', $this->classA->id)->count());

        $file = $this->export();
        $file['periods'] = array_values(array_filter($file['periods'], fn ($p) => $p['label'] !== 'Period 2'));
        [, $out] = $this->preview($file);
        $this->assertStringContainsString('Remove period Period 2 and its 1 timetable lessons', $out);
        $this->assertSame(0, $this->apply($file));
        $this->assertSame(0, Lesson::count());
    }
}
