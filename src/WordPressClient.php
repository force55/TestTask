<?php

declare(strict_types=1);

namespace WpDraft;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Cookie\SetCookie;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Http\Message\ResponseInterface;

final class WordPressClient
{
    private const USER_AGENT     = 'wp-draft-creator/1.0';
    private const TEST_COOKIE    = 'wordpress_test_cookie';
    private const LOGGED_IN_FLAG = 'wordpress_logged_in_';

    public function __construct(
        private readonly ClientInterface $http,
        private readonly string $baseUrl,
        private readonly string $username,
        private readonly string $password,
    ) {
    }

    /**
     * Creates a draft post. Returns the new post ID.
     *
     * Uses the same browser-style flow the WP admin UI uses, so no plugin
     * or special server config is required:
     *   1. POST /wp-login.php             — exchange username+password for cookies
     *   2. GET  /wp-admin/admin-ajax.php  — pull the REST nonce
     *   3. POST /wp-json/wp/v2/posts      — create the draft with cookies + X-WP-Nonce
     *
     * @throws WordPressClientException on network or HTTP failure.
     */
    public function createDraft(string $title, string $content): int
    {
        $jar = $this->seedCookieJar();
        $this->login($jar);
        $nonce = $this->fetchNonce($jar);

        return $this->postDraft($title, $content, $jar, $nonce);
    }

    private function seedCookieJar(): CookieJar
    {
        // Defensive: CookieJar silently drops cookies with an empty Domain,
        // which would then make WP think cookies are disabled and reject
        // the login. CreateDraftCommand already validates the URL, but
        // WordPressClient is reusable so we re-check here.
        $host = parse_url($this->baseUrl, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            throw new WordPressClientException("Cannot parse host from base URL: '{$this->baseUrl}'");
        }

        // WP requires this cookie on the login POST as proof that the client
        // supports cookies — otherwise login is rejected with a generic
        // "Cookies are blocked" message.
        $jar = new CookieJar();
        $jar->setCookie(new SetCookie([
            'Name'   => self::TEST_COOKIE,
            'Value'  => 'WP Cookie check',
            'Domain' => $host,
            'Path'   => '/',
        ]));

        return $jar;
    }

    private function login(CookieJar $jar): void
    {
        $response = $this->request('POST', '/wp-login.php', [
            'cookies'     => $jar,
            'form_params' => [
                'log'         => $this->username,
                'pwd'         => $this->password,
                'wp-submit'   => 'Log In',
                'redirect_to' => rtrim($this->baseUrl, '/') . '/wp-admin/',
                'testcookie'  => '1',
            ],
            // Don't follow the 302 — the cookies are already in our jar
            // by then, and we don't need /wp-admin/'s body.
            'allow_redirects' => false,
        ]);

        // The only reliable success signal is the wordpress_logged_in_*
        // cookie being set by wp_set_auth_cookie() — status code is
        // unreliable because of redirect chains and HTTPS upgrades.
        foreach ($jar->toArray() as $cookie) {
            if (str_starts_with((string) ($cookie['Name'] ?? ''), self::LOGGED_IN_FLAG)) {
                return;
            }
        }

        $body = (string) $response->getBody();
        throw new WordPressClientException(
            'Login failed: ' . $this->extractLoginError($body),
            httpStatus: $response->getStatusCode(),
            rawBody:    $body,
        );
    }

    private function extractLoginError(string $body): string
    {
        if (preg_match('#<div[^>]*id=["\']login_error["\'][^>]*>(.*?)</div>#is', $body, $m)) {
            $text = html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5);
            $text = trim((string) preg_replace('/\s+/', ' ', $text));
            if ($text !== '') {
                return $text;
            }
        }

        // When WP doesn't render the standard error block, the request was
        // almost always intercepted by 2FA / CAPTCHA / a login limiter
        // before reaching the credential check — the "wrong credentials"
        // path nearly always produces the error div.
        return 'login was blocked (2FA / CAPTCHA / login limiter), or the credentials are wrong.';
    }

    private function fetchNonce(CookieJar $jar): string
    {
        $response = $this->request('GET', '/wp-admin/admin-ajax.php?action=rest-nonce', [
            'cookies' => $jar,
        ]);

        $nonce = trim((string) $response->getBody());

        // Real WP nonces are NONCE_LENGTH chars (default 10) of hex. WP
        // signals failure with two sentinel values that we must reject:
        //   "-1" — check_ajax_referer / nonce-check failure
        //   "0"  — admin-ajax fall-through for actions with no nopriv
        //          handler (i.e. user isn't logged in despite our cookies)
        // Both are caught by the >=10-char hex requirement, which also
        // rejects HTML wrappers, plugin debug output, etc.
        if ($response->getStatusCode() !== 200 || !preg_match('/^[a-f0-9]{10,}$/i', $nonce)) {
            throw new WordPressClientException(
                "Could not obtain REST nonce — the account may lack admin access, or a security plugin is blocking admin-ajax.php (got: '{$nonce}').",
                httpStatus: $response->getStatusCode(),
                rawBody:    $nonce,
            );
        }

        return $nonce;
    }

    private function postDraft(string $title, string $content, CookieJar $jar, string $nonce): int
    {
        $response = $this->request('POST', '/wp-json/wp/v2/posts', [
            'cookies' => $jar,
            'headers' => [
                'Accept'     => 'application/json',
                'X-WP-Nonce' => $nonce,
            ],
            'json' => [
                'title'   => $title,
                'content' => $content,
                'status'  => 'draft',
            ],
        ]);

        $httpStatus = $response->getStatusCode();
        $rawBody    = (string) $response->getBody();
        $decoded    = json_decode($rawBody, true);

        // Coerce non-array results (scalar JSON like `"Forbidden"` or 42,
        // invalid JSON) to null — fromHttp expects ?array and downstream
        // logic treats null as "no JSON body".
        if (!is_array($decoded)) {
            $decoded = null;
        }

        if ($httpStatus >= 200 && $httpStatus < 300 && isset($decoded['id'])) {
            return (int) $decoded['id'];
        }

        throw WordPressClientException::fromHttp($httpStatus, $decoded, $rawBody);
    }

    /**
     * Shared request wrapper: prepends baseUrl, injects User-Agent,
     * disables Guzzle's non-2xx exceptions, and translates transport
     * failures into WordPressClientException.
     */
    private function request(string $method, string $path, array $options): ResponseInterface
    {
        $url = rtrim($this->baseUrl, '/') . $path;
        $options['http_errors'] = false;
        $options['headers']     = ($options['headers'] ?? []) + ['User-Agent' => self::USER_AGENT];

        try {
            return $this->http->request($method, $url, $options);
        } catch (ConnectException $e) {
            throw WordPressClientException::fromConnect($e);
        } catch (GuzzleException $e) {
            throw new WordPressClientException('Request failed: ' . $e->getMessage());
        }
    }
}
