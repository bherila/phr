<?php

namespace Tests\Unit\Scripts;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

class BlobsScriptTest extends TestCase
{
    /** Synthetic remote; the real one lives only in the private x-data configuration. */
    private const REMOTE = [
        'BLOBS_REMOTE_HOST' => 'blobs.example.test',
        'BLOBS_REMOTE_PATH' => '/srv/app/shared/storage/app/private',
    ];

    /** @var list<string> */
    private array $temporaryDirectories = [];

    protected function tearDown(): void
    {
        foreach ($this->temporaryDirectories as $directory) {
            $this->removeDirectory($directory);
        }

        parent::tearDown();
    }

    public function test_scaffolding_files_do_not_bypass_empty_mirror_guard(): void
    {
        $xData = $this->temporaryDirectory();
        mkdir($xData.'/phr', 0700, true);
        file_put_contents($xData.'/phr/.gitignore', "*\n");
        file_put_contents($xData.'/phr/.DS_Store', 'scaffold');

        $process = $this->runScript(['push', '--apply', '--prune'], $xData, null, self::REMOTE);

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('local mirror is empty', $process->getErrorOutput());
    }

    /** @return array<string, array{list<string>}> */
    public static function subcommands(): array
    {
        return ['pull' => [['pull', '--apply']], 'push' => [['push', '--apply']], 'verify' => [['verify']]];
    }

    /**
     * A remembered default once pointed at a host holding a stale copy, where `pull --apply`
     * would have pruned the mirror to match it. Without a configured remote, nothing runs.
     *
     * @param  list<string>  $arguments
     */
    #[DataProvider('subcommands')]
    public function test_refuses_without_a_configured_remote(array $arguments): void
    {
        $xData = $this->temporaryDirectory();
        mkdir($xData.'/phr', 0700, true);
        file_put_contents($xData.'/phr/payload.bin', 'data');
        $bin = $this->transportRecorder();

        $process = $this->runScript($arguments, $xData, $bin);

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('no production remote configured', $process->getErrorOutput());
        $this->assertFileDoesNotExist($bin.'/calls');
    }

    public function test_reads_the_remote_from_the_private_file_and_lets_the_environment_win(): void
    {
        $xData = $this->temporaryDirectory();
        file_put_contents($xData.'/phr.blobs.env', "# private\nBLOBS_REMOTE_HOST=file.example.test\nBLOBS_REMOTE_PATH=/srv/file/private/\nBLOBS_REMOTE_RSYNC_PATH=sudo -n -u app rsync\n");
        $bin = $this->transportRecorder();

        $process = $this->runScript(['pull'], $xData, $bin);

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $calls = (string) file_get_contents($bin.'/calls');
        $this->assertStringContainsString("rsync\n", $calls);
        $this->assertStringContainsString("--rsync-path=sudo -n -u app rsync\n", $calls);
        $this->assertStringContainsString("--dry-run\n", $calls, 'pull stays a dry run without --apply');
        $this->assertStringContainsString("--delete\nfile.example.test:/srv/file/private/\n{$xData}/phr/\n", $calls, 'pull reads production and writes only the mirror');

        unlink($bin.'/calls');
        $process = $this->runScript(['push'], $xData.'/missing', $bin, self::REMOTE);
        $this->assertSame(1, $process->getExitCode(), 'push needs a local mirror');
        file_put_contents($xData.'/phr.blobs.env', "BLOBS_REMOTE_HOST=file.example.test\nBLOBS_REMOTE_PATH=/srv/file/private\n");
        file_put_contents($xData.'/phr/payload.bin', 'data'); // the dry-run pull above created the mirror
        $process = $this->runScript(['push'], $xData, $bin, ['BLOBS_REMOTE_HOST' => 'env.example.test']);
        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $calls = (string) file_get_contents($bin.'/calls');
        $this->assertStringContainsString("{$xData}/phr/\nenv.example.test:/srv/file/private/\n", $calls);
        $this->assertStringNotContainsString('--delete', $calls, 'push never deletes without --prune');
        $this->assertStringNotContainsString('--rsync-path', $calls);
    }

    /** @return array<string, array{string, string}> */
    public static function unsafeConfigurations(): array
    {
        return [
            'shell in host' => ['BLOBS_REMOTE_HOST', 'host;id'],
            'option as host' => ['BLOBS_REMOTE_HOST', '-oProxyCommand=id'],
            'quote in path' => ['BLOBS_REMOTE_PATH', "/srv/a'b"],
            'traversing path' => ['BLOBS_REMOTE_PATH', '/srv/../etc'],
            'not rsync' => ['BLOBS_REMOTE_RSYNC_PATH', 'sudo -n -u app sh'],
            'shell in rsync path' => ['BLOBS_REMOTE_RSYNC_PATH', 'id; rsync'],
        ];
    }

    #[DataProvider('unsafeConfigurations')]
    public function test_refuses_a_remote_that_is_not_plain(string $key, string $value): void
    {
        $bin = $this->transportRecorder();

        $process = $this->runScript(['verify'], $this->temporaryDirectory(), $bin, [$key => $value] + self::REMOTE);

        $this->assertSame(1, $process->getExitCode());
        $this->assertFileDoesNotExist($bin.'/calls');
    }

