<?php

namespace Tests\Feature;

use App\Jobs\IngestUrlJob;
use App\Services\Relay\QueueReservationReaper;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\CreatesRelaySourceTables;
use Tests\Support\RelayQueueSupervisorHarness;
use Tests\TestCase;

/**
 * A deploy recreates the worker container, which leaves the payload of the
 * download that was running in the queue's reserved set and its row stuck in
 * `downloading`. Nothing returns a reserved payload to the queue, so the
 * supervisor clears those itself before it spawns a worker.
 */
class QueueReservationReaperTest extends TestCase
{
    use CreatesRelaySourceTables;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createSourceTables();
        DB::table('content_sources')->delete();

        config([
            'queue.default' => 'redis',
            'media_relay.queue.name' => 'default',
        ]);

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
            'source' => 'https://example.com/film.mkv',
            'ingest_status' => 'downloading',
            'ingest_connections' => 8,
            'ingest_speed_bps' => 1024,
            'created_at' => now(),
            'updated_at' => now(),
        ], $attributes));
    }

    protected function payload(string $type, int $id): string
    {
        return (string) json_encode([
            'uuid' => (string) Str::uuid(),
            'displayName' => IngestUrlJob::class,
            'job' => 'Illuminate\Queue\CallQueuedHandler@call',
            'maxTries' => 3,
            'data' => [
                'commandName' => IngestUrlJob::class,
                'command' => serialize(new IngestUrlJob($type, $id, 'https://example.com/film.mkv', 'Film.mkv')),
            ],
        ]);
    }

    public function test_it_drops_dead_reservations_and_queues_their_rows_again(): void
    {
        $stuck = $this->row();
        $alreadyQueued = $this->row(['ingest_status' => 'queued']);

        Redis::shouldReceive('zrange')
            ->once()
            ->with('queues:default:reserved', 0, -1)
            ->andReturn([$this->payload('content', $stuck), $this->payload('content', $alreadyQueued), 'not a job']);
        Redis::shouldReceive('del')->once()->with('queues:default:reserved')->andReturn(3);

        $result = app(QueueReservationReaper::class)->reap();

        Queue::assertPushed(IngestUrlJob::class, 1);

        $row = DB::table('content_sources')->where('id', $stuck)->first();
        $this->assertSame('queued', $row->ingest_status);
        // A reservation is not a live download: its counters must not survive.
        $this->assertSame(0, (int) $row->ingest_connections);
        $this->assertNull($row->ingest_error);

        // A row that is not downloading carries its own job state; leave it be.
        $this->assertSame('queued', DB::table('content_sources')->where('id', $alreadyQueued)->value('ingest_status'));

        $this->assertSame(['reserved' => 3, 'reset' => 1, 'requeued' => 1], $result);
    }

    public function test_an_empty_reservation_set_touches_nothing(): void
    {
        $row = $this->row();

        Redis::shouldReceive('zrange')->once()->andReturn([]);
        Redis::shouldReceive('del')->never();

        $result = app(QueueReservationReaper::class)->reap();

        Queue::assertNothingPushed();
        $this->assertSame('downloading', DB::table('content_sources')->where('id', $row)->value('ingest_status'));
        $this->assertSame(['reserved' => 0, 'reset' => 0, 'requeued' => 0], $result);
    }

    public function test_a_non_redis_queue_is_never_inspected(): void
    {
        config(['queue.default' => 'sync']);

        Redis::shouldReceive('zrange')->never();

        $this->assertSame(
            ['reserved' => 0, 'reset' => 0, 'requeued' => 0],
            app(QueueReservationReaper::class)->reap()
        );
    }

    public function test_the_supervisor_reap_leaves_a_healthy_pool_alone(): void
    {
        Redis::shouldReceive('zrange')->once()->andReturn([]);

        $supervisor = new RelayQueueSupervisorHarness();
        $supervisor->reapDead();
        $supervisor->reconcile('bot');

        Queue::assertNothingPushed();
        $this->assertSame(['bot'], $supervisor->spawnedRoles);
    }
}
