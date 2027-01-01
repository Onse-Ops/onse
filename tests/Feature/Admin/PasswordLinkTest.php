<?php

namespace Tests\Feature\Admin;

use App\Enums\SystemRole;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use RuntimeException;
use Tests\TestCase;

/** Where email doesn't work an owner passes the password link on; nobody else ever sees one. */
class PasswordLinkTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['mail.default' => 'log']);
    }

    private function link(User $actor, User $target): ?array
    {
        $this->actingAs($actor)->get(route('dashboard'));

        return $this->actingAs($actor)->from(route('dashboard'))->followingRedirects()->post(route('admin.users.password-link', $target))->inertiaPage()['flash']['passwordLink'] ?? null;
    }

    private function manager(): User
    {
        $role = Role::query()->create(['name' => 'helpdesk', 'label' => 'Helpdesk']);
        $role->syncPermissions(['users.manage']);

        return $this->userWithRole('helpdesk');
    }

    public function test_an_owner_gets_the_link_to_pass_on(): void
    {
        $target = User::factory()->create();
        $link = $this->link($this->owner(), $target);
        $this->assertSame($target->email, $link['email']);
        $this->assertStringContainsString('reset-password/', $link['url']);
        $this->assertDatabaseHas('activity_log', ['event' => 'password_link_shown', 'subject_id' => $target->id]);
    }

    public function test_someone_who_only_manages_users_does_not(): void
    {
        $this->assertNull($this->link($this->manager(), User::factory()->create()));
        $this->assertSame(0, DB::table('password_reset_tokens')->count());
    }

    public function test_never_for_another_owner_or_a_deactivated_account(): void
    {
        $owner = $this->owner();
        $this->assertNull($this->link($owner, $this->owner()));
        $this->assertNull($this->link($owner, User::factory()->create(['is_active' => false])));
    }

    public function test_with_email_it_is_sent_and_not_shown(): void
    {
        config(['mail.default' => 'array']);
        Notification::fake();
        $target = $this->userWithRole(SystemRole::Employee);
        $this->assertNull($this->link($this->owner(), $target));
        Notification::assertCount(1);
    }

    public function test_when_the_mail_server_fails_the_owner_gets_the_link(): void
    {
        config(['mail.default' => 'broken', 'mail.mailers.broken' => ['transport' => 'broken']]);
        Mail::extend('broken', fn () => throw new RuntimeException('no route to host'));
        $this->assertNotNull($this->link($this->owner(), User::factory()->create()));
    }

    public function test_a_failover_never_ends_in_the_log(): void
    {
        $this->assertSame(['smtp'], config('mail.mailers.failover.mailers'));
        Mail::extend('broken', fn () => throw new RuntimeException('no route to host'));
        config(['mail.default' => 'failover', 'mail.mailers.smtp' => ['transport' => 'broken']]);
        $this->assertNotNull($this->link($this->owner(), User::factory()->create()));
    }

    public function test_a_link_dies_when_its_person_becomes_an_owner(): void
    {
        $target = User::factory()->create();
        $link = $this->link($this->owner(), $target);
        $token = basename((string) parse_url($link['url'], PHP_URL_PATH));
        $this->assertTrue(Password::tokenExists($target, $token));
        $target->assignRole(SystemRole::Employee);
        $this->assertTrue(Password::tokenExists($target, $token));

        $target->assignRole(SystemRole::Owner);
        $this->assertFalse(Password::tokenExists($target, $token));
    }

    public function test_a_failed_email_does_not_make_the_owner_wait(): void
    {
        config(['mail.default' => 'broken', 'mail.mailers.broken' => ['transport' => 'broken']]);
        Mail::extend('broken', fn () => throw new RuntimeException('no route to host'));
        $target = User::factory()->create();
        $this->assertNull($this->link($this->manager(), $target));
        $this->assertSame(0, DB::table('password_reset_tokens')->count());
        $this->assertNotNull($this->link($this->owner(), $target));
    }
}
