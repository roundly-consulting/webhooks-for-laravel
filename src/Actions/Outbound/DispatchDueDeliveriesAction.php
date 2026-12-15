<?php

declare(strict_types=1);

namespace RoundlyConsulting\Webhooks\Actions\Outbound;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use RoundlyConsulting\Webhooks\Enums\AttemptError;
use RoundlyConsulting\Webhooks\Enums\InboundStatus;
use RoundlyConsulting\Webhooks\Enums\OutboundStatus;
use RoundlyConsulting\Webhooks\Events\DeliveryFailed;
use RoundlyConsulting\Webhooks\Models\OutboundAttempt;
use RoundlyConsulting\Webhooks\Models\OutboundDelivery;
use RoundlyConsulting\Webhooks\Models\OutboundEndpoint;
use RoundlyConsulting\Webhooks\Support\Clock;
use RoundlyConsulting\Webhooks\Support\ModelSeams;
use RoundlyConsulting\Webhooks\Support\Queues;
use RoundlyConsulting\Webhooks\Support\WebhooksConfig;

/**
 * The sweep `webhooks:retry` runs every minute:
 *
 *  - outbound deliveries that are due and have no live job — parked (throttled), waiting longer
 *    than the queue can delay, or whose job is late by more than `outbound.requeue_after` (lost;
 *    each further copy waits twice as long as the last one did, up to an hour);
 *  - attempts whose worker died (an expired claim): recorded as `worker_lost`, then retried;
 *  - inbound deliveries stored but never queued.
 *
 * A row whose short-delay job is merely a few seconds late is left alone. At most
 * `outbound.sweep_batch` outbound jobs per run — a post-outage backlog drains over several runs.
 * Returns how many jobs were dispatched.
 */
