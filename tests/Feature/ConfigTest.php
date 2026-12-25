<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

use BugCapsule\BugCapsule;
use BugCapsule\Laravel\BugCapsuleServiceProvider;
use BugCapsule\Laravel\Http\TraceRequests;
use BugCapsule\Laravel\Integration;
use BugCapsule\Laravel\Settings;
use BugCapsule\Laravel\Tests\Support\TestCase;
use Illuminate\Contracts\Http\Kernel as HttpKernel;

final class ConfigTest extends TestCase
{
    private const ENV = [
        'BUGCAPSULE_ENABLED' => 'true',
        'BUGCAPSULE_INGEST_KEY' => 'env-ingest-key-not-real-02',
        'BUGCAPSULE_SERVICE' => 'from-env',
        'BUGCAPSULE_ENVIRONMENT' => 'staging',
        'BUGCAPSULE_RELEASE' => 'from-env@1.2.3+4',
        'BUGCAPSULE_URL' => 'http://127.0.0.1:9',
        'BUGCAPSULE_TRACES_SAMPLE_RATE' => '0.25',
        'BUGCAPSULE_CLOSE_TIMEOUT' => '0.3',
        'BUGCAPSULE_TRUSTED_TRACE_ROUTES' => 'api/*, webhooks/*',
    ];

    protected function tearDown(): void
    {
        foreach (array_keys(self::ENV) as $name) {
            $this->setEnv($name, '');
        }
        parent::tearDown();
    }

    public function testConfigFileReadsEveryVariableAndHoldsOnlyPlainValues(): void
    {
        foreach (self::ENV as $name => $value) {
            $this->setEnv($name, $value);
        }
        $config = require BugCapsuleServiceProvider::configFile();

        self::assertTrue($config['enabled']); // env() turns "true" into true
        self::assertSame('env-ingest-key-not-real-02', $config['ingest_key']);
        self::assertSame('from-env', $config['service']);
        self::assertSame('staging', $config['environment']);
        self::assertSame('from-env@1.2.3+4', $config['release']);
        self::assertSame('http://127.0.0.1:9', $config['url']);
        self::assertSame('0.25', $config['traces_sample_rate']);
        self::assertSame('0.3', $config['close_timeout']);
        self::assertSame('api/*, webhooks/*', $config['trusted_trace_routes']);
        self::assertSame(['api/*', 'webhooks/*'], Settings::fromConfig($config)->trustedTraceRoutes);
        // config:cache writes var_export(): only scalars and arrays survive it.
        self::assertSame($config, eval('return ' . var_export($config, true) . ';'));
        array_walk_recursive($config, static function (mixed $v): void {
            self::assertTrue($v === null || \is_scalar($v), 'no objects or closures in the config file');
        });
    }

    public function testPublishedConfigNeedsNoPackageClassAfterUninstall(): void
    {
        // A published config/bugcapsule.php stays in the app after
        // `composer remove bugcapsule/laravel`: it must load without the package.
        $code = (string) file_get_contents(BugCapsuleServiceProvider::configFile());
        foreach (token_get_all($code) as $t) {
            if (\is_array($t)) {
                self::assertNotContains($t[0], [T_NEW, T_DOUBLE_COLON, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_USE], 'config file references a class: ' . $t[1]);
            }
        }
    }

    public function testDefaultConfigHasNoWarnings(): void
    {
        $s = Settings::fromConfig(require BugCapsuleServiceProvider::configFile());
        self::assertSame([], $s->warnings);
        self::assertSame([], $s->errors);
        self::assertSame([], $s->trustedTraceRoutes);
        self::assertTrue($s->enabled, 'enabled by default; inactive until a key and a service are set');
        self::assertSame(0.5, $s->coreOptions['closeTimeout']);
    }

    public function testCachedConfigWorksWithoutTheEnvironment(): void
    {
        // What `php artisan config:cache` does: evaluate the config files with
        // the environment of that moment and store var_export() of the result.
        // (Testbench never loads a cached config; the real command runs in the
        // L10-consumer Laravel app.)
        foreach (self::ENV as $name => $value) {
            $this->setEnv($name, $value);
        }
        $cached = eval('return ' . var_export(require BugCapsuleServiceProvider::configFile(), true) . ';');
        foreach (array_keys(self::ENV) as $name) {
            $this->setEnv($name, '');
        }
        self::assertFalse(getenv('BUGCAPSULE_SERVICE'));

        $this->app['config']->set('bugcapsule', $cached);
        BugCapsule::close(0.0);
        $client = (new Integration($this->app))->init();

        self::assertNotNull($client);
        self::assertTrue($client->isEnabled());
        $o = $client->options();
        self::assertSame('from-env', $o->service);
        self::assertSame('staging', $o->environment);
        self::assertSame('from-env@1.2.3+4', $o->release);
        self::assertSame(0.25, $o->tracesSampleRate);
        self::assertSame(0.3, $o->closeTimeout);
        self::assertSame('env-ingest-key-not-real-02', $o->ingestKey);
    }

