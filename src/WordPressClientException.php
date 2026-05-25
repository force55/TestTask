<?php

declare(strict_types=1);

namespace WpDraft;

use GuzzleHttp\Exception\ConnectException;
use RuntimeException;

final class WordPressClientException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?int $httpStatus = null,
        public readonly ?string $wpCode = null,
        public readonly ?array $decoded = null,
        public readonly ?string $rawBody = null,
    ) {
        parent::__construct($message);
    }

    public static function fromConnect(ConnectException $e): self
    {
        // Guzzle doesn't expose cURL error codes in a stable way here,
        // so we match on the message text. Brittle in theory, fine in
        // practice — the default arm catches anything we miss.
        $message = $e->getMessage();

        $friendly = match (true) {
            str_contains($message, 'timed out'),
            str_contains($message, 'Operation timeout')      => 'Connection timed out.',
            str_contains($message, 'Could not resolve host'),
            str_contains($message, 'name resolution')        => 'Cannot resolve host — check the site URL.',
            str_contains($message, 'Connection refused')     => 'Connection refused — site may be down.',
            str_contains($message, 'SSL'),
            str_contains($message, 'certificate')            => 'SSL/TLS error: ' . $message,
            default                                          => 'Cannot reach site: ' . $message,
        };

        return new self($friendly);
    }

    public static function fromHttp(int $httpStatus, ?array $decoded, string $rawBody): self
    {
        // Coerce types defensively — WP plugins sometimes return numeric
        // codes or weird shapes, and we don't want a TypeError here.
        $wpCode = is_array($decoded) && isset($decoded['code'])    ? (string) $decoded['code']    : null;
        $rawMsg = is_array($decoded) && isset($decoded['message']) ? (string) $decoded['message'] : null;

        // WP often wraps error messages in HTML (<strong>, <a>, &amp;) —
        // strip it so terminal output stays readable.
        $message = $rawMsg !== null
            ? trim(html_entity_decode(strip_tags($rawMsg), ENT_QUOTES | ENT_HTML5))
            : '';

        return new self(
            message:    $message,
            httpStatus: $httpStatus,
            wpCode:     $wpCode,
            decoded:    $decoded,
            rawBody:    $rawBody,
        );
    }
}