final readonly class DispatchDueDeliveriesAction
{
    private const int CHUNK = 200;

    /** The longest a re-dispatched job is given before the sweep tries again (seconds). */
    private const int MAX_PATIENCE = 3600;

    public function __construct(
        private Queues $queues,
        private RecordEndpointFailureAction $failures,
        private Dispatcher $events,
    ) {}

    public function execute(): int
    {
        $this->recoverLostAttempts();

        return $this->dispatchOutbound() + $this->requeueInbound();
    }

    private function dispatchOutbound(): int
    {
        $now = Clock::now();
        $batch = WebhooksConfig::sweepBatch();
        $count = 0;

        ModelSeams::outboundDelivery()::query()
            ->whereIn('status', [OutboundStatus::Pending->value, OutboundStatus::Retrying->value])
            ->where(static fn (Builder $query) => $query->whereNull('claimed_until')->orWhere('claimed_until', '<', Clock::format($now)))
            ->where(static fn (Builder $query) => $query
                ->where(static fn (Builder $due) => $due->whereNull('dispatch_token')->where(static fn (Builder $at) => $at->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', Clock::format($now))))
                ->orWhere(static fn (Builder $lost) => $lost->whereNotNull('dispatch_token')->where('redispatch_at', '<=', Clock::format($now))))
            ->chunkById(min(self::CHUNK, $batch), function ($deliveries) use (&$count, $batch, $now): bool {
                foreach ($deliveries as $delivery) {
                    if ($count >= $batch) {
                        return false;
                    }

                    $this->queues->outbound($delivery, patience: self::patience($delivery, $now));
                    $count++;
                }

                return $count < $batch;
            });

        return $count;
    }

    /**
     * How long a fresh job may wait: a job that went unclaimed since its dispatch may only be
     * late behind a backlog, so its copy gets twice that wait (capped) — a backlogged queue is not
     * fed one more copy per delivery on every run. A row that was not dispatched (or whose job
     * was merely due) gets the configured `outbound.requeue_after`.
     */
    private static function patience(OutboundDelivery $delivery, CarbonImmutable $now): ?int
    {
        $dispatched = $delivery->dispatch_token === null ? null : $delivery->dispatched_at;

        if ($dispatched === null) {
            return null;
        }

        $waited = (int) $dispatched->diffInSeconds($now, true);

        return min(self::MAX_PATIENCE, max(WebhooksConfig::outboundRequeueAfter(), 2 * $waited));
    }

    /**
     * A `sending` row whose claim expired: the worker died mid-attempt.
     */
    private function recoverLostAttempts(): void
    {
        $now = Clock::now();

        ModelSeams::outboundDelivery()::query()
            ->where('status', OutboundStatus::Sending->value)
            ->where('claimed_until', '<', Clock::format($now))
            ->chunkById(self::CHUNK, function ($deliveries) use ($now): void {
                foreach ($deliveries as $delivery) {
                    try {
                        $this->recover($delivery, $now);
                    } catch (UniqueConstraintViolationException $exception) {
                        // Its worker (or a parallel sweep) recorded that attempt number first: the
                        // row is left to it, and the rest of the sweep still runs.
                        report($exception);
                    }
                }
            });
    }

    /**
     * Claims one lost row (only as it was read: still `sending`, its claim expired, the same
     * series, attempt count and dispatch token) and records its `worker_lost` attempt, both in
     * one transaction. A row something else moved on is skipped.
     */
    private function recover(OutboundDelivery $delivery, CarbonImmutable $now): void
    {
        $number = $delivery->attempts + 1;
        $final = $number >= $delivery->max_attempts;

        $attempt = $delivery->getConnection()->transaction(function () use ($delivery, $number, $final, $now): ?OutboundAttempt {
            $claimed = ModelSeams::outboundDelivery()::query()
                ->whereKey($delivery->getKey())
                ->where('status', OutboundStatus::Sending->value)
                ->where('claimed_until', '<', Clock::format($now))
                ->where('series', $delivery->series)
                ->where('attempts', $delivery->attempts)
                ->when(
                    $delivery->dispatch_token === null,
                    fn (Builder $query) => $query->whereNull('dispatch_token'),
                    fn (Builder $query) => $query->where('dispatch_token', $delivery->dispatch_token),
                )
                ->update([
                    'attempts' => $number,
                    'status' => ($final ? OutboundStatus::Failed : OutboundStatus::Retrying)->value,
                    'failed_at' => $final ? Clock::format($now) : null,
                    'last_error_code' => AttemptError::WorkerLost->value,
                    'last_error_message' => AttemptError::WorkerLost->value,
                    'claimed_until' => null,
                    'dispatch_token' => null,
                    'next_attempt_at' => $final ? null : Clock::format($now),
                ]);

            if ($claimed !== 1) {
                return null;
            }

            $class = ModelSeams::outboundAttempt();
            $attempt = new $class;

            $attempt->forceFill([
                'delivery_id' => $delivery->getKey(),
                'series' => $delivery->series,
                'number' => $number,
                'manual' => $delivery->series > 1,
                'started_at' => $delivery->claimed_until ?? $now,
                'error_code' => AttemptError::WorkerLost,
                'error_message' => AttemptError::WorkerLost->value,
            ])->save();

            return $attempt;
        });

        if (! $attempt instanceof OutboundAttempt) {
            return;
        }

        $delivery->refresh();
        // A lost last attempt ends the delivery like any other final failure.
        $this->events->dispatch(new DeliveryFailed($delivery, $attempt, $final, $final ? null : $now));
        $endpoint = $delivery->endpoint;

        if ($final && $endpoint instanceof OutboundEndpoint) {
            $this->failures->execute($endpoint);
        }
    }

    private function requeueInbound(): int
    {
        $before = Clock::format(Clock::now()->subSeconds(WebhooksConfig::inboundRequeueAfter()));
        $count = 0;

        ModelSeams::inboundDelivery()::query()
            ->where('status', InboundStatus::Received->value)
            ->whereNull('queued_at')
            ->where('received_at', '<=', $before)
            ->chunkById(self::CHUNK, function ($deliveries) use (&$count): void {
                foreach ($deliveries as $delivery) {
                    $this->queues->inbound($delivery);
                    // Conditional: on a sync queue the job already moved the status on.
                    $query = ModelSeams::inboundDelivery()::query()->whereKey($delivery->getKey());
                    (clone $query)->update(['queued_at' => Clock::format(Clock::now())]);
                    $query->where('status', InboundStatus::Received->value)->update(['status' => InboundStatus::Queued->value]);
                    $count++;
                }
            });

        return $count;
    }
}
