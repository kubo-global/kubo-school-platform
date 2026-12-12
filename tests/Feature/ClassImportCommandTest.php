<?php

namespace Tests\Feature;

use App\Models\Enrollment;
use App\Models\Grade;
use App\Models\Offering;
use App\Models\OperationReceipt;
use App\Models\School;
use App\Models\Student;
use App\Operations\ClassImport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class ClassImportCommandTest extends TestCase
{
    use RefreshDatabase;

    private Offering $offering;

    private string $file;

    public function setUp(): void
    {
        parent::setUp();
        School::factory()->create();
        $this->offering = Offering::factory()->create([
            'schoolyear_id' => $this->schoolyear->id,
            'grade_id' => Grade::factory()->create(['name' => 'Grade 1'])->id,
            'name' => 'A',
        ]);
        $this->file = tempnam(sys_get_temp_dir(), 'class');
        file_put_contents($this->file, "first name,last name,gender,birth date\nSait,Camara,m,2020-03-01\nOumie,Gaye,f,2020-05-17\nBakary,Jaw,m,\n");
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        parent::tearDown();
    }

    private function args(array $extra = []): array
    {
        return ['file' => $this->file, '--grade' => 'Grade 1', '--class' => 'A'] + $extra;
    }

    private function digest(): string
    {
        return ClassImport::preview(file_get_contents($this->file), $this->offering)['digest'];
    }

    public function test_preview_shows_counts_but_no_names_and_writes_nothing(): void
    {
        $before = Student::count();
        Artisan::call('kubo:import', $this->args());
        $out = Artisan::output();

        $this->assertStringContainsString('Grade 1 A: 3 to add (2 boys, 1 girls), 0 already in the class, 0 errors', $out);
        foreach (['Sait', 'Camara', 'Oumie', 'Gaye', 'Bakary', 'Jaw'] as $name) {
            $this->assertStringNotContainsString($name, $out);
        }
        $this->assertSame($before, Student::count());
    }

    public function test_apply_imports_and_leaves_a_receipt_without_names(): void
    {
        $this->artisan('kubo:import', $this->args(['--apply' => true, '--digest' => $this->digest(), '--by' => 'tester']))
            ->expectsOutputToContain('Imported 3 pupils into Grade 1 A.')
            ->assertSuccessful();

        $this->assertSame(3, Enrollment::where('offering_id', $this->offering->id)->count());
        $receipt = OperationReceipt::sole();
        $this->assertSame('class.import', $receipt->operation);
        $this->assertSame('tester', $receipt->actor);
        $this->assertStringNotContainsString('Camara', json_encode($receipt->effect));
    }

    public function test_a_second_run_skips_the_pupils_already_in_the_class(): void
    {
        $this->artisan('kubo:import', $this->args(['--apply' => true, '--digest' => $this->digest()]))->assertSuccessful();

        $this->artisan('kubo:import', $this->args())
            ->expectsOutputToContain('0 to add (0 boys, 0 girls), 3 already in the class')
            ->assertSuccessful();
    }

    public function test_a_stale_digest_is_refused(): void
    {
        $digest = $this->digest();
        file_put_contents($this->file, "Sait,Camara,m\n", FILE_APPEND);

        $this->artisan('kubo:import', $this->args(['--apply' => true, '--digest' => $digest]))
            ->expectsOutputToContain('Preview again')
            ->assertFailed();
        $this->assertSame(0, Enrollment::where('offering_id', $this->offering->id)->count());
    }

    public function test_errors_name_the_line_and_block_the_import(): void
    {
        file_put_contents($this->file, "Sait,Camara,x\nOumie,,f\n");

        $this->artisan('kubo:import', $this->args())
            ->expectsOutputToContain('line 1: gender must be m or f')
            ->expectsOutputToContain('line 2: first and last name are both required')
            ->assertFailed();
        $this->artisan('kubo:import', $this->args(['--apply' => true, '--digest' => $this->digest()]))
            ->expectsOutputToContain('nothing was imported')
            ->assertFailed();
        $this->assertSame(0, Enrollment::count());
    }

    public function test_an_unknown_class_lists_the_classes(): void
    {
        $this->artisan('kubo:import', ['file' => $this->file, '--grade' => 'Grade 1', '--class' => 'Z'])
            ->expectsOutputToContain('Classes: Grade 1 A')
            ->assertFailed();
    }

    public function test_without_a_file_it_lists_the_classes_with_counts(): void
    {
        $this->artisan('kubo:import')->expectsOutputToContain('Grade 1 A')->assertSuccessful();
    }
}
