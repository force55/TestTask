# WordPress Draft Creator

A small PHP CLI script that creates a draft post on a WordPress site via the
REST API, authenticating with the site's regular username and password.
**No WordPress-side plugin or configuration is required** — the script uses
the same browser-style flow the WP admin UI uses (login form → session
cookies → REST nonce).

## Requirements

- PHP 8.1+
- Composer
- A WordPress site reachable over HTTP/HTTPS with the standard `wp-login.php`
  and `wp-admin/admin-ajax.php` endpoints exposed (default WP setup — nothing
  to install)
- An account with `edit_posts` capability (Author, Editor, or Administrator)

## Install

```bash
composer install
```

## Usage

```bash
php create-draft.php <site-url> <login> <password>
```

Example:

```bash
php create-draft.php https://example.com admin 'p@ssw0rd'
```

On success the script prints the created post ID and exits with code `0`:

```
Draft created. Post ID: 142
```

On failure it prints a short error to stderr and exits with code `1`. Examples:

```
Error: HTTP 200: Login failed: The password you entered for the username admin is incorrect.

Error: Cannot resolve host — check the site URL.

Error: Connection timed out.

Error: Could not obtain REST nonce — the account may lack admin access, or a security plugin is blocking admin-ajax.php (got: '-1').

Error: HTTP 403 [rest_cannot_create]: Sorry, you are not allowed to create posts as this user. — user lacks permission to create posts.
```

## How authentication works

The WordPress REST API does **not** accept the user's regular password via
HTTP Basic Auth out of the box (Basic Auth would normally require the
`WP-API/Basic-Auth` plugin, which has to be installed manually). Instead,
this script replicates the flow the WP admin browser uses, which works on
any stock WordPress install:

1. **Login** — `POST /wp-login.php` with `log`, `pwd`, `wp-submit`,
   `testcookie=1`. WP responds with a `302` redirect and sets the
   `wordpress_logged_in_*` cookie, which we capture in a Guzzle `CookieJar`.
   Login failure shows up as a `200` with `<div id="login_error">` — we
   parse the message out of it.
2. **REST nonce** — `GET /wp-admin/admin-ajax.php?action=rest-nonce` with
   the session cookies. WP returns a 10-character hex nonce on success,
   `-1` for unauthenticated requests.
3. **Create draft** — `POST /wp-json/wp/v2/posts` with the session cookies
   plus `X-WP-Nonce: <nonce>` header, JSON body `{title, content, status:
   "draft"}`.

### Caveats

The flow assumes a vanilla login form. It will not work if the site has:

- **Two-factor authentication** (Wordfence 2FA, miniOrange 2FA, etc.) —
  the login POST would land on the 2FA challenge page instead of the
  admin redirect
- **CAPTCHA on wp-login.php** (Google reCAPTCHA plugins, etc.)
- **Login rate limiting** that locks out after a few failed attempts
  (Limit Login Attempts, Wordfence)
- **`admin-ajax.php` blocked** by a security plugin or firewall rule
- **WordPress multisite** where subsite logins redirect to the network's
  primary domain — cookies are host-scoped, so the session set on the
  primary domain won't come back on requests to the subsite's REST API

In any of those cases the script will fail with a clear message at the
login or nonce step.

**Supported:** subdirectory installs (`https://example.com/blog/`) work
out of the box — the script appends `/wp-login.php`, `/wp-admin/...`, and
`/wp-json/...` to whatever base URL you provide, so any single-site WP
install is fine regardless of the path prefix.

## Error handling

| Scenario                            | How it's handled                                                                                |
|-------------------------------------|-------------------------------------------------------------------------------------------------|
| Site unreachable / DNS              | `ConnectException` → "Cannot resolve host" / "Connection refused"                               |
| Timeout                             | `connect_timeout = 5s`, `timeout = 15s` per request → "Connection timed out."                   |
| Wrong login/password                | WP's login form error parsed from `<div id="login_error">` → "Login failed: ..."                |
| 2FA / CAPTCHA / login limiter       | Login POST returns 200 without auth cookie → generic "Login failed" with hint                   |
| Account lacks admin access          | `admin-ajax.php?action=rest-nonce` returns `-1` → "Could not obtain REST nonce..."              |
| Account lacks `edit_posts`          | REST returns `403` + `rest_cannot_create` → "user lacks permission to create posts"             |
| Not a WP site / no API              | WP code `rest_no_route` or HTTP `404` → hint about permalinks / wrong URL                       |
| Non-JSON error body (CDN / WAF)     | HTML page extracted to a short text snippet                                                     |
| Server error                        | HTTP `5xx` (with no recognised WP code) → "server error, try again later"                       |

When a JSON body is present, WordPress error codes take precedence over HTTP
status, because plugins lie about status (e.g. some return HTTP 500 with
`incorrect_password` instead of 401).

## Tests

```bash
composer test
# or:
vendor/bin/phpunit
```

15 tests / 50 assertions, all mocked via Guzzle's `MockHandler` — no real
network calls happen. The suite covers:

- the full 3-step happy path (login → nonce → post), asserting request
  shape and the `X-WP-Nonce` header
- login failure with `<div id="login_error">` parsing
- login response without an error block (2FA / CAPTCHA fall-through case)
- nonce endpoint returning `-1`
- REST-level permission failure on post creation
- network-level `ConnectException`
- scalar JSON body (`"Forbidden"`) regression test
- HTML-page response (CDN / WAF) snippet extraction
- numeric WP error code coercion to string

## Security note

Passing a password as a CLI argument exposes it in shell history and in
`ps` output. For a real production use case, prefer reading the password
from `stdin`, an environment variable, or a secrets manager. This script
keeps the CLI-argument approach because the task asks for the simplest
possible interface.

## Project layout

```
create-draft.php                       — thin entry point (parses argv, runs the command)
src/
  CreateDraftCommand.php               — CLI orchestration: validation, exit codes
  WordPressClient.php                  — 3-step browser-flow client (login → nonce → post)
  WordPressClientException.php         — typed exception carrying httpStatus / wpCode / rawBody
  ErrorFormatter.php                   — converts exceptions into human-readable CLI messages
tests/
  WordPressClientTest.php              — PHPUnit tests for the 3-step flow (mocked Guzzle)
  ErrorFormatterTest.php               — PHPUnit tests for error formatting and hint logic
composer.json                          — dependencies + PSR-4 autoload + `composer test` shortcut
composer.lock                          — pinned versions (committed for reproducible installs)
phpunit.xml.dist                       — PHPUnit configuration
README.md                              — this file
.gitignore                             — vendor / IDE / OS / test cache
```

Each class has one job: `WordPressClient` knows the WP login / nonce / REST
shape, `ErrorFormatter` turns exceptions into terminal strings,
`CreateDraftCommand` does CLI ergonomics (argv parsing, exit codes), and
the entry script is small enough to fit on one screen. `ClientInterface`
is injected into `WordPressClient`, so tests swap in `MockHandler` without
touching the network.
