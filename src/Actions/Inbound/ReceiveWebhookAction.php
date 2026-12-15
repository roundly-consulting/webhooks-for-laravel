<?php

declare(strict_types=1);

namespace RoundlyConsulting\Webhooks\Actions\Inbound;

use Closure;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Request;
use JsonException;
use RoundlyConsulting\Crypto\Facades\Crypto;
use RoundlyConsulting\Sentinel\DataTransferObjects\IdempotentResult;
use RoundlyConsulting\Sentinel\Exceptions\IdempotencyKeyReusedException;
use RoundlyConsulting\Sentinel\Exceptions\IdempotencyRequestInProgressException;
use RoundlyConsulting\Sentinel\Exceptions\IdempotentResponseUnavailableException;
use RoundlyConsulting\Sentinel\SentinelManager;
use RoundlyConsulting\Webhooks\Accessors\SchemeRegistry;
use RoundlyConsulting\Webhooks\DataTransferObjects\AcceptedDelivery;
use RoundlyConsulting\Webhooks\DataTransferObjects\VerifiedWebhook;
use RoundlyConsulting\Webhooks\Enums\DuplicateResponse;
use RoundlyConsulting\Webhooks\Enums\RejectionReason;
use RoundlyConsulting\Webhooks\Events\WebhookRejected;
use RoundlyConsulting\Webhooks\Exceptions\PayloadSanitizerException;
use RoundlyConsulting\Webhooks\Exceptions\WebhookSignatureException;
use RoundlyConsulting\Webhooks\Http\Problem;
use RoundlyConsulting\Webhooks\Models\InboundEndpoint;
use RoundlyConsulting\Webhooks\Schemes\Rfc9421Scheme;
use RoundlyConsulting\Webhooks\Support\InboundLimiter;
use RoundlyConsulting\Webhooks\Support\Keys;
use RoundlyConsulting\Webhooks\Support\ModelSeams;
use RoundlyConsulting\Webhooks\Support\UrlKeys;
use RoundlyConsulting\Webhooks\Support\WebhooksConfig;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * The inbound pipeline, in a fixed order — the first failure wins, and none of them stores or
 * queues anything:
 *
 *  1. key shape (404) · 2. endpoint lookup — unknown, deleted and disabled all 404 ·
 *  3. rejection guard per endpoint + IP (429) · 4. size (413) · 5. content type (415) ·
 *  5b. per-endpoint limit on verified deliveries (429 — checked here, spent only by a verified
 *  delivery) · 6. signature + timestamp (401; an RFC 9421 nonce checked unused, not yet
 *  recorded) · 7. JSON decode, arrays only (400) · 8. replay / idempotency (200 duplicate or
 *  409) · 9. store + commit the nonce (a copy that lost it: replayed) + queue → 202.
 *
 * Size and content type run before the signature, so an unauthenticated caller cannot make the
 * app compute MACs over megabytes. The delivery limit runs before it too: a signature verified
 * and then refused would have used up its RFC 9421 nonce, and the sender's retry would be
 * refused as a replay. Processing never happens here — only on the queue.
 */
