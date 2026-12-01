<?php

namespace App\Services\Relay;

use App\ContentSource;
use App\EpisodeSource;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * Clears the queue reservations a killed worker leaves behind.
 *
 * A deploy recreates the worker container, so the job that was mid-download
 * stays in the queue's reserved set and its source row stays `downloading`.
 * Nothing ever returns that payload to the queue and nothing fails the row, so
 * the source sits there until someone resets it by hand.
 *
 * The supervisor runs this once at start, before it spawns a worker of its
 * own, which is what makes it safe: every reservation it can see belongs to a
 * process that no longer exists. The reservations are dropped and their
 * `downloading` rows go back through SourceRequeuer, so the reset counters and
 * the single dispatch are the same ones the panel and the stale command use.
 */
class QueueReservationReaper
{
    /**
     * @return array{reserved:int,reset:int,requeued:int}|null null when the queue cannot be read
     */
    public function reap(): ?array
    {
        if ((string) config('queue.default') !== 'redis') {
            return ['reserved' => 0, 'reset' => 0, 'requeued' => 0];
        }

        $queue = (string) config('media_relay.queue.name', 'default');
        $key = "queues:{$queue}:reserved";

        try {
            $payloads = array_map('strval', (array) Redis::zrange($key, 0, -1));
        } catch (Throwable $e) {
            return null;
        }

        if ($payloads === []) {
            return ['reserved' => 0, 'reset' => 0, 'requeued' => 0];
        }

        $pairs = [];

        foreach ($payloads as $payload) {
            $pair = $this->sourcePair($payload);

            if ($pair !== null) {
                $pairs[$pair] = true;
            }
        }

        try {
            Redis::del($key);
        } catch (Throwable $e) {
            return null;
        }

        $requeuer = app(SourceRequeuer::class);
        $reset = 0;
        $requeued = 0;

        foreach (array_keys($pairs) as $pair) {
            [$type, $id] = explode(':', (string) $pair);
            $source = $this->source($type, (int) $id);

            // Only a row that still claims to be downloading has lost its job.
            // Anything else has its own state (a scheduled retry, a finished
            // upload) and is not ours to touch.
            if (!$source || (string) $source->ingest_status !== 'downloading') {
                continue;
            }

            $source->ingest_status = 'failed';
            $source->ingest_error = 'reset: the worker that owned this download was restarted';
            $source->ingest_connections = 0;
            $source->ingest_speed_bps = 0;
            $source->ingest_next_retry_at = null;
            $source->save();
            $reset++;

            if ($requeuer->requeue($type, (int) $source->id, true)['ok']) {
                $requeued++;
            }
        }

        return ['reserved' => count($payloads), 'reset' => $reset, 'requeued' => $requeued];
    }

    /** `type:id` of the ingest job in a queue payload, or null for any other job. */
    protected function sourcePair(string $payload): ?string
    {
        $decoded = json_decode($payload, true);
        $command = is_array($decoded) ? ($decoded['data']['command'] ?? null) : null;

        if (!is_string($command)) {
            return null;
        }

        if (preg_match('/"sourceType";s:\d+:"(episode|content)";/', $command, $type)
            && preg_match('/"sourceId";i:(\d+);/', $command, $id)) {
            return $type[1] . ':' . (int) $id[1];
        }

        return null;
    }

    protected function source(string $sourceType, int $sourceId)
    {
        return $sourceType === 'content'
            ? ContentSource::find($sourceId)
            : EpisodeSource::find($sourceId);
    }
}
