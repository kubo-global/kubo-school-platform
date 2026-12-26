<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Server;
use App\Support\ServerStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * What a school can read out over the phone. It is opened when something is
 * wrong, so whatever fails, the page itself has to show.
 */
class ServerStatusTest extends TestCase
{
    use RefreshDatabase;

    public function setUp(): void
    {
        parent::setUp();
        Server::fake('example-server');
        ServerStatus::fakeFreeBytes(20 * 1024 ** 3);
        config(['kubo-kolibri.kolibri_url' => 'http://kolibri.test', 'kubo-kolibri.kolibri_password' => 'kolibri-secret', 'app.demo' => false]);
        Http::fake(['kolibri.test/*' => Http::response(['kolibri_version' => '0.19.5'])]);
        Process::fake(['*' => Process::result('abc1234 2026-12-26')]);
    }

    protected function tearDown(): void
    {
        Server::fake(null);
        ServerStatus::fakeFreeBytes(null);
        parent::tearDown();
    }

    private function headmaster(): User
    {
        $user = User::factory()->create();
        $user->assignRole('headmaster');

        return $user;
    }

    #[Test]
    public function the_headmaster_reads_out_what_helps_and_nothing_secret(): void
    {
        config(['database.connections.mysql.password' => 'db-secret']);

        $this->actingAs($this->headmaster())->get(route('backup.index'))->assertOk()
            ->assertSeeInOrder(['example-server', 'abc1234 of 26 December 2026', 'Free space', '20.0 GB', 'working, version 0.19.5'])
            ->assertDontSee('secret')->assertDontSee('kolibri.test')->assertDontSee('almost full');
    }

    #[Test]
    public function the_page_shows_when_everything_else_fails(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('down'));
        Process::fake(['*' => Process::result(errorOutput: 'not a git repository', exitCode: 128)]);

        $this->actingAs($this->headmaster())->get(route('backup.index'))->assertOk()
            ->assertSeeInOrder(['KUBO version', 'unknown', 'Kolibri', 'does not answer']);
    }

    #[Test]
    public function an_almost_full_server_is_said_on_the_dashboard_too(): void
    {
        $headmaster = $this->headmaster();
        $this->actingAs($headmaster)->get('/dashboard')->assertOk()->assertDontSee('almost full');

        ServerStatus::fakeFreeBytes(1024 ** 3);
        $this->get('/dashboard')->assertSee('The server is almost full');
        $this->get(route('backup.index'))->assertSee('1.0 GB, almost full');
    }

    #[Test]
    public function teachers_do_not_see_it_and_the_public_demo_hides_the_server_name(): void
    {
        $teacher = User::factory()->create();
        $teacher->assignRole('teacher');
        $this->actingAs($teacher)->get(route('backup.index'))->assertForbidden();

        config(['app.demo' => true, 'kubo-kolibri.kolibri_password' => '']);
        $this->assertContains('not used here', array_column(ServerStatus::lines(), 'value'));
        $this->assertNotContains('Server', array_column(ServerStatus::lines(), 'label'));
    }

    #[Test]
    public function the_log_is_a_file_a_day_with_an_end_also_with_an_older_env(): void
    {
        $this->assertSame(['daily'], config('logging.channels.stack.channels'));
        $this->assertSame(14, (int) config('logging.channels.daily.max_files'));
    }
}
