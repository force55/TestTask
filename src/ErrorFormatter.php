<?php

declare(strict_types=1);

namespace WpDraft;

final class ErrorFormatter
{
    public function format(WordPressClientException $e): string
    {
        // No HTTP status — network-level failure. The message is already
        // user-friendly (built by WordPressClientException::fromConnect).
        if ($e->httpStatus === null) {
            return $e->getMessage();
        }

        if ($e->decoded === null) {
            // Explicit message set by the client (e.g. login or nonce
            // failure) — trust it as-is, no status-based hint guessing.
            if ($e->getMessage() !== '') {
                return "HTTP {$e->httpStatus}: {$e->getMessage()}";
            }

            // No JSON, no explicit message — likely an HTML error page
            // from a CDN / WAF / nginx. Extract a short readable snippet.
            $hint    = $this->hintForHttpStatus($e->httpStatus);
            $snippet = $this->snippet($e->rawBody ?? '');
            if ($snippet !== '') {
                return "HTTP {$e->httpStatus}: non-JSON response: {$snippet}{$hint}";
            }

            return "HTTP {$e->httpStatus}: empty response{$hint}";
        }

        // JSON body — code-based hint wins, status-based is the fallback.
        $hint     = $this->hintForWpCode($e->wpCode) ?? $this->hintForHttpStatus($e->httpStatus);
        $codePart = $e->wpCode !== null ? " [{$e->wpCode}]" : '';

        // Skip the colon+message when the JSON body had no "message" field —
        // otherwise we'd render "HTTP 500:  — server error..." (double space).
        if ($e->getMessage() === '') {
            return "HTTP {$e->httpStatus}{$codePart}{$hint}";
        }

        return "HTTP {$e->httpStatus}{$codePart}: {$e->getMessage()}{$hint}";
    }

    private function snippet(string $rawBody): string
    {
        $stripped = preg_replace('#<(script|style)[^>]*>.*?</\1>#is', '', $rawBody) ?? $rawBody;
        $snippet  = trim(preg_replace('/\s+/', ' ', strip_tags($stripped)) ?? '');

        return $snippet === '' ? '' : mb_substr($snippet, 0, 200);
    }

    /**
     * Map known WordPress error codes to hints. Code-based detection wins
     * over status-based, because plugins lie about status (some return
     * HTTP 500 with code "incorrect_password" on a wrong password instead
     * of a proper 401).
     */
    private function hintForWpCode(?string $code): ?string
    {
        return match ($code) {
            'incorrect_password',
            'invalid_username',
            'empty_username'        => ' — wrong login or password.',
            'rest_cannot_create',
            'rest_forbidden'        => ' — user lacks permission to create posts.',
            'rest_no_route'         => ' — REST endpoint not found. Are pretty permalinks enabled?',
            default                 => null,
        };
    }

    private function hintForHttpStatus(int $httpStatus): string
    {
        return match (true) {
            $httpStatus === 401 => ' — REST API rejected the session — nonce may have expired or been invalidated.',
            $httpStatus === 403 => ' — user lacks permission to create posts (or the request was blocked by a WAF).',
            $httpStatus === 404 => ' — REST endpoint not found. Is this a WordPress site? Are pretty permalinks enabled?',
            $httpStatus >= 500  => ' — server error, try again later.',
            default             => '',
        };
    }
}
