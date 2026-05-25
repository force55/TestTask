<?php

declare(strict_types=1);

namespace WpDraft\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use WpDraft\WordPressClient;
use WpDraft\WordPressClientException;

final class WordPressClientTest extends TestCase
{
    private const NONCE = 'a1b2c3d4e5';

    /** @var array<int, array<string, mixed>> */
    private array $history = [];

    public function testHappyPathWalksLoginNonceThenCreatesDraft(): void
    {
        $client = $this->clientWithResponses([
            $this->successfulLoginResponse(),
            $this->successfulNonceResponse(),
            new Response(201, [], json_encode(['id' => 142, 'status' => 'draft'])),
        ]);

        $id = $client->createDraft('My title', 'Body text');

        self::assertSame(142, $id);
        self::assertCount(3, $this->history);

        // 1. Login request
        $login = $this->history[0]['request'];
        self::assertSame('POST', $login->getMethod());
        self::assertStringEndsWith('/wp-login.php', (string) $login->getUri());
        $loginBody = (string) $login->getBody();
        self::assertStringContainsString('log=user', $loginBody);
        self::assertStringContainsString('pwd=pass', $loginBody);
        self::assertStringContainsString('testcookie=1', $loginBody);
        self::assertStringContainsString('wordpress_test_cookie=', $login->getHeaderLine('Cookie'));

        // 2. Nonce fetch
        $nonceReq = $this->history[1]['request'];
        self::assertSame('GET', $nonceReq->getMethod());
        self::assertStringEndsWith('/wp-admin/admin-ajax.php?action=rest-nonce', (string) $nonceReq->getUri());
        self::assertStringContainsString('wordpress_logged_in_xyz=', $nonceReq->getHeaderLine('Cookie'));

        // 3. Draft creation
        $postReq = $this->history[2]['request'];
        self::assertSame('POST', $postReq->getMethod());
        self::assertStringEndsWith('/wp-json/wp/v2/posts', (string) $postReq->getUri());
        self::assertSame(self::NONCE, $postReq->getHeaderLine('X-WP-Nonce'));
        self::assertSame('application/json', $postReq->getHeaderLine('Content-Type'));

        $payload = json_decode((string) $postReq->getBody(), true);
        self::assertSame('My title', $payload['title']);
        self::assertSame('draft', $payload['status']);
    }

    public function testThrowsWhenLoginFailsAndExtractsWpErrorMessage(): void
    {
        $loginHtml = '<html><body><div id="login_error"><strong>Error:</strong> The password you entered for the username <strong>vlad</strong> is incorrect. <a href="...">Lost?</a></div></body></html>';

        $client = $this->clientWithResponses([
            new Response(200, [], $loginHtml),
        ]);

        try {
            $client->createDraft('Title', 'Body');
            self::fail('Expected WordPressClientException');
        } catch (WordPressClientException $e) {
            self::assertStringContainsString('Login failed', $e->getMessage());
            self::assertStringContainsString('The password you entered for the username vlad is incorrect', $e->getMessage());
            self::assertSame(200, $e->httpStatus);
        }
    }

    public function testThrowsWhenLoginRespondsWithoutErrorBlock(): void
    {
        // No <div id="login_error"> in body — falls back to generic message.
        $client = $this->clientWithResponses([
            new Response(200, [], '<html>just a login form</html>'),
        ]);

        try {
            $client->createDraft('Title', 'Body');
            self::fail('Expected WordPressClientException');
        } catch (WordPressClientException $e) {
            self::assertStringContainsString('Login failed', $e->getMessage());
            self::assertStringContainsString('2FA / CAPTCHA / login limiter', $e->getMessage());
        }
    }

    public function testThrowsWhenNonceEndpointReturnsMinusOne(): void
    {
        $client = $this->clientWithResponses([
            $this->successfulLoginResponse(),
            new Response(200, [], '-1'),
        ]);

        $this->expectException(WordPressClientException::class);
        $this->expectExceptionMessage('Could not obtain REST nonce');

        $client->createDraft('Title', 'Body');
    }

