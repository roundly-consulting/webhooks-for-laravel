<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use GuzzleHttp\Psr7\Request as PsrRequest;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use RoundlyConsulting\Sentinel\DataTransferObjects\SigningOptions;
use RoundlyConsulting\Sentinel\Http\Signatures\MessageSigner;
use RoundlyConsulting\Sentinel\Keys\KeyStoreManager;
use RoundlyConsulting\Webhooks\Actions\Inbound\ReceiveWebhookAction;
use RoundlyConsulting\Webhooks\DataTransferObjects\IncomingWebhook;
use RoundlyConsulting\Webhooks\DataTransferObjects\OutgoingWebhook;
use RoundlyConsulting\Webhooks\DataTransferObjects\SanitizeContext;
use RoundlyConsulting\Webhooks\Enums\Direction;
use RoundlyConsulting\Webhooks\Enums\RejectionReason;
use RoundlyConsulting\Webhooks\Enums\SecretEncoding;
use RoundlyConsulting\Webhooks\Exceptions\DeliveryInProgressException;
use RoundlyConsulting\Webhooks\Exceptions\EndpointNotAcceptingException;
use RoundlyConsulting\Webhooks\Exceptions\EndpointNotFoundException;
use RoundlyConsulting\Webhooks\Exceptions\InvalidEndpointException;
use RoundlyConsulting\Webhooks\Exceptions\InvalidEventTypeException;
use RoundlyConsulting\Webhooks\Exceptions\PayloadPrunedException;
use RoundlyConsulting\Webhooks\Exceptions\PayloadTooLargeException;
use RoundlyConsulting\Webhooks\Exceptions\SecretRotationException;
use RoundlyConsulting\Webhooks\Exceptions\SigningUnavailableException;
use RoundlyConsulting\Webhooks\Exceptions\UnknownHandlerException;
use RoundlyConsulting\Webhooks\Exceptions\UnknownSchemeException;
use RoundlyConsulting\Webhooks\Exceptions\WebhooksException;
use RoundlyConsulting\Webhooks\Exceptions\WebhookSignatureException;
use RoundlyConsulting\Webhooks\Http\Problem;
use RoundlyConsulting\Webhooks\Http\Resources\InboundDeliveryResource;
use RoundlyConsulting\Webhooks\Http\Resources\InboundEndpointResource;
use RoundlyConsulting\Webhooks\Http\Resources\OutboundAttemptResource;
use RoundlyConsulting\Webhooks\Http\Resources\OutboundDeliveryResource;
use RoundlyConsulting\Webhooks\Http\Resources\OutboundEndpointResource;
use RoundlyConsulting\Webhooks\Models\InboundDelivery;
use RoundlyConsulting\Webhooks\Models\InboundEndpoint;
use RoundlyConsulting\Webhooks\Models\OutboundAttempt;
use RoundlyConsulting\Webhooks\Models\OutboundDelivery;
use RoundlyConsulting\Webhooks\Models\OutboundEndpoint;
use RoundlyConsulting\Webhooks\Schemes\DefaultScheme;
use RoundlyConsulting\Webhooks\Schemes\EndpointSecrets;
use RoundlyConsulting\Webhooks\Schemes\Rfc9421Scheme;
use RoundlyConsulting\Webhooks\Support\Backoff;
use RoundlyConsulting\Webhooks\Support\BodyReader;
use RoundlyConsulting\Webhooks\Support\EventTypes;
use RoundlyConsulting\Webhooks\Support\HeaderRules;
use RoundlyConsulting\Webhooks\Support\KeyRedactingSanitizer;
use RoundlyConsulting\Webhooks\Support\MacEngine;
use RoundlyConsulting\Webhooks\Support\OutboundDeliveries;
use RoundlyConsulting\Webhooks\Support\OutboundMessages;
use RoundlyConsulting\Webhooks\Support\Secrets;
use RoundlyConsulting\Webhooks\Support\UrlKeys;
use RoundlyConsulting\Webhooks\Tests\Fixtures\App\Models\Team;
use RoundlyConsulting\Webhooks\Tests\Support\FixedRandomizer;

/*
 * The contract fixtures the Rust twin (webhooks-for-rust-laravel) copies byte-identical: the
 * SQLite schema, Standard Webhooks verdicts, outbound bodies and ids, idempotency keys, backoff,
 * problem responses, secrets, header/event/key rules, the sanitizer, the body reader, inbound
 * payload decoding, the resources, exception messages and an RFC 9421 signed delivery. Run with
 * WEBHOOKS_WRITE_CONTRACT=1 to rewrite them.
 */