    public function testCoreSdkDoesNotReadTheEnvironmentBehindTheConfig(): void
    {
        // After config:cache, env() returns null outside config files; the
        // package must not read BUGCAPSULE_* itself (the core SDK would).
        $this->setEnv('BUGCAPSULE_SERVICE', 'from-env');
        $this->setEnv('BUGCAPSULE_RELEASE', 'from-env@9.9.9');

        $integration = new Integration($this->app);
        $this->app['config']->set('bugcapsule.service', null);
        self::assertNull($integration->init()?->options()->service);
        self::assertFalse($integration->isActive(), 'service missing in config: off, although BUGCAPSULE_SERVICE is set');

        $client = $this->app->make(Integration::class)->client();
        self::assertNotNull($client);
        self::assertSame('laravel-fixture', $client->options()->service);
        self::assertNull($client->options()->release);
    }

    public function testDisabledMeansNoClientNoHooksNoSends(): void
    {
        $this->refreshWith(['enabled' => false]);

        $integration = $this->app->make(Integration::class);
        self::assertNull($integration->client());
        self::assertNull(BugCapsule::client());
        self::assertNotContains(TraceRequests::class, $this->app->make(HttpKernel::class)->getGlobalMiddleware());

        $this->get('/ok')->assertOk()->assertSee('ok-body');
        $this->get('/boom')->assertStatus(500);
        report(new \RuntimeException('x'));

        self::assertSame(0, $this->memory->sendCount());
        self::assertSame(['enabled' => false, 'active' => false], array_intersect_key($integration->diagnostics(), ['enabled' => 1, 'active' => 1]));
        // QA-B F9: the effective state, not the config switches.
        self::assertSame(['http' => false, 'reportExceptions' => false, 'queue' => false], array_intersect_key($integration->diagnostics(), ['http' => 1, 'reportExceptions' => 1, 'queue' => 1]));
    }

    public function testActiveDiagnosticsShowTheInstalledParts(): void
    {
        $this->refreshWith(['http' => ['enabled' => false]]);
        self::assertSame(['active' => true, 'http' => false, 'reportExceptions' => true, 'queue' => true], array_intersect_key($this->app->make(Integration::class)->diagnostics(), ['active' => 1, 'http' => 1, 'reportExceptions' => 1, 'queue' => 1]));
    }

    /** @return iterable<string, array{mixed}> */
    public static function unrecognisedEnabledValues(): iterable
    {
        yield 'disabled' => ['disabled'];
        yield 'nope' => ['nope'];
        yield 'false#' => ['false#'];
        yield 'int 2' => [2];
        yield 'array' => [[]];
    }

    /** QA-A F8 / QA-B F4 (lead decision): an unrecognised enabled value turns the package off, with a warning. */
    #[\PHPUnit\Framework\Attributes\DataProvider('unrecognisedEnabledValues')]
    public function testUnrecognisedEnabledValueFailsClosed(mixed $value): void
    {
        $this->refreshWith(['enabled' => $value]);
        $integration = $this->app->make(Integration::class);
        self::assertNull($integration->client());
        self::assertNull(BugCapsule::client());
        self::assertNotContains(TraceRequests::class, $this->app->make(HttpKernel::class)->getGlobalMiddleware());
        $this->get('/boom')->assertStatus(500);
        self::assertSame(0, $this->memory->sendCount());
        $d = $integration->diagnostics();
        self::assertFalse($d['enabled']);
        self::assertFalse($d['active']);
        self::assertContains('enabled must be a boolean; using false', $d['warnings']);
        self::assertStringNotContainsString(\is_string($value) ? $value : '#none#', implode(' ', $d['warnings']), 'names only, never the value');
    }

    public function testEmptyEnabledStillMeansTheDefault(): void
    {
        self::assertTrue(Settings::fromConfig(['enabled' => ''])->enabled);
        self::assertTrue(Settings::fromConfig(['enabled' => ' '])->enabled);
        self::assertSame([], Settings::fromConfig(['enabled' => ''])->warnings);
    }

    /** @return iterable<string, array{mixed}> */
    public static function offValues(): iterable
    {
        yield 'false' => [false];
        yield 'string false' => ['false'];
        yield 'string 0' => ['0'];
        yield 'off' => ['off'];
        yield 'NO' => ['NO'];
        yield 'int 0' => [0];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('offValues')]
    public function testEnabledAcceptsTheCoreSdkWords(mixed $value): void
    {
        self::assertFalse(Settings::fromConfig(['enabled' => $value])->enabled);
    }

    public function testInvalidValuesNeverThrowAndFallBack(): void
    {
        $s = Settings::fromConfig([
            'enabled' => 'maybe',
            'trusted_trace_routes' => 42,
            'http' => 'sometimes',
            'report_exceptions' => [],
            'traces_sample_rate' => 'lots',
            'close_timeout' => 'never',
        ]);
        self::assertFalse($s->enabled, 'fails closed');
        self::assertSame([], $s->trustedTraceRoutes);
        self::assertTrue($s->httpEnabled);
        self::assertTrue($s->reportExceptions);
        self::assertSame([
            'enabled must be a boolean; using false',
            'trusted_trace_routes must be a list of path patterns; no incoming trace is continued',
            'http.enabled must be a boolean; using true',
            'report_exceptions must be a boolean; using true',
        ], $s->warnings);
        self::assertSame('lots', $s->coreOptions['tracesSampleRate'], 'left to the core SDK, which warns and uses 0');

        $routes = Settings::fromConfig(['trusted_trace_routes' => ['/api/*', '', 7, "bad\npattern", 'api/*']]);
        self::assertSame(['api/*'], $routes->trustedTraceRoutes);
        self::assertCount(3, $routes->warnings);

        self::assertFalse(Settings::fromConfig('not an array')->enabled);
        self::assertFalse(Settings::fromConfig(null)->enabled);
    }

