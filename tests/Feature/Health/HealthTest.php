<?php

namespace Tests\Feature\Health;

use App\Support\Health\HealthCheck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class HealthTest extends TestCase
{
    use RefreshDatabase;

    public function test_anyone_sees_the_status_only(): void
    {
        config(['onse.health_token' => 'secret-token']);

        $this->getJson('/health')
            ->assertOk()
            ->assertExactJson(['status' => 'ok']);

        $this->getJson('/health', ['Authorization' => 'Bearer wrong'])
            ->assertOk()
            ->assertExactJson(['status' => 'ok']);
    }

    public function test_no_details_without_a_configured_token(): void
    {
        config(['onse.health_token' => null]);

        $this->getJson('/health', ['Authorization' => 'Bearer '])
            ->assertOk()
            ->assertJsonMissingPath('checks');
    }

    public function test_the_token_shows_version_and_checks(): void
    {
        config(['onse.health_token' => 'secret-token', 'onse.version' => 'v9.9.9']);
        HealthCheck::beat();
        DB::table('failed_jobs')->insert([
            'uuid' => 'a', 'connection' => 'sync', 'queue' => 'default',
            'payload' => '{}', 'exception' => 'x', 'failed_at' => now(),
        ]);

        $this->getJson('/health', ['Authorization' => 'Bearer secret-token'])
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('version', 'v9.9.9')
            ->assertJsonPath('checks.database.ok', true)
            ->assertJsonPath('checks.cache.ok', true)
            ->assertJsonPath('checks.scheduler.last_run_seconds_ago', 0)
            ->assertJsonPath('checks.queue.failed_24h', 1)
            ->assertJsonPath('checks.storage.ok', true)
            ->assertJsonPath('checks.storage.disk', config('filesystems.documents'));
    }

    public function test_an_unreachable_documents_disk_fails_the_check(): void
    {
        config(['onse.health_token' => 'secret-token', 'filesystems.documents' => 'broken']);
        Storage::shouldReceive('disk')->with('broken')->andThrow(new \RuntimeException('no bucket'));

        $this->getJson('/health', ['Authorization' => 'Bearer secret-token'])
            ->assertStatus(503)
            ->assertJsonPath('checks.storage.ok', false)
            ->assertJsonPath('checks.storage.error', 'RuntimeException');
    }

    public function test_a_stale_scheduler_fails_the_check(): void
    {
        config(['onse.health_token' => 'secret-token']);
        Cache::forever(HealthCheck::HEARTBEAT_KEY, now()->subMinutes(10)->getTimestamp());

        $this->getJson('/health', ['Authorization' => 'Bearer secret-token'])
            ->assertStatus(503)
            ->assertJsonPath('status', 'failing')
            ->assertJsonPath('checks.scheduler.ok', false);
    }

    public function test_a_fresh_instance_without_a_heartbeat_is_healthy(): void
    {
        $this->getJson('/health')->assertOk();
    }

    public function test_the_scheduler_leaves_a_heartbeat(): void
    {
        $this->artisan('schedule:run')->assertSuccessful();

        $this->assertIsNumeric(Cache::get(HealthCheck::HEARTBEAT_KEY));
    }
}
