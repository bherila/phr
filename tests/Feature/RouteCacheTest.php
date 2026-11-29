<?php

namespace Tests\Feature;

use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Every release serves cached routes and events (#471; verify-phr-candidate.sh builds
 * them). A route that cannot be cached, such as a duplicate route name, would fail the
 * deployment, so it fails here first. The caches are written to scratch paths in child
 * processes and never touch bootstrap/cache, which every other test would then load.
 */
final class RouteCacheTest extends TestCase
{
    private string $scratch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->scratch = sys_get_temp_dir().'/phr-route-cache-'.bin2hex(random_bytes(6));
        mkdir($this->scratch, 0700, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->scratch.'/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->scratch);
        parent::tearDown();
    }

    public function test_routes_and_events_cache_and_the_cached_routes_match_the_uncached_ones(): void
    {
        $uncached = $this->routes($this->artisan_(['route:list', '--json'], cached: false));

        $this->artisan_(['route:cache'], cached: true);
        $this->artisan_(['event:cache'], cached: true);
        $this->assertFileExists($this->scratch.'/routes.php');
        $this->assertFileExists($this->scratch.'/events.php');

        $state = json_decode($this->artisan_(['about', '--only=cache', '--json'], cached: true), true, flags: JSON_THROW_ON_ERROR);
        $this->assertTrue($state['cache']['routes']);
        $this->assertTrue($state['cache']['events']);

        $cached = $this->routes($this->artisan_(['route:list', '--json'], cached: true));
        $this->assertNotEmpty($uncached);
        $this->assertSame($uncached, $cached);
    }

    /** @param list<string> $arguments */
    private function artisan_(array $arguments, bool $cached): string
    {
        $env = $cached
            ? ['APP_ROUTES_CACHE' => $this->scratch.'/routes.php', 'APP_EVENTS_CACHE' => $this->scratch.'/events.php']
            : ['APP_ROUTES_CACHE' => $this->scratch.'/absent-routes.php', 'APP_EVENTS_CACHE' => $this->scratch.'/absent-events.php'];
        $process = new Process([PHP_BINARY, '-d', 'memory_limit=1G', base_path('artisan'), ...$arguments, '--no-ansi'], base_path(), $env, null, 120);
        $process->mustRun();

        return $process->getOutput();
    }

    /**
     * Each route as "METHOD URI name action". Caching names an unnamed route
     * generated::<random>, so an unnamed route compares as unnamed either way.
     *
     * @return list<string>
     */
    private function routes(string $json): array
    {
        /** @var list<array{method: string, uri: string, name: string|null, action: string}> $routes */
        $routes = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        $lines = array_map(static function (array $route): string {
            $name = $route['name'] ?? '';
            $name = str_starts_with($name, 'generated::') ? '' : $name;

            return $route['method'].' '.$route['uri'].' '.$name.' '.$route['action'];
        }, $routes);
        sort($lines);

        return $lines;
    }
}
