<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

use BugCapsule\BugCapsule;
use BugCapsule\Laravel\Tests\Support\TestCase;
use Illuminate\Testing\TestResponse;

/**
 * Section 06: body, status, headers and error behaviour are the same with the
 * package active, with the package disabled, and without the package at all
 * (baseline).
 */
final class HostBehaviourTest extends TestCase
{
    private bool $withProvider = true;
    private bool $debug = false;

    protected function getPackageProviders($app): array
    {
        return $this->withProvider ? parent::getPackageProviders($app) : [];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.debug', $this->debug);
        if (!$this->withProvider) {
            $app['config']->set('bugcapsule', null);
        }
    }

    public function testResponsesAreIdenticalActiveDisabledAndWithoutThePackage(): void
    {
        $active = $this->snapshot();
        self::assertGreaterThan(0, $this->memory->sendCount(), 'the active run really captured');

        $this->bugcapsule = ['enabled' => false];
        $this->rebuild();
        $disabled = $this->snapshot();

        $this->withProvider = false;
        $this->rebuild();
        $baseline = $this->snapshot();

        self::assertSame($baseline, $disabled);
        self::assertSame($baseline, $active);
    }

    public function testDebugModeKeepsStatusAndHeaders(): void
    {
        // With APP_DEBUG the error page lists stack frames, which include the
        // middleware: only the body of error pages may differ there.
        $this->debug = true;
        $this->rebuild();
        $active = $this->snapshot(false);

        $this->withProvider = false;
        $this->rebuild();

        self::assertSame($this->snapshot(false), $active);
    }

    /** @return array<string, array{status: int, headers: array<string, list<string|null>>, body?: string, exception?: string|null}> */
    private function snapshot(bool $withBody = true): array
    {
        $tp = ['traceparent' => '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01'];
        $requests = [
            'ok' => fn (): TestResponse => $this->get('/ok'),
            'ok traceparent' => fn (): TestResponse => $this->get('/ok', $tp),
            'route param' => fn (): TestResponse => $this->get('/users/5?x=1'),
            'json 201' => fn (): TestResponse => $this->postJson('/api/orders/9', ['a' => 1], $tp),
            'exception' => fn (): TestResponse => $this->get('/boom'),
            'exception json' => fn (): TestResponse => $this->getJson('/boom'),
            'abort 403' => fn (): TestResponse => $this->get('/abort/403'),
            'abort 503 json' => fn (): TestResponse => $this->getJson('/abort/503'),
            'not found' => fn (): TestResponse => $this->get('/missing/path'),
            'method not allowed' => fn (): TestResponse => $this->delete('/ok'),
            'plain 500' => fn (): TestResponse => $this->get('/status500'),
            'canary post' => fn (): TestResponse => $this->post('/canary?token=t', ['password' => 'p']),
        ];
        $out = [];
        foreach ($requests as $name => $send) {
            $r = $send();
            $headers = $r->headers->all();
            unset($headers['date']);
            ksort($headers);
            $row = ['status' => $r->getStatusCode(), 'headers' => $headers];
            if ($withBody) {
                $row['body'] = (string) $r->getContent();
                $row['exception'] = $r->exception === null ? null : $r->exception::class;
            }
            $out[$name] = $row;
        }

        return $out;
    }

    private function rebuild(): void
    {
        BugCapsule::close(0.0);
        $this->refreshApplication();
    }
}