function webhooksContract(string $name, string $actual): void
{
    $path = __DIR__.'/../Fixtures/contract/'.$name;

    if (getenv('WEBHOOKS_WRITE_CONTRACT') === '1') {
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, $actual);
    }

    expect($actual)->toBe((string) file_get_contents($path), "contract fixture [{$name}]");
}

/** @param array<mixed> $value */
function webhooksContractJson(array $value): string
{
    return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)."\n";
}

/**
 * A private static method of a package class, for the pure rules it holds.
 */
function webhooksContractCall(string $class, string $method, mixed ...$arguments): mixed
{
    return (new ReflectionMethod($class, $method))->invoke(null, ...$arguments);
}

it('matches the schema contract fixture', function (): void {
    if (Schema::getConnection()->getDriverName() !== 'sqlite') {
        $this->markTestSkipped('The schema fixture comes from SQLite.');
    }

    $tables = [];

    foreach (['webhook_inbound_endpoints', 'webhook_inbound_deliveries', 'webhook_outbound_endpoints', 'webhook_outbound_deliveries', 'webhook_outbound_attempts'] as $table) {
        $indexes = array_map(static fn (array $index): array => [
            'name' => $index['name'],
            'columns' => $index['columns'],
            'unique' => (bool) $index['unique'],
            'primary' => (bool) $index['primary'],
        ], Schema::getIndexes($table));
        usort($indexes, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        $foreignKeys = array_map(static fn (array $key): array => [
            'columns' => $key['columns'],
            'foreign_table' => $key['foreign_table'],
            'foreign_columns' => $key['foreign_columns'],
            'on_update' => strtolower((string) $key['on_update']),
            'on_delete' => strtolower((string) $key['on_delete']),
        ], Schema::getForeignKeys($table));
        usort($foreignKeys, static fn (array $a, array $b): int => strcmp(implode(',', $a['columns']), implode(',', $b['columns'])));

        $tables[$table] = [
            'columns' => array_map(static fn (array $column): array => [
                'name' => $column['name'],
                'type' => strtolower((string) $column['type']),
                'nullable' => (bool) $column['nullable'],
                'default' => $column['default'],
                'auto_increment' => (bool) $column['auto_increment'],
            ], Schema::getColumns($table)),
            'indexes' => $indexes,
            'foreign_keys' => $foreignKeys,
        ];
    }

    webhooksContract('schema.sqlite.json', webhooksContractJson($tables));
});

it('matches the default scheme verdicts contract fixture', function (): void {
    $now = 1794139200;
    $id = 'msg_01JCDEF0000000000000000000';
    $body = '{"type":"invoice.paid","timestamp":"2026-11-08T12:00:00Z","data":{"invoice":42}}';
    $secrets = new EndpointSecrets([V3_SECRET, V2_SECRET], app(MacEngine::class));
    $sign = static fn (string $secret, string $at, string $signedBody = ''): string => documentedSignature($secret, $id, $at, $signedBody === '' ? $body : $signedBody);
    $current = $sign(V3_SECRET, (string) $now);
    $previous = $sign(V2_SECRET, (string) $now);
    $headers = static fn (array $overrides): array => array_filter([
        'webhook-id' => $id,
        'webhook-timestamp' => (string) $now,
        'webhook-signature' => $current,
        ...$overrides,
    ], static fn (mixed $value): bool => $value !== null);

    $cases = [
        'current secret' => $headers([]),
        'previous secret' => $headers(['webhook-signature' => $previous]),
        'both secrets' => $headers(['webhook-signature' => $current.' '.$previous]),
        'missing signature' => $headers(['webhook-signature' => null]),
        'blank signature' => $headers(['webhook-signature' => '   ']),
        'missing timestamp' => $headers(['webhook-timestamp' => null]),
        'empty timestamp' => $headers(['webhook-timestamp' => '']),
        'missing id' => $headers(['webhook-id' => null]),
        'letters in the timestamp' => $headers(['webhook-timestamp' => '17941392OO']),
        'thirteen digit timestamp' => $headers(['webhook-timestamp' => '1794139200000']),
        'twelve digit timestamp past year 9999' => $headers(['webhook-timestamp' => '999999999999']),
        'signed timestamp past the tolerance' => $headers(['webhook-timestamp' => (string) ($now - 301), 'webhook-signature' => $sign(V3_SECRET, (string) ($now - 301))]),
        'signed timestamp at the tolerance' => $headers(['webhook-timestamp' => (string) ($now - 300), 'webhook-signature' => $sign(V3_SECRET, (string) ($now - 300))]),
        'signed timestamp ahead within the tolerance' => $headers(['webhook-timestamp' => (string) ($now + 300), 'webhook-signature' => $sign(V3_SECRET, (string) ($now + 300))]),
        'id with a space' => $headers(['webhook-id' => 'msg 1']),
        'id of 256 characters' => $headers(['webhook-id' => str_repeat('a', 256)]),
        'oversized signature header' => $headers(['webhook-signature' => $current.str_repeat(' ', 4097)]),
        'nine entries' => $headers(['webhook-signature' => implode(' ', array_fill(0, 8, 'v1,AAAA')).' '.$current]),
        'eight entries' => $headers(['webhook-signature' => implode(' ', array_fill(0, 7, 'v1,AAAA')).' '.$current]),
        'unknown versions only' => $headers(['webhook-signature' => 'v2,'.substr($current, 3)]),
        'bad base64 before a good entry' => $headers(['webhook-signature' => 'v1,!!!! '.$current]),
        'tampered mac' => $headers(['webhook-signature' => 'v1,'.base64_encode(str_repeat("\0", 32))]),
        'extra spaces between entries' => $headers(['webhook-signature' => '  v1,AAAA    '.$previous.'  ']),
        'unpadded base64' => $headers(['webhook-signature' => rtrim($current, '=')]),
    ];

    $scheme = new DefaultScheme;
    $vectors = [];

    foreach ($cases as $name => $caseHeaders) {
        $request = new IncomingWebhook($caseHeaders, $body, CarbonImmutable::createFromTimestampUTC($now), str_repeat('k', 32), 300);

        try {
            $verdict = $scheme->verify($request, $secrets);
            $expected = [
                'id' => $verdict->deliveryId,
                'timestamp' => $verdict->timestamp?->getTimestamp(),
                'id_signed' => $verdict->idIsSigned,
                'slot' => $verdict->slot->value,
            ];
        } catch (WebhookSignatureException $exception) {
            $expected = ['reason' => $exception->reason()->value];
        }

        $vectors[] = ['name' => $name, 'headers' => $caseHeaders, 'expected' => $expected];
    }

    $signed = $scheme->sign(new OutgoingWebhook($id, CarbonImmutable::createFromTimestampUTC($now), $body, 'invoice.paid'), $secrets);

    webhooksContract('default-scheme-verdicts.json', webhooksContractJson([
        'now' => $now,
        'tolerance' => 300,
        'secrets' => [V3_SECRET, V2_SECRET],
        'body' => $body,
        'signed_headers' => $signed->headers,
        'vectors' => $vectors,
    ]));
});

it('matches the outbound messages contract fixture', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-08 12:00:00', 'UTC'));

    $payloads = [
        'a map' => ['invoice' => 42, 'paid' => true, 'note' => null],
        'unicode and slashes' => ['name' => 'Žluťoučký kůň', 'url' => 'https://example.com/a/b?c=d&e=f', 'emoji' => '🙂'],
        'floats' => ['one' => 1.0, 'tenth' => 0.1, 'third' => 1 / 3, 'big' => 1.5e300, 'tiny' => 1.0e-7, 'negative_zero' => -0.0, 'hundred' => 100.0, 'millions' => 12345678.5, 'e15' => 1.0e15, 'e16' => 1.0e16, 'e20' => 1.0e20, 'tenthousandth' => 0.0001, 'small' => 0.00001],
        'integers' => ['max' => PHP_INT_MAX, 'min' => PHP_INT_MIN, 'zero' => 0, 'negative' => -42],
        'escapes' => ['quote' => '"q"', 'backslash' => 'a\\b', 'controls' => "\x01\t\n\r\x08\x0c\x1f", 'line_separators' => "a\u{2028}b\u{2029}c", 'delete' => "\x7f", 'html' => '<a href="x">&amp;</a>\''],
        'nested' => ['order' => ['id' => 7, 'lines' => [['sku' => 'A', 'qty' => 2], ['sku' => 'B', 'qty' => 1]], 'tags' => []]],
        'a list' => [1, 'two', 3.5, false],
        'empty' => [],
    ];

    $bodies = [];

    foreach ($payloads as $name => $payload) {
        config()->set('webhooks.outbound.delivery.envelope', true);
        $enveloped = OutboundMessages::encode('invoice.paid', $payload);
        config()->set('webhooks.outbound.delivery.envelope', false);
        $bare = OutboundMessages::encode('invoice.paid', $payload);

        $bodies[] = [
            'name' => $name,
            'payload' => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR),
            'enveloped' => $enveloped,
            'bare' => $bare,
        ];
    }

    $ids = [];

    foreach ([[1, 'evt_1'], [1, 'evt_2'], [42, 'evt_1'], [42, 'order-42:paid'], [7, 'Ünïcode id'], [123456789, str_repeat('x', 255)]] as [$key, $id]) {
        $endpoint = new OutboundEndpoint;
        $endpoint->forceFill(['id' => $key]);
        $publicId = OutboundDeliveries::publicId($endpoint, $id);
        $delivery = (new OutboundDelivery)->forceFill(['public_id' => $publicId]);

        $ids[] = ['endpoint' => $key, 'id' => $id, 'public_id' => $publicId, 'webhook_id' => $delivery->webhookId()];
    }

    webhooksContract('outbound-messages.json', webhooksContractJson([
        'now' => '2026-11-08T12:00:00Z',
        'event_type' => 'invoice.paid',
        'bodies' => $bodies,
        'public_ids' => $ids,
        'ping' => OutboundMessages::encode('webhook.ping', ['ping' => true]),
    ]));
});

