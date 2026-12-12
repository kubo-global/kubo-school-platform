<?php

namespace Tests\Feature;

use App\Models\OperationReceipt;
use App\Models\User;
use App\Operations\ClassTeachers;
use App\Operations\SchoolInstall;
use App\Operations\SchoolReadiness;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ClassTeachersCommandTest extends TestCase
{
    use RefreshDatabase;

    private string $file;

    public function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-10-01');
        DB::table('model_has_roles')->delete();
        $spec = [
            'school' => ['name' => 'Example Lower Basic School', 'country' => 'GM'],
            'year' => ['name' => '2026-2027', 'start' => '2026-09-14', 'end' => '2027-07-16'],
            'classes' => ['Grade 1' => 3],
            'subjects' => ['English language'],
            'admin' => ['first_name' => 'KUBO', 'last_name' => 'Admin'],
        ];
        SchoolInstall::apply($spec, SchoolInstall::preview($spec)['digest']);
        $this->file = tempnam(sys_get_temp_dir(), 'teachers');
        $this->write("grade,class,first name,last name\nGrade 1,A,Awa,Teacherone\nGrade 1,B,Lamin,Teachertwo\n");
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function write(string $csv): void
    {
        file_put_contents($this->file, $csv);
    }

    private function digest(): string
    {
        return ClassTeachers::preview(file_get_contents($this->file))['digest'];
    }

    private function principalOf(string $class): ?User
    {
        $id = DB::table('teacher_offering')->join('offerings', 'offerings.id', '=', 'teacher_offering.offering_id')
            ->where('offerings.name', $class)->where('principal', true)->value('user_id');

        return $id ? User::find($id) : null;
    }

    public function test_preview_shows_what_happens_and_writes_nothing(): void
    {
        $this->artisan('kubo:teachers', ['file' => $this->file])
            ->expectsOutputToContain('Awa Teacherone')
            ->expectsOutputToContain('new account, class teacher')
            ->assertSuccessful();

        $this->assertNull(User::where('last_name', 'Teacherone')->first());
        $this->assertNull($this->principalOf('A'));
    }

    public function test_apply_makes_accounts_without_a_way_in_and_class_teachers(): void
    {
        Artisan::call('kubo:teachers', ['file' => $this->file, '--apply' => true, '--digest' => $this->digest(), '--by' => 'tester']);
        $out = Artisan::output();

        $this->assertStringContainsString('Class teachers set.', $out);
        $this->assertStringContainsString('2 new accounts, without a PIN yet.', $out);
        $awa = User::where('last_name', 'Teacherone')->sole();
        $this->assertTrue($awa->sign_in_pending);
        $this->assertTrue($awa->uses_pin);
        $this->assertTrue($awa->hasRole('teacher'));
        $this->assertSame($awa->id, $this->principalOf('A')->id);
        $this->assertSame('Teachertwo', $this->principalOf('B')->last_name);
        $this->assertSame('tester', OperationReceipt::where('operation', 'class.teachers')->sole()->actor);

        $readiness = collect(SchoolReadiness::check())->keyBy('key');
        $this->assertSame('1 of 3 classes have no class teacher: Grade 1 C.', $readiness['class-teachers']['says']);
        $this->assertTrue($readiness['teachers']['ok']);
        $this->assertSame('2 staff accounts cannot sign in yet: no PIN chosen.', $readiness['sign-in']['says']);
    }

    public function test_an_existing_account_is_reused_and_one_teacher_can_lead_two_classes(): void
    {
        $existing = User::factory()->create(['first_name' => 'Awa', 'last_name' => 'Teacherone', 'archived' => false]);
        $existing->assignRole('teacher');
        $this->write("Grade 1,A,Awa,Teacherone\nGrade 1,B,Fatou,New\nGrade 1,C,Fatou,New\n");

        Artisan::call('kubo:teachers', ['file' => $this->file, '--apply' => true, '--digest' => $this->digest()]);
        $out = Artisan::output();

        $this->assertSame(1, User::where('last_name', 'Teacherone')->count());
        $this->assertSame($existing->id, $this->principalOf('A')->id);
        $this->assertSame(1, User::where('last_name', 'New')->count());
        $this->assertSame($this->principalOf('B')->id, $this->principalOf('C')->id);
        $this->assertStringContainsString('1 new account, without a PIN yet.', $out);
    }

    public function test_a_class_with_a_class_teacher_is_left_as_it_is(): void
    {
        $this->write("Grade 1,A,Awa,Teacherone\n");
        Artisan::call('kubo:teachers', ['file' => $this->file, '--apply' => true, '--digest' => $this->digest()]);
        $this->write("Grade 1,A,Someone,Else\n");

        $this->artisan('kubo:teachers', ['file' => $this->file])
            ->expectsOutputToContain('left as it is, the class already has a class teacher')
            ->assertSuccessful();
        Artisan::call('kubo:teachers', ['file' => $this->file, '--apply' => true, '--digest' => $this->digest()]);

        $this->assertSame('Teacherone', $this->principalOf('A')->last_name);
        $this->assertNull(User::where('last_name', 'Else')->first());
    }

    public function test_errors_name_the_line_and_change_nothing(): void
    {
        $this->write("Grade 1,Z,Awa,Teacherone\nGrade 1,A,Lamin,\nGrade 1,B,X,Y\nGrade 1,B,P,Q\n");

        $this->artisan('kubo:teachers', ['file' => $this->file])
            ->expectsOutputToContain('line 1: no class "Grade 1 Z" in 2026-2027')
            ->expectsOutputToContain('line 2: first and last name are both required')
            ->expectsOutputToContain('line 4: this class appears twice (line 3)')
            ->assertFailed();
        $this->artisan('kubo:teachers', ['file' => $this->file, '--apply' => true, '--digest' => $this->digest()])
            ->expectsOutputToContain('nothing was changed')
            ->assertFailed();
        $this->assertSame(0, DB::table('teacher_offering')->count());
    }

    public function test_a_stale_digest_is_refused(): void
    {
        $digest = $this->digest();
        $this->write("Grade 1,C,Isatou,Late\n");

        $this->artisan('kubo:teachers', ['file' => $this->file, '--apply' => true, '--digest' => $digest])
            ->expectsOutputToContain('Preview again')
            ->assertFailed();
    }
}
