<?php

declare(strict_types=1);

namespace WpDraft;

use DateTimeImmutable;
use DateTimeInterface;
use GuzzleHttp\Client as GuzzleClient;

final class CreateDraftCommand
{
    private const CONNECT_TIMEOUT_SEC = 5.0;
    private const REQUEST_TIMEOUT_SEC = 15.0;

    public function __construct(
        private readonly ErrorFormatter $errorFormatter = new ErrorFormatter(),
    ) {
    }

    public function run(array $argv): int
    {
        if (count($argv) < 4) {
            $cmd = basename($argv[0]);
            fwrite(STDERR, "Usage: php {$cmd} <site-url> <login> <password>\n");

            return 1;
        }

        [$site, $login, $password] = [$argv[1], $argv[2], $argv[3]];

        // FILTER_VALIDATE_URL also accepts mailto:/ftp:/... — require http(s)
        // explicitly, otherwise Guzzle throws an InvalidArgumentException
        // that bypasses our client's error handling.
        if (!filter_var($site, FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', $site)) {
            return $this->fail("Invalid site URL: '{$site}' — must start with http:// or https://");
        }

        $client = new WordPressClient(
            http: new GuzzleClient([
                'connect_timeout' => self::CONNECT_TIMEOUT_SEC,
                'timeout'         => self::REQUEST_TIMEOUT_SEC,
            ]),
            baseUrl:  $site,
            username: $login,
            password: $password,
        );

        $timestamp = (new DateTimeImmutable())->format(DateTimeInterface::ATOM);

        try {
            $postId = $client->createDraft(
                title:   "Test draft ({$timestamp})",
                content: 'Draft post created via WordPress REST API.',
            );
        } catch (WordPressClientException $e) {
            return $this->fail($this->errorFormatter->format($e));
        }

        echo "Draft created. Post ID: {$postId}\n";

        return 0;
    }

    private function fail(string $message): int
    {
        fwrite(STDERR, "Error: {$message}\n");

        return 1;
    }
}