it('matches the idempotency keys contract fixture', function (): void {
    $keys = [];

    foreach (['msg_1', ' padded ', '', '   ', str_repeat('a', 255), str_repeat('a', 256), "tab\there", 'ünïcode', '~!@#$%^&*()_+{}|:"<>?', "line\nbreak"] as $key) {
        $keys[] = ['key' => $key, 'normalised' => webhooksContractCall(ReceiveWebhookAction::class, 'normalised', $key)];
    }

    $headers = [];

    foreach (['abc', '  abc  ', '"abc"', '"  abc  "', '"', '""', '"abc', 'abc"', '" "'] as $value) {
        $request = Request::create('/webhooks/x', 'POST', server: ['HTTP_IDEMPOTENCY_KEY' => $value]);
        $headers[] = ['header' => $value, 'key' => webhooksContractCall(ReceiveWebhookAction::class, 'headerKey', $request)];
    }

    $nonces = [];

    foreach ([
        'sig1=("@method");created=1;keyid="k";nonce="abc"',
        'sig1=("@method");nonce="a\\"b\\\\c";created=1, sig2=("@path");nonce="second"',
        'sig1=("@method");created=1',
        'sig1=("@method"); nonce="spaced"',
    ] as $input) {
        $request = Request::create('/webhooks/x', 'POST', server: ['HTTP_SIGNATURE_INPUT' => $input]);
        $nonces[] = ['signature_input' => $input, 'nonces' => webhooksContractCall(ReceiveWebhookAction::class, 'nonces', $request)];
    }

    webhooksContract('idempotency-keys.json', webhooksContractJson(['keys' => $keys, 'headers' => $headers, 'nonces' => $nonces]));
});

