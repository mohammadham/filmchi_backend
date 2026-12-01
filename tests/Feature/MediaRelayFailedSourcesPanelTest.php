<?php

namespace Tests\Feature;

use App\Http\Controllers\MediaRelayController;
use App\Http\Middleware\CheckLogin;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use ReflectionMethod;
use Tests\Feature\Concerns\CreatesRelaySourceTables;
use Tests\TestCase;

/**
 * The failed-source list pages both source tables as one list, and the
 * "requeue everything" button counts exactly the rows that walk accepts.
 */
class MediaRelayFailedSourcesPanelTest extends TestCase
{
    use CreatesRelaySourceTables;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createSourceTables();
        DB::table('episode_sources')->delete();
        DB::table('content_sources')->delete();

        // The page probes both upstreams for its health badges.
        Http::fake(['*' => Http::response(['ok' => true, 'result' => []], 200)]);
        Queue::fake();

        $this->withoutMiddleware(CheckLogin::class);
    }

    protected function tearDown(): void
    {
        $this->dropSourceTables();

        parent::tearDown();
    }

    protected function row(string $table, array $attributes = []): int
    {
        return (int) DB::table($table)->insertGetId(array_merge([
            $table === 'episode_sources' ? 'episode_id' : 'content_id' => 1,
            'title' => 'Row',
            'quality' => '1080',
            'source' => 'https://example.com/file.mkv',
            'ingest_status' => 'failed',
            'ingest_attempts' => 2,
            'ingest_fail_count' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ], $attributes));
    }

    protected function page(int $page)
    {
        $controller = app(MediaRelayController::class);
        $method = new ReflectionMethod($controller, 'failedSources');
        $method->setAccessible(true);

        return $method->invoke($controller, $page);
    }

    protected function requeueableCount(): int
    {
        $controller = app(MediaRelayController::class);
        $method = new ReflectionMethod($controller, 'requeueableCount');
        $method->setAccessible(true);

        return $method->invoke($controller);
    }

    public function test_page_two_continues_the_combined_list_instead_of_restarting_it(): void
    {
        $episodes = [];

        for ($i = 0; $i < 20; $i++) {
            $episodes[] = $this->row('episode_sources', ['updated_at' => now()->subMinutes($i)]);
        }

        $contents = [];

        for ($i = 0; $i < 20; $i++) {
            $contents[] = $this->row('content_sources', ['updated_at' => now()->subHours(1)->subMinutes($i)]);
        }

        $first = $this->page(1);
        $second = $this->page(2);

        $this->assertSame(40, $first->total());
        $this->assertSame(2, $first->lastPage());
        $this->assertSame(25, $first->count());
        $this->assertSame(15, $second->count());

        $firstIds = $first->getCollection()->map(fn ($row) => $row->source_type . ':' . $row->id)->all();
        $secondIds = $second->getCollection()->map(fn ($row) => $row->source_type . ':' . $row->id)->all();

        foreach ($episodes as $id) {
            $this->assertContains('episode:' . $id, $firstIds);
        }

        // The cut is on the combined list: the 5 newest content rows fill page
        // one instead of page two restarting at the top of one table.
        foreach (array_slice($contents, 0, 5) as $id) {
            $this->assertContains('content:' . $id, $firstIds, 'the page boundary cuts the combined list, not one table');
        }

        $this->assertSame([], array_intersect($firstIds, $secondIds), 'no row is listed on two pages');
    }

    public function test_a_page_past_the_end_falls_back_to_the_last_page(): void
    {
        for ($i = 0; $i < 26; $i++) {
            $this->row('content_sources', ['updated_at' => now()->subMinutes($i)]);
        }

        // Requeueing rows shrinks the list under the reader's feet; an old page
        // number must land on the last page instead of an empty table.
        $page = $this->page(9);

        $this->assertSame(2, $page->currentPage());
        $this->assertSame(1, $page->count());
    }

    public function test_the_button_counts_only_the_rows_the_walk_can_queue(): void
    {
        $this->row('content_sources', ['ingest_status' => 'failed']);
        $this->row('content_sources', ['ingest_status' => 'retrying', 'ingest_next_retry_at' => now()->subMinute()]);
        $this->row('content_sources', ['ingest_status' => 'retrying', 'ingest_next_retry_at' => now()->addHour()]);
        $this->row('content_sources', ['source' => 'ftp://example.com/file.mkv']);

        // The list already drops a row that is no longer an HTTP link; of the
        // three that remain, only the scheduled retry is not requeueable yet.
        $this->assertSame(3, $this->page(1)->total());
        $this->assertSame(
            2,
            $this->requeueableCount(),
            'a retry that is still scheduled is shown but not counted'
        );
    }

    public function test_the_panel_shows_the_pager_only_when_the_list_has_more_than_one_page(): void
    {
        $this->row('content_sources');

        $this->get(route('mediaRelay'))
            ->assertOk()
            ->assertDontSee('page-link', false);

        for ($i = 0; $i < 30; $i++) {
            $this->row('content_sources');
        }

        $this->get(route('mediaRelay', ['page' => 2]))
            ->assertOk()
            ->assertSee('page-link', false)
            ->assertSee('برگرداندن همهٔ قابل صف‌شدن‌ها');
    }

    public function test_the_requeue_all_button_is_disabled_only_when_nothing_is_requeueable(): void
    {
        $this->row('content_sources', ['source' => 'ftp://example.com/file.mkv']);

        $disabled = $this->get(route('mediaRelay'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/disabled[^>]*>\s*برگرداندن همهٔ قابل صف‌شدن‌ها/u', $disabled);

        $this->row('content_sources');

        $enabled = $this->get(route('mediaRelay'))->assertOk()->getContent();
        $this->assertDoesNotMatchRegularExpression('/disabled[^>]*>\s*برگرداندن همهٔ قابل صف‌شدن‌ها/u', $enabled);
    }
}
