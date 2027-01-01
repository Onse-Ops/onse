<?php

use App\Compliance\ComplianceExport;
use App\Support\Health\HealthCheck;
use Illuminate\Support\Facades\Schedule;

// Commands of a module check it themselves (ModuleCommand): while it is off
// they are still started here, and do nothing.

// Heartbeat for GET /health: proves the scheduler is running.
Schedule::call(fn () => HealthCheck::beat())->everyMinute()->name('health:heartbeat');

// ECB publishes around 16:00 CET; NBU sets the next day's rate in the
// afternoon. Crypto is fetched with them (one daily close).
Schedule::command('fx:fetch')->dailyAt('17:30')->timezone('Europe/Berlin')->withoutOverlapping()->onOneServer();

// Nightly ledger integrity check (logs CRITICAL on failure → Sentry).
Schedule::command('ledger:verify')->dailyAt('03:00')->withoutOverlapping()->onOneServer();

// Wallet sync (PRD §6.3): queue one job per active wallet.
Schedule::command('wallets:sync')->cron('*/'.max(5, (int) config('crypto.sync_every_minutes')).' * * * *')->withoutOverlapping()->onOneServer();

// Draft this month's payroll for every entity with pay on the 20th (PRD §7.5).
Schedule::command('payroll:draft')->monthlyOn(20, '06:00')->timezone('Europe/Berlin')->withoutOverlapping()->onOneServer();

// Budget overrun alerts (PRD §8.3).
Schedule::command('pnl:alerts')->dailyAt('08:00')->timezone('Europe/Berlin')->withoutOverlapping()->onOneServer();

// Commitments: on to their next date, drafts for those set to (PRD §5.4).
Schedule::command('commitments:run')->dailyAt('06:30')->timezone('Europe/Berlin')->withoutOverlapping()->onOneServer();
// Then what people must hear about payments: matched ones are already answered.
Schedule::command('payments:alerts')->dailyAt('08:15')->timezone('Europe/Berlin')->withoutOverlapping()->onOneServer();

// Company documents (licences, extracts…) expiring in the next 30 days.
Schedule::command('entities:document-reminders')->dailyAt('09:00')->timezone('Europe/Berlin')->withoutOverlapping()->onOneServer();
Schedule::command('counterparties:document-reminders')->dailyAt('09:10')->timezone('Europe/Berlin')->withoutOverlapping()->onOneServer();

// Compliance packs a crashed or aborted download left behind.
Schedule::call(fn () => ComplianceExport::sweep())->hourly()->name('compliance:sweep-exports');
Schedule::command('compliance:reminders')->dailyAt('09:05')->timezone('Europe/Berlin')->withoutOverlapping()->onOneServer();

// Signature reminders and contract expiry warnings (PRD §7.2–7.3).
Schedule::command('agreements:reminders')->dailyAt('09:00')->timezone('Europe/Berlin')->withoutOverlapping()->onOneServer();

// Public demo instance: start again from fresh demo data every night.
if (config('onse.demo')) {
    Schedule::command('demo:reset')->dailyAt('04:00')->timezone('Europe/Berlin')->withoutOverlapping()->onOneServer();
}