it('matches the backoff contract fixture', function (): void {
    $vectors = [];
    $defaults = config('webhooks.outbound.retry');
    $configs = [
        'default' => [],
        'schedule' => ['webhooks.outbound.retry.schedule' => [10, 60, 300]],
        'no jitter' => ['webhooks.outbound.retry.jitter_permille' => 0],
        'steep' => ['webhooks.outbound.retry.base' => 5, 'webhooks.outbound.retry.multiplier' => 10, 'webhooks.outbound.retry.cap' => 3600, 'webhooks.outbound.retry.max_retry_after' => 600],
    ];

    foreach ($configs as $name => $settings) {
        foreach ($settings as $key => $value) {
            config()->set($key, $value);
        }

        foreach ([-100, 0, 37, 100, 500] as $jitter) {
            $backoff = new Backoff(new FixedRandomizer($jitter));

            foreach (range(1, 10) as $attempt) {
                foreach ([null, 30, 100000] as $retryAfter) {
                    $vectors[] = ['config' => $name, 'jitter' => $jitter, 'attempt' => $attempt, 'retry_after' => $retryAfter, 'delay' => $backoff->delay($attempt, $retryAfter)];
                }
            }
        }

        config()->set('webhooks.outbound.retry', $defaults);
    }

    webhooksContract('backoff.json', webhooksContractJson(['configs' => $configs, 'vectors' => $vectors]));
});

it('matches the problems contract fixture', function (): void {
    $problems = [];

    foreach (RejectionReason::cases() as $reason) {
        $response = Problem::response($reason);
        $problems[] = [
            'reason' => $reason->value,
            'status' => $response->getStatusCode(),
            'content_type' => $response->headers->get('Content-Type'),
            'body' => $response->getContent(),
        ];
    }

    $limited = Problem::response(RejectionReason::RateLimited, ['Retry-After' => '17']);
    $missingId = Problem::response(RejectionReason::MissingId, status: 400);

    webhooksContract('problems.json', webhooksContractJson([
        'problems' => $problems,
        'rate_limited' => ['status' => $limited->getStatusCode(), 'retry_after' => $limited->headers->get('Retry-After'), 'body' => $limited->getContent()],
        'missing_id_400' => ['status' => $missingId->getStatusCode(), 'body' => $missingId->getContent()],
        'accepted' => ['status' => 202, 'body' => Problem::accepted('01JCDEF0000000000000000000')->getContent()],
        'duplicate' => ['status' => 200, 'body' => Problem::duplicate()->getContent()],
    ]));
});