    public function test_refuses_an_unknown_key_in_the_private_file(): void
    {
        $xData = $this->temporaryDirectory();
        file_put_contents($xData.'/phr.blobs.env', "BLOBS_REMOTE_HOST=file.example.test\nPATH=/tmp\n");

        $process = $this->runScript(['pull'], $xData, $this->transportRecorder());

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('unknown key: PATH', $process->getErrorOutput());
    }

    public function test_verify_counts_bytes_portably_on_linux(): void
    {
        $xData = $this->temporaryDirectory();
        mkdir($xData.'/phr', 0700, true);
        file_put_contents($xData.'/phr/payload.bin', 'data');
        file_put_contents($xData.'/phr/.gitignore', "*\n");

        $bin = $this->temporaryDirectory();
        $ssh = $bin.'/ssh';
        file_put_contents($ssh, "#!/bin/sh\nprintf '%s\\n' \"\$@\" > \"\$(dirname \"\$0\")/calls\"\nprintf '1\\n4\\n'\n");
        chmod($ssh, 0700);

        $process = $this->runScript(['verify'], $xData, $bin, ['BLOBS_REMOTE_RSYNC_PATH' => 'sudo -n -u app rsync'] + self::REMOTE);

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString('remote  1 files, 4 bytes', $process->getOutput());
        $this->assertStringContainsString('x-data  1 files, 4 bytes', $process->getOutput());
        $this->assertStringContainsString('match', $process->getOutput());
        $calls = (string) file_get_contents($bin.'/calls');
        $this->assertStringStartsWith("-n\nblobs.example.test\ncd / && set -o pipefail; ", $calls);
        // The remote listing runs as the account rsync runs as.
        $this->assertSame(2, substr_count($calls, "sudo -n -u app find '/srv/app/shared/storage/app/private'"));
    }

    public function test_verify_fails_when_the_remote_cannot_be_listed(): void
    {
        $xData = $this->temporaryDirectory();
        mkdir($xData.'/phr', 0700, true);
        $bin = $this->temporaryDirectory();
        file_put_contents($bin.'/ssh', "#!/bin/sh\nprintf '0\\n0\\n'\nexit 1\n");
        chmod($bin.'/ssh', 0700);

        $process = $this->runScript(['verify'], $xData, $bin, self::REMOTE);

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('could not list', $process->getErrorOutput());
        $this->assertStringNotContainsString('match', $process->getOutput());
    }

    public function test_pull_forces_private_modes_after_archive_sync(): void
    {
        $xData = $this->temporaryDirectory();
        $bin = $this->temporaryDirectory();
        $rsync = $bin.'/rsync';
        file_put_contents($rsync, <<<'SH'
#!/bin/sh
destination=''
private_modes=0
for argument do
    destination="$argument"
    [ "$argument" = '--chmod=Du=rwx,Dgo=,Fu=rw,Fgo=' ] && private_modes=1
done
[ "$private_modes" -eq 1 ] || exit 9

destination=${destination%/}
mkdir -p "$destination/nested"
touch "$destination/nested/payload.bin"
chmod 0755 "$destination" "$destination/nested"
chmod 0644 "$destination/nested/payload.bin"
SH);
        chmod($rsync, 0700);

        $process = $this->runScript(['pull', '--apply'], $xData, $bin, self::REMOTE);

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        clearstatcache();
        $this->assertSame(0700, fileperms($xData.'/phr') & 0777);
        $this->assertSame(0700, fileperms($xData.'/phr/nested') & 0777);
        $this->assertSame(0600, fileperms($xData.'/phr/nested/payload.bin') & 0777);
    }

    /** A bin directory whose rsync and ssh record their arguments, one per line, and succeed. */
    private function transportRecorder(): string
    {
        $bin = $this->temporaryDirectory();
        foreach (['rsync', 'ssh'] as $command) {
            file_put_contents($bin.'/'.$command, "#!/bin/sh\n{ echo {$command}; printf '%s\\n' \"\$@\"; } >> \"\$(dirname \"\$0\")/calls\"\n");
            chmod($bin.'/'.$command, 0700);
        }

        return $bin;
    }

    /**
     * @param  list<string>  $arguments
     * @param  array<string, string>  $remote
     */
    private function runScript(array $arguments, string $xData, ?string $bin = null, array $remote = []): Process
    {
        $projectRoot = dirname(__DIR__, 3);
        $path = $bin === null ? (string) getenv('PATH') : $bin.':'.getenv('PATH');
        // Unset (false) rather than inherit any BLOBS_REMOTE_* from the developer's shell.
        $process = new Process(
            ['bash', $projectRoot.'/scripts/blobs.sh', ...$arguments],
            $projectRoot,
            ['X_DATA_DIR' => $xData, 'PATH' => $path] + $remote
                + ['BLOBS_REMOTE_HOST' => false, 'BLOBS_REMOTE_PATH' => false, 'BLOBS_REMOTE_RSYNC_PATH' => false],
        );
        $process->run();

        return $process;
    }

    private function temporaryDirectory(): string
    {
        $directory = sys_get_temp_dir().'/phr-blobs-test-'.bin2hex(random_bytes(8));
        mkdir($directory, 0700, true);
        $this->temporaryDirectories[] = $directory;

        return $directory;
    }

    private function removeDirectory(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($directory);
    }
}
