<?php

namespace Tests\Feature\I18n;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LocaleTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_locale_drives_the_interface(): void
    {
        $user = User::factory()->create(['locale' => 'uk']);

        $this->actingAs($user)->get(route('dashboard'))->assertInertia(fn ($page) => $page
            ->where('locale', 'uk')
            ->where('translations.Users', 'Користувачі')
            ->where('locales.uk', 'Українська'));
    }

    public function test_english_sends_no_translation_table(): void
    {
        $this->actingAs(User::factory()->create())->get(route('dashboard'))
            ->assertInertia(fn ($page) => $page->where('locale', 'en')->where('translations', []));
    }

    public function test_guests_get_their_browser_language(): void
    {
        $this->get(route('login'), ['Accept-Language' => 'uk-UA,uk;q=0.9'])
            ->assertInertia(fn ($page) => $page->where('locale', 'uk'));

        $this->get(route('login'), ['Accept-Language' => 'de-DE'])
            ->assertInertia(fn ($page) => $page->where('locale', 'en'));

        // Russian and Portuguese (Portugal or Brazil) too.
        $this->get(route('login'), ['Accept-Language' => 'ru-RU,ru;q=0.9'])
            ->assertInertia(fn ($page) => $page->where('locale', 'ru'));
        $this->get(route('login'), ['Accept-Language' => 'pt-PT'])
            ->assertInertia(fn ($page) => $page->where('locale', 'pt'));
        $this->get(route('login'), ['Accept-Language' => 'pt-BR,pt;q=0.8'])
            ->assertInertia(fn ($page) => $page->where('locale', 'pt'));
    }

    public function test_user_can_switch_language(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->patch(route('locale.update'), ['locale' => 'uk'])->assertRedirect();
        $this->assertSame('uk', $user->fresh()->locale);

        $this->actingAs($user)->patch(route('locale.update'), ['locale' => 'fr'])->assertSessionHasErrors('locale');
    }

    public function test_server_messages_are_translated(): void
    {
        $user = User::factory()->inactive()->create(['email' => 'x@example.com']);

        $this->post(route('login.store'), ['email' => 'x@example.com', 'password' => 'password'], ['Accept-Language' => 'uk'])
            ->assertSessionHasErrors(['email' => 'Ваш обліковий запис деактивовано. Зверніться до адміністратора.']);
    }
}