it('matches the secrets contract fixture', function (): void {
    $keyBytes = [];

    foreach ([V1_SECRET, V2_SECRET, 'whsec_', 'whsec_not*base64', 'whsec_QUJD', 'plain-shared-secret', '', 'whsec_QUJD=', 'whsec_QUI'] as $secret) {
        foreach (SecretEncoding::cases() as $encoding) {
            $bytes = Secrets::keyBytes($secret, $encoding);
            $keyBytes[] = ['input' => $secret, 'encoding' => $encoding->value, 'hex' => $bytes === null ? null : bin2hex($bytes)];
        }
    }

    $imported = [];

    foreach (['shh', '', str_repeat('a', 1024), str_repeat('a', 1025), "new\nline", "tab\t", "del\x7f", 'whsec_not*base64', V2_SECRET, 'ünïcode'] as $secret) {
        foreach (SecretEncoding::cases() as $encoding) {
            try {
                Secrets::imported($secret, $encoding);
                $ok = true;
            } catch (InvalidEndpointException) {
                $ok = false;
            }

            $imported[] = ['input' => $secret, 'encoding' => $encoding->value, 'accepted' => $ok];
        }
    }

    webhooksContract('secrets.json', webhooksContractJson(['key_bytes' => $keyBytes, 'imported' => $imported]));
});

