<?php

namespace Tests\Feature;

use App\Http\Middleware\CheckLogin;
use App\Jobs\IngestUrlJob;
use App\Jobs\RequeueFailedSources;
use App\Services\Relay\SourceRequeuer;
use Illuminate\Bus\UniqueLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Concerns\CreatesRelaySourceTables;
use Tests\TestCase;

/**
 * The panel's "requeue everything" button walks the whole list from the queue,
 * so no row is left behind by a request that ran out of time.
 */
class RequeueFailedSourcesTest extends TestCase
{
    use CreatesRelaySourceTables;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createSourceTables();
        DB::table('episode_sources')->delete();
        DB::table('content_sources')->delete();

        Queue::fake();
    }

    protected function tearDown(): void
    {
        $this->dropSourceTables();

        parent::tearDown();
    }

    protected function row(array $attributes = []): int
    {
        return (int) DB::table('content_sources')->insertGetId(array_merge([
            'content_id' => 1,
            'title' => 'Film',
            'quality' => '1080',
            'source' => 'https://example.com/film.mkv',
            'ingest_status' => 'failed',
            'ingest_attempts' => 3,
            'ingest_fail_count' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ], $attributes));
    }

    protected function status(int $id): ?string
    {
        return DB::table('content_sources')->where('id', $id)->value('ingest_status');
    }

    public function test_it_queues_failed_rows_and_leaves_every_retry_to_its_own_job(): void
    {
        $failed = $this->row();
        $due = $this->row(['ingest_status' => 'retrying', 'ingest_next_retry_at' => now()->subMinute()]);
        $waiting = $this->row(['ingest_status' => 'retrying', 'ingest_next_retry_at' => now()->addHour()]);
        $notHttp = $this->row(['source' => 'ftp://example.com/film.mkv']);

        (new RequeueFailedSources())->handle(app(SourceRequeuer::class));

        Queue::assertPushed(IngestUrlJob::class, 1);

        $this->assertSame('queued', $this->status($failed));
        $this->assertSame('retrying', $this->status($due), 'a due retry already owns a queued job and is not queued twice');
        $this->assertSame('retrying', $this->status($waiting), 'a scheduled retry is left to its own job');
        $this->assertSame('failed', $this->status($notHttp), 'a row that is no longer an HTTP link is never queued');
    }

    public function test_a_row_that_already_owns_a_queued_job_is_not_dispatched_again(): void
    {
        $queued = $this->row();

        // A copy of this source is already waiting in the queue, so its unique
        // lock is held; the walk must leave the row and the queue untouched.
        $waiting = new IngestUrlJob('content', $queued, 'https://example.com/film.mkv', 'Film.mkv');
        (new UniqueLock(app(\Illuminate\Contracts\Cache\Repository::class)))->acquire($waiting);

        (new RequeueFailedSources())->handle(app(SourceRequeuer::class));

        Queue::assertNotPushed(IngestUrlJob::class);
        $this->assertSame('failed', $this->status($queued), 'the row keeps its own state instead of a phantom queued one');
    }

    public function test_the_panel_button_starts_the_walk_instead_of_holding_the_request(): void
    {
        $this->withoutMiddleware(CheckLogin::class);

        $this->post(route('requeueAllRelaySources'))
            ->assertRedirect()
            ->assertSessionHas('success');

        Queue::assertPushed(RequeueFailedSources::class);
    }
}
