<?php

use App\Models\SyncAttempt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

// All schedules run in the business timezone; the app clock itself is UTC.
$tz = config('bwms.business_timezone');

// NFR-9: the balance projection must equal the ledger.
Schedule::command('stock:verify')->dailyAt('02:15')->timezone($tz)->withoutOverlapping();

// Oversold flags follow stock changes as they happen; a batch expiring overnight fires no
// change, so recheck every open order just after midnight.
Schedule::command('orders:recheck-oversold')->dailyAt('00:05')->timezone($tz)->withoutOverlapping();

// NFR-9: the ledger must stay append-only at the database level.
Schedule::command('bwms:check-triggers')->dailyAt('02:10')->timezone($tz);

// Ordermentum (B3.2). Each command is a no-op while its switch is off.
Schedule::command('channels:poll-ordermentum')->everyTenMinutes()->withoutOverlapping();
Schedule::command('channels:ordermentum reconcile')->dailyAt('03:00')->timezone($tz)->onOneServer();

// Reorder summary for managers; does nothing unless switched on in the reorder settings.
Schedule::command('reorder:daily-email')->dailyAt('07:00')->timezone($tz)->onOneServer();

// Suggested POs, one per supplier, ready for Monday's purchasing.
Schedule::command('purchasing:suggest')->weeklyOn(1, '06:00')->timezone($tz)->onOneServer();

// NFR-12: sync_attempts are kept 90 days.
Schedule::command('model:prune', ['--model' => [SyncAttempt::class]])->dailyAt('03:30')->timezone($tz);

// Portal API idempotency records: kept 30 days, well beyond the portal's retry window (B4.3).
Schedule::call(fn () => DB::table('api_idempotency_keys')->where('created_at', '<', now()->subDays(30))->delete())
    ->name('prune-api-idempotency-keys')->dailyAt('03:40')->timezone($tz);
