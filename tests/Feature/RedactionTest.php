<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

use BugCapsule\Laravel\Integration;
use BugCapsule\Laravel\Tests\Support\Routes;
use BugCapsule\Laravel\Tests\Support\TestCase;

/**
 * Section 09 canaries: a fake secret in every request source and in the
 * exception message must not appear in anything the SDK serialized.
 */
final class RedactionTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:' . base64_encode(random_bytes(32))); // encrypted cookies
    }

    public function testCanariesAreAbsentFromEnvelopesAndDiagnostics(): void
    {
        $c = Routes::CANARY;
        $this->withCookie('session_secret', $c)
            ->withUnencryptedCookie('plain_cookie', $c)
            ->withHeaders([
                'X-Api-Key' => $c,
                'Authorization' => 'Bearer ' . $c,
                'User-Agent' => 'agent ' . $c,
                'X-Forwarded-For' => '203.0.113.9',
                'Referer' => 'https://example.test/?q=' . $c,
            ])
            ->withServerVariables(['REMOTE_ADDR' => '198.51.100.23'])
            ->post('/canary?token=' . $c . '&email=user@example.test', ['password' => $c, 'card' => '4111111111111111'])
            ->assertStatus(500);
        $this->get('/users/' . $c)->assertOk();
        $this->get('/abort/500')->assertStatus(500);
        $this->get('/no-route/' . $c)->assertNotFound();

        self::assertCount(1, $this->events());
        self::assertCount(4, $this->transactions());
        $serialized = implode("\n", $this->memory->bodies());
        $client = $this->app->make(Integration::class)->client();
        self::assertNotNull($client);
        $serialized .= json_encode($client->diagnostics(), JSON_THROW_ON_ERROR);
        $serialized .= json_encode($this->app->make(Integration::class)->diagnostics(), JSON_THROW_ON_ERROR);

        foreach ([$c, '7f3a9c', '4111111111111111', 'user@example.test', '203.0.113.9', '198.51.100.23', self::KEY, 'Bearer', 'session_secret', 'password', 'charging card'] as $needle) {
            self::assertStringNotContainsString($needle, $serialized, 'leaked: ' . substr($needle, 0, 6));
        }
        // What is there: the exception type, the route template, the status.
        self::assertStringContainsString('FixtureException', $serialized);
        self::assertStringContainsString('POST /canary', $serialized);
        self::assertStringContainsString('GET /users/{id}', $serialized);
        self::assertStringContainsString('GET <unmatched>', $serialized);
    }

    public function testExceptionMessageIsFilteredEvenOnItsOwn(): void
    {
        $this->get('/boom')->assertStatus(500);

        $event = $this->events()[0];
        self::assertSame('[filtered]', $event['exception']['values'][0]['value'] ?? '[filtered]');
        self::assertStringNotContainsString(Routes::CANARY, json_encode($event, JSON_THROW_ON_ERROR));
    }
}
