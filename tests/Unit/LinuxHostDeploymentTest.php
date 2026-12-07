<?php

namespace Tests\Unit;

use PHPUnit\Framework\Assert;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Production runs from a dedicated account on a plain Linux host: nginx in front of the account's
 * own PHP-FPM pool, the system PHP, and host-owned cron gated by a marker file. Nothing that
 * reaches that host may assume cPanel (its PHP path, .htaccess handler, managed crontab lines).
 */
class LinuxHostDeploymentTest extends TestCase
{
    private string $root;

    private string $temporary;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = dirname(__DIR__, 2);
        $this->temporary = sys_get_temp_dir().'/linux-host-deploy-'.bin2hex(random_bytes(8));
        mkdir($this->temporary, 0700);
        $this->temporary = (string) realpath($this->temporary);
    }

    protected function tearDown(): void
    {
        (new Process(['rm', '-rf', '--', $this->temporary]))->mustRun();
        parent::tearDown();
    }

    private function file(string $path): string
    {
        $contents = file_get_contents($this->root.'/'.$path);
        Assert::assertIsString($contents);

        return $contents;
    }

    private function deployStep(): string
    {
        $this->assertSame(1, preg_match('/^      - name: Deploy with the shared deployment action\R(.*?)(?=^      - |\z)/ms', $this->file('.github/workflows/ci.yml'), $step));

        return $step[1];
    }

    /** @return list<string> */
    private static function input(string $step, string $name): array
    {
        if (preg_match('/^          '.preg_quote($name, '/').': ([^|\r\n]+)$/m', $step, $inline) === 1) {
            return [trim($inline[1])];
        }
        Assert::assertSame(1, preg_match('/^          '.preg_quote($name, '/').': \|\R((?:            [^\r\n]+(?:\R|$))+)/m', $step, $block), "Missing input {$name}.");

        return array_map('trim', explode("\n", trim($block[1])));
    }

    /** @return array<string, list<string>> composed hook file => its sources, in order */
    private function composedHooks(): array
    {
        $workflow = $this->file('.github/workflows/ci.yml');
        $this->assertSame(1, preg_match('/^      - name: Compose the production hooks\R(.*?)(?=^      - |\z)/ms', $workflow, $step));
        $this->assertStringContainsString('set -euo pipefail', $step[1]);
        preg_match_all('/^          cat ((?:[A-Za-z0-9._\/-]+ )+)> "\$RUNNER_TEMP\/([a-z-]+\.sh)"$/m', $step[1], $matches, PREG_SET_ORDER);
        $hooks = [];
        foreach ($matches as $match) {
            $hooks[$match[2]] = explode(' ', trim($match[1]));
        }
        $this->assertLessThan(strpos($workflow, '      - name: Deploy with the shared deployment action'), strpos($workflow, '      - name: Compose the production hooks'));

        return $hooks;
    }

    public function test_production_deploys_with_the_plain_linux_host_profile(): void
    {
        $step = $this->deployStep();
        $this->assertSame(['linux'], self::input($step, 'host-profile'));
        $this->assertSame(['phr-laravel'], self::input($step, 'deploy-dir'));
        $this->assertSame(['https://phr.bherila.net'], self::input($step, 'site-url'));
        // The vhost answers on loopback:443 for the site's name with a self-signed certificate.
        $this->assertSame(['https://127.0.0.1'], self::input($step, 'origin-url'));
        $this->assertSame(['.config/phr/deployment.env'], self::input($step, 'env-source'));
        $this->assertSame(['false'], self::input($step, 'install-cron'));
        $this->assertSame(['.config/phr/cron-enabled'], self::input($step, 'cron-gate-file'));
        $this->assertSame(['false'], self::input($step, 'verify-web-php'));
        $this->assertSame(['2G'], self::input($step, 'artisan-memory-limit'));
        $this->assertSame(['scripts/deploy/linux/preflight.sh'], self::input($step, 'preflight-script'));
        foreach (['DB_URL=', 'DB_SOCKET=', 'DB_CONNECTION=mariadb', 'DB_HOST=127.0.0.1', 'APP_ENV=production', 'APP_DEBUG=false'] as $assertion) {
            $this->assertContains($assertion, self::input($step, 'env-assert'));
        }
        foreach (['php-binary', 'set-php-handler', 'cron-lines', 'extra-cron-lines', 'cron-memory-limit'] as $cpanelOnly) {
            $this->assertDoesNotMatchRegularExpression('/^          '.$cpanelOnly.':/m', $step, "{$cpanelOnly} belongs to the cPanel profile.");
        }
        $this->assertStringNotContainsString('/opt/cpanel', $step);
        $this->assertStringNotContainsString('ea-php', $step);
        $this->assertStringContainsString('secrets.PHR_PRODUCTION_SSH_KEY', $step);
        $this->assertStringContainsString('secrets.SSH_KNOWN_HOSTS', $step);
    }

    public function test_production_composes_the_local_database_check_and_the_web_server_grant(): void
    {
        $hooks = $this->composedHooks();
        $step = $this->deployStep();
        $this->assertSame(['${{ runner.temp }}/phr-pre-migrate.sh'], self::input($step, 'pre-migrate-script'));
        $this->assertSame(['${{ runner.temp }}/phr-post-activate.sh'], self::input($step, 'post-activate-script'));
        // The database check must refuse before any secret is provisioned or migration runs.
        $this->assertSame(['scripts/deploy/linux/assert-local-database.sh', '.github/scripts/provision-phr-candidate-secrets.sh'], $hooks['phr-pre-migrate.sh']);
        // Nginx must be able to read the activated release before Laravel is brought up.
        $this->assertSame(['.github/scripts/grant-phr-web-server-read.sh', '.github/scripts/verify-phr-activation.sh'], $hooks['phr-post-activate.sh']);
        $paths = self::input($step, 'paths');
        $this->assertContains('scripts', $paths, 'The local database check boots the uploaded candidate.');
    }

    /** @param array<string, string> $env */
    private function runGrant(string $hook, string $home, array $env): Process
    {
        $process = new Process(['bash', $hook, 'sample-app', PHP_BINARY, '.deployments/sample-app/releases/release'], null,
            ['HOME' => $home, 'PATH' => $this->temporary.'/bin:'.getenv('PATH')] + $env);
        $process->run();

        return $process;
    }

    public function test_web_server_grant_continues_into_the_next_hook_and_stops_it_on_failure(): void
    {
        $home = $this->temporary.'/home';
        mkdir($home.'/sample-app/public', 0700, true);
        mkdir($this->temporary.'/bin');
        $log = $this->temporary.'/acl.log';
        file_put_contents($this->temporary.'/bin/setfacl', "#!/bin/sh\n[ -z \"\$FAIL_ACL\" ] || exit 1\nprintf '%s\\n' \"\$*\" >> \"\$ACL_LOG\"\n");
        chmod($this->temporary.'/bin/setfacl', 0700);
        $next = $this->temporary.'/next.sh';
        file_put_contents($next, "#!/usr/bin/env bash\nset -euo pipefail\nprintf 'next %s|%s|%s\\n' \"\$1\" \"\$2\" \"\$3\"\ntrap -p EXIT\n");
        $hook = $this->temporary.'/composed.sh';
        file_put_contents($hook, $this->file('.github/scripts/grant-phr-web-server-read.sh').file_get_contents($next));

        $granted = $this->runGrant($hook, $home, ['ACL_LOG' => $log]);
        $this->assertTrue($granted->isSuccessful(), $granted->getErrorOutput());
        $this->assertSame('next sample-app|'.PHP_BINARY.'|.deployments/sample-app/releases/release'."\n", $granted->getOutput(),
            'The grant must hand the same arguments to the next hook and leave no EXIT trap behind.');
        $this->assertStringContainsString('u:nginx:--x '.$home.'/sample-app', (string) file_get_contents($log));

        $refused = $this->runGrant($hook, $home, ['ACL_LOG' => $log, 'FAIL_ACL' => '1']);
        $this->assertFalse($refused->isSuccessful());
        $this->assertStringNotContainsString('next ', $refused->getOutput(), 'A failed grant must stop the composed hook.');
    }

    public function test_maintenance_workflows_use_the_same_host_profile_and_cron_gate_as_the_deploy(): void
    {
        $gate = self::input($this->deployStep(), 'cron-gate-file')[0];
        $diagnostic = $this->file('.github/workflows/maintenance-diagnostic.yml');
        $this->assertStringContainsString('DIAG_HOST_PROFILE: linux', $diagnostic);
        $this->assertStringContainsString('DIAG_PHP_BINARY: /usr/bin/php', $diagnostic);
        $resume = $this->file('.github/workflows/maintenance-resume.yml');
        $this->assertStringContainsString('RESUME_HOST_PROFILE: linux', $resume);
        $this->assertStringContainsString('RESUME_PHP_BINARY: /usr/bin/php', $resume);
        $this->assertStringContainsString('RESUME_CRON_GATE_FILE: '.$gate, $resume);
    }

    public function test_nothing_that_reaches_production_assumes_a_cpanel_php(): void
    {
        foreach (['.github/workflows/ci.yml', '.github/workflows/maintenance-diagnostic.yml', '.github/workflows/maintenance-resume.yml',
            '.github/workflows/ohif-dist.yml', '.github/workflows/ehi-host-calibration.yml', 'scripts/calibrate/run-host-calibration.sh'] as $path) {
            $this->assertStringNotContainsString('/opt/cpanel', $this->file($path), "{$path} reaches the plain Linux host.");
        }
    }
}