it('matches the rules contract fixture', function (): void {
    $headers = [];
    $headerCases = [
        'plain' => ['X-Tenant' => 'acme'],
        'lower-cased names' => ['X-Tenant' => 'acme', 'x-other' => 'b'],
        'bad name' => ['X Tenant' => 'acme'],
        'name of 129 characters' => [str_repeat('a', 129) => 'v'],
        'newline value' => ['x-a' => "a\r\nb"],
        'nul value' => ['x-a' => "a\0b"],
        'reserved content-type' => ['Content-Type' => 'text/plain'],
        'reserved webhook-' => ['webhook-id' => 'x'],
        'reserved signature' => ['Signature-Input' => 'x'],
        'reserved proxy-' => ['Proxy-Authorization' => 'x'],
        'authorization' => ['Authorization' => 'Bearer x'],
        'host' => ['Host' => 'other.example'],
        'too many' => array_combine(array_map(static fn (int $i): string => "x-h{$i}", range(1, 21)), array_fill(0, 21, 'v')),
        'twenty' => array_combine(array_map(static fn (int $i): string => "x-h{$i}", range(1, 20)), array_fill(0, 20, 'v')),
        'too large' => ['x-a' => str_repeat('a', 8190)],
        'at the size limit' => ['x-a' => str_repeat('a', 8189)],
    ];

    foreach ([[], ['authorization'], ['authorization', 'host']] as $overrides) {
        foreach ([true, false] as $ssrf) {
            config()->set('webhooks.outbound.headers.allowed_overrides', $overrides);
            config()->set('webhooks.ssrf.enabled', $ssrf);

            foreach ($headerCases as $name => $input) {
                try {
                    $result = ['headers' => HeaderRules::validate($input)];
                } catch (InvalidEndpointException $exception) {
                    $result = ['error' => $exception->getMessage()];
                }

                $headers[] = ['name' => $name, 'overrides' => $overrides, 'ssrf' => $ssrf, 'input' => $input, 'result' => $result, 'sendable' => HeaderRules::sendable($input)];
            }
        }
    }

    config()->set('webhooks.outbound.headers.allowed_overrides', []);
    config()->set('webhooks.ssrf.enabled', true);

    $secretBearing = [];

    foreach (['authorization', 'cookie', 'set-cookie', 'proxy-authorization', 'webhook-signature', 'signature-input', 'x-api-token', 'x-client-secret', 'x-hub-signature-256', 'x-api-key', 'content-type', 'user-agent', 'webhook-id'] as $name) {
        $secretBearing[] = ['name' => $name, 'secret_bearing' => HeaderRules::secretBearing($name)];
    }

    $types = [];

    foreach (['invoice.paid', 'invoice', 'a.b.c_d', 'Invoice.paid', 'invoice..paid', '.invoice', 'invoice.', 'invoice-paid', str_repeat('a', 100), str_repeat('a', 101), '', 'webhook.ping', 'a.*'] as $type) {
        $types[] = ['type' => $type, 'valid' => EventTypes::valid($type)];
    }

    $subscriptions = [];

    foreach ([['*'], ['invoice.*'], ['invoice.paid', 'invoice.paid'], [], ['bad type'], ['*.paid'], ['invoice.*.paid'], [42], array_map(static fn (int $i): string => "t{$i}", range(1, 101)), array_map(static fn (int $i): string => "t{$i}", range(1, 100)), ['a', '*', 'b.*']] as $input) {
        try {
            $result = ['list' => EventTypes::subscriptions($input)];
        } catch (InvalidEndpointException) {
            $result = ['error' => true];
        }

        $subscriptions[] = ['input' => $input, 'result' => $result];
    }

    $matches = [];

    foreach ([[['*'], 'invoice.paid'], [['invoice.*'], 'invoice.paid'], [['invoice.*'], 'invoice'], [['invoice.*'], 'invoices.paid'], [['invoice.*'], 'invoice.paid.late'], [['invoice.paid'], 'invoice.paid'], [['invoice.paid'], 'invoice.void'], [[], 'invoice.paid']] as [$subscribed, $type]) {
        $matches[] = ['subscriptions' => $subscribed, 'type' => $type, 'matches' => EventTypes::matches($subscribed, $type)];
    }

    $urlKeys = [];

    foreach ([str_repeat('aZ09', 8), str_repeat('a', 31), str_repeat('a', 33), str_repeat('a', 31).'-', str_repeat('a', 31).'é'] as $key) {
        $urlKeys[] = ['key' => $key, 'valid' => UrlKeys::valid($key)];
    }

    $sanitizer = [];
    $deep = ['password' => 'x'];

    foreach (range(1, 66) as $level) {
        $deep = ['level' => $level, 'next' => $deep];
    }

    foreach ([
        ['type' => 'user.created', 'data' => ['email' => 'a@b.c', 'Password' => 'hunter2', 'nested' => ['API_KEY' => 'k', 'card_number' => 4242, 'list' => [['token' => 't', 'ok' => 1]]]]],
        ['secret' => ['inner' => 'whole value replaced'], 'safe' => 'kept'],
        ['tokens' => 'not a listed key', 'ssn' => null, 'cvc' => false],
        $deep,
    ] as $payload) {
        $context = new SanitizeContext(Direction::Inbound, new InboundEndpoint, null);
        $sanitizer[] = [
            'payload' => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'sanitized' => json_encode((new KeyRedactingSanitizer)->sanitize($payload, $context), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ];
    }

    $bodies = [];

    foreach ([
        ['', 10], ['short', 10], ['exactly10!', 10], ['eleven char', 10], ["\xC5\xBDlu\xC5\xA5", 3], ["\xC5\xBDlu\xC5\xA5", 6], ["a\0b", 10], ["bad \xFF byte", 20], ["\xF0\x9F\x99\x82\xF0\x9F\x99\x82", 5], [str_repeat('x', 9000), 8192],
    ] as [$bytes, $cap]) {
        $excerpt = BodyReader::read(Utils::streamFor($bytes), $cap);
        $bodies[] = ['base64' => base64_encode($bytes), 'cap' => $cap, 'text' => $excerpt->text, 'truncated' => $excerpt->truncated];
    }

    $contentTypes = [];

    foreach ([null, ['application/json'], ['application/*', 'text/plain'], ['*/*']] as $allowed) {
        $endpoint = (new InboundEndpoint)->forceFill(['allowed_content_types' => $allowed]);

        foreach (['application/json', 'Application/JSON; charset=utf-8', 'application/vnd.api+json', 'application/cloudevents+json', 'application/x-www-form-urlencoded', 'text/plain', 'application/', ' application/json ', 'application/json+x', null] as $type) {
            $server = $type === null ? [] : ['CONTENT_TYPE' => $type];
            $request = Request::create('/webhooks/x', 'POST', server: $server);
            $contentTypes[] = ['allowed' => $allowed, 'content_type' => $type, 'accepted' => webhooksContractCall(ReceiveWebhookAction::class, 'acceptsContentType', $request, $endpoint)];
        }
    }

    $decoded = [];
    $nest = static fn (int $depth): string => str_repeat('[', $depth).str_repeat(']', $depth);

    foreach ([
        '{"a":1,"b":[1,2,{"c":"d"}]}',
        '{"big":12345678901234567890,"neg":-12345678901234567890,"max":9223372036854775807,"over":9223372036854775808,"min":-9223372036854775808}',
        '{"f":1.0,"g":1e2,"h":0.1,"i":-0.0,"j":1.5e300,"k":12.50}',
        '{"esc":"é \/\"","raw":"é/"}',
        '[1,"two",null,true]',
        '"a string"',
        '42',
        'null',
        'not json',
        '{"a":1,}',
        $nest(64),
        $nest(65),
        '{"dup":1,"dup":2,"x":3}',
        "\xEF\xBB\xBF{\"bom\":true}",
        '  {"spaced" : true}  ',
        '{"invalid":"\xFF"}',
    ] as $body) {
        $payload = webhooksContractCall(ReceiveWebhookAction::class, 'decode', $body);
        $decoded[] = [
            'base64' => base64_encode($body),
            'stored' => $payload === null ? null : json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION),
        ];
    }

    webhooksContract('rules.json', webhooksContractJson([
        'headers' => $headers,
        'secret_bearing' => $secretBearing,
        'event_types' => $types,
        'subscriptions' => $subscriptions,
        'matches' => $matches,
        'url_keys' => $urlKeys,
        'sanitizer' => ['redact_keys' => config('webhooks.sanitizer.redact_keys'), 'replacement' => config('webhooks.sanitizer.replacement'), 'cases' => $sanitizer],
        'body_reader' => $bodies,
        'content_types' => $contentTypes,
        'decode' => $decoded,
    ]));
});