    public function testInvalidCoreValuesWarnAndKeepRequestsWorking(): void
    {
        $this->refreshWith(['traces_sample_rate' => 'lots', 'close_timeout' => 5, 'environment' => str_repeat('e', 100)]);

        $client = $this->app->make(Integration::class)->client();
        self::assertNotNull($client);
        self::assertTrue($client->isEnabled());
        $warnings = $client->diagnostics()['warnings'];
        self::assertContains('tracesSampleRate must be a number from 0 to 1; tracing is off (0)', $warnings);
        self::assertContains('closeTimeout must be 0-2 seconds; using 2', $warnings);
        self::assertSame(2.0, $client->options()->closeTimeout);

        $this->get('/boom')->assertStatus(500);
        self::assertCount(1, $this->events());
        self::assertSame([], $this->transactions(), 'sample rate fell back to 0');
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function clientOffConfigs(): iterable
    {
        yield 'missing key' => [['ingest_key' => null], 'ingestKey is missing'];
        yield 'short key' => [['ingest_key' => 'short'], 'ingestKey is invalid'];
        yield 'missing service' => [['service' => ''], 'service is missing'];
        yield 'remote http url' => [['url' => 'http://ingest.example.com'], 'url must use https'];
        yield 'url with credentials' => [['url' => 'https://user:pw@127.0.0.1'], 'url must not contain credentials'];
    }

    /** @param array<string, mixed> $override */
    #[\PHPUnit\Framework\Attributes\DataProvider('clientOffConfigs')]
    public function testMisconfiguredClientHooksNothing(array $override, string $error): void
    {
        $this->refreshWith($override);

        $integration = $this->app->make(Integration::class);
        self::assertFalse($integration->isActive());
        $d = $integration->diagnostics();
        self::assertNotNull($d['client']);
        self::assertSame('disabled', $d['client']['state']);
        self::assertStringContainsString($error, implode('; ', $d['client']['errors']));
        self::assertStringNotContainsString('pw@', json_encode($d, JSON_THROW_ON_ERROR));
        self::assertNotContains(TraceRequests::class, $this->app->make(HttpKernel::class)->getGlobalMiddleware());

        $this->get('/boom')->assertStatus(500);
        self::assertSame(0, $this->memory->sendCount());
    }

    public function testHookThatIsNotAClassKeepsTheClientOff(): void
    {
        $this->refreshWith(['before_send' => 'not a class name']);

        $integration = $this->app->make(Integration::class);
        self::assertNull($integration->client());
        self::assertSame(['before_send must be a class name'], $integration->diagnostics()['errors']);
        $this->get('/ok')->assertOk();
    }

    public function testHookClassThatDoesNotExistKeepsTheClientOff(): void
    {
        $this->refreshWith(['before_send' => 'App\\Missing\\Scrubber']);

        $integration = $this->app->make(Integration::class);
        self::assertNull($integration->client());
        self::assertSame(['client not created (BindingResolutionException)'], $integration->diagnostics()['errors']);
        $this->get('/boom')->assertStatus(500);
        self::assertSame(0, $this->memory->sendCount());
    }

    public function testBeforeSendHookFromTheContainerRuns(): void
    {
        $this->refreshWith(['before_send' => DropAllEvents::class]);

        $this->get('/boom')->assertStatus(500);
        self::assertSame([], $this->events());
        self::assertSame(1, DropAllEvents::$calls);
    }

    public function testHttpAndExceptionHooksCanBeTurnedOffSeparately(): void
    {
        $this->refreshWith(['http' => ['enabled' => false], 'report_exceptions' => false]);

        self::assertNotContains(TraceRequests::class, $this->app->make(HttpKernel::class)->getGlobalMiddleware());
        $this->get('/boom')->assertStatus(500);
        self::assertSame([], $this->events());
        self::assertSame([], $this->transactions());
    }

    /** @param array<string, mixed> $override */
    private function refreshWith(array $override): void
    {
        $this->bugcapsule = $override;
        BugCapsule::close(0.0);
        $this->refreshApplication();
    }

    private function setEnv(string $name, string $value): void
    {
        if ($value === '') {
            putenv($name);
            unset($_ENV[$name], $_SERVER[$name]);

            return;
        }
        putenv($name . '=' . $value);
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
    }
}

final class DropAllEvents
{
    public static int $calls = 0;

    /** @param array<string, mixed> $event */
    public function __invoke(array $event): ?array
    {
        self::$calls++;

        return null;
    }
}
