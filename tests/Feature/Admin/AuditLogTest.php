<?php

namespace Tests\Feature\Admin;

use App\Enums\SystemRole;
use App\Models\Entity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuditLogTest extends TestCase
{
    use RefreshDatabase;

    public function test_audit_log_requires_global_audit_permission(): void
    {
        $entity = Entity::factory()->create();

        $this->actingAs($this->userWithRole(SystemRole::Auditor, $entity))->get(route('admin.audit-log'))->assertForbidden();
        $this->actingAs($this->userWithRole(SystemRole::Auditor))->get(route('admin.audit-log'))->assertOk();
    }

    public function test_audit_log_lists_and_filters_activity(): void
    {
        $owner = $this->owner();
        $this->actingAs($owner);
        Entity::factory()->create(['name' => 'Audited Co']);
        activity('auth')->causedBy($owner)->event('login')->log('login');

        $this->get(route('admin.audit-log'))->assertInertia(fn ($page) => $page
            ->component('admin/audit-log/index')
            ->where('activities.data.0.event', 'login')
            ->where('activities.data.1.subject.label', 'Audited Co'));

        $this->get(route('admin.audit-log', ['log' => 'auth']))->assertInertia(fn ($page) => $page
            ->where('filters.log', 'auth')
            ->where('activities.data', fn ($rows) => collect($rows)->every(fn ($r) => $r['log'] === 'auth')));

        $this->get(route('admin.audit-log', ['log' => 'bogus']))->assertInertia(fn ($page) => $page->where('filters.log', null));
    }
}
