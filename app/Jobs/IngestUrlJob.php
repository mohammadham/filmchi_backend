<?php

namespace App\Jobs;

use App\Content;
use App\ContentSource;
use App\Episode;
use App\EpisodeSource;
use App\Season;
use App\IngestAttempt;
use App\Services\Relay\ChunkResumeState;
use App\Services\Relay\ChunkRouter;
use App\Services\Relay\DestinationCheck;
use App\Services\Relay\DestinationUnavailable;
use App\Services\Relay\DiskBudget;
use App\Services\Relay\DiskBudgetExceeded;
use App\Services\Relay\IngestAttemptLogger;
use App\Services\Relay\RelaySettings;
use App\Services\Relay\SourceQuarantine;
use App\Services\Relay\SpeedDropDetector;
use App\Services\Relay\UploadMetrics;
use App\Services\Relay\WorkerRegistry;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Downloads a remote URL to a persistent .part file and hands the upload to
 * the dedicated upload queue.
 *
 * Download and upload intentionally use separate worker pools: two files can
 * keep downloading while two other files are uploading, so neither panel
 * list goes empty simply because both ingest workers reached the upload
 * phase. The upload job owns the .part file from the hand-off onward.
 */
class IngestUrlJob implements ShouldQueue, ShouldBeUniqueUntilProcessing
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Download + upload of a multi-gigabyte file. */
    public $timeout = 7000;

    public $tries = 3;

    /** @var array<int, int> */
    public $backoff = [300];

    /**
     * One queued copy per source.
     *
     * A row that already waits in the queue must not be queued a second
     * time: two workers would write the same .part file and spend this file's
     * connection budget twice. The lock is held from dispatch until the job
     * starts, and is released then on purpose: a job blocked by the disk
     * budget queues its own delayed copy from inside handle(), and holding the
     * lock through processing would swallow that copy. The ceiling only frees
     * a lock whose job disappeared without ever being processed.
     */
    public $uniqueFor = 86400;

    public function uniqueId(): string
    {
        return self::uniqueIdFor($this->sourceType, $this->sourceId);
    }

    public static function uniqueIdFor(string $sourceType, int $sourceId): string
    {
        return 'relay-ingest:' . $sourceType . ':' . $sourceId;
    }

    /** @var array<int,int> Workers that served this attempt, for zero-byte evidence. */
    protected array $triedWorkers = [];

    /** @var string */
    public $sourceType;

    /** @var int */
    public $sourceId;

    /** @var string */
    public $url;

    /** @var string */
    public $name;

    public function __construct(string $sourceType, int $sourceId, string $url, string $name)
    {
        $this->sourceType = $sourceType;
        $this->sourceId = $sourceId;
        $this->url = $url;
        $this->name = $name;

        $this->onQueue((string) config('media_relay.queue.name', 'default'));

        // $tries is captured with the queued job, so a timeout also obeys the
        // retry policy saved when the operator queued this URL.
        $this->tries = $this->configuredMaxAttempts();
        $this->backoff = [$this->configuredRetryDelay()];
    }

    public function handle(): void
    {
        // A queue worker is long-lived; refresh panel-saved ingest tuning for
        // every job instead of only at process boot.
        RelaySettings::apply();

        $source = $this->source();

        if (!$source) {
            return;
        }

        // A retried queue job can outlive its DB row (worker crash, timeout,
        // deploy). Never download a source that already finished; upload
        // retries belong to the storage layer, not to a second ingest.
        if ((string) $source->ingest_status === 'completed') {
            Log::info('ingest skipped: source already completed', ['source_id' => $this->sourceId]);

            return;
        }

        // A quarantined link stays out of the queue until a successful probe
        // revives it. A job that was already queued before that must not fetch
        // a byte, so it closes the row instead of downloading nothing again.
        if (app(SourceQuarantine::class)->isQuarantined($source)) {
            Log::info('ingest skipped: source quarantined', ['source_id' => $this->sourceId]);

            $source->ingest_status = 'failed';
            $source->ingest_error = 'منبع قرنطینه است و تا probe موفق بعدی دوباره صف نمی‌شود.';
            $source->ingest_next_retry_at = null;
            $source->save();

            return;
        }

        $source->ingest_attempts = (int) $source->ingest_attempts + 1;
        $source->ingest_next_retry_at = null;
        $source->save();

        $dir = storage_path('app/ingest');
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $part = $dir . '/ingest-' . $this->sourceId . '.part';

        $handedOff = false;

        try {
            $source->ingest_bytes = 0;
            $source->ingest_speed_bps = 0;
            $source->ingest_connections = 0;
            $source->ingest_started_at = now();
            $source->upload_status = null;
            $this->setStatus($source, 'downloading', 0);
            $this->download($source, $part);

            if (!$this->isRemoteSizeAcceptable($part)) {
                throw new \RuntimeException(sprintf(
                    'File is %d MB, above the configured %d MB upload limit.',
                    (int) (filesize($part) / 1048576),
                    (int) config('media_relay.upload.max_size', 2048)
                ));
            }

            $source->ingest_bytes = (int) @filesize($part);
            $source->ingest_progress = 100;
            $source->ingest_connections = 0;
            $source->ingest_status = 'uploading';
            $source->upload_status = UploadMetrics::STATUS_QUEUED;
            $source->ingest_next_retry_at = null;
            $source->upload_next_retry_at = null;
            $source->save();

            UploadIngestJob::dispatch(
                $this->sourceType,
                (int) $this->sourceId,
                $part,
                $this->name,
                $this->guessMime($source->source),
                $this->folderFor($source)
            )->onQueue((string) config('media_relay.upload.queue', 'uploads'));

            $handedOff = true;

            $this->logAttempt($source, IngestAttempt::OUTCOME_DOWNLOADED);
        } catch (DiskBudgetExceeded | DestinationUnavailable $e) {
            // Nothing was fetched: the files already on disk have not been
            // uploaded yet, or the destination cannot take them at all. That
            // is not a source failure, so no attempt is spent and the partial
            // file stays for the next run. A release() would burn one of this
            // job's tries on a condition that can outlast them, so a fresh
            // attempt is queued after the delay.
            $delay = $this->blockedRetryDelay();
            $attemptNo = max(1, (int) $source->ingest_attempts);

            $source->ingest_attempts = max(0, $attemptNo - 1);
            $source->ingest_error = Str::limit($e->getMessage(), 500);
            $source->ingest_connections = 0;
            $source->ingest_speed_bps = 0;
            $source->upload_status = null;
            $source->ingest_status = 'retrying';
            $source->ingest_next_retry_at = now()->addSeconds($delay);
            $source->save();

            $this->logAttempt($source, IngestAttempt::OUTCOME_DEFERRED, [
                'attempt_no' => $attemptNo,
                'error' => $e->getMessage(),
            ]);

            static::dispatch($this->sourceType, (int) $this->sourceId, $this->url, $this->name)
                ->delay(now()->addSeconds($delay));

            return;
        } catch (Throwable $e) {
            Log::warning('URL ingest failed', [
                'source_type' => $this->sourceType,
                'source_id' => $this->sourceId,
                'message' => $e->getMessage(),
            ]);

            $source->ingest_fail_count = (int) $source->ingest_fail_count + 1;
            $source->ingest_error = Str::limit($e->getMessage(), 500);
            $source->ingest_connections = 0;
            $source->ingest_speed_bps = 0;

            if (!$handedOff) {
                $source->upload_status = null;
            }

            if ($this->recordFailedAttempt($source, $part, $e->getMessage())) {
                // The link is dead: the remaining tries would fetch nothing.
                $this->logAttempt($source, IngestAttempt::OUTCOME_QUARANTINED, ['error' => $source->ingest_error]);

                return;
            }

            $attempt = max(1, (int) $source->ingest_attempts);
            $maxAttempts = max(1, (int) $this->tries);

            if ($attempt < $maxAttempts) {
                $delay = $this->configuredRetryDelay();

                // release() returns the job to the tail of the same download
                // queue after the delay. It does not hold a worker while it
                // waits, and it cannot jump ahead of already queued work.
                $source->ingest_status = 'retrying';
                $source->ingest_next_retry_at = now()->addSeconds($delay);
                $source->save();

                $this->logAttempt($source, IngestAttempt::OUTCOME_RETRYING);

                $this->release($delay);

                return;
            }

            $source->ingest_status = 'failed';
            $source->ingest_next_retry_at = null;
            $source->save();

            $this->logAttempt($source, IngestAttempt::OUTCOME_FAILED);
        } finally {
            // Once handed off, the upload job owns this file until it either
            // stores it or exhausts its retries. While the queue still intends
            // to retry this source the partial file is kept, so the next
            // attempt resumes its completed chunks instead of starting over.
            if (!$handedOff && is_file($part) && (string) $source->ingest_status !== 'retrying') {
                @unlink($part);
                ChunkResumeState::forPart($part)->forget();
            }
        }
    }

    /**
     * Final queue failure (a timeout or a crash outside the try/catch) still
     * has to leave an accurate terminal state and error count in the panel.
     */
    public function failed(Throwable $e): void
    {
        $source = $this->source();

        if (!$source || (string) $source->ingest_status === 'completed') {
            return;
        }

        $source->ingest_fail_count = (int) $source->ingest_fail_count + 1;
        $source->ingest_status = 'failed';
        $source->ingest_error = Str::limit($e->getMessage(), 500);
        $source->ingest_next_retry_at = null;
        $source->ingest_connections = 0;
        $source->ingest_speed_bps = 0;
        $source->save();

        $part = storage_path('app/ingest/ingest-' . $this->sourceId . '.part');

        $quarantined = $this->recordFailedAttempt($source, $part, $e->getMessage());

        $this->logAttempt(
            $source,
            $quarantined ? IngestAttempt::OUTCOME_QUARANTINED : IngestAttempt::OUTCOME_FAILED,
            ['error' => $source->ingest_error ?? $e->getMessage()]
        );

        if (is_file($part)) {
            @unlink($part);
        }

        ChunkResumeState::forPart($part)->forget();
    }

    protected function configuredMaxAttempts(): int
    {
        return max(1, min(10, (int) config('media_relay.ingest.retry_max_attempts', 3)));
    }

    protected function configuredRetryDelay(): int
    {
        return max(1, (int) config('media_relay.ingest.retry_delay_seconds', 300));
    }

    /** Counts consecutive admissions this source was refused for lack of room. */
    protected function blockCounterKey(): string
    {
        return 'relay:ingest:blocked:' . $this->sourceType . ':' . (int) $this->sourceId;
    }

    /**
     * How long to wait before asking the budget again after a refusal.
     *
     * A fixed delay re-queued every blocked source every five minutes: a few
     * hundred jobs an hour that can achieve nothing, competing with the upload
     * jobs that would actually free the space. The wait doubles per refusal up
     * to six hours, so a source stays in the panel's list without the churn.
     */
    protected function blockedRetryDelay(): int
    {
        $key = $this->blockCounterKey();
        $blocks = (int) Cache::get($key, 0) + 1;

        Cache::put($key, $blocks, now()->addDay());

        $base = max(30, $this->configuredRetryDelay());
        $factor = 2 ** min(6, max(0, $blocks - 1));

        return (int) min(6 * 3600, $base * $factor);
    }

    protected function source()
    {
        if ($this->sourceType === 'content') {
            return ContentSource::find($this->sourceId);
        }

        if ($this->sourceType === 'episode') {
            return EpisodeSource::find($this->sourceId);
        }

        return null;
    }

    /**
     * The title's storage folder: files of one anime live together on both
     * tiers instead of piling up in the root. Falls back to the title itself.
     */
    protected function folderFor($source): ?string
    {
        $content = null;

        if ($source instanceof ContentSource) {
            $content = Content::find($source->content_id);
        } elseif ($source instanceof EpisodeSource) {
            $episode = Episode::find($source->episode_id);
            $season = $episode ? Season::find($episode->season_id) : null;
            $content = $season ? Content::find($season->content_id) : null;
        }

        if (!$content) {
            return null;
        }

        $folder = (string) ($content->storage_folder ?: $content->title);
        $folder = preg_replace('#[\\\\/]+#', ' ', $folder);
        $folder = preg_replace('/\s+/u', ' ', (string) $folder);

        return trim((string) $folder) ?: null;
    }

    protected function setStatus($source, string $status, int $progress, ?int $bytes = null, ?int $speedBps = null): void
    {
        $source->ingest_status = $status;
        $source->ingest_progress = max(0, min(100, $progress));

        if ($bytes !== null) {
            $source->ingest_bytes = max(0, $bytes);
        }

        if ($speedBps !== null) {
            $source->ingest_speed_bps = max(0, $speedBps);
        }

        if ($status !== 'downloading') {
            $source->ingest_connections = 0;
        }

        $source->save();
    }

    /**
     * Fetch the remote file to disk.
     *
     * The scraper host throttles every connection to about 100 KB/s, so when
     * it advertises byte ranges the file is pulled over several connections at
     * once; a source without range support falls back to a plain stream.
     */
    protected function download($source, string $part): void
    {
        // Bytes are only worth fetching when they can be stored: prove the
        // upload destination first. Its answer is cached for a few seconds.
        $this->assertDestinationReady();

        $probe = $this->probeSource();
        $maxBytes = (int) config('media_relay.upload.max_size', 2048) * 1048576;

        if ($probe['size'] > $maxBytes) {
            throw new \RuntimeException(sprintf(
                    'Remote file is %d MB, above the configured %d MB upload limit.',
                    (int) ($probe['size'] / 1048576),
                    (int) config('media_relay.upload.max_size', 2048)
                ));
        }

        // Admission comes before the first byte is written: this file's own
        // Content-Length is what will land on the disk, and the files already
        // there are already claimed.
        $this->assertDiskBudget($probe['size'], $part);

        // A range-capable source must not fall back to one connection after a
        // segmented failure. The origin throttles a single stream to roughly
        // 10-20 KB/s, so a 400 MB file would hold a queue slot for 6+ hours and
        // block every upload behind it. Fail the job instead; the queue retry
        // gets a fresh Worker and a fresh range, while the slot is released.
        if (!$probe['ranges'] || $probe['size'] <= 0 || $this->connectionCount() <= 1) {
            $this->downloadStream($source, $part, $probe['size']);

            return;
        }

        try {
            $this->downloadSegmented($source, $part, $probe['size']);

            return;
        } catch (Throwable $e) {
            Log::warning('Segmented ingest download failed; not falling back to single stream', [
                'source_id' => $this->sourceId,
                'message' => $e->getMessage(),
            ]);

            // Keep the .part file: the next attempt resumes the chunks that are
            // already flushed to disk instead of re-fetching the whole file.
            $registry = app(WorkerRegistry::class);

            // A retry-budget failure means many ranged chunks failed over a
            // multi-minute pass, not one cold Worker answering early. Another
            // full segmented pass would only double the slot occupancy for the
            // same dead origin, so fail the job and let the queue backoff it.
            $skipColdRetry = str_contains($e->getMessage(), 'retry budget exhausted');

            // A cold Worker/origin can answer one chunk with 200 even after
            // the probe was told ranges exist. Give the origin one short
            // warm-up pass, then either retry segmented or fail the job.
            if (!$skipColdRetry && $registry->isEligible($this->url) && $registry->hasActiveWorkers()) {
                usleep((int) config('media_relay.workers.cold_retry_delay_ms', 2000) * 1000);

                try {
                    $retryProbe = $this->probeSource();

                    if (!$retryProbe['ranges'] || $retryProbe['size'] <= 0 || $this->connectionCount() <= 1) {
                        throw new \RuntimeException('source stopped advertising byte ranges after a failed segmented download');
                    }

                    $this->downloadSegmented($source, $part, $retryProbe['size']);

                    return;
                } catch (Throwable $retryError) {
                    Log::warning('Worker cold-retry failed; failing job for a later retry', [
                        'source_id' => $this->sourceId,
                        'message' => $retryError->getMessage(),
                    ]);

                    throw $retryError;
                }
            }

            throw $e;
        }
    }

    /**
     * The destination has to be ready before the source is fetched: the relay
     * enabled, Telegram Drive configured, and the storage chat writable. Kept
     * in one method so tests can stand in for the service.
     */
    protected function assertDestinationReady(): void
    {
        app(DestinationCheck::class)->assertReady();
    }

    /**
     * Admission for one file.
     *
     * The reservation is this file's own Content-Length minus the bytes the
     * .part file has actually written (a retry only needs the missing tail),
     * measured against what is left of the ingest budget after the files on
     * disk. The pre-sized length is never mistaken for progress: on a platform
     * that cannot report allocated blocks nothing is subtracted.
     *
     * A median file size cannot answer this: one 2 GB episode does not fit in
     * the 900 MB that are actually left.
     */
    /**
     * Append this attempt to the permanent history. The row's own counters are
     * reset by a requeue; this table is what survives that reset.
     */
    protected function logAttempt($source, string $outcome, array $context = []): void
    {
        app(IngestAttemptLogger::class)->record($source, $outcome, $context + [
            'workers' => array_values($this->triedWorkers),
        ]);
    }

    /** Remember a Worker that served this attempt (a proxy route id). */
    protected function noteWorker($workerId): void
    {
        $workerId = (int) $workerId;

        if ($workerId > 0) {
            $this->triedWorkers[$workerId] = $workerId;
        }
    }

    /**
     * A failed attempt that wrote nothing is evidence about the route, not the
     * file. The evidence is kept on the row (attempts plus the distinct
     * Workers), and only a repeated pattern over several routes quarantines the
     * link. An attempt that did write bytes clears the evidence: the link
     * clearly works, so a later failure starts from zero again.
     */
    protected function recordFailedAttempt($source, string $part, ?string $lastError = null): bool
    {
        $quarantine = app(SourceQuarantine::class);

        // Progress reported during the attempt plus the bytes actually allocated
        // on disk. The .part may be pre-sized, so its length is not evidence; a
        // platform that cannot report allocated blocks contributes zero, and a
        // resumed file keeps its earlier evidence through the progress value.
        $written = max(
            (int) ($source->ingest_bytes ?? 0),
            is_file($part) ? DiskBudget::writtenBytes($part) : 0
        );

        if ($written > 0) {
            $quarantine->clearEvidence($source);

            return false;
        }

        $quarantine->noteZeroByteAttempt($source, array_values($this->triedWorkers), $lastError);

        if (!$quarantine->shouldQuarantine($source)) {
            return false;
        }

        return $quarantine->markDead($source, $lastError);
    }

    protected function assertDiskBudget(int $contentLength, string $part): void
    {
        $written = DiskBudget::writtenBytes($part);

        $reserve = $contentLength > 0
            ? max(0, $contentLength - $written)
            : DiskBudget::typicalBytes();

        // A file with bytes on disk is already part of the backlog and has to
        // be allowed to finish, even when that backlog is above the ceiling.
        // Otherwise every started part freezes at once and nothing drains.
        $ceiling = $written <= 0;

        if ($this->diskBudgetAllows($reserve, $ceiling)) {
            // Admission succeeded, so the refusals before it are stale: the
            // next block must start again from the base delay.
            Cache::forget($this->blockCounterKey());

            return;
        }

        throw new DiskBudgetExceeded(sprintf(
            'disk budget exhausted: %d MB needed, %d MB left for ingest (%d MB on disk of a %d MB budget)',
            (int) round($reserve / 1048576),
            (int) round(DiskBudget::remainingBytes() / 1048576),
            (int) round(DiskBudget::ingestBytes() / 1048576),
            (int) round(DiskBudget::budgetBytes() / 1048576)
        ));
    }

    /** Kept separate so admission can be asserted without filling a disk. */
    protected function diskBudgetAllows(int $reserveBytes, bool $ceiling = true): bool
    {
        return DiskBudget::canAdmit($reserveBytes, null, null, $ceiling);
    }

    /**
     * Connections used for a single file.
     *
     * A positive aggregate ceiling is divided by the panel concurrency so
     * four parallel files cannot open four times the socket budget. With no
     * ceiling the old per-file value applies unchanged.
     */
    protected function connectionCount(): int
    {
        $perFile = max(1, (int) config('media_relay.ingest.connections', 8));
        $total = max(0, (int) config('media_relay.ingest.total_connections', 0));

        if ($total === 0) {
            return $perFile;
        }

        $max = max(1, min(4, (int) config('media_relay.ingest.concurrency', 1)));
        $concurrency = max(1, DiskBudget::desiredDownloads($max));

        return max(1, min($perFile, intdiv($total, $concurrency)));
    }

    /**
     * Ask for two bytes and read the answer: the total size and whether the
     * source honours Range requests. A source that ignores the range answers
     * 200 with the full length, which lands here as ranges = false.
     */
    protected function probeSource(): array
    {
        $registry = app(WorkerRegistry::class);
        $attempts = 2;
        $route = null;

        for ($attempt = 0; $attempt < $attempts; $attempt++) {
            // Keep the same Worker for the cold-cache retry. Re-routing here
            // can land on a different cold Worker, which answers 200 again and
            // makes the job fall back to the single-connection downloader.
            if ($route === null) {
                $route = $registry->route($this->url, '0-1');
            }

            $warm = $attempt === 0 && $route['proxied'];

            $probe = $this->readProbe(
                $route,
                $warm ? max(2, (int) config('media_relay.workers.warmup_bytes', 1048576)) : 2
            );

            $probe['proxied'] = (bool) $route['proxied'];
            $probe['worker_id'] = $route['worker_id'];
            $this->noteWorker($route['worker_id']);

            if (!$route['proxied'] || $probe['ranges'] || $probe['status'] !== 200) {
                return $probe;
            }

            if ($attempt + 1 < $attempts) {
                usleep((int) config('media_relay.workers.cold_retry_delay_ms', 2000) * 1000);
            }
        }

        return $probe;
    }

    /**
     * Read only headers and a bounded prefix of a probe response.
     *
     * A Worker may answer a cold ranged request with 200 and the full file.
     * Reading a small prefix lets the origin/CDN warm up without buffering the
     * media; probeSource then asks once more for a real 206.
     */
    protected function readProbe(array $route, int $maxBytes): array
    {
        $requestHeaders = [];

        foreach (($route['headers'] ?? []) as $name => $value) {
            $requestHeaders[] = $name . ': ' . $value;
        }

        if (!$route['proxied']) {
            $requestHeaders[] = 'Range: bytes=0-1';
        }

        $context = stream_context_create(['http' => [
            'method' => 'GET',
            'header' => implode("\r\n", $requestHeaders),
            'timeout' => 30,
            'user_agent' => (string) config('media_relay.relay.user_agent', 'flixy-media-relay/1.0'),
            'follow_location' => 1,
            'ignore_errors' => true,
        ]]);

        $remote = @fopen($route['url'], 'rb', false, $context);

        if ($remote === false) {
            throw new \RuntimeException('could not open the source URL');
        }

        $headers = $http_response_header ?? [];
        $status = 0;
        $size = 0;
        $ranges = false;

        foreach ($headers as $header) {
            $header = (string) $header;

            if (preg_match('#^HTTP/\S+\s+(\d{3})#i', $header, $m)) {
                $status = (int) $m[1];
            } elseif (stripos($header, 'content-range:') === 0) {
                if (preg_match('#/(\d+)\s*$#', $header, $m)) {
                    $size = (int) $m[1];
                }
                $ranges = true;
            } elseif (stripos($header, 'content-length:') === 0 && $size === 0) {
                $size = (int) trim(substr($header, 15));
            } elseif (
                !$route['proxied']
                && stripos($header, 'accept-ranges:') === 0
                && stripos($header, 'bytes') !== false
            ) {
                $ranges = true;
            }
        }

        $read = 0;
        $sample = '';

        while (!feof($remote) && $read < $maxBytes) {
            $buffer = fread($remote, min(65536, max(1, $maxBytes - $read)));

            if ($buffer === false || $buffer === '') {
                break;
            }

            if (strlen($sample) < 300) {
                $sample .= substr($buffer, 0, 300 - strlen($sample));
            }

            $read += strlen($buffer);
        }

        fclose($remote);

        // The probe is the first request of every download: when it is
        // rate-limited or blocked, every chunk fails the same way, so this
        // line explains a later "retry budget exhausted" without guessing.
        if ($status >= 400) {
            Log::warning('relay source probe rejected', [
                'source_id' => $this->sourceId,
                'source_type' => $this->sourceType,
                'url' => $route['url'],
                'worker_id' => $route['worker_id'] ?? null,
                'proxied' => (bool) ($route['proxied'] ?? false),
                'http_status' => $status,
                'body' => $this->bodyExcerpt($sample),
            ]);
        }

        return ['size' => $size, 'ranges' => $ranges, 'status' => $status];
    }

    protected function curlHeaders(array $headers): array
    {
        $out = [];

        foreach ($headers as $name => $value) {
            $out[] = $name . ': ' . $value;
        }

        return $out;
    }

    /**
     * Pull the file as a dynamic queue of small ranged chunks.
     *
     * Instead of slicing the file into one big equal chunk per connection
     * (100-230 MB each), the file is cut into fixed-size chunks and every
     * finished slot immediately picks up the next chunk. Fast Workers
     * naturally take more chunks, a retry only repeats a few MB instead of a
     * couple hundred, and no single chunk can sit for minutes without
     * progress. Writing at an offset keeps completed chunks on disk.
     */
    protected function downloadSegmented($source, string $part, int $total): void
    {
        $chunkMb = max(1, (int) config('media_relay.ingest.chunk_mb', 8));
        $minChunkMb = max(1, (int) config('media_relay.ingest.min_chunk_mb', 1));
        $maxChunkMb = max($minChunkMb, (int) config('media_relay.ingest.max_chunk_mb', 16));
        $chunkSize = max($minChunkMb, min($maxChunkMb, $chunkMb)) * 1048576;
        $registry = app(WorkerRegistry::class);
        $pool = collect();
        $slots = 1;
        $strategy = (string) config('media_relay.workers.selection_strategy', 'round_robin');
        $chunkSpeed = $strategy === 'chunk_speed';
        $workerScores = [];
        $chunkCounts = [];
        $assignedTotal = 0;
        $probeCursor = 0;
        $forceProbeChunks = 0;
        $probeWaitSeconds = 0.0;
        $lastSpeedSampleAt = microtime(true);
        $lastSpeedSampleBytes = 0;
        $lastReprobeAt = 0.0;
        $speedGuard = null;
        $speedCheckSeconds = 5.0;
        $speedReprobeChunks = 2;
        $speedReprobeCooldown = 30;

        if ($chunkSpeed) {
            $speedGuard = new SpeedDropDetector(
                (int) config('media_relay.ingest.speed_window_samples', 6),
                (float) config('media_relay.ingest.speed_drop_ratio', 0.70),
                (int) config('media_relay.ingest.speed_drop_confirmations', 2)
            );
            $speedCheckSeconds = max(3.0, (float) config('media_relay.ingest.speed_check_seconds', 5));
            $speedReprobeChunks = max(1, (int) config('media_relay.ingest.speed_reprobe_chunks', 2));
            $speedReprobeCooldown = max(5, (int) config('media_relay.ingest.speed_reprobe_cooldown_seconds', 30));
        }

        // Cap how many Workers one file may use. 0 keeps the whole pool.
        $maxWorkers = max(0, (int) config('media_relay.ingest.max_workers', 0));

        // Worker changes during a long download (an endpoint was added, a
        // cooled-down one recovered) must be picked up instead of freezing the
        // width at the start. The closure also recalculates the number of
        // slots, so a newly added Worker can fill idle connections without
        // waiting for the next file.
        $refreshPool = function () use ($registry, $maxWorkers, $total, $chunkSize, &$pool, &$slots, &$workerScores) {
            $fresh = $registry->selectPool($this->url);

            if ($maxWorkers > 0) {
                $fresh = $fresh->take($maxWorkers);
            }

            $pool = $fresh->values();

            foreach ($pool as $worker) {
                $workerId = (int) $worker->id;

                // Keep a score learned from probes/real chunks for this file;
                // only seed a Worker that has no live score yet. Re-seeding
                // with a stale DB value would keep a degraded Worker in the
                // candidate list.
                if (!array_key_exists($workerId, $workerScores)) {
                    $workerScores[$workerId] = (int) ($worker->last_speed_bps ?? 0);
                }
            }

            $slots = $this->segmentedSlotCount($pool, $total, $chunkSize);

            return $registry->poolVersion();
        };

        $poolVersion = $refreshPool();

        $source->ingest_connections = $slots;
        $source->save();

        // Chunk count first: the resume manifest is keyed by the chunk size, so
        // a changed chunk_mb must restart the file instead of trusting offsets
        // that no longer line up.
        $chunkCount = (int) ceil($total / $chunkSize);

        $out = @fopen($part, 'c+b');

        if ($out === false) {
            throw new \RuntimeException('could not open the ingest target file');
        }

        // Completed chunks from an earlier attempt of this source. The target is
        // pre-sized, so its length cannot say how much of it is real; only the
        // sidecar manifest knows which ranges are already there.
        $resume = ChunkResumeState::forPart($part);
        $resumedChunks = $resume->chunks($total, $chunkSize, $chunkCount);

        if (!ftruncate($out, $total)) {
            fclose($out);

            throw new \RuntimeException('could not reserve space for the ingest target file');
        }

        if ($resumedChunks === []) {
            $resume->begin($total, $chunkSize);
        }

        $resumedBytes = 0;

        foreach (array_keys($resumedChunks) as $resumedIndex) {
            $resumedStart = $resumedIndex * $chunkSize;
            $resumedBytes += min($chunkSize, $total - $resumedStart);
        }

        if ($resumedChunks !== []) {
            Log::info('relay download resuming from the partial file', [
                'source_id' => $this->sourceId,
                'chunks_done' => count($resumedChunks),
                'chunks_total' => $chunkCount,
                'bytes_done' => $resumedBytes,
                'bytes_total' => $total,
            ]);
        }

        // Pending queue: chunk index => ['start' => int, 'length' => int].
        // Materialise chunks lazily so max_pending_chunks bounds memory while
        // still letting the remaining chunks be fetched as slots free up.
        $pending = [];
        $configuredPending = max(0, (int) config('media_relay.ingest.max_pending_chunks', 0));
        $pendingLimit = $configuredPending > 0 ? $configuredPending : $chunkCount;
        $nextChunk = 0;

        $fillPending = function () use (&$pending, &$nextChunk, $chunkCount, $chunkSize, $total, $pendingLimit, &$resumedChunks) {
            while ($nextChunk < $chunkCount && count($pending) < $pendingLimit) {
                $index = $nextChunk;
                $nextChunk++;

                // Already flushed to disk by an earlier attempt: never refetch.
                if (isset($resumedChunks[$index])) {
                    continue;
                }

                $start = $index * $chunkSize;
                $pending[$index] = ['start' => $start, 'length' => min($chunkSize, $total - $start)];
            }
        };

        $fillPending();

        $multi = curl_multi_init();

        // curl keeps finished connections alive for reuse: its default cache
        // holds four per easy handle, so a file with a handful of slots can
        // leave several times the budget open at the origin. Capping the cache
        // alone is not enough either, because cached sockets sit next to the
        // active ones; the multi handle's total is capped to the slots as well,
        // so the sockets the origin sees never exceed the panel's budget.
        $syncConnectionCache = function () use ($multi, &$slots) {
            $slots = max(1, (int) $slots);

            curl_multi_setopt($multi, CURLMOPT_MAXCONNECTS, $slots);
            curl_multi_setopt($multi, CURLMOPT_MAX_TOTAL_CONNECTIONS, $slots);
        };

        $syncConnectionCache();

        $handles = [];   // chunk index => curl handle
        $routes = [];    // chunk index => route used
        $written = [];   // chunk index => bytes written
        $lengths = [];   // chunk index => expected bytes
        $inFlight = [];  // chunk index => true, ordered by dispatch
        $failed = [];    // chunk index => error message
        // Response diagnostics kept per chunk. A failing chunk records the
        // status line, the Worker's upstream status, Retry-After and the first
        // bytes of the body, so the log explains *why* a download failed
        // instead of one generic "retry budget exhausted".
        $httpCodes = [];
        $upstreamStatuses = [];
        $retryAfter = [];
        $contentTypes = [];
        $bodySamples = [];
        // One failure per Worker for this file. A failing origin can fail
        // dozens of chunks at once; charging every chunk to its Worker used to
        // push the whole pool over the auto-disable threshold in seconds.
        $failedWorkerMessages = [];
        $poolSizeAtStart = max(1, $pool->count());
        $received = $resumedBytes;
        $downloadStartedAt = microtime(true);

        try {
            // Track the curl handle object hash -> chunk index. The write
            // callback only receives the handle, and resource ids get reused,
            // so an explicit map set at dispatch time is the safe binding.
            $handleChunkMap = [];

            $bindHandle = function ($handle, int $index) use (&$handleChunkMap) {
                $handleChunkMap[spl_object_id($handle)] = $index;
            };

            $chunkFor = function ($handle) use (&$handleChunkMap) {
                return $handleChunkMap[spl_object_id($handle)] ?? null;
            };

            $writer = function ($ch, string $data) use ($out, $chunkSize, $chunkFor, &$lengths, &$written, &$received, &$bodySamples, &$httpCodes) {
                $index = $chunkFor($ch);

                if ($index === null) {
                    return 0;
                }

                // Only an error response has a meaningful body. A 206 body is
                // media bytes and must never reach the log; headers always
                // arrive before the first write, so the status is known here.
                $status = (int) ($httpCodes[$index] ?? 0);
                $sample = $bodySamples[$index] ?? '';

                if (($status === 0 || $status >= 400) && strlen($sample) < 512) {
                    $bodySamples[$index] = $sample . substr($data, 0, 512 - strlen($sample));
                }

                $start = $index * $chunkSize;
                $remaining = ($lengths[$index] ?? 0) - ($written[$index] ?? 0);

                // A source that ignored the range and started sending the
                // whole file would run past the chunk; stop it there.
                if ($remaining <= 0) {
                    return 0;
                }

                if (strlen($data) > $remaining) {
                    $data = substr($data, 0, $remaining);
                }

                fseek($out, $start + ($written[$index] ?? 0));
                $bytes = fwrite($out, $data);

                if ($bytes === false || $bytes !== strlen($data)) {
                    return 0;
                }

                $written[$index] = ($written[$index] ?? 0) + $bytes;
                $received += $bytes;

                return $bytes;
            };

            // Every chunk is distributed across the whole usable pool,
            // regardless of whether the pool was ordered by speed, LRU, or
            // priority. A long download must not collapse onto one Worker.
            $workerIndices = $pool->keys()->all();
            $workerCount = $pool->count();
            $currentWorker = 0;
            $poolRefreshSeconds = max(3, (int) config('media_relay.ingest.pool_refresh_seconds', 10));
            $lastPoolRefresh = microtime(true);

            // Status line and the headers a Worker uses to describe its own
            // upstream answer. Kept per chunk so a failure can be logged as
            // "HTTP 429 (upstream 429)" instead of one generic message.
            $headerReader = function ($ch, string $header) use ($chunkFor, &$httpCodes, &$upstreamStatuses, &$retryAfter, &$contentTypes) {
                $index = $chunkFor($ch);

                if ($index === null) {
                    return strlen($header);
                }

                $line = trim($header);

                if ($line === '') {
                    return strlen($header);
                }

                if (preg_match('#^HTTP/\S+\s+(\d{3})#i', $line, $match)) {
                    $httpCodes[$index] = (int) $match[1];

                    return strlen($header);
                }

                $separator = strpos($line, ':');

                if ($separator === false) {
                    return strlen($header);
                }

                $name = strtolower(trim(substr($line, 0, $separator)));
                $value = trim(substr($line, $separator + 1));

                if ($name === 'x-proxy-upstream-status') {
                    $upstreamStatuses[$index] = $value;
                } elseif ($name === 'retry-after') {
                    $retryAfter[$index] = $value;
                } elseif ($name === 'content-type') {
                    $contentTypes[$index] = $value;
                }

                return strlen($header);
            };

            $startChunk = function (int $index) use ($registry, $multi, &$pending, &$handles, &$routes, &$written, &$lengths, &$inFlight, $writer, $headerReader, $chunkSize, $bindHandle, &$workerIndices, &$workerCount, &$currentWorker, &$pool, $chunkSpeed, &$workerScores, &$chunkCounts, &$assignedTotal, &$probeCursor, &$forceProbeChunks, &$probeWaitSeconds) {
                $meta = $pending[$index];
                unset($pending[$index]);

                // A retried chunk comes back with the Worker that just failed
                // it excluded, so one stalled endpoint cannot swallow the retry.
                $excludeWorkers = array_values(array_filter(
                    array_map('intval', (array) ($meta['exclude'] ?? [])),
                    function (int $id) {
                        return $id > 0;
                    }
                ));

                $start = $meta['start'];
                $length = $meta['length'];
                $written[$index] = 0;
                $lengths[$index] = $length;
                $inFlight[$index] = true;

                $range = $start . '-' . ($start + $length - 1);

                if ($workerCount > 0) {
                    $worker = null;

                    if ($chunkSpeed) {
                        // Normally probe the two strongest candidates plus one
                        // explorer. After a throughput drop, force a full-pool
                        // probe for a few chunks so a newly better Worker can
                        // replace a degraded one immediately.
                        if ($forceProbeChunks > 0) {
                            $candidates = $pool->values();
                            $forceProbeChunks = max(0, $forceProbeChunks - 1);
                        } else {
                            $candidates = $pool->sortByDesc(function ($candidate) use (&$workerScores) {
                                return (int) ($workerScores[(int) $candidate->id] ?? $candidate->last_speed_bps ?? 0);
                            })->take(2)->values();

                            // Explore one additional Worker in rotation. Without
                            // this, a Worker with a stale low score would never be
                            // probed and could never prove it is faster for this
                            // chunk.
                            if ($workerCount > 1) {
                                $explorer = $pool->get($workerIndices[$probeCursor % $workerCount]);
                                $probeCursor++;

                                if ($explorer !== null && !$candidates->contains(function ($candidate) use ($explorer) {
                                    return (int) $candidate->id === (int) $explorer->id;
                                })) {
                                    $candidates->push($explorer);
                                }
                            }
                        }

                        if ($candidates->isNotEmpty()) {
                            $sampleBytes = max(16384, min(65536, intdiv($length, 8)));
                            $probeStartedAt = microtime(true);
                            $probe = $this->probeChunkWorkers($candidates, $range, $sampleBytes);
                            // Probe time is not download throughput; exclude it
                            // from the speed-drop sample window.
                            $probeWaitSeconds += max(0.0, microtime(true) - $probeStartedAt);

                            foreach ($probe as $workerId => $speed) {
                                $workerScores[(int) $workerId] = (int) round(
                                    (($workerScores[(int) $workerId] ?? 0) * 0.5) + ((int) $speed * 0.5)
                                );
                            }

                            $chosen = ChunkRouter::choose($probe, $chunkCounts, $assignedTotal);

                            if ($chosen !== null) {
                                $worker = $pool->firstWhere('id', $chosen);
                            }
                        }
                    }

                    if ($worker === null) {
                        // Round-robin fallback when a probe fails. The pool's
                        // ordering still reflects the selected strategy.
                        if ($currentWorker >= $workerCount) {
                            $currentWorker = 0;
                        }

                        $worker = $pool->get($workerIndices[$currentWorker]);
                        $currentWorker = ($currentWorker + 1) % $workerCount;
                    }

                    if ($worker !== null && in_array((int) $worker->id, $excludeWorkers, true)) {
                        $alternative = $pool->first(function ($candidate) use ($excludeWorkers) {
                            return !in_array((int) $candidate->id, $excludeWorkers, true);
                        });

                        if ($alternative !== null) {
                            $worker = $alternative;
                        }
                    }

                    if ($chunkSpeed && $worker !== null) {
                        $workerId = (int) $worker->id;
                        $chunkCounts[$workerId] = (int) ($chunkCounts[$workerId] ?? 0) + 1;
                        $assignedTotal++;
                    }

                    $route = $registry->routeFor($worker, $this->url, $range);
                } else {
                    $route = $registry->route($this->url, $range, $excludeWorkers);
                }

                $routes[$index] = $route;
                $options = [
                    CURLOPT_FOLLOWLOCATION => true,
                    CURLOPT_MAXREDIRS => 3,
                    CURLOPT_CONNECTTIMEOUT => 30,
                    CURLOPT_LOW_SPEED_LIMIT => 1,
                    CURLOPT_LOW_SPEED_TIME => (int) config('media_relay.ingest.chunk_stall_timeout', 60),
                    // Hard ceiling in addition to the low-speed check so a
                    // half-open connection cannot keep a slot forever.
                    CURLOPT_TIMEOUT => max(30, (int) config('media_relay.ingest.chunk_stall_timeout', 60) * 2),
                    CURLOPT_TCP_KEEPALIVE => 1,
                    CURLOPT_USERAGENT => (string) config('media_relay.relay.user_agent', 'flixy-media-relay/1.0'),
                    CURLOPT_HEADERFUNCTION => $headerReader,
                    CURLOPT_WRITEFUNCTION => $writer,
                ];

                if ($route['proxied']) {
                    if (!empty($route['headers'])) {
                        $options[CURLOPT_HTTPHEADER] = $this->curlHeaders($route['headers']);
                    }
                } else {
                    $options[CURLOPT_RANGE] = $range;
                }

                $handle = curl_init($route['url']);
                curl_setopt_array($handle, $options);

                curl_multi_add_handle($multi, $handle);
                $handles[$index] = $handle;
                $bindHandle($handle, $index);
            };

            // Fill every slot with the first chunks of the queue.
            $fillSlots = function () use (&$handles, &$pending, &$slots, $startChunk, $fillPending) {
                $fillPending();

                while (count($handles) < $slots) {
                    $index = array_key_first($pending);

                    if ($index === null) {
                        break;
                    }

                    $startChunk($index);
                }
            };

            $fillSlots();

            $lastUpdate = microtime(true);
            $lastSpeedSampleAt = microtime(true);
            $lastSpeedSampleBytes = $received;
            // Any probes during the initial fill happened before this window.
            $probeWaitSeconds = 0.0;

            // curl_multi_info_read is the only reliable "this handle finished"
            // signal, so the loop polls it and refills freed slots from the
            // pending queue as soon as a chunk completes.
            $harvest = function () use ($multi, $registry, &$handles, &$routes, &$written, &$lengths, &$inFlight, &$failed, &$failedWorkerMessages, &$received, &$pending, &$handleChunkMap, &$workerScores, &$httpCodes, &$upstreamStatuses, &$retryAfter, &$contentTypes, &$bodySamples, $chunkSize, $startChunk, $fillSlots, $out, $resume) {
                while (true) {
                    $info = curl_multi_info_read($multi);

                    if ($info === false) {
                        break;
                    }

                    $handle = $info['handle'];
                    $index = null;

                    foreach ($handles as $candidate => $candidateHandle) {
                        if ($candidateHandle === $handle) {
                            $index = $candidate;
                            break;
                        }
                    }

                    if ($index === null) {
                        continue;
                    }

                    $errno = curl_errno($handle);
                    $code = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
                    $durationMs = max(1, (int) round(((float) curl_getinfo($handle, CURLINFO_TOTAL_TIME)) * 1000));
                    $route = $routes[$index] ?? [];
                    $expected = $lengths[$index];
                    $got = $written[$index] ?? 0;
                    $message = null;

                    if ($errno !== 0) {
                        $message = curl_error($handle);
                    } elseif ($code !== 206) {
                        $message = 'the source answered ' . $code . ' to a ranged request';
                    } elseif ($got !== $expected) {
                        $message = sprintf(
                            'chunk %d stopped at %d of %d bytes',
                            $index,
                            $got,
                            $expected
                        );
                    }

                    if ($message === null) {
                        unset($bodySamples[$index]);

                        // Record the chunk only after its bytes left PHP and the
                        // kernel cache, so a resumed attempt never skips a range
                        // that was not really written.
                        @fflush($out);

                        if (function_exists('fsync')) {
                            @fsync($out);
                        }

                        $resume->remember($index);

                        $registry->reportSuccess($route['worker_id'] ?? null, $got, $durationMs);

                        $workerId = (int) ($route['worker_id'] ?? 0);

                        if ($workerId > 0 && $got > 0) {
                            $actualSpeed = $got / max(0.001, $durationMs / 1000);
                            $workerScores[$workerId] = (int) round(
                                (($workerScores[$workerId] ?? 0) * 0.5) + ($actualSpeed * 0.5)
                            );

                            unset($failedWorkerMessages[$workerId]);
                        }
                    } else {
                        $failed[$index] = $message;
                        $chunkStart = $index * $chunkSize;
                        $chunkLength = (int) ($lengths[$index] ?? 0);

                        Log::warning('relay chunk failed', [
                            'source_id' => $this->sourceId,
                            'source_type' => $this->sourceType,
                            'chunk' => $index,
                            'range' => $chunkStart . '-' . ($chunkStart + max(0, $chunkLength - 1)),
                            'worker_id' => $route['worker_id'] ?? null,
                            'worker' => $route['worker_name'] ?? null,
                            'proxied' => (bool) ($route['proxied'] ?? false),
                            'http_status' => $httpCodes[$index] ?? null,
                            'upstream_status' => $upstreamStatuses[$index] ?? null,
                            'retry_after' => $retryAfter[$index] ?? null,
                            'content_type' => $contentTypes[$index] ?? null,
                            'curl_errno' => $errno,
                            'curl_error' => $errno !== 0 ? $message : null,
                            'bytes' => $got . '/' . $expected,
                            'duration_ms' => $durationMs,
                            'error' => $message,
                            'body' => $this->bodyExcerpt($bodySamples[$index] ?? null),
                        ]);

                        if (!empty($route['worker_id'])) {
                            $failedWorkerMessages[(int) $route['worker_id']] = $message;
                        }
                    }

                    curl_multi_remove_handle($multi, $handle);
                    curl_close($handle);
                    unset($handles[$index], $inFlight[$index], $handleChunkMap[spl_object_id($handle)]);

                    // Free slot: materialise more work and immediately pick up
                    // the next pending chunk.
                    $fillSlots();
                }
            };

            // Failed chunks are retried by feeding them back into this same
            // queue: a whole wave of retries is dispatched across free slots
            // at once instead of one blocking range at a time. Sequential
            // retries were what exhausted the retry budget on slow endpoints.
            $retryAttempts = [];
            $retryRounds = 2;
            $retryStartedAt = microtime(true);
            // Bound the whole retry pass so a dead source still releases the
            // download slot quickly. With concurrent retries one dead source
            // costs a wave of stall timeouts, not one per failed chunk.
            $retryBudget = max(30, (int) config('media_relay.ingest.chunk_retry_budget', 180));
            $budgetExhausted = false;

            while (true) {
                $status = curl_multi_exec($multi, $running);

                if ($running) {
                    curl_multi_select($multi, 1.0);
                }

                $harvest();

                $healthChanged = $registry->poolVersion() !== $poolVersion;

                if ($healthChanged || microtime(true) - $lastPoolRefresh >= $poolRefreshSeconds) {
                    // A Worker recovered (or was removed) mid-download: refresh
                    // immediately so its capacity helps the current file, not
                    // just the next one.
                    $poolVersion = $refreshPool();
                    $syncConnectionCache();
                    $workerIndices = $pool->keys()->all();
                    $workerCount = $pool->count();
                    $currentWorker = $workerCount > 0 ? $currentWorker % $workerCount : 0;
                    $lastPoolRefresh = microtime(true);
                    $source->ingest_connections = max(count($handles), $slots);
                    $source->save();
                    $fillSlots();
                }

                if ($speedGuard !== null && ($sampleNow = microtime(true)) - $lastSpeedSampleAt >= $speedCheckSeconds) {
                    $elapsed = $sampleNow - $lastSpeedSampleAt - $probeWaitSeconds;
                    $probeWaitSeconds = 0.0;
                    $lastSpeedSampleAt = $sampleNow;

                    if ($elapsed >= 0.5) {
                        $currentSpeed = max(0.0, ($received - $lastSpeedSampleBytes) / $elapsed);
                        $lastSpeedSampleBytes = $received;

                        if ($sampleNow - $lastReprobeAt >= $speedReprobeCooldown) {
                            $baseline = $speedGuard->baseline();

                            if ($speedGuard->observe($currentSpeed)) {
                                $forceProbeChunks = $speedReprobeChunks;
                                $lastReprobeAt = $sampleNow;
                                $poolVersion = $refreshPool();
                                $syncConnectionCache();
                                $workerIndices = $pool->keys()->all();
                                $workerCount = $pool->count();
                                $currentWorker = $workerCount > 0 ? $currentWorker % $workerCount : 0;
                                $probeCursor = 0;
                                $lastPoolRefresh = $sampleNow;
                                $source->ingest_connections = max(count($handles), $slots);
                                $source->save();
                                $fillSlots();

                                Log::warning('relay download speed dropped; re-probing Workers', [
                                    'source_id' => $this->sourceId,
                                    'current_bps' => (int) round($currentSpeed),
                                    'baseline_bps' => (int) round($baseline),
                                    'probe_chunks' => $forceProbeChunks,
                                ]);
                            }
                        } else {
                            // A re-probe is already cooling down; start a fresh
                            // baseline instead of carrying the old peak into it.
                            $speedGuard->reset($currentSpeed);
                        }
                    } else {
                        // Almost the whole interval was probe time.
                        $lastSpeedSampleBytes = $received;
                    }
                }

                if (microtime(true) - $lastUpdate >= 5) {
                    $elapsed = max(1, microtime(true) - $downloadStartedAt);
                    $this->setStatus(
                        $source,
                        'downloading',
                        (int) min(100, $received / $total * 100),
                        $received,
                        (int) round($received / $elapsed)
                    );
                    $lastUpdate = microtime(true);
                }
                if (!empty($handles) || !empty($pending) || $nextChunk < $chunkCount) {
                    // Still transferring: keep polling, harvesting, refilling.
                } elseif (!empty($failed) && $status === CURLM_OK) {
                    // Every dispatchable chunk finished. Requeue the failures
                    // so the next wave runs in parallel on other Workers.
                    $retryable = [];

                    foreach (array_keys($failed) as $failedIndex) {
                        if ((int) ($retryAttempts[$failedIndex] ?? 0) < $retryRounds) {
                            $retryable[$failedIndex] = true;
                        }
                    }

                    if (empty($retryable)) {
                        break;
                    }

                    if (microtime(true) - $retryStartedAt >= $retryBudget) {
                        // Another wave would hold this download slot past the
                        // budget: report the failures gathered so far.
                        $budgetExhausted = true;
                        break;
                    }

                    foreach (array_keys($retryable) as $failedIndex) {
                        $retryAttempts[$failedIndex] = (int) ($retryAttempts[$failedIndex] ?? 0) + 1;
                        $retryStart = $failedIndex * $chunkSize;
                        // Restarting a range rewrites bytes already counted as
                        // received, so drop them before they arrive twice.
                        $received = max(0, $received - (int) ($written[$failedIndex] ?? 0));
                        $pending[$failedIndex] = [
                            'start' => $retryStart,
                            'length' => min($chunkSize, $total - $retryStart),
                            'exclude' => [(int) ($routes[$failedIndex]['worker_id'] ?? 0)],
                        ];
                        unset($failed[$failedIndex]);
                    }

                    $fillSlots();
                } else {
                    break;
                }
            }

            $harvest();

            $failuresReported = false;
            $reportFailures = function () use (&$failuresReported, &$failedWorkerMessages, $poolSizeAtStart, $registry) {
                if ($failuresReported) {
                    return;
                }

                $failuresReported = true;

                // If most of the pool failed the same file, the origin is the
                // common factor, not every Worker. Do not auto-disable the
                // pool for a source outage; keep one failure at most for
                // isolated Workers so a genuinely bad endpoint still leaves
                // the pool.
                $widespreadFailure = $poolSizeAtStart >= 3
                    && count($failedWorkerMessages) >= (int) ceil($poolSizeAtStart / 2);

                if ($widespreadFailure) {
                    Log::warning('Source-wide transfer failure; Worker pool left intact', [
                        'source_id' => $this->sourceId,
                        'failed_workers' => count($failedWorkerMessages),
                        'pool_size' => $poolSizeAtStart,
                    ]);

                    return;
                }

                foreach ($failedWorkerMessages as $workerId => $message) {
                    $registry->reportFailure($workerId, $message);
                }
            };


            $reportFailures();

            if (!empty($failed)) {
                $summary = $this->failureSummary($failed, $routes, $httpCodes, $upstreamStatuses, $bodySamples, $retryStartedAt);

                Log::error('relay segmented download failed', [
                    'source_id' => $this->sourceId,
                    'source_type' => $this->sourceType,
                    'url' => $this->url,
                    'reason' => $budgetExhausted ? 'retry budget exhausted' : 'chunks still failing after retries',
                    'elapsed_s' => (int) round(microtime(true) - $retryStartedAt),
                    'failed_chunks' => count($failed),
                    'summary' => $summary,
                ]);

                throw new \RuntimeException(($budgetExhausted ? 'segmented download retry budget exhausted: ' : '') . $summary);
            }
        } finally {
            curl_multi_close($multi);
            fflush($out);
            fclose($out);
        }

        clearstatcache(true, $part);

        if ((int) filesize($part) !== $total) {
            throw new \RuntimeException(sprintf(
                'the assembled file is %d bytes, expected %d',
                (int) filesize($part),
                $total
            ));
        }

        // The whole file is on disk now; the manifest has done its job.
        $resume->forget();
    }

    /**
     * Width of the segmented download for the current Worker pool.
     *
     * Each slot owns one connection. With Workers, the pool size times
     * streams-per-worker sets the width and the configured connection budget
     * remains the ceiling; without Workers only the direct budget applies.
     */

    /**
     * Measure the first bytes of one chunk through several Workers in
     * parallel. Only successful responses with at least one byte contribute a
     * speed; a failed probe simply removes that Worker from this chunk's
     * choice and never marks it unhealthy.
     *
     * @param  \Illuminate\Support\Collection<int, \App\RelayWorker>  $workers
     * @return array<int, int> Worker id => bytes per second
     */
    protected function probeChunkWorkers($workers, string $range, int $sampleBytes): array
    {
        if ($workers->isEmpty() || $sampleBytes <= 0) {
            return [];
        }

        $start = (int) explode('-', $range)[0];
        $sampleRange = $start . '-' . ($start + $sampleBytes - 1);
        $registry = app(WorkerRegistry::class);
        $multi = curl_multi_init();
        $handles = [];
        $states = [];
        $speeds = [];

        foreach ($workers as $worker) {
            $url = $registry->buildUrl($worker, $this->url, $sampleRange);
            $handle = curl_init($url);

            if ($handle === false) {
                continue;
            }

            $state = new \stdClass();
            $state->workerId = (int) $worker->id;
            $state->bytes = 0;
            $state->startedAt = microtime(true);

            $writer = function ($ch, string $data) use ($state, $sampleBytes) {
                if ($state->bytes >= $sampleBytes) {
                    return 0;
                }

                $take = min(strlen($data), $sampleBytes - $state->bytes);
                $state->bytes += $take;

                return $take;
            };

            $options = [
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 3,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 8,
                CURLOPT_LOW_SPEED_LIMIT => 1,
                CURLOPT_LOW_SPEED_TIME => 3,
                CURLOPT_NOSIGNAL => true,
                CURLOPT_USERAGENT => (string) config('media_relay.relay.user_agent', 'flixy-media-relay/1.0'),
                CURLOPT_WRITEFUNCTION => $writer,
            ];

            $headers = $registry->headers($worker);

            if (!empty($headers)) {
                $options[CURLOPT_HTTPHEADER] = $this->curlHeaders($headers);
            }

            curl_setopt_array($handle, $options);
            curl_multi_add_handle($multi, $handle);

            $key = spl_object_id($handle);
            $handles[$key] = $handle;
            $states[$key] = $state;
        }

        if (empty($handles)) {
            curl_multi_close($multi);

            return [];
        }

        $running = 0;

        do {
            curl_multi_exec($multi, $running);

            if ($running) {
                curl_multi_select($multi, 0.5);
            }

            while (($info = curl_multi_info_read($multi)) !== false) {
                $handle = $info['handle'];
                $key = spl_object_id($handle);

                if (!isset($states[$key])) {
                    continue;
                }

                $state = $states[$key];
                $duration = max(0.001, microtime(true) - $state->startedAt);
                $code = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);

                if ($state->bytes > 0 && in_array($code, [200, 206], true)) {
                    $speeds[$state->workerId] = (int) round($state->bytes / $duration);
                }

                curl_multi_remove_handle($multi, $handle);
                curl_close($handle);
                unset($handles[$key], $states[$key]);
            }
        } while ($running > 0 || !empty($handles));

        curl_multi_close($multi);

        return $speeds;
    }

    protected function segmentedSlotCount(Collection $pool, int $total, int $chunkSize): int
    {
        $slots = $pool->isNotEmpty()
            ? min(
                $pool->count() * max(1, (int) config('media_relay.ingest.streams_per_worker', 1)),
                $this->connectionCount()
            )
            : $this->connectionCount();

        return max(1, min($slots, (int) ceil($total / max(1, $chunkSize))));
    }

    /**
     * Download one range with a single Worker. Used for retrying just the
     * failed chunks after the concurrent first pass.
     */
    protected function downloadChunk(array $route, $out, int $start, int $length, string $range): array
    {
        $this->noteWorker($route['worker_id'] ?? null);

        $written = 0;
        $httpStatus = 0;
        $upstreamStatus = null;
        $retryAfterHeader = null;
        $body = '';
        $options = [
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_CONNECTTIMEOUT => 30,
            CURLOPT_LOW_SPEED_LIMIT => 1,
            CURLOPT_LOW_SPEED_TIME => (int) config('media_relay.ingest.chunk_stall_timeout', 60),
            CURLOPT_TIMEOUT => max(30, (int) config('media_relay.ingest.chunk_stall_timeout', 60) * 2),
            CURLOPT_TCP_KEEPALIVE => 1,
            CURLOPT_USERAGENT => (string) config('media_relay.relay.user_agent', 'flixy-media-relay/1.0'),
            CURLOPT_HEADERFUNCTION => function ($ch, string $header) use (&$httpStatus, &$upstreamStatus, &$retryAfterHeader) {
                $line = trim($header);

                if (preg_match('#^HTTP/\S+\s+(\d{3})#i', $line, $match)) {
                    $httpStatus = (int) $match[1];

                    return strlen($header);
                }

                $separator = strpos($line, ':');

                if ($separator === false) {
                    return strlen($header);
                }

                $name = strtolower(trim(substr($line, 0, $separator)));
                $value = trim(substr($line, $separator + 1));

                if ($name === 'x-proxy-upstream-status') {
                    $upstreamStatus = $value;
                } elseif ($name === 'retry-after') {
                    $retryAfterHeader = $value;
                }

                return strlen($header);
            },
            CURLOPT_WRITEFUNCTION => function ($ch, string $data) use ($out, $start, $length, &$written, &$body, &$httpStatus) {
                $remaining = $length - $written;

                if ($remaining <= 0) {
                    return 0;
                }

                if (($httpStatus === 0 || $httpStatus >= 400) && strlen($body) < 512) {
                    $body .= substr($data, 0, 512 - strlen($body));
                }

                if (strlen($data) > $remaining) {
                    $data = substr($data, 0, $remaining);
                }

                fseek($out, $start + $written);
                $bytes = fwrite($out, $data);

                if ($bytes === false || $bytes !== strlen($data)) {
                    return 0;
                }

                $written += $bytes;

                return $bytes;
            },
        ];

        if ($route['proxied']) {
            if (!empty($route['headers'])) {
                $options[CURLOPT_HTTPHEADER] = $this->curlHeaders($route['headers']);
            }
        } else {
            $options[CURLOPT_RANGE] = $range;
        }

        $handle = curl_init($route['url']);

        if ($handle === false) {
            return ['ok' => false, 'bytes' => 0, 'duration_ms' => 0, 'error' => 'could not initialise curl'];
        }

        curl_setopt_array($handle, $options);
        curl_exec($handle);

        $errno = curl_errno($handle);
        $code = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $durationMs = max(1, (int) round(((float) curl_getinfo($handle, CURLINFO_TOTAL_TIME)) * 1000));
        $error = $errno !== 0
            ? curl_error($handle)
            : ($code !== 206
                ? 'the source answered ' . $code . ' to a ranged request'
                : ($written !== $length ? 'the retry stopped early' : ''));

        curl_close($handle);

        return [
            'ok' => $error === '' && $written === $length,
            'bytes' => $written,
            'duration_ms' => $durationMs,
            'error' => $error ?: 'chunk retry failed',
            'http_status' => $httpStatus > 0 ? $httpStatus : $code,
            'upstream_status' => $upstreamStatus,
            'retry_after' => $retryAfterHeader,
            'body' => $this->bodyExcerpt($body),
        ];
    }

    /**
     * Single-connection fallback for sources without range support.
     */
    protected function downloadStream($source, string $part, int $expected): void
    {
        $route = app(WorkerRegistry::class)->route($this->url);
        $requestHeaders = [];

        foreach (($route['headers'] ?? []) as $name => $value) {
            $requestHeaders[] = $name . ': ' . $value;
        }

        $context = stream_context_create(['http' => [
            'method' => 'GET',
            'header' => implode("\r\n", $requestHeaders),
            // Per-read timeout: this is a stall guard, not a cap on the whole
            // transfer, so a slow-but-alive source keeps working while a dead
            // one frees the single worker within minutes.
            'timeout' => (int) config('media_relay.ingest.stall_timeout', 300),
            'user_agent' => (string) config('media_relay.relay.user_agent', 'flixy-media-relay/1.0'),
            'follow_location' => 1,
        ]]);

        $remote = @fopen($route['url'], 'rb', false, $context);

        if ($remote === false) {
            throw new \RuntimeException("could not open the source URL");
        }

        if ($expected === 0) {
            foreach (stream_get_meta_data($remote)['wrapper_data'] ?? [] as $header) {
                if (stripos((string) $header, 'content-length:') === 0) {
                    $expected = (int) trim(substr((string) $header, 15));
                    break;
                }
            }
        }

        // A sequential stream always starts at byte zero, so a manifest left by
        // a segmented attempt no longer describes this file.
        ChunkResumeState::forPart($part)->forget();

        $out = @fopen($part, 'wb');

        if ($out === false) {
            fclose($remote);

            throw new \RuntimeException('could not open the ingest target file');
        }

        $source->ingest_connections = 1;
        $source->save();

        $received = 0;
        $lastUpdate = microtime(true);
        $downloadStartedAt = microtime(true);
        $minStreamBps = max(0, (int) config('media_relay.ingest.min_stream_kbps', 64)) * 1024;
        $streamWindow = max(30, (int) config('media_relay.ingest.stream_stall_seconds', 180));
        $speedWindowStartedAt = $downloadStartedAt;
        $speedWindowBytes = 0;

        try {
            while (!feof($remote)) {
                // A TLS reset is a warning in PHP; promote it to a normal
                // false return so the retry path handles it instead of the
                // error handler turning it into a failed job.
                // Keep each read small enough that the speed guard can run
                // while the source is still sending. A 1 MB read on a
                // 10 KB/s connection blocks for over a minute before the
                // window check gets a chance to fire.
                $buffer = @fread($remote, 65536);

                if ($buffer === false) {
                    break;
                }

                fwrite($out, $buffer);
                $received += strlen($buffer);

                if ($minStreamBps > 0 && microtime(true) - $speedWindowStartedAt >= $streamWindow) {
                    $windowSeconds = max(0.001, microtime(true) - $speedWindowStartedAt);
                    $windowSpeed = ($received - $speedWindowBytes) / $windowSeconds;

                    if ($windowSpeed < $minStreamBps) {
                        throw new \RuntimeException(sprintf(
                            'single-stream transfer is too slow: %.0f KB/s for %d seconds (minimum %d KB/s)',
                            $windowSpeed / 1024,
                            $streamWindow,
                            (int) ($minStreamBps / 1024)
                        ));
                    }

                    $speedWindowStartedAt = microtime(true);
                    $speedWindowBytes = $received;
                }

                if (microtime(true) - $lastUpdate >= 5) {
                    $elapsed = max(1, microtime(true) - $downloadStartedAt);
                    $progress = $expected > 0 ? (int) ($received / $expected * 100) : 0;
                    $this->setStatus(
                        $source,
                        'downloading',
                        $progress,
                        $received,
                        (int) round($received / $elapsed)
                    );
                    $lastUpdate = microtime(true);
                }
            }
        } finally {
            fclose($remote);
            fclose($out);
        }

        if ($received === 0) {
            throw new \RuntimeException('the source URL returned no bytes');
        }

        if ($expected > 0 && $received < $expected) {
            throw new \RuntimeException(sprintf(
                'the transfer stopped early: %d of %d bytes (stall or dropped connection)',
                $received,
                $expected
            ));
        }
    }

    /**
     * Bounded, printable body sample from a failed response. A Worker or CDN
     * usually answers 429/403 with a short JSON/HTML body; media bytes must
     * never end up in the log.
     */
    protected function bodyExcerpt(?string $body): string
    {
        if ($body === null || $body === '') {
            return '';
        }

        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/', ' ', $body);

        if ($text === null) {
            $text = $body;
        }

        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;

        return Str::limit(trim((string) $text), 300);
    }

    /**
     * One line explaining a failed segmented download: how many chunks failed,
     * which HTTP statuses they returned, and a sample body from the first
     * failure. It is also stored in ingest_error, so the Media Relay panel
     * shows the cause without shell access to the server.
     */
    protected function failureSummary(array $failed, array $routes, array $httpCodes, array $upstreamStatuses, array $bodySamples, float $startedAt): string
    {
        $codes = [];

        foreach (array_keys($failed) as $index) {
            $code = (int) ($httpCodes[$index] ?? 0);
            $codes[$code] = ($codes[$code] ?? 0) + 1;
        }

        ksort($codes);

        $parts = [];

        foreach ($codes as $code => $count) {
            $parts[] = ($code > 0 ? 'HTTP ' . $code : 'no response') . ' x' . $count;
        }

        $first = array_key_first($failed);

        if ($first === null) {
            return 'no failed chunk recorded';
        }

        $route = $routes[$first] ?? [];
        $worker = !empty($route['worker_id'])
            ? 'worker #' . $route['worker_id'] . (!empty($route['worker_name']) ? ' (' . $route['worker_name'] . ')' : '')
            : 'direct';
        $status = (int) ($httpCodes[$first] ?? 0);
        $upstream = (string) ($upstreamStatuses[$first] ?? '');
        $body = $this->bodyExcerpt($bodySamples[$first] ?? null);
        $detail = Str::limit((string) ($failed[$first] ?? ''), 140);

        $summary = sprintf(
            '%d chunk(s) failed after %ds [%s]; first: chunk %s via %s, %s%s%s',
            count($failed),
            (int) round(microtime(true) - $startedAt),
            implode(', ', $parts),
            (string) $first,
            $worker,
            $status > 0 ? 'HTTP ' . $status : 'no HTTP response',
            $upstream !== '' ? ', upstream ' . $upstream : '',
            $body !== '' ? ', body: "' . $body . '"' : ($detail !== '' ? ', detail: "' . $detail . '"' : '')
        );

        return Str::limit($summary, 380);
    }

    protected function isRemoteSizeAcceptable(string $part): bool
    {
        $maxBytes = (int) config('media_relay.upload.max_size', 2048) * 1048576;

        return filesize($part) <= $maxBytes;
    }

    protected function guessMime(string $url): string
    {
        $extension = strtolower(pathinfo(parse_url($url, PHP_URL_PATH) ?? '', PATHINFO_EXTENSION));

        return match ($extension) {
            'mp4' => 'video/mp4',
            'mkv' => 'video/x-matroska',
            'mov' => 'video/quicktime',
            'webm' => 'video/webm',
            'm3u8' => 'application/vnd.apple.mpegurl',
            default => 'video/mp4',
        };
    }
}