it('matches the resources contract fixture', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-08 12:00:00', 'UTC'));
    $team = Team::query()->create(['name' => 'Acme']);
    $at = CarbonImmutable::parse('2026-11-08 12:00:00', 'UTC');

    $inbound = InboundEndpoint::factory()->create([
        'name' => 'Billing',
        'url_key' => str_repeat('aZ09', 8),
        'handler' => 'billing',
        'owner_type' => $team->getMorphClass(),
        'owner_id' => $team->getKey(),
        'secret_rotated_at' => $at->subDay(),
        'previous_secret_expires_at' => $at->addDay(),
        'last_received_at' => $at->subHour(),
    ]);
    $outbound = OutboundEndpoint::factory()->create([
        'name' => 'Receiver',
        'description' => 'Their billing hook',
        'url' => 'https://user:pass@hooks.example.com:8443/in/secret-token?sig=abc',
        'url_host' => 'hooks.example.com',
        'event_types' => ['invoice.*', 'customer.created'],
        'headers' => ['x-tenant' => 'acme', 'authorization' => 'Bearer t'],
        'owner_type' => $team->getMorphClass(),
        'owner_id' => $team->getKey(),
        'consecutive_failures' => 2,
        'last_failure_at' => $at->subMinutes(5),
        'last_success_at' => $at->subDay(),
    ]);
    $inboundDelivery = InboundDelivery::factory()->for($inbound, 'endpoint')->create([
        'public_id' => '01JCDEF0000000000000000001',
        'idempotency_key' => 'msg_1',
        'event_type' => 'invoice.paid',
        'status' => 'failed',
        'payload' => ['type' => 'invoice.paid', 'data' => ['id' => 42]],
        'signature_slot' => 'previous',
        'received_at' => $at->subMinutes(10),
        'processed_at' => null,
        'failed_at' => $at->subMinutes(9),
        'runs' => 2,
        'last_error_code' => 'RuntimeException',
        'last_error_message' => 'boom',
    ]);
    $outboundDelivery = OutboundDelivery::factory()->for($outbound, 'endpoint')->create([
        'public_id' => '01JCDEF0000000000000000002',
        'event_type' => 'invoice.paid',
        'status' => 'retrying',
        'attempts' => 3,
        'series' => 2,
        'max_attempts' => 8,
        'next_attempt_at' => $at->addMinutes(4),
        'last_response_status' => 503,
        'last_error_code' => 'http_status',
        'succeeded_at' => null,
    ]);
    $attempt = OutboundAttempt::factory()->for($outboundDelivery, 'delivery')->create([
        'series' => 2,
        'number' => 3,
        'manual' => true,
        'started_at' => $at->subMinute(),
        'duration_ms' => 120,
        'response_status' => 503,
        'response_truncated' => true,
        'retry_after_seconds' => 240,
        'error_code' => 'http_status',
        'error_message' => 'HTTP 503',
    ]);

    $request = Request::create('/');
    $render = static fn (object $resource): array => $resource->resolve($request);

    webhooksContract('resources.json', webhooksContractJson([
        'inbound_endpoint' => $render(new InboundEndpointResource($inbound->load('owner'))),
        'inbound_endpoint_without_owner' => $render(new InboundEndpointResource($inbound->fresh())),
        'inbound_delivery' => $render(new InboundDeliveryResource($inboundDelivery)),
        'inbound_delivery_with_payload' => $render((new InboundDeliveryResource($inboundDelivery))->withPayload()),
        'outbound_endpoint' => $render(new OutboundEndpointResource($outbound->load('owner'))),
        'outbound_delivery' => $render(new OutboundDeliveryResource($outboundDelivery)),
        'outbound_attempt' => $render(new OutboundAttemptResource($attempt)),
        'redacted_urls' => array_map(static fn (string $url): array => ['url' => $url, 'redacted' => OutboundEndpointResource::redact($url)], [
            'https://hooks.example.com/in', 'http://10.0.0.1:8080/x?y=z', 'https://[::1]:8443/p', 'not a url', 'https://Hooks.Example.COM',
        ]),
    ]));
});

