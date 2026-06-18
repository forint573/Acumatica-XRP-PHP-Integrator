<?php

declare(strict_types=1);

namespace Megzo\Acumatica\Exceptions;

/**
 * Thrown for any failure while talking to the Acumatica ERP REST API:
 * authentication failures, transport (cURL) errors, and non-2xx responses.
 *
 * When the error comes from an HTTP response, $statusCode holds the HTTP status
 * and $responseBody holds the raw body Acumatica returned (it returns a JSON
 * object describing validation/exception details).
 *
 * Use {@see summarize()} to turn that raw body into one short, human-readable
 * reason — Acumatica buries the actual cause in places the HTTP status line and
 * the top-level `message` never reveal (per-field `error` props and nested
 * `innerException` chains). Folding that into your logged message is the
 * difference between "failed with HTTP 422" and "CustomerClass 'X' cannot be
 * found in the system."
 */
class AcumaticaException extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $statusCode = 0,
        public readonly ?string $responseBody = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $statusCode, $previous);
    }

    /**
     * Distil Acumatica's error response body into a short, human-readable reason.
     *
     * Acumatica spreads the real cause across several shapes depending on the failure:
     *  - validation:  `modelState` (field => [messages])
     *  - contract PUT: the body echoes the entity with an `error` property on each
     *                  offending field — the top-level `message` is only a generic
     *                  wrapper ("… raised at least one error. Please review the errors.")
     *  - HTTP 500:     the useful text sits in a nested `innerException.exceptionMessage`,
     *                  while the outer `exceptionMessage` is just "Operation failed."
     *  - OAuth:        `{"error":"invalid_grant","error_description":"…"}`
     *
     * This walks all of them, puts the most specific text first, redacts anything
     * credential-shaped, scrubs invalid UTF-8, and caps the length so it fits a
     * typical log / `last_error` column.
     *
     * Returns '' when there's nothing usable (so callers can fall back to the HTTP line).
     */
    public static function summarize(?string $body, int $max = 600): string
    {
        $body = trim((string) $body);
        if ($body === '') {
            return '';
        }

        $decoded = json_decode($body, true);
        if (is_array($decoded)) {
            $parts = [];

            // Per-field validation errors (most specific) — Acumatica uses `modelState`.
            foreach (['modelState', 'ModelState'] as $key) {
                if (!empty($decoded[$key]) && is_array($decoded[$key])) {
                    foreach ($decoded[$key] as $field => $msgs) {
                        $msgs    = is_array($msgs) ? $msgs : [$msgs];
                        $parts[] = (is_string($field) && $field !== '' ? $field . ': ' : '') . implode('; ', array_map('strval', $msgs));
                    }
                }
            }

            // Contract per-field errors: the body echoes the entity with an "error"
            // property on each offending field (e.g.
            // {"CustomerClass":{"value":"X","error":"… cannot be found …"}}) and/or a
            // nested linked entity. Walk the whole body and collect every field "error".
            $fieldErrors = [];
            self::collectFieldErrors($decoded, $fieldErrors);
            foreach ($fieldErrors as $fe) {
                $parts[] = $fe;
            }

            // OAuth/identity errors: {"error":"invalid_grant","error_description":"…"}.
            foreach (['error_description'] as $key) {
                if (!empty($decoded[$key]) && is_string($decoded[$key])) {
                    $parts[] = $decoded[$key];
                    break;
                }
            }

            // Every exceptionMessage in the tree, INCLUDING nested innerException chains.
            // On a HTTP 500 the top-level exceptionMessage is a useless wrapper ("Operation
            // failed.") while the REAL cause sits in innerException.exceptionMessage (and
            // sometimes one level deeper). Collecting them all and joining surfaces it.
            $exMsgs = [];
            self::collectExceptionMessages($decoded, $exMsgs);
            foreach ($exMsgs as $m) {
                $parts[] = $m;
            }

            // Last-resort generic wrapper if nothing more specific was found.
            if (!$parts) {
                foreach (['message', 'Message'] as $key) {
                    if (!empty($decoded[$key]) && is_string($decoded[$key])) {
                        $parts[] = $decoded[$key];
                        break;
                    }
                }
            }

            // Specific field/inner errors first; duplicates de-dupe out.
            $text = trim(implode(' | ', array_values(array_unique(array_filter($parts)))));
            if ($text !== '') {
                return self::clip($text, $max);
            }
        }

        // Not JSON (HTML error page, plain text) — return a trimmed snippet.
        return self::clip(preg_replace('/\s+/', ' ', $body), $max);
    }

    /**
     * Recursively gather Acumatica's per-field "error" strings, labelling each with the
     * field path it sits under (e.g. "CustomerClass: 'Customer Class' cannot be found.").
     * The contract API attaches an `error` key to the offending field object rather than a
     * flat list, so a generic top-level wrapper is all `message`/`exceptionMessage` carry.
     *
     * @param array<mixed>  $node
     * @param array<string> $out
     */
    private static function collectFieldErrors(array $node, array &$out, string $path = '', int $depth = 0): void
    {
        if ($depth > 8 || count($out) > 25) {
            return;
        }
        foreach ($node as $key => $val) {
            if ($key === 'error' && is_string($val) && trim($val) !== '') {
                $out[] = ($path !== '' ? $path . ': ' : '') . trim($val);
            } elseif (is_array($val)) {
                $childPath = is_string($key) && $key !== 'value' ? ($path !== '' ? $path . '.' . $key : $key) : $path;
                self::collectFieldErrors($val, $out, $childPath, $depth + 1);
            }
        }
    }

    /**
     * Recursively gather every `exceptionMessage` in the body, following innerException
     * chains. A HTTP 500 wraps the real cause in nested inner exceptions; the outermost
     * message ("Operation failed.") is useless on its own.
     *
     * @param array<mixed>  $node
     * @param array<string> $out
     */
    private static function collectExceptionMessages(array $node, array &$out, int $depth = 0): void
    {
        if ($depth > 8 || count($out) > 12) {
            return;
        }
        foreach ($node as $key => $val) {
            if (($key === 'exceptionMessage' || $key === 'ExceptionMessage') && is_string($val) && trim($val) !== '') {
                $out[] = trim($val);
            } elseif (is_array($val)) {
                self::collectExceptionMessages($val, $out, $depth + 1);
            }
        }
    }

    private static function clip(string $s, int $max): string
    {
        // Scrub invalid UTF-8 — otherwise htmlspecialchars()/esc() blanks the whole string
        // when the message is rendered, hiding the diagnostic we went to surface.
        if (!mb_check_encoding($s, 'UTF-8')) {
            $s = mb_convert_encoding($s, 'UTF-8', 'UTF-8');
        }

        // Redact anything credential-shaped before it reaches a log or a UI. The OAuth token
        // request POSTs client_secret + password as a form body; a fronting proxy/WAF/debug
        // page could reflect that body back in a non-JSON error response — neutralise it.
        $s = preg_replace('/\bBearer\s+[A-Za-z0-9._\-]+/i', 'Bearer [REDACTED]', $s) ?? $s;
        $s = preg_replace(
            '/\b(client_secret|client_id|password|pwd|access_token|refresh_token|secret|authorization)\b(\s*[=:]\s*)[^\s&"\']+/i',
            '$1$2[REDACTED]',
            $s,
        ) ?? $s;

        $s = trim($s);

        return mb_strlen($s) > $max ? mb_substr($s, 0, $max - 1) . '…' : $s;
    }
}