final readonly class ReceiveWebhookAction
{
    public function __construct(
        private VerifyInboundRequestAction $verify,
        private AcceptInboundDeliveryAction $accept,
        private InboundLimiter $limiter,
        private SentinelManager $sentinel,
        private Dispatcher $events,
        private SchemeRegistry $schemes,
    ) {}

    public function execute(string $key, Request $request): Response
    {
        if (! UrlKeys::valid($key)) {
            return Problem::response(RejectionReason::NotFound);
        }

        $endpoint = ModelSeams::inboundEndpoint()::query()->where('url_key', $key)->first();

        // Unknown keys fire nothing: a stranger cannot spam the host's listeners.
        if ($endpoint === null) {
            return Problem::response(RejectionReason::NotFound);
        }

        if (! $endpoint->enabled) {
            return $this->refuse($endpoint, $request, RejectionReason::EndpointDisabled, hit: false);
        }

        $ip = $request->ip() ?? 'unknown';
        $wait = $this->limiter->rejectionsExhausted(Keys::of($endpoint), $ip);

        if ($wait !== null) {
            return $this->rateLimited($endpoint, $request, 'rej:'.Keys::of($endpoint).':'.$ip, $wait);
        }

        $limit = min($endpoint->max_payload_bytes ?? WebhooksConfig::inboundMaxPayloadBytes(), WebhooksConfig::inboundPayloadCeiling());
        $declared = $request->headers->get('Content-Length');

        if (is_string($declared) && ctype_digit($declared) && (int) $declared > $limit) {
            return $this->refuse($endpoint, $request, RejectionReason::PayloadTooLarge);
        }

        $body = self::readBody($request, $limit);

        if ($body === null) {
            return $this->refuse($endpoint, $request, RejectionReason::PayloadTooLarge);
        }

        if (! self::acceptsContentType($request, $endpoint)) {
            return $this->refuse($endpoint, $request, RejectionReason::UnsupportedContentType);
        }

        $wait = $this->limiter->deliveriesExhausted(Keys::of($endpoint), $endpoint->rate_limit_per_minute ?? WebhooksConfig::inboundRateLimit());

        if ($wait !== null) {
            return $this->rateLimited($endpoint, $request, 'del:'.Keys::of($endpoint), $wait);
        }

        try {
            // Its single use (an RFC 9421 nonce) is committed only with the stored delivery.
            $verified = $this->verify->execute($endpoint, $request, $body, deferCommit: true);
        } catch (WebhookSignatureException $exception) {
            return $this->signatureRefused($endpoint, $request, $exception);
        }

        $this->limiter->hitDelivery(Keys::of($endpoint));

        $payload = self::decode($body);

        if ($payload === null) {
            return $this->refuse($endpoint, $request, RejectionReason::InvalidPayload);
        }

        $idempotencyKey = self::idempotencyKey($verified, $request);

        // No delivery id at all (a scheme without one, and no Idempotency-Key): a malformed request.
        if ($idempotencyKey === null) {
            return $this->refuse($endpoint, $request, RejectionReason::MissingId, hit: false, status: 400);
        }

        try {
            $result = $this->store($endpoint, $verified, $idempotencyKey, $payload, self::headers($request), $body);
        } catch (IdempotencyKeyReusedException) {
            return $this->refuse($endpoint, $request, RejectionReason::IdempotencyKeyReused, hit: false);
        } catch (IdempotencyRequestInProgressException) {
            return Problem::response(RejectionReason::InProgress, ['Retry-After' => '1']);
        } catch (PayloadSanitizerException) {
            return Problem::response(RejectionReason::SanitizerFailed);
        } catch (WebhookSignatureException $exception) {
            // A concurrent copy committed the nonce first (or the window closed meanwhile): this
            // copy stored nothing, and is answered like any replay.
            return $this->signatureRefused($endpoint, $request, $exception);
        } catch (IdempotentResponseUnavailableException $exception) {
            // An earlier request stored the delivery but the store could not keep its result:
            // the retry is a duplicate when the delivery is there.
            if (! $this->accept->isStored($endpoint, $idempotencyKey)) {
                throw $exception;
            }

            return $this->duplicate();
        }

        if ($result->duplicate) {
            // A duplicate of a delivery stored while the queue was down queues it now.
            $this->accept->requeueStalled($endpoint, $idempotencyKey, $result->id);

            return $this->duplicate();
        }

        return Problem::accepted($result->id);
    }

    /**
     * The idempotency run: once per delivery id per endpoint, fingerprinted by the body digest.
     * An id the signature does not cover gets a second guard on the body itself, so a captured
     * delivery resent under a fresh id header is still a duplicate — unless the scheme already
     * refuses a second use of the request (a verified RFC 9421 nonce), where the guard would only
     * merge distinct deliveries that happen to share a body.
     *
     * @param  array<array-key, mixed>  $payload
     * @param  array<string, string>  $headers
     */
    private function store(InboundEndpoint $endpoint, VerifiedWebhook $verified, string $idempotencyKey, array $payload, array $headers, string $body): AcceptedDelivery
    {
        $digest = Crypto::digest()->hex($body);
        $scope = 'webhooks:in:'.Keys::of($endpoint);
        $ttl = WebhooksConfig::dedupeTtl();
        $stored = null;
        // The store keeps plain arrays: converted at this boundary, both ways.
        $accept = function () use ($endpoint, $verified, $idempotencyKey, $payload, $headers, $body, &$stored): array {
            $stored = $this->accept->execute($endpoint, $verified, $idempotencyKey, $payload, $headers, $body);

            return $stored->toStored();
        };
        $run = fn (): array => self::outcome($this->sentinel->idempotency()->run($idempotencyKey, $scope, $accept, $digest, $ttl))->toStored();

        try {
            return $this->guarded($endpoint, $verified, $run, $digest, $scope, $ttl);
        } catch (Throwable $exception) {
            // Stored and queued by this request, then the idempotency store failed to keep the
            // result: the delivery is accepted all the same (a retry is a duplicate).
            if (! $stored instanceof AcceptedDelivery || $stored->duplicate) {
                throw $exception;
            }

            report($exception);

            return $stored;
        }
    }

    /**
     * @param  Closure(): array<string, mixed>  $run
     */
    private function guarded(InboundEndpoint $endpoint, VerifiedWebhook $verified, Closure $run, string $digest, string $scope, int $ttl): AcceptedDelivery
    {
        // Signed only when the scheme supplied the id: an id-less verdict falls back to the
        // unsigned `Idempotency-Key`, whatever the scheme claims.
        if ($verified->replayProtected || ($verified->idIsSigned && $verified->deliveryId !== null && $verified->deliveryId !== '')) {
            return AcceptedDelivery::fromStored($run());
        }

        // No signed timestamp either: nothing bounds a replay in time, so the stored deliveries'
        // digests keep guarding after the idempotency store forgot the body.
        if ($verified->timestamp === null) {
            $guarded = fn (): array => self::storedTwin($endpoint, $digest)?->toStored() ?? $run();
        } else {
            $guarded = $run;

            // A timestamp checked against the tolerance refuses the captured request once it is
            // past it: a longer guard would only merge genuine deliveries that share a body. An
            // RFC 9421 `created` is bounded by the sentinel profile's max_age instead, so it keeps
            // the full TTL.
            if (! $this->schemes->resolve($endpoint->signature_scheme) instanceof Rfc9421Scheme) {
                $ttl = max(60, 2 * ($endpoint->tolerance_seconds ?? WebhooksConfig::tolerance()));
            }
        }

        return self::outcome($this->sentinel->idempotency()->run('body:'.$digest, $scope.':body', $guarded, $digest, $ttl));
    }

    /**
     * A delivery of this endpoint with the same body, still in the log.
     */
    private static function storedTwin(InboundEndpoint $endpoint, string $digest): ?AcceptedDelivery
    {
        $twin = ModelSeams::inboundDelivery()::query()
            ->where('endpoint_id', Keys::of($endpoint))
            ->where('payload_digest', $digest)
            ->first();

        return $twin === null ? null : new AcceptedDelivery($twin->public_id, true);
    }

    private static function outcome(IdempotentResult $result): AcceptedDelivery
    {
        return AcceptedDelivery::fromStored($result->value, $result->replayed);
    }

    /**
     * A replayed request is a duplicate when its delivery is stored (O-1); every other refusal
     * counts against the rejection guard.
     */
    private function signatureRefused(InboundEndpoint $endpoint, Request $request, WebhookSignatureException $exception): Response
    {
        if ($exception->reason() === RejectionReason::Replayed && $this->replayOfStored($endpoint, $request)) {
            return $this->duplicate();
        }

        return $this->refuse($endpoint, $request, $exception->reason());
    }

    private function duplicate(): Response
    {
        return WebhooksConfig::onDuplicate() === DuplicateResponse::Accept
            ? Problem::duplicate()
            : Problem::response(RejectionReason::Conflict);
    }

    private function refuse(InboundEndpoint $endpoint, Request $request, RejectionReason $reason, bool $hit = true, ?int $status = null): Response
    {
        if ($hit) {
            $this->limiter->hitRejection(Keys::of($endpoint), $request->ip() ?? 'unknown');
        }

        $this->announce($endpoint, $request, $reason, $status ?? $reason->status());

        return Problem::response($reason, status: $status);
    }

    private function rateLimited(InboundEndpoint $endpoint, Request $request, string $flag, int $wait): Response
    {
        if ($this->limiter->firstInWindow($flag)) {
            $this->announce($endpoint, $request, RejectionReason::RateLimited, 429);
        }

        return Problem::response(RejectionReason::RateLimited, ['Retry-After' => (string) $wait]);
    }

    private function announce(InboundEndpoint $endpoint, Request $request, RejectionReason $reason, int $status): void
    {
        $agent = $request->userAgent();

        $this->events->dispatch(new WebhookRejected(
            Keys::of($endpoint),
            $reason,
            $status,
            $request->ip(),
            $agent === null ? null : mb_substr($agent, 0, 255),
        ));
    }

    /**
     * An RFC 9421 nonce seen before is a duplicate only when its delivery is stored — sentinel
     * remembers a nonce as soon as the signature verifies, before any later step. The delivery
     * may be stored under its id header, its `Idempotency-Key` or (neither sent) its nonce.
     */
    private function replayOfStored(InboundEndpoint $endpoint, Request $request): bool
    {
        $options = $endpoint->scheme_options ?? [];
        // As the scheme reads it: trimmed, and blank means the default.
        $header = is_string($options['id_header'] ?? null) ? trim($options['id_header']) : '';
        $header = $header === '' ? Rfc9421Scheme::DEFAULT_ID_HEADER : $header;
        $keys = array_filter([
            self::normalised($request->headers->get($header)),
            // As the pipeline reads it: an `Idempotency-Key` counts only when accepted.
            WebhooksConfig::acceptIdempotencyHeader() ? self::normalised(self::headerKey($request)) : null,
            ...array_map(static fn (string $nonce): ?string => self::normalised('nonce:'.$nonce), self::nonces($request)),
        ]);

        return $keys !== [] && ModelSeams::inboundDelivery()::query()
            ->where('endpoint_id', Keys::of($endpoint))
            ->whereIn('idempotency_key', array_values($keys))
            ->exists();
    }

    /**
     * The `nonce` parameters of a request's `Signature-Input` (RFC 9651 strings, unescaped).
     *
     * @return list<string>
     */
    private static function nonces(Request $request): array
    {
        $input = $request->headers->get('Signature-Input');

        if (! is_string($input) || preg_match_all('/;\s*nonce="((?:[^"\\\\]|\\\\.)*)"/', $input, $matches) < 1) {
            return [];
        }

        return array_map(static fn (string $nonce): string => (string) preg_replace('/\\\\(.)/', '$1', $nonce), $matches[1]);
    }

    /**
     * The body, read at most `$limit + 1` bytes (a chunked body has no Content-Length); null
     * when it is over the limit.
     */
    private static function readBody(Request $request, int $limit): ?string
    {
        $stream = $request->getContent(true);
        $body = stream_get_contents($stream, $limit + 1);

        if (! is_string($body) || strlen($body) > $limit) {
            return null;
        }

        return $body;
    }

    private static function acceptsContentType(Request $request, InboundEndpoint $endpoint): bool
    {
        $header = $request->headers->get('Content-Type');

        if (! is_string($header)) {
            return false;
        }

        $type = strtolower(trim(explode(';', $header, 2)[0]));

        foreach ($endpoint->allowed_content_types ?? WebhooksConfig::inboundContentTypes() as $allowed) {
            $pattern = '#^'.str_replace('\*', '[a-z0-9!\#$&^_.+-]+', preg_quote($allowed, '#')).'$#D';

            if ($allowed === $type || preg_match($pattern, $type) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * JSON to arrays only (never objects), depth ≤ 64, big integers kept as strings. A scalar top
     * level is refused.
     *
     * @return array<array-key, mixed>|null
     */
    private static function decode(string $body): ?array
    {
        try {
            $decoded = json_decode($body, true, 64, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException) {
            return null;
        }

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * The scheme's delivery id wins (a signed id cannot be split by a forged header); else the
     * `Idempotency-Key` header when accepted.
     */
    private static function idempotencyKey(VerifiedWebhook $verified, Request $request): ?string
    {
        if ($verified->deliveryId !== null && $verified->deliveryId !== '') {
            return self::normalised($verified->deliveryId);
        }

        return WebhooksConfig::acceptIdempotencyHeader() ? self::normalised(self::headerKey($request)) : null;
    }

    /**
     * An `Idempotency-Key` header: an RFC 9651 string (`"…"`) or a bare token.
     */
    private static function headerKey(Request $request): ?string
    {
        $value = $request->headers->get('Idempotency-Key');

        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        if (strlen($value) >= 2 && str_starts_with($value, '"') && str_ends_with($value, '"')) {
            $value = substr($value, 1, -1);
        }

        return trim($value);
    }

    /**
     * 1–255 printable ASCII bytes as is; longer (or other) keys become `sha256:<hex>`.
     */
    private static function normalised(?string $key): ?string
    {
        if ($key === null || trim($key) === '') {
            return null;
        }

        return strlen($key) <= 255 && preg_match('/^[\x20-\x7e]+$/D', $key) === 1
            ? $key
            : 'sha256:'.Crypto::digest()->hex($key);
    }

    /**
     * @return array<string, string>
     */
    private static function headers(Request $request): array
    {
        $headers = [];

        foreach ($request->headers->all() as $name => $values) {
            $first = $values[0] ?? null;

            if (is_string($first)) {
                $headers[strtolower($name)] = $first;
            }
        }

        return $headers;
    }
}
