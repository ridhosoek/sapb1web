<?php

namespace Tests\Feature;

use App\Domain\Shared\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\ControlDepartment;
use App\Models\ControlPool;
use App\Models\SapDocument;
use App\Models\User;
use App\Models\UserOperationalProfile;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AuditLogIndexTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_super_admin_sees_current_company_events_and_escaped_actor_name(): void
    {
        $admin = $this->operationalUser(UserRole::SuperAdmin);
        $actor = User::factory()->create(['name' => '<script>alert(1)</script>']);
        $selectedDocument = SapDocument::factory()->create(['company_db' => 'TEST_DB']);
        $otherDocument = SapDocument::factory()->create(['company_db' => 'SECOND_DB']);
        AuditLog::query()->create([
            'actor_id' => $actor->id,
            'event' => 'document.approved',
            'auditable_type' => SapDocument::class,
            'auditable_id' => $selectedDocument->id,
            'metadata' => ['step_order' => 1, 'warehouse_code' => '<img src=x onerror=alert(1)>'],
            'ip_address' => '192.0.2.10',
        ]);
        AuditLog::query()->create([
            'actor_id' => $actor->id,
            'event' => 'document.rejected',
            'auditable_type' => SapDocument::class,
            'auditable_id' => $otherDocument->id,
            'metadata' => ['company_db' => 'TEST_DB'],
        ]);
        AuditLog::query()->create([
            'event' => 'auth.login_failed',
            'metadata' => ['company_db' => 'TEST_DB', 'email_fingerprint' => 'secret-fingerprint'],
        ]);
        AuditLog::query()->create([
            'event' => 'approval_workflow.updated',
            'metadata' => [
                'company_db' => 'TEST_DB',
                'before' => ['approver_ids' => [1, 2], 'is_active' => true],
                'after' => ['approver_ids' => [2, 1], 'is_active' => false, 'email' => 'private@example.test'],
            ],
        ]);
        AuditLog::query()->create([
            'event' => 'user.updated',
            'metadata' => ['company_db' => 'SECOND_DB'],
        ]);

        $this->withoutVite()->actingAs($admin)->get(route('admin.audit-logs.index'))
            ->assertOk()
            ->assertSee('Document Approved')
            ->assertSee('Auth Login Failed')
            ->assertSee('Approver Ids: 1, 2 → 2, 1')
            ->assertSee('Is Active: Ya → Tidak')
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)
            ->assertSee('192.0.2.10')
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertDontSee('<img src=x onerror=alert(1)>', false)
            ->assertDontSee('<td>Document Rejected</td>', false)
            ->assertDontSee('<td>User Updated</td>', false)
            ->assertDontSee('secret-fingerprint')
            ->assertDontSee('private@example.test');
    }

    public function test_super_admin_can_filter_audit_events_by_event_actor_and_date(): void
    {
        $admin = $this->operationalUser(UserRole::SuperAdmin);
        $actor = User::factory()->create(['name' => 'Rina Audit']);
        AuditLog::query()->create([
            'actor_id' => $actor->id,
            'event' => 'user.created',
            'metadata' => ['company_db' => 'TEST_DB'],
            'created_at' => '2026-12-10 10:00:00',
        ]);
        AuditLog::query()->create([
            'actor_id' => $actor->id,
            'event' => 'user.updated',
            'metadata' => ['company_db' => 'TEST_DB'],
            'created_at' => '2026-12-09 10:00:00',
        ]);

        $this->withoutVite()->actingAs($admin)->get(route('admin.audit-logs.index', [
            'event' => 'user.created',
            'actor' => 'Rina',
            'from' => '2026-12-10',
        ]))->assertOk()
            ->assertSee('User Created')
            ->assertDontSee('<td>User Updated</td>', false)
            ->assertSee('Rina Audit');
    }

    public function test_guest_is_redirected_from_audit_log(): void
    {
        $this->get(route('admin.audit-logs.index'))->assertRedirect(route('login'));
    }

    #[DataProvider('unprivilegedRoles')]
    public function test_non_super_admin_cannot_view_audit_log(UserRole $role): void
    {
        $user = $this->operationalUser($role);

        $this->actingAs($user)->get(route('admin.audit-logs.index'))->assertForbidden();
    }

    /** @return array<string, array{UserRole}> */
    public static function unprivilegedRoles(): array
    {
        return [
            'Admin Operasional' => [UserRole::AdminOperational],
            'Manager Operasional' => [UserRole::ManagerOperational],
            'Admin HO' => [UserRole::AdminHo],
            'Manager Admin HO' => [UserRole::ManagerAdminHo],
        ];
    }

    private function operationalUser(UserRole $role): User
    {
        $pool = ControlPool::query()->create(['code' => fake()->unique()->numerify('POOL###'), 'name' => 'Pool', 'is_active' => true]);
        $department = ControlDepartment::query()->create([
            'pool_id' => $pool->id,
            'external_id' => fake()->uuid(),
            'code' => 'TSP',
            'name' => 'Transport',
            'is_active' => true,
        ]);
        $user = User::factory()->create(['role' => $role, 'is_active' => true]);
        UserOperationalProfile::query()->create([
            'user_id' => $user->id,
            'pool_id' => $pool->id,
            'department_id' => $department->id,
            'warehouse_code' => 'DMI-01',
        ]);

        return $user;
    }
}