it('matches the errors contract fixture', function (): void {
    $errors = [
        'delivery_in_progress' => DeliveryInProgressException::make(),
        'endpoint_disabled' => EndpointNotAcceptingException::disabled(),
        'endpoint_not_subscribed' => EndpointNotAcceptingException::notSubscribed('invoice.paid'),
        'endpoint_not_found' => EndpointNotFoundException::make(),
        'invalid_url' => InvalidEndpointException::url(),
        'invalid_header' => InvalidEndpointException::header('reserved'),
        'invalid_event_types' => InvalidEndpointException::eventTypes(),
        'invalid_secret' => InvalidEndpointException::secret(),
        'scheme_cannot_sign' => InvalidEndpointException::schemeCannotSign('github'),
        'invalid_option' => InvalidEndpointException::option('id_header'),
        'event_type_malformed' => InvalidEventTypeException::malformed('Bad Type'),
        'event_type_malformed_long' => InvalidEventTypeException::malformed(str_repeat('a', 150)),
        'event_type_unknown' => InvalidEventTypeException::unknown('invoice.void'),
        'payload_pruned' => PayloadPrunedException::make(),
        'payload_too_large' => PayloadTooLargeException::make(300000, 262144),
        'grace_too_long' => SecretRotationException::graceTooLong(604800),
        'grace_in_the_past' => SecretRotationException::graceInThePast(),
        'signing_unavailable' => SigningUnavailableException::make(),
        'unknown_handler' => UnknownHandlerException::named('billing'),
        'unknown_handler_long' => UnknownHandlerException::named(str_repeat('h', 150)),
        'not_a_handler' => UnknownHandlerException::notAHandler('billing'),
        'unknown_scheme' => UnknownSchemeException::named('github'),
        'unknown_scheme_long' => UnknownSchemeException::named(str_repeat('s', 100)),
        'not_a_scheme' => UnknownSchemeException::notAScheme('github'),
        'signature_rejected' => WebhookSignatureException::because(RejectionReason::StaleTimestamp),
    ];

    webhooksContract('errors.json', webhooksContractJson(array_map(static fn (WebhooksException $exception): string => $exception->getMessage(), $errors)));
});

it('matches the rfc9421 contract fixture', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-08 12:00:00', 'UTC'));
    $key = 'base64:cGFydG5lci1zaGFyZWQtc2VjcmV0LTMyLWJ5dGVzLWxvbmctZm9yLWhtYWM=';
    config()->set('sentinel.keys.rings.partner', ['driver' => 'config', 'key_id' => 'partner', 'algorithm' => 'hmac-sha256', 'key' => $key, 'algorithms' => ['hmac-sha256']]);
    app(KeyStoreManager::class)->flush();

    $body = '{"type":"invoice.paid","timestamp":"2026-11-08T12:00:00Z","data":{"invoice":42}}';
    $request = new PsrRequest('POST', 'https://hooks.example.com/in/abc?tenant=acme', [
        'user-agent' => 'Laravel Webhooks',
        'content-type' => 'application/json',
        'webhook-id' => 'msg_01JCDEF0000000000000000000',
        'webhook-timestamp' => '1794139200',
    ], $body);

    $signed = app(MessageSigner::class)->sign($request, 'partner', new SigningOptions(components: Rfc9421Scheme::OUTBOUND_COMPONENTS, ring: 'partner', nonce: false));

    webhooksContract('rfc9421.json', webhooksContractJson([
        'key' => $key,
        'key_id' => 'partner',
        'components' => Rfc9421Scheme::OUTBOUND_COMPONENTS,
        'method' => 'POST',
        'url' => 'https://hooks.example.com/in/abc?tenant=acme',
        'body' => $body,
        'created' => 1794139200,
        'headers' => [
            'content-digest' => $signed->getHeaderLine('content-digest'),
            'signature-input' => $signed->getHeaderLine('signature-input'),
            'signature' => $signed->getHeaderLine('signature'),
        ],
    ]));
});
