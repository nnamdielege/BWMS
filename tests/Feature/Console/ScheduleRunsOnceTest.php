<?php

namespace Tests\Feature\Console;

use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Production's crontab once ran schedule:run twice a minute. These jobs must still run once.
 * The second run here starts after the first has finished, which withoutOverlapping() alone
 * lets through: it frees its lock when the job ends.
 */
class ScheduleRunsOnceTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> the artisan commands started */
    private array $started = [];

    protected function setUp(): void
    {
        parent::setUp();

        // The store production uses (.env.example); the suite's default is array.
        config(['cache.default' => 'database']);

        Event::listen(ScheduledTaskStarting::class, function (ScheduledTaskStarting $e) {
            $this->started[] = (string) $e->task->command;
            // The real command would run in a separate process, against the .env database: run nothing instead.
            $e->task->command = 'echo skipped';
        });
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> command, due (Brisbane), next due */
    public static function jobs(): array
    {
        return [
            'reorder email' => ['reorder:daily-email', '2026-12-28 07:00:01', '2026-12-29 07:00:01'],
            'Ordermentum reconcile' => ['channels:ordermentum reconcile', '2026-12-28 03:00:01', '2026-12-29 03:00:01'],
            'suggested POs' => ['purchasing:suggest', '2026-12-28 06:00:01', '2027-01-04 06:00:01'],
        ];
    }

    #[DataProvider('jobs')]
    public function test_two_schedule_runs_in_the_same_minute_run_the_job_once(string $command, string $due, string $nextDue)
    {
        $this->travelTo(Carbon::parse($due, 'Australia/Brisbane'));
        $this->scheduleRun();
        $this->assertSame(1, $this->timesStarted($command), 'The first schedule:run runs it');

        $this->travel(5)->seconds();
        $this->scheduleRun();
        $this->assertSame(1, $this->timesStarted($command), 'A second schedule:run in the same minute does not');

        $this->travelTo(Carbon::parse($nextDue, 'Australia/Brisbane'));
        $this->scheduleRun();
        $this->assertSame(2, $this->timesStarted($command), 'It runs again when next due');
    }

    public function test_the_database_cache_store_gives_atomic_locks()
    {
        $this->assertInstanceOf(LockProvider::class, Cache::store()->getStore());

        $first = Cache::lock('schedule-runs-once-test', 60);
        $this->assertTrue($first->get());
        $this->assertFalse(Cache::lock('schedule-runs-once-test', 60)->get(), 'Held by the first');
        $first->release();
        $this->assertTrue(Cache::lock('schedule-runs-once-test', 60)->get());
    }

    /** schedule:run as a new process would do it: the Schedule remembers locks it won, so it is rebuilt. */
    private function scheduleRun(): void
    {
        $this->app->forgetInstance(Schedule::class);
        Facade::clearResolvedInstance(Schedule::class);
        require base_path('routes/console.php');

        $this->artisan('schedule:run')->assertSuccessful();
    }

    private function timesStarted(string $command): int
    {
        return count(array_filter($this->started, fn (string $c) => str_ends_with($c, $command)));
    }
}
