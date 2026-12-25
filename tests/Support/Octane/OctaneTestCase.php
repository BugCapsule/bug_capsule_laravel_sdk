<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Support\Octane;

use BugCapsule\BugCapsule;
use BugCapsule\Laravel\Integration;
use BugCapsule\Transport\InMemoryTransport;
use BugCapsule\Transport\TransportInterface;
use Illuminate\Container\Container;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Illuminate\Foundation\Bootstrap\RegisterProviders;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;

/**
 * Base for tests that run a real Octane worker in-process (OctaneWorker).
 * Like bin/bootstrap.php, APP_RUNNING_IN_CONSOLE is false while it runs.
 */
abstract class OctaneTestCase extends TestCase
{
    protected InMemoryTransport $memory;
    /** @var list<OctaneWorker> */
    private array $workers = [];
    private mixed $runningInConsole = null;
    private bool $hadRunningInConsole = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->memory = new InMemoryTransport();
        $this->hadRunningInConsole = \array_key_exists('APP_RUNNING_IN_CONSOLE', $_ENV);
        $this->runningInConsole = $_ENV['APP_RUNNING_IN_CONSOLE'] ?? null;
        $_ENV['APP_RUNNING_IN_CONSOLE'] = false;
    }

    protected function tearDown(): void
    {
        foreach ($this->workers as $w) {
            $w->app->flush();
        }
        $this->workers = [];
        BugCapsule::close(0.0);
        HandleExceptions::flushState($this);
        // ApplicationBuilder::withProviders() keeps its list in a static.
        RegisterProviders::flushState();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        Container::setInstance(null);
        if ($this->hadRunningInConsole) {
            $_ENV['APP_RUNNING_IN_CONSOLE'] = $this->runningInConsole;
        } else {
            unset($_ENV['APP_RUNNING_IN_CONSOLE']);
        }
        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $bugcapsule
     * @param list<class-string> $providers
     * @param ?callable(\Illuminate\Foundation\Application): void $configure
     */
    protected function worker(array $bugcapsule = [], ?TransportInterface $transport = null, array $providers = [], ?callable $configure = null, bool $withPackage = true, bool $memory = true): OctaneWorker
    {
        $w = new OctaneWorker($bugcapsule, $transport ?? ($memory ? $this->memory : null), $providers, $configure, $withPackage);
        $this->workers[] = $w;

        return $w;
    }

    protected static function integration(OctaneWorker $w): Integration
    {
        return $w->app->make(Integration::class);
    }

    /** @return list<array<string, mixed>> */
    protected function events(): array
    {
        return $this->memory->events();
    }

    /** @return list<array<string, mixed>> */
    protected function transactions(): array
    {
        $out = [];
        foreach ($this->memory->envelopes() as $e) {
            foreach ($e['items'] as $item) {
                if ($item['type'] === 'transaction') {
                    $out[] = $item['payload'];
                }
            }
        }

        return $out;
    }

    /** Events sent plus events still queued in the client (nothing is lost from the count). */
    protected static function queuedItems(OctaneWorker $w): int
    {
        $d = self::integration($w)->client()?->diagnostics();
        $items = \is_array($d) && \is_array($d['queue'] ?? null) ? ($d['queue']['items'] ?? 0) : 0;

        return \is_int($items) ? $items : 0;
    }
}
