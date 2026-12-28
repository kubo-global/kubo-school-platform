<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * deploy.sh finishes an update or puts everything back. It runs here on a real
 * git checkout, with stand-ins for artisan, composer and the database: the
 * "database" is a text file, and a file named after a command makes it fail.
 */
class DeployScriptTest extends TestCase
{
    private string $dir;

    private string $old;

    private string $new;

    protected function setUp(): void
    {
        if (exec('command -v flock') === '') {
            $this->markTestSkipped('needs flock, which every Linux has');
        }
        $this->dir = sys_get_temp_dir().'/kubo-deploy-'.bin2hex(random_bytes(6));
        mkdir($this->dir.'/bin', 0700, true);
        mkdir($this->dir.'/origin/public/build', 0700, true);
        copy(__DIR__.'/../../deploy.sh', $this->dir.'/origin/deploy.sh');
        chmod($this->dir.'/origin/deploy.sh', 0755);
        file_put_contents($this->dir.'/origin/artisan', '');
        file_put_contents($this->dir.'/origin/.gitignore', "/vendor\n/storage\n/bootstrap\n.env\n");
        file_put_contents($this->dir.'/origin/version', 'old');
        $this->sh('git init -q -b main && git add -A && git commit -qm old', 'origin');
        $this->sh('git clone -q origin app');
        $this->old = $this->sh('git rev-parse HEAD', 'origin');
        file_put_contents($this->dir.'/origin/version', 'new');
        $this->sh('git commit -qam new', 'origin');
        $this->new = $this->sh('git rev-parse HEAD', 'origin');

        mkdir($this->dir.'/app/vendor');
        mkdir($this->dir.'/app/storage/framework', 0700, true);
        file_put_contents($this->dir.'/app/vendor/autoload.php', 'old');
        file_put_contents($this->dir.'/app/.env', "DB_CONNECTION=mysql\nDB_DATABASE=\"kubo\"\nDB_USERNAME=kubo\nDB_PASSWORD='secret'\n");
        file_put_contents($this->dir.'/database', "marks\n");
        file_put_contents($this->dir.'/counts', "people\t12\nplaces in a class\t10\nmarks\t300\npoints in all marks\t15000\n");

        $this->standIn('sudo', 'exit 0');
        $this->standIn('systemctl', 'exit 0');
        $this->standIn('composer', 'cp version vendor/autoload.php; may composer');
        $this->standIn('php', <<<'SH'
            case "$2" in
                down) touch storage/framework/down ;;
                up) rm -f storage/framework/down ;;
                migrate) echo half-a-table >>"$T/database"; [ ! -f "$T/counts.new" ] || mv "$T/counts.new" "$T/counts"; may migrate ;;
                config:cache) may caches ;;
            esac
            SH);
        $this->standIn('mysqldump', '[ "$MYSQL_PWD" = secret ] || exit 1; cat "$T/database"; may mysqldump; echo "-- Dump completed"');
        // Asked for its tables it lists them; told to drop them it does; else it takes in the copy.
        $this->standIn('mysql', <<<'SH'
            may mysql
            case "$*" in *information_schema*) echo "drop table x;"; exit ;; *"select 1"*) exit ;; *"count(*)"*) cat "$T/counts"; exit ;; esac
            in="$(cat)"
            case "$in" in *"drop table"*) : >"$T/database" ;; *) printf '%s\n' "$in" | grep -v '^--' >>"$T/database" ;; esac
            SH);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
    }

    #[Test]
    public function an_update_that_loses_or_changes_marks_goes_back(): void
    {
        $before = file_get_contents($this->dir.'/counts');
        foreach (['marks: 300 before the update, 299 after' => ["marks\t300", "marks\t299"],
            'people: 12 before the update, 11 after' => ["people\t12", "people\t11"],
            'points in all marks: 15000 before the update, 14990 after' => ["\t15000", "\t14990"]] as $says => [$from, $to]) {
            file_put_contents($this->dir.'/counts', $before);
            file_put_contents($this->dir.'/counts.new', str_replace($from, $to, $before));
            [$code, $out] = $this->deploy();
            $this->assertSame(1, $code, $out);
            $this->assertStringContainsString($says, $out);
            $this->assertStringContainsString('KUBO is as it was before the update', $out);
            $this->assertState($this->old, 'old', "marks\n", open: true);
        }
    }

    #[Test]
    public function an_update_that_only_adds_goes_live_and_says_the_marks_are_there(): void
    {
        file_put_contents($this->dir.'/counts.new', str_replace(["people\t12", "\t15000"], ["people\t13", "\t15001"], file_get_contents($this->dir.'/counts')));
        [$code, $out] = $this->deploy();
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('13 people, 300 marks, all there', $out);
    }

    #[Test]
    public function an_update_goes_live_and_leaves_nothing_behind(): void
    {
        [$code, $out] = $this->deploy();

        $this->assertSame(0, $code, $out);
        $this->assertState($this->new, 'new', "marks\nhalf-a-table\n", open: true);
        $this->assertDirectoryDoesNotExist($this->dir.'/app/storage/app/deploy');
    }

    /** @return array<string, array{string}> */
    public static function failures(): array
    {
        return ['copy of the data' => ['mysqldump'], 'packages' => ['composer'], 'migrations' => ['migrate']];
    }

    #[Test]
    #[DataProvider('failures')]
    public function a_failed_step_puts_the_code_the_packages_and_the_data_back(string $step): void
    {
        $this->makeFail($step);
        [$code, $out] = $this->deploy();

        $this->assertSame(1, $code, $out);
        $this->assertState($this->old, 'old', "marks\n", open: true);
        $this->assertDirectoryDoesNotExist($this->dir.'/app/storage/app/deploy');

        // The next try starts clean.
        $this->mend($step);
        $this->assertSame(0, $this->deploy()[0]);
        $this->assertState($this->new, 'new', "marks\nhalf-a-table\n", open: true);
    }

    #[Test]
    public function without_internet_kubo_never_closes(): void
    {
        rename($this->dir.'/origin', $this->dir.'/gone');
        $this->standIn('php', 'echo "$2" >>"$T/asked"');

        [$code, $out] = $this->deploy();
        $this->assertNotSame(0, $code);
        $this->assertMatchesRegularExpression('/Download .*failed/', $out);
        $this->assertFileDoesNotExist($this->dir.'/asked');
        $this->assertState($this->old, 'old', "marks\n", open: true);
    }

    #[Test]
    public function kubo_stays_closed_when_going_back_fails_until_it_works(): void
    {
        $this->makeFail('migrate');
        $this->makeFail('caches');
        [$code, $out] = $this->deploy();
        $this->assertSame(3, $code);
        $this->assertStringContainsString('KUBO stays closed', $out);
        $this->assertFileExists($this->dir.'/app/storage/framework/down');

        [$code] = $this->deploy('--back');
        $this->assertSame(3, $code);
        $this->assertFileExists($this->dir.'/app/storage/framework/down');

        $this->mend('caches');
        [$code, $out] = $this->deploy('--back');
        $this->assertSame(0, $code, $out);
        $this->assertState($this->old, 'old', "marks\n", open: true);
    }

    #[Test]
    public function after_a_power_cut_the_next_run_goes_back_first(): void
    {
        // Halfway the migrations everything is gone at once, deploy.sh too.
        $this->makeFail('migrate', 'touch "$T/app/.git/index.lock"; kill -9 $(ps -o pid= -g $(ps -o pgid= $$))');
        $this->deploy(setsid: true);
        $this->assertState($this->new, 'new', "marks\nhalf-a-table\n", open: false);

        // The server is on the new commit already, and still kubo does not call it up to date.
        $this->assertStringContainsString('STOPPED HALFWAY', $this->kubo('status'));
        $preview = $this->kubo('deploy');
        $this->assertStringContainsString('stopped halfway', $preview);
        $this->assertStringNotContainsString('Nothing to do', $preview);

        $this->mend('migrate');
        [$code, $out] = $this->deploy();
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('stopped halfway', $out);
        $this->assertStringNotContainsString('HALFWAY', $this->kubo('status'));
        $this->assertStringContainsString('Nothing to do', $this->kubo('deploy'));
        $this->assertState($this->new, 'new', "marks\nhalf-a-table\n", open: true);
    }

    #[Test]
    public function back_changes_nothing_when_no_update_stopped_halfway(): void
    {
        [$code, $out] = $this->deploy('--back');

        $this->assertSame(0, $code);
        $this->assertStringContainsString('Nothing was changed', $out);
        $this->assertState($this->old, 'old', "marks\n", open: true);
    }

    #[Test]
    public function only_one_deploy_runs_at_a_time(): void
    {
        mkdir($this->dir.'/app/storage/app');
        $lock = fopen($this->dir.'/app/storage/app/deploy.lock', 'w');
        flock($lock, LOCK_EX);

        [$code, $out] = $this->deploy();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('another deploy is running', $out);
        $this->assertState($this->old, 'old', "marks\n", open: true);
    }

    #[Test]
    public function kubo_deploy_brings_its_own_update_script_and_ends_in_plain_words(): void
    {
        // The school still has a script that knows nothing of going back.
        file_put_contents($this->dir.'/app/deploy.sh', "#!/bin/bash\necho the old script\n");
        $this->aBackupWorks();
        $this->standIn('curl', 'may curl; printf 200');

        $out = $this->kubo('deploy', '--yes');
        $this->assertStringNotContainsString('the old script', $out);
        $this->assertStringContainsString('300 marks, all there', $out);
        $this->assertStringContainsString('The sign-in page opens. KUBO at one is up to date and ready to use.', $out);
        $this->assertState($this->new, 'new', "marks\nhalf-a-table\n", open: true);
        $this->assertSame('', $this->sh('git status --porcelain', 'app'));
    }

    #[Test]
    public function kubo_deploy_says_so_when_it_cannot_see_the_sign_in_page(): void
    {
        $this->aBackupWorks();
        $this->standIn('curl', 'printf 502');

        $out = $this->kubo('deploy', '--yes');
        $this->assertStringContainsString('could not see its sign-in page', $out);
        $this->assertStringNotContainsString('ready to use', $out);
    }

    #[Test]
    public function a_script_left_by_an_earlier_try_is_no_change_of_the_school(): void
    {
        file_put_contents($this->dir.'/origin/deploy.sh', "\n# newer\n", FILE_APPEND);
        $this->sh('git commit -qam newer', 'origin');
        file_put_contents($this->dir.'/app/deploy.sh', "\n# theirs\n", FILE_APPEND);
        $this->assertStringContainsString('Local changes on the server', $this->kubo('deploy'));

        copy($this->dir.'/origin/deploy.sh', $this->dir.'/app/deploy.sh');
        $this->assertStringNotContainsString('Local changes on the server', $this->kubo('deploy'));
    }

    #[Test]
    public function a_full_disk_stops_an_update_but_not_going_back(): void
    {
        $this->standIn('df', 'printf "Filesystem 1M Used Available\\n/dev/x 30000 29000 900 97%% /\\n"');
        $this->assertStringContainsString('The server has 900 MB free', $this->kubo('deploy'));

        mkdir($this->dir.'/app/storage/app/deploy', 0700, true);
        file_put_contents($this->dir.'/app/storage/app/deploy/from', $this->old);
        $this->assertStringContainsString('stopped halfway', $this->kubo('deploy'));
    }

    private function assertState(string $commit, string $packages, string $data, bool $open): void
    {
        $this->assertSame($commit, $this->sh('git rev-parse HEAD', 'app'));
        $this->assertSame($packages, file_get_contents($this->dir.'/app/vendor/autoload.php'));
        $this->assertSame($data, file_get_contents($this->dir.'/database'));
        $this->assertSame($open, ! file_exists($this->dir.'/app/storage/framework/down'));
    }

    /** @return array{int, string} */
    private function deploy(string $argument = 'main', bool $setsid = false): array
    {
        exec('cd '.escapeshellarg($this->dir.'/app').' && '.$this->env().($setsid ? 'setsid -w ' : '')
            .'./deploy.sh '.$argument.' 2>&1', $out, $code);

        return [$code, implode("\n", $out)];
    }

    /** What `kubo <command>` says of this checkout, with nobody there to say yes unless --yes does. */
    private function kubo(string $command, string $flags = ''): string
    {
        $this->standIn('ssh', 'case "$*" in *" true") exit 0 ;; *"./deploy.sh"*) eval "${!#}"; exit ;; esac; while [ $# -gt 0 ] && [ "$1" != bash ]; do shift; done; eval "$@"');
        file_put_contents($this->dir.'/schools', 'one kubo@one.example '.$this->dir."/app\n");
        @mkdir($this->dir.'/.config/kubo', 0700, true);
        file_put_contents($this->dir.'/.config/kubo/may', "one all\n");
        exec($this->env().'HOME='.escapeshellarg($this->dir).' KUBO_SCHOOLS='.escapeshellarg($this->dir.'/schools').' bash '
            .escapeshellarg(realpath(__DIR__.'/../../tools/kubo/kubo')).' '.$command.' one '.$flags.' </dev/null 2>&1', $out);

        return implode("\n", $out);
    }

    /** kubo makes a backup first, and trusts none that is nearly empty. */
    private function aBackupWorks(): void
    {
        $this->standIn('mysqldump', 'cat "$T/database"; echo "-- $(head -c 4000 /dev/urandom | base64 -w0)"; echo "-- Dump completed"');
        $this->standIn('scp', 'while [ $# -gt 2 ]; do shift; done; cp "${1#*:}" "$2"');
    }

    private function makeFail(string $what, string $how = 'exit 1'): void
    {
        file_put_contents($this->dir.'/fail-'.$what, $how);
    }

    private function mend(string $what): void
    {
        unlink($this->dir.'/fail-'.$what);
    }

    private function standIn(string $name, string $script): void
    {
        file_put_contents($this->dir.'/bin/'.$name, "#!/bin/bash\nmay() { [ ! -f \"\$T/fail-\$1\" ] || eval \"\$(cat \"\$T/fail-\$1\")\"; }\n".$script."\n");
        chmod($this->dir.'/bin/'.$name, 0700);
    }

    private function env(): string
    {
        return 'T='.escapeshellarg($this->dir).' PATH='.escapeshellarg($this->dir.'/bin:'.getenv('PATH')).' ';
    }

    private function sh(string $command, string $in = ''): string
    {
        exec('cd '.escapeshellarg($this->dir.'/'.$in).' && export GIT_AUTHOR_NAME=t GIT_AUTHOR_EMAIL=t@example.org GIT_COMMITTER_NAME=t GIT_COMMITTER_EMAIL=t@example.org && '.$command.' 2>&1', $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));

        return implode("\n", $out);
    }
}
