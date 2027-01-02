<?php

namespace Tests\Feature\Settings;

use App\Http\Middleware\KeepNothingInBrowser;
use App\Models\Entity;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/** Onse as an installed app, and what of it stays on the phone. */
class InstallTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_manifest_has_the_name_and_language_of_the_instance(): void
    {
        config(['onse.name' => 'Our Home']);

        $manifest = $this->get('/manifest.webmanifest?lang=ru')->assertOk()
            ->assertHeader('Content-Type', 'application/manifest+json')
            ->assertJson(['id' => '/', 'name' => 'Our Home', 'lang' => 'ru', 'start_url' => '/dashboard', 'display' => 'standalone'])
            ->assertJsonPath('shortcuts.0.name', 'Записать расход');

        foreach ($manifest->json('icons') as $icon) {
            [$width, $height] = (array) getimagesize(public_path($icon['src']));
            $this->assertSame($icon['sizes'], "{$width}x{$height}");
        }
        foreach ([$manifest->json('start_url'), ...array_column($manifest->json('shortcuts'), 'url')] as $url) {
            $this->actingAs(User::factory()->owner()->create())->get($url)->assertOk();
        }
    }

    public function test_an_unknown_language_or_no_name_is_no_problem(): void
    {
        config(['onse.name' => null]);

        $this->get('/manifest.webmanifest?lang=../xx')->assertOk()->assertJson(['name' => 'Onse', 'lang' => 'en']);
        $this->get('/service-worker.js?lang[]=ru')->assertOk();
    }

    public function test_the_worker_shows_our_page_without_a_connection_and_stores_nothing(): void
    {
        $user = User::factory()->owner()->create();
        $worker = $this->actingAs($user)->get('/service-worker.js?lang=ru')->assertOk()
            ->assertHeader('Content-Type', 'text/javascript; charset=utf-8');
        $code = (string) $worker->getContent();

        foreach (['caches', 'cache.put', 'indexedDB', 'importScripts', $user->name, $user->email] as $word) {
            $this->assertStringNotContainsString($word, $code);
        }
        $this->assertStringContainsString('fetch(event.request).catch(', $code);
        $this->assertStringContainsString('Нет связи', $code);
        $this->assertSame([], $worker->headers->getCookies());
    }

    public function test_the_name_of_the_instance_cannot_run_as_a_script(): void
    {
        config(['onse.name' => '</script><script>alert(1)</script>"\'']);

        $this->assertStringNotContainsString('<script>alert', (string) $this->get('/service-worker.js')->getContent());
    }

    public function test_the_browser_is_told_to_keep_no_page_and_no_file(): void
    {
        Storage::fake((string) config('filesystems.documents'));
        $this->assertNothingKept($this->get(route('login')));
        $this->assertNothingKept($this->get(route('dashboard'))->assertRedirect());

        $entity = Entity::factory()->create();
        $this->actingAs(User::factory()->owner()->create());

        $this->assertNothingKept($this->get(route('dashboard'))->assertOk());
        $this->assertNothingKept($this->get(route('dashboard'), ['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest']));
        $this->assertNothingKept($this->get(route('finance.transactions.show', 999999))->assertNotFound());
        $this->assertNothingKept($this->get(route('pnl.export', ['entity' => $entity->id]))->assertOk());
    }

    public function test_page_data_in_the_browser_history_is_encrypted_where_the_browser_can(): void
    {
        $this->actingAs(User::factory()->owner()->create());

        // Over plain http the cookie never arrives; encrypting would break every page there.
        $this->get(route('profile.edit'))->assertInertia(fn (AssertableInertia $page) => $this->assertFalse($page->toArray()['encryptHistory'] ?? false));

        $this->withUnencryptedCookie(KeepNothingInBrowser::COOKIE, '1')->get(route('profile.edit'))
            ->assertSee('"encryptHistory":true', false);
    }

    public function test_the_key_goes_away_however_the_session_ended(): void
    {
        $this->actingAs($user = User::factory()->owner()->create());
        $this->post(route('logout'));
        $this->get(route('login'))->assertSee('"clearHistory":true', false);

        // Deactivated while signed in.
        $this->actingAs($user);
        $user->forceFill(['is_active' => false])->save();
        $this->followingRedirects()->get(route('dashboard'))->assertSee('"clearHistory":true', false);
    }

    public function test_everyone_signed_in_can_read_how_to_install(): void
    {
        $this->get(route('settings.install'))->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create())->get(route('settings.install'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('settings/install'));
    }

    /** @param TestResponse<Response> $response */
    private function assertNothingKept(TestResponse $response): void
    {
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }
}
