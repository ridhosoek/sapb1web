<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\ControlDepartment;
use App\Models\ControlPool;
use App\Models\User;
use App\Models\UserOperationalProfile;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_active_user_can_log_in(): void
    {
        $user = User::factory()->create(['password' => 'secret-password', 'is_active' => true]);

        $response = $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'secret-password',
            'sap_company_db' => 'SECOND_DB',
        ]);

        $response->assertRedirect(route('dashboard'));
        $response->assertSessionHas('sap_company_db', 'SECOND_DB');
        $this->assertAuthenticatedAs($user);
        $loginAudit = AuditLog::query()->where('event', 'auth.logged_in')->sole();
        $this->assertSame($user->id, $loginAudit->actor_id);
        $this->assertSame('SECOND_DB', $loginAudit->metadata['company_db']);
        $this->assertStringNotContainsString('secret-password', json_encode($loginAudit->metadata));
    }

    public function test_inactive_user_cannot_log_in(): void
    {
        $user = User::factory()->create(['password' => 'secret-password', 'is_active' => false]);

        $response = $this->from(route('login'))->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'secret-password',
            'sap_company_db' => 'TEST_DB',
        ]);

        $response->assertRedirect(route('login'));
        $response->assertSessionHasErrors('email');
        $this->assertGuest();
        $failedAudit = AuditLog::query()->where('event', 'auth.login_failed')->sole();
        $this->assertNull($failedAudit->actor_id);
        $this->assertSame('TEST_DB', $failedAudit->metadata['company_db']);
        $this->assertArrayHasKey('email_fingerprint', $failedAudit->metadata);
        $this->assertStringNotContainsString($user->email, json_encode($failedAudit->metadata));
        $this->assertStringNotContainsString('secret-password', json_encode($failedAudit->metadata));
    }

    public function test_logout_records_actor_and_selected_company(): void
    {
        $user = User::factory()->create(['password' => 'secret-password', 'is_active' => true]);
        $pool = ControlPool::query()->create(['code' => 'TEST', 'name' => 'Test Pool', 'is_active' => true]);
        $department = ControlDepartment::query()->create([
            'pool_id' => $pool->id,
            'external_id' => 'TEST-DEPT',
            'code' => 'TSP',
            'name' => 'Transport',
            'is_active' => true,
        ]);
        UserOperationalProfile::query()->create([
            'user_id' => $user->id,
            'pool_id' => $pool->id,
            'department_id' => $department->id,
            'warehouse_code' => 'TEST-01',
        ]);
        $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'secret-password',
            'sap_company_db' => 'SECOND_DB',
        ])->assertRedirect(route('dashboard'));

        $this->post(route('logout'))->assertRedirect(route('login'));

        $logoutAudit = AuditLog::query()->where('event', 'auth.logged_out')->sole();
        $this->assertSame($user->id, $logoutAudit->actor_id);
        $this->assertSame('SECOND_DB', $logoutAudit->metadata['company_db']);
        $this->assertGuest();
    }

    public function test_login_is_rate_limited_after_repeated_failures(): void
    {
        $user = User::factory()->create(['password' => 'secret-password']);

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->post(route('login.store'), [
                'email' => $user->email,
                'password' => 'incorrect',
                'sap_company_db' => 'TEST_DB',
            ]);
        }

        $response = $this->from(route('login'))->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'incorrect',
            'sap_company_db' => 'TEST_DB',
        ]);

        $response->assertRedirect(route('login'));
        $response->assertSessionHasErrors('email');
        $this->assertStringStartsWith('Terlalu banyak percobaan login.', session('errors')->first('email'));
        RateLimiter::clear(Str::transliterate(Str::lower($user->email).'|127.0.0.1'));
    }

    public function test_login_page_lists_only_configured_sap_company_databases(): void
    {
        $this->withoutVite()
            ->get(route('login'))
            ->assertOk()
            ->assertSee('<option value="TEST_DB"', false)
            ->assertSee('<option value="SECOND_DB"', false);
    }

    public function test_user_cannot_select_an_unconfigured_sap_company_database(): void
    {
        $user = User::factory()->create(['password' => 'secret-password']);

        $response = $this->from(route('login'))->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'secret-password',
            'sap_company_db' => 'UNTRUSTED_DB',
        ]);

        $response->assertRedirect(route('login'));
        $response->assertSessionHasErrors('sap_company_db');
        $this->assertGuest();
    }
}