    public function testThrowsWhenNonceEndpointReturnsZeroSentinel(): void
    {
        // admin-ajax dies with '0' when an action has no nopriv handler
        // and the user isn't logged in. '0' is a single hex char, so a
        // loose regex would accept it as a "valid" nonce and we'd waste
        // the next request on a guaranteed-fail REST call.
        $client = $this->clientWithResponses([
            $this->successfulLoginResponse(),
            new Response(200, [], '0'),
        ]);

        $this->expectException(WordPressClientException::class);
        $this->expectExceptionMessage("got: '0'");

        $client->createDraft('Title', 'Body');
    }

    public function testThrowsWhenNonceLooksLikeHtml(): void
    {
        // Security plugin / maintenance mode may return HTML on admin-ajax.
        $client = $this->clientWithResponses([
            $this->successfulLoginResponse(),
            new Response(200, [], '<html>Maintenance</html>'),
        ]);

        $this->expectException(WordPressClientException::class);
        $this->expectExceptionMessage('Could not obtain REST nonce');

        $client->createDraft('Title', 'Body');
    }

    public function testThrowsFriendlyMessageOnConnectFailure(): void
    {
        $mock = new MockHandler([
            new ConnectException(
                'cURL error 6: Could not resolve host: nope.example',
                new Request('POST', 'https://nope.example/wp-login.php'),
            ),
        ]);
        $client = new WordPressClient(
            http:     new Client(['handler' => HandlerStack::create($mock)]),
            baseUrl:  'https://nope.example',
            username: 'u',
            password: 'p',
        );

        $this->expectException(WordPressClientException::class);
        $this->expectExceptionMessage('Cannot resolve host');

        $client->createDraft('Title', 'Body');
    }

    public function testPropagatesWpRestErrorOnPostCreation(): void
    {
        $body = json_encode([
            'code'    => 'rest_cannot_create',
            'message' => 'Sorry, you are not allowed to create posts as this user.',
        ]);
        $client = $this->clientWithResponses([
            $this->successfulLoginResponse(),
            $this->successfulNonceResponse(),
            new Response(403, [], $body),
        ]);

        try {
            $client->createDraft('Title', 'Body');
            self::fail('Expected WordPressClientException');
        } catch (WordPressClientException $e) {
            self::assertSame(403, $e->httpStatus);
            self::assertSame('rest_cannot_create', $e->wpCode);
        }
    }

    public function testThrowsWhenBaseUrlHasNoParseableHost(): void
    {
        $client = new WordPressClient(
            http:     new Client(['handler' => HandlerStack::create(new MockHandler())]),
            baseUrl:  'not-a-url',
            username: 'u',
            password: 'p',
        );

        $this->expectException(WordPressClientException::class);
        $this->expectExceptionMessage('Cannot parse host');

        $client->createDraft('Title', 'Body');
    }

    public function testScalarJsonBodyOnPostStepDoesNotCrash(): void
    {
        // Regression: a body of `"Forbidden"` makes json_decode return a
        // string. Without coercion to null this would TypeError on the
        // ?array $decoded parameter in fromHttp().
        $client = $this->clientWithResponses([
            $this->successfulLoginResponse(),
            $this->successfulNonceResponse(),
            new Response(500, [], '"Forbidden"'),
        ]);

        try {
            $client->createDraft('Title', 'Body');
            self::fail('Expected exception');
        } catch (WordPressClientException $e) {
            self::assertSame(500, $e->httpStatus);
            self::assertNull($e->decoded);
            self::assertSame('"Forbidden"', $e->rawBody);
        }
    }

    private function successfulLoginResponse(): Response
    {
        // 302 redirect with auth cookie set — what wp-login.php returns
        // on a successful login.
        return new Response(302, [
            'Set-Cookie' => [
                'wordpress_logged_in_xyz=abc123; path=/; HttpOnly',
            ],
            'Location' => 'https://example.com/wp-admin/',
        ], '');
    }

    private function successfulNonceResponse(): Response
    {
        return new Response(200, ['Content-Type' => 'text/html'], self::NONCE);
    }

    /** @param Response[] $responses */
    private function clientWithResponses(array $responses): WordPressClient
    {
        $mock  = new MockHandler($responses);
        $stack = HandlerStack::create($mock);
        // Middleware::history takes the container by reference. Property
        // access on $this->history acts as the reference target, so every
        // request appends to the array the test assertions read from.
        $stack->push(Middleware::history($this->history));

        return new WordPressClient(
            http:     new Client(['handler' => $stack]),
            baseUrl:  'https://example.com',
            username: 'user',
            password: 'pass',
        );
    }
}
