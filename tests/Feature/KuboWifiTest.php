<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * `kubo wifi <school>`: the stand-in for ssh runs the server's part for real, with
 * stand-ins for systemctl and sudo. The network names and passwords are invented.
 */
class KuboWifiTest extends TestCase
{
    private string $home;

    protected function setUp(): void
    {
        $this->home = sys_get_temp_dir().'/kubo-wifi-'.bin2hex(random_bytes(6));
        mkdir($this->home.'/bin', 0700, true);
        mkdir($this->home.'/app');
        file_put_contents($this->home.'/schools', "one kubo@one.example {$this->home}/app\n");
        $this->standIn('ssh', 'case "$*" in *" true") exit 0 ;; esac; all="$*"; exec bash -c "${all#*kubo@one.example }"');
        $this->standIn('systemctl', '[ -f "$HOME/hostapd.conf" ]');
        // sudo -n sh -c "cat /etc/hostapd/*.conf"
        $this->standIn('sudo', '[ "$1" = -n ] && [ ! -f "$HOME/asks" ] || exit 1; echo "$4" >"$HOME/ran"; cat "$HOME/hostapd.conf"');
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->home));
    }

    private function standIn(string $name, string $script): void
    {
        file_put_contents("{$this->home}/bin/{$name}", "#!/bin/bash\n{$script}\n");
        chmod("{$this->home}/bin/{$name}", 0700);
    }

    #[Test]
    public function it_shows_the_name_and_password_the_server_uses(): void
    {
        file_put_contents($this->home.'/hostapd.conf', "interface=wlan0\n#ssid=old\nssid=Example School\nwpa=2\nwpa_passphrase=in=vented \$1 \"x\"\n");
        [$code, $out] = $this->kubo('wifi', 'one');

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString("network:   Example School\npassword:  in=vented \$1 \"x\"\n", $out);
        $this->assertStringNotContainsString('old', $out);
        $this->assertSame("cat /etc/hostapd/*.conf\n", file_get_contents($this->home.'/ran'));
    }

    #[Test]
    public function an_agent_gets_no_password(): void
    {
        file_put_contents($this->home.'/hostapd.conf', "ssid=Example\nwpa_passphrase=invented-pass\n");
        [$code, $out] = $this->kubo('wifi', 'one', '--json');

        $this->assertSame(2, $code);
        $this->assertStringNotContainsString('invented-pass', $out);
        $this->assertStringContainsString('for a person', json_decode($out, true)['error']);
        $this->assertFileDoesNotExist($this->home.'/ran');
    }

    #[Test]
    public function it_says_why_there_is_no_password(): void
    {
        [$code, $out] = $this->kubo('wifi', 'one');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('does not make a Wi-Fi itself', $out);

        file_put_contents($this->home.'/hostapd.conf', "ssid=Example\n");
        $this->assertStringContainsString('none, the network is open', $this->kubo('wifi', 'one')[1]);
        file_put_contents($this->home.'/hostapd.conf', "ssid=Example\nwpa_psk=0123abcd\n");
        $out = $this->kubo('wifi', 'one')[1];
        $this->assertStringContainsString('kept in another form', $out);
        $this->assertStringNotContainsString('0123abcd', $out);

        touch($this->home.'/asks');
        [$code, $out] = $this->kubo('wifi', 'one');
        $this->assertSame(4, $code);
        $this->assertStringContainsString('without a sudo password', $out);
        $this->assertStringContainsString('kubo ssh one', $out);
    }

    /** @return array{int, string} the exit code, and what was said on both outputs */
    private function kubo(string ...$args): array
    {
        $process = proc_open(
            [getenv('KUBO_TEST_BASH') ?: 'bash', __DIR__.'/../../tools/kubo/kubo', ...$args],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes, null, ['HOME' => $this->home, 'PATH' => $this->home.'/bin:'.(getenv('PATH') ?: '/usr/bin:/bin'), 'KUBO_SCHOOLS' => $this->home.'/schools', 'KUBO_TRIES' => '1'],
        );
        $out = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);

        return [proc_close($process), $out];
    }
}
