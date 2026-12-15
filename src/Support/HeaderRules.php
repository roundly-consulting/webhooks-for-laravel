<?php

declare(strict_types=1);

namespace RoundlyConsulting\Webhooks\Support;

use RoundlyConsulting\Webhooks\Exceptions\InvalidEndpointException;

/**
 * Custom outbound headers: RFC 9110 token names, no control bytes but tab in values, ≤ 20 headers, ≤ 8 KB.
 * Framing, signature and proxy headers are never settable; `host` and `authorization` only when
 * `webhooks.outbound.headers.allowed_overrides` lists them (`host` only with the SSRF guard off).
 *
 * @internal
 */
final class HeaderRules
{
    private const array ALWAYS_RESERVED = [
        'content-length', 'content-type', 'transfer-encoding', 'connection', 'te', 'upgrade', 'cookie',
        'content-digest', 'keep-alive', 'expect', 'trailer',
    ];

    private const array OVERRIDABLE = ['host', 'authorization'];

    /**
     * @param  array<array-key, mixed>  $headers
     * @return array<string, string> lower-cased names
     *
     * @throws InvalidEndpointException
     */
    public static function validate(array $headers): array
    {
        if (count($headers) > 20) {
            throw InvalidEndpointException::header('too_many');
        }

        $valid = [];
        $size = 0;
        $overrides = WebhooksConfig::allowedHeaderOverrides();

        foreach ($headers as $name => $value) {
            $problem = self::problem($name, $value, $overrides);

            // (The string checks only restate what problem() verified, for the types.)
            if ($problem !== null || ! is_string($name) || ! is_string($value)) {
                throw InvalidEndpointException::header($problem ?? 'value');
            }

            $size += strlen($name) + strlen($value);
            $valid[strtolower($name)] = $value;
        }

        if ($size > 8192) {
            throw InvalidEndpointException::header('too_large');
        }

        return $valid;
    }

    /**
     * The stored headers that may still be sent — re-checked on every attempt, so a revoked
     * override (or a row written around the actions) is dropped, never sent.
     *
     * @param  array<array-key, mixed>  $headers
     * @return array<string, string> lower-cased names
     */
    public static function sendable(array $headers): array
    {
        $overrides = WebhooksConfig::allowedHeaderOverrides();
        $sendable = [];

        foreach ($headers as $name => $value) {
            if (is_string($name) && is_string($value) && self::problem($name, $value, $overrides) === null) {
                $sendable[strtolower($name)] = $value;
            }
        }

        return $sendable;
    }

    /**
     * @param  list<string>  $overrides
     */
    private static function problem(mixed $name, mixed $value, array $overrides): ?string
    {
        if (! is_string($name) || preg_match('/^[!#$%&\'*+.^_`|~0-9A-Za-z-]{1,128}$/D', $name) !== 1) {
            return 'name';
        }

        $lower = strtolower($name);

        // Any byte the HTTP layer refuses (control bytes but tab, DEL): stored, it would fail every
        // delivery without ever disabling the endpoint.
        if (! is_string($value) || preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $value) === 1) {
            return 'value';
        }

        // `host` only with the SSRF guard off: the guard always sends the vetted host.
        $overridable = in_array($lower, self::OVERRIDABLE, true) && in_array($lower, $overrides, true)
            && ! ($lower === 'host' && WebhooksConfig::ssrfEnabled());

        if (self::reserved($lower) && ! $overridable) {
            return 'reserved';
        }

        return null;
    }

    public static function reserved(string $name): bool
    {
        return in_array($name, self::ALWAYS_RESERVED, true)
            || in_array($name, self::OVERRIDABLE, true)
            || str_starts_with($name, 'webhook-')
            || str_starts_with($name, 'signature')
            || str_starts_with($name, 'proxy-');
    }

    /**
     * Headers that carry a credential or a signature — never stored, never logged.
     */
    public static function secretBearing(string $name): bool
    {
        return in_array($name, ['authorization', 'cookie', 'set-cookie', 'proxy-authorization', 'webhook-signature'], true)
            || str_starts_with($name, 'signature')
            || str_contains($name, 'token')
            || str_contains($name, 'secret')
            || str_contains($name, 'signature')
            || str_contains($name, 'api-key');
    }
}
