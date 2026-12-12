<?php

namespace Tests\Feature;

use App\Models\Offering;
use App\Models\OperationReceipt;
use App\Models\School;
use App\Models\Subject;
use App\Models\User;
use App\Operations\SchoolInstall;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SchoolInstallCommandTest extends TestCase
{
    use RefreshDatabase;

    private string $file;

    public function setUp(): void
    {
        parent::setUp();
        // The test baseline has admin-level accounts, which counts as installed.
        DB::table('model_has_roles')->delete();
        $this->file = tempnam(sys_get_temp_dir(), 'school');
        $this->write($this->spec());
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        parent::tearDown();
    }

    private function spec(array $override = []): array
    {
        return array_replace_recursive([
            'school' => ['name' => 'Example Lower Basic School', 'country' => 'GM'],
            'year' => ['name' => '2026-2027', 'start' => '2026-09-14', 'end' => '2027-07-16'],
            'classes' => ['Grade 1' => 3],
            'subjects' => ['English language', 'Mathematics', 'Integrated studies'],
            'settings' => ['report_type' => 'book'],
            'admin' => ['first_name' => 'KUBO', 'last_name' => 'Admin'],
        ], $override);
    }

    private function write(array $spec): void
    {
        file_put_contents($this->file, json_encode($spec));
    }

    private function digest(): string
    {
        return SchoolInstall::preview(json_decode(file_get_contents($this->file), true))['digest'];
    }

    public function test_preview_lists_what_will_be_created_and_writes_nothing(): void
    {
        $this->artisan('kubo:install', ['file' => $this->file])
            ->expectsOutputToContain('Classes:  Grade 1: A, B, C')
            ->expectsOutputToContain('Setting:  report_type = book')
            ->expectsOutputToContain('digest: ')
            ->assertSuccessful();

        $this->assertSame(0, School::count());
    }

    public function test_apply_sets_up_the_school_settings_and_account_with_receipts(): void
    {
        $digest = $this->digest();
        $this->artisan('kubo:install', ['file' => $this->file, '--apply' => true, '--digest' => $digest, '--by' => 'tester'])
            ->expectsOutputToContain('Sign in as KUBO Admin with password: ')
            ->assertSuccessful();

        $school = School::sole();
        $this->assertSame('Example Lower Basic School', $school->name);
        $this->assertSame(['A', 'B', 'C'], Offering::orderBy('name')->pluck('name')->all());
        $this->assertSame(3, Subject::count());
        $this->assertSame('book', $school->config('report_type'));

        $admin = User::where('first_name', 'KUBO')->where('last_name', 'Admin')->sole();
        $this->assertTrue($admin->hasRole('admin'));

        $this->assertSame(['setting.set', 'school.install'], OperationReceipt::orderBy('id')->pluck('operation')->all());
        $receipt = OperationReceipt::where('operation', 'school.install')->sole();
        $this->assertSame($digest, $receipt->digest);
        $this->assertSame('tester', $receipt->actor);
        $this->assertStringNotContainsString('password', json_encode($receipt->effect));
    }

    public function test_the_printed_password_signs_in(): void
    {
        Artisan::call('kubo:install', ['file' => $this->file, '--apply' => true, '--digest' => $this->digest()]);
        preg_match('/with password: (\S+)/', Artisan::output(), $m);

        $this->assertNotEmpty($m[1] ?? null);
        $this->assertTrue(Hash::check($m[1], User::where('first_name', 'KUBO')->sole()->password));
    }

    public function test_a_changed_file_is_refused(): void
    {
        $digest = $this->digest();
        $this->write($this->spec(['classes' => ['Grade 1' => 4]]));

        $this->artisan('kubo:install', ['file' => $this->file, '--apply' => true, '--digest' => $digest])
            ->expectsOutputToContain('Preview again')
            ->assertFailed();
        $this->assertSame(0, School::count());
    }

    public function test_an_installed_school_is_refused(): void
    {
        School::factory()->create();

        $this->artisan('kubo:install', ['file' => $this->file])
            ->expectsOutputToContain('already set up')
            ->assertFailed();
    }

    public function test_the_preview_lists_what_is_not_known_yet(): void
    {
        $this->write($this->spec(['unknown' => ['year.dates' => 'Guessed; ask the head teacher.']]));

        $this->artisan('kubo:install', ['file' => $this->file])
            ->expectsOutputToContain('Unknown:  year.dates: Guessed; ask the head teacher.')
            ->assertSuccessful();

        $this->write($this->spec(['unknown' => ['Year Dates' => 'x']]));
        $this->artisan('kubo:install', ['file' => $this->file])->assertFailed();
    }

    public function test_bad_files_are_refused(): void
    {
        $this->write($this->spec(['classes' => ['Grade 9' => 1]]));
        $this->artisan('kubo:install', ['file' => $this->file])->expectsOutputToContain('Not a grade')->assertFailed();

        $this->write($this->spec(['settings' => ['term_mark' => 'average']]));
        $this->artisan('kubo:install', ['file' => $this->file])->expectsOutputToContain('not a value of term_mark')->assertFailed();

        $this->write($this->spec(['admin' => ['password' => 'secret']]));
        $this->artisan('kubo:install', ['file' => $this->file])->expectsOutputToContain('Keep passwords out')->assertFailed();

        file_put_contents($this->file, 'not json');
        $this->artisan('kubo:install', ['file' => $this->file])->expectsOutputToContain('Cannot read')->assertFailed();
    }

    public function test_one_class_takes_the_year_as_its_name_like_the_wizard(): void
    {
        $this->write($this->spec(['classes' => ['Grade 1' => 1]]));
        $this->artisan('kubo:install', ['file' => $this->file, '--apply' => true, '--digest' => $this->digest()])->assertSuccessful();

        $this->assertSame(['2026-2027'], Offering::pluck('name')->all());
    }
}
