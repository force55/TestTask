<?php

declare(strict_types=1);

namespace WpDraft\Tests;

use PHPUnit\Framework\TestCase;
use WpDraft\ErrorFormatter;
use WpDraft\WordPressClientException;

final class ErrorFormatterTest extends TestCase
{
    private ErrorFormatter $formatter;

    protected function setUp(): void
    {
        $this->formatter = new ErrorFormatter();
    }

    public function testNetworkErrorReturnsRawMessage(): void
    {
        $e = new WordPressClientException('Cannot resolve host — check the site URL.');

        self::assertSame(
            'Cannot resolve host — check the site URL.',
            $this->formatter->format($e),
        );
    }

    public function testWpCodeHintBeatsHttpStatus(): void
    {
        // The Basic-Auth plugin returns HTTP 500 on wrong password with
        // code "incorrect_password" — the hint should reflect the auth
        // failure, not "server error, try again later".
        $e = WordPressClientException::fromHttp(
            500,
            ['code' => 'incorrect_password', 'message' => '<strong>Error:</strong> wrong password'],
            '{"code":"incorrect_password",...}',
        );

        $result = $this->formatter->format($e);

        self::assertStringContainsString('[incorrect_password]', $result);
        self::assertStringContainsString('Error: wrong password', $result);
        self::assertStringContainsString('wrong login or password', $result);
        self::assertStringNotContainsString('server error', $result);
    }

    public function testFallsBackToHttpStatusHintWhenCodeUnknown(): void
    {
        $e = WordPressClientException::fromHttp(
            404,
            ['code' => 'something_obscure', 'message' => 'No route'],
            '{}',
        );

        $result = $this->formatter->format($e);

        self::assertStringContainsString('HTTP 404', $result);
        self::assertStringContainsString('REST endpoint not found', $result);
    }

    public function testHtmlBodyProducesReadableSnippet(): void
    {
        $html = '<html><head><style>body{color:red}</style></head><body>Bad Gateway</body></html>';
        $e = WordPressClientException::fromHttp(502, null, $html);

        $result = $this->formatter->format($e);

        self::assertStringContainsString('HTTP 502', $result);
        self::assertStringContainsString('non-JSON response', $result);
        self::assertStringContainsString('Bad Gateway', $result);
        self::assertStringNotContainsString('color:red', $result);
        self::assertStringContainsString('server error', $result);
    }

    public function testEmptyBodyProducesEmptyResponseMessage(): void
    {
        $e = WordPressClientException::fromHttp(500, null, '');

        self::assertStringContainsString('empty response', $this->formatter->format($e));
    }

    public function testScalarJsonBodyDoesNotCrash(): void
    {
        // Regression for the case where json_decode returns a string/int
        // instead of an array — WordPressClient now coerces non-array to
        // null, and fromHttp tolerates null decoded.
        $e = WordPressClientException::fromHttp(500, null, '"Forbidden"');

        $result = $this->formatter->format($e);

        self::assertStringContainsString('HTTP 500', $result);
        self::assertStringContainsString('Forbidden', $result);
    }

    public function testExplicitMessageOnNonJsonResponseIsUsedDirectly(): void
    {
        // Login / nonce failures throw with an explicit message and no
        // decoded body — the formatter should trust that message and not
        // try to extract a snippet or attach a status-based hint.
        $e = new WordPressClientException(
            message:    'Login failed: incorrect login or password',
            httpStatus: 200,
            rawBody:    '<html>login form html...</html>',
        );

        self::assertSame(
            'HTTP 200: Login failed: incorrect login or password',
            $this->formatter->format($e),
        );
    }

    public function testNumericWpCodeIsCoercedToString(): void
    {
        // Defensive: some plugins use numeric error codes. Without
        // coercion in fromHttp this would TypeError on ?string $wpCode.
        $e = WordPressClientException::fromHttp(
            400,
            ['code' => 42, 'message' => 'Numeric code'],
            '{"code":42,"message":"Numeric code"}',
        );

        $result = $this->formatter->format($e);

        self::assertSame('42', $e->wpCode);
        self::assertStringContainsString('[42]', $result);
        self::assertStringContainsString('Numeric code', $result);
    }
}
