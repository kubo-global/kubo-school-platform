<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * `kubo clients` draws a school's computer lab from its room file, with every
 * client (a KUBO X on a monitor) in its place. Until the clients check in with
 * the server, --demo makes them up. These run tools/kubo/kubo itself, as a laptop
 * would, with no school list and no server.
 */
class KuboClientsTest extends TestCase
{
    private string $home;

    protected function setUp(): void
    {
        parent::setUp();
        $this->home = sys_get_temp_dir().'/kubo-clients-'.bin2hex(random_bytes(4));
        mkdir($this->home.'/.config/kubo/rooms', 0700, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->home));
        parent::tearDown();
    }

    /** @return array{0: int, 1: string, 2: string} the exit code, stdout and stderr */
    private function kubo(string ...$args): array
    {
        $env = ['HOME' => $this->home, 'PATH' => getenv('PATH') ?: '/usr/bin:/bin', 'KUBO_SCHOOLS' => '', 'LANG' => 'C.UTF-8'];
        $process = proc_open(
            array_merge(['bash', __DIR__.'/../../tools/kubo/kubo'], $args),
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes, null, $env,
        );
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $out, $err];
    }

    #[Test]
    public function every_room_file_has_its_clients_numbered_from_one(): void
    {
        $expected = ['hilltop' => 51, 'lakeside' => 25, 'riverside' => 26];
        $rooms = array_map(fn ($f) => basename($f, '.room'), glob(__DIR__.'/../../tools/kubo/rooms/*.room'));
        sort($rooms);
        $this->assertSame(array_keys($expected), $rooms);

        foreach ($expected as $school => $count) {
            [$exit, $out] = $this->kubo('clients', $school, '--demo', '--json');
            $this->assertSame(0, $exit, $school);
            $answer = json_decode($out, true);
            $this->assertTrue($answer['demo']);
            $this->assertSame($count, $answer['counts']['clients'], $school);
            $this->assertSame(range(1, $count), array_column($answer['clients'], 'number'), $school);
            $counts = $answer['counts'];
            $this->assertSame($count, $counts['on'] + $counts['off'] + $counts['trouble'] + $counts['never'], $school);
        }
    }

    #[Test]
    public function tables_that_stand_together_share_a_border_in_every_turn(): void
    {
        // At Riverside the table of 1 stands against the table of 6.
        [$exit, $out] = $this->kubo('clients', 'riverside', '--demo');
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('Riverside, computer lab, seen from the back', $out);
        $this->assertStringContainsString('┼───────┤', $out);

        [, $left] = $this->kubo('clients', 'riverside', '--demo', '--turn', 'left');
        $this->assertStringContainsString('turned left, the screen on the left', $left);
        $this->assertStringContainsString('└───────┼───────┤', $left);

        [, $around] = $this->kubo('clients', 'riverside', '--demo', '--turn', 'around');
        $this->assertStringContainsString('├───────┼', $around);
    }

    #[Test]
    public function a_room_file_that_does_not_read_names_its_line(): void
    {
        file_put_contents($this->home.'/.config/kubo/rooms/lab.room', "name A lab\n\n1 2\n\n3 x\n");
        [$exit, , $err] = $this->kubo('clients', 'lab', '--demo');
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('line 5: x is not a client number', $err);

        file_put_contents($this->home.'/.config/kubo/rooms/lab.room', "1 2\n2\n");
        [$exit, , $err] = $this->kubo('clients', 'lab', '--demo');
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('client 2 is in the room twice', $err);
    }

    #[Test]
    public function an_action_previews_with_a_digest_and_made_up_clients_get_nothing(): void
    {
        [$exit, $out] = $this->kubo('clients', 'lakeside', 'do', 'restart', '--demo', '--json');
        $this->assertSame(3, $exit);
        $preview = json_decode($out, true);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $preview['digest']);
        $this->assertStringContainsString('--demo --apply '.$preview['digest'], $preview['next']);
        $this->assertStringContainsString('Restart at Lakeside, computer lab, every client', $preview['preview'][0]);

        [$exit, $out] = $this->kubo('clients', 'lakeside', 'do', 'restart', '--demo', '--json', '--apply', $preview['digest']);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('nothing was sent', json_decode($out, true)['error']);

        [$exit] = $this->kubo('clients', 'lakeside', 'do', 'restart', '--demo', '--json', '--apply', str_repeat('0', 64));
        $this->assertSame(1, $exit);
    }

    #[Test]
    public function only_the_fixed_actions_are_sent(): void
    {
        $this->assertSame(2, $this->kubo('clients', 'lakeside', 'do', 'rm', '--demo')[0]);
        $this->assertSame(2, $this->kubo('clients', 'lakeside', 'do', 'homepage', 'kubo.local', '--demo')[0]);
        $this->assertSame(2, $this->kubo('clients', 'lakeside', 'do', 'message', str_repeat('x', 201), '--demo')[0]);
        $this->assertSame(2, $this->kubo('clients', 'lakeside', 'do', 'restart', 'now', '--demo')[0]);
    }

    #[Test]
    public function one_client_by_its_number(): void
    {
        [$exit, $out] = $this->kubo('client', 'riverside', '6', '--demo', '--json');
        $this->assertSame(0, $exit);
        $this->assertSame(6, json_decode($out, true)['client']['number']);

        [$exit, , $err] = $this->kubo('client', 'riverside', '27', '--demo');
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('there is no client 27 in Riverside, computer lab', $err);
    }

    #[Test]
    public function without_demo_the_clients_come_from_the_server(): void
    {
        [$exit, , $err] = $this->kubo('clients', 'riverside');
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('no school list', $err);
    }
}
