<?php

namespace App\Jobs;

use App\ContentSource;
use App\EpisodeSource;
use App\Services\Relay\SourceRequeuer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Puts every row the panel's failed-source list accepts back on the queue.
 *
 * The list is paged and can hold thousands of rows, so the panel button only
 * starts this walk: an HTTP request may not outlive its own execution limit.
 *
 * Both tables are followed by id with chunkById, which stays correct while
 * requeued rows leave the filter mid-walk. SourceRequeuer still refuses
 * quarantined, blocked and non-HTTP rows one by one.
 */
class RequeueFailedSources implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Rows read per query, small enough to keep each chunk's dispatches short. */
    protected const CHUNK = 200;

    /** Far above the walk itself; it only bounds a pathological backlog. */
    public $timeout = 900;

    public $tries = 1;

    /** A second click while the walk is still running adds nothing. */
    public $uniqueFor = 1800;

    public function uniqueId(): string
    {
        return 'requeue-failed-sources';
    }

    public function handle(SourceRequeuer $requeuer): void
    {
        $queued = 0;

        foreach (['episode' => EpisodeSource::class, 'content' => ContentSource::class] as $type => $model) {
            $query = $model::query()
                ->select('id')
                ->where('source', 'like', 'http%')
                ->where(function ($due) {
                    $due->where('ingest_status', 'failed')
                        ->orWhere(function ($retrying) {
                            $retrying->where('ingest_status', 'retrying')
                                ->where(function ($when) {
                                    $when->whereNull('ingest_next_retry_at')
                                        ->orWhere('ingest_next_retry_at', '<=', now());
                                });
                        });
                });

            if ($type === 'episode' && Schema::hasColumn('episode_sources', 'is_blocked')) {
                $query->where('is_blocked', false);
            }

            $query->chunkById(self::CHUNK, function ($rows) use ($type, $requeuer, &$queued) {
                foreach ($rows as $row) {
                    if ($requeuer->requeue($type, (int) $row->id, true)['ok']) {
                        $queued++;
                    }
                }
            });
        }

        Log::info('relay bulk requeue finished', ['queued' => $queued]);
    }
}