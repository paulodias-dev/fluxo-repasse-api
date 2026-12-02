<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use App\Support\TenantRoles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class WorkspaceIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_secondary_finance_is_scoped_and_admin_is_forbidden(): void
    {
        config()->set('jwt.secret', str_repeat('workspace-integration-qa-', 4));
        config()->set('jwt.blacklist_enabled', true);
        config()->set('auth.require_workspace_membership', true);
        config()->set('auth.workspace_pilot_enabled', true);
        $tenant = Tenant::query()->create(['name' => 'Origem', 'slug' => 'workspace-integration', 'is_active' => true]);
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'email_verified_at' => now()]);
        $roles = TenantRoles::provision((int) $tenant->id);
        $user->roles()->sync([$roles['tenant_admin']->id]);
        $token = auth('api')->login($user);
        $old = $this->withToken($token)->postJson('/api/v1/repasse-cases', ['title' => 'Origem', 'plate' => 'AAA1234'])
            ->assertCreated()->json('data.id');
        $target = $this->withToken($token)->postJson('/api/v1/auth/workspaces', [
            'kind' => 'company', 'name' => 'Destino', 'request_key' => (string) Str::uuid(),
        ])->assertOk()->json('data.id');
        $secondary = $this->withToken($token)->postJson('/api/v1/auth/workspaces/switch', ['workspace_id' => $target])
            ->assertOk()->json('access_token');
        $this->withToken($secondary)->getJson('/api/v1/auth/me')->assertOk()
            ->assertJsonPath('data.tenant_id', $target)->assertJsonPath('data.workspace_mode', 'secondary');
        $this->withToken($secondary)->getJson('/api/v1/repasse-cases/'.$old.'/finance/entries')->assertNotFound();
        $this->withToken($secondary)->getJson('/api/v1/repasse-cases/'.$old.'/evidence')->assertNotFound();
        $new = $this->withToken($secondary)->postJson('/api/v1/repasse-cases', ['title' => 'Destino', 'plate' => 'AAA1234'])
            ->assertCreated()->json('data.id');
        $entry = $this->withToken($secondary)->postJson('/api/v1/repasse-cases/'.$new.'/finance/entries', [
            'kind' => 'expense', 'status' => 'realized', 'category' => 'Combustível', 'description' => 'Despesa QA',
            'amount_cents' => 10000, 'effective_on' => now()->toDateString(),
        ])->assertCreated()->json('data.id');
        $this->assertDatabaseHas('repasse_case_financial_entries', ['id' => $entry, 'tenant_id' => $target, 'paid_by_user_id' => $user->id]);
        $this->withToken($secondary)->getJson('/api/v1/repasse-cases/'.$new.'/evidence')->assertOk();
        $task = $this->withToken($secondary)->postJson('/api/v1/repasse-cases/'.$new.'/tasks', [
            'title' => 'Revisão QA', 'assigned_to' => $user->id,
        ])->assertCreated()->json('data.id');
        $this->assertDatabaseHas('repasse_case_tasks', ['id' => $task, 'tenant_id' => $target, 'assigned_to' => $user->id]);
        $this->withToken($secondary)->patchJson('/api/v1/repasse-cases/'.$new.'/tasks/'.$task, ['status' => 'done'])->assertOk();
        $item = $this->withToken($secondary)->postJson('/api/v1/repasse-cases/'.$new.'/checklist', ['label' => 'Conferir documentação'])->assertCreated()->json('data.id');
        $this->withToken($secondary)->patchJson('/api/v1/repasse-cases/'.$new.'/checklist/'.$item, ['checked' => true])->assertOk();
        $this->withToken($secondary)->postJson('/api/v1/repasse-cases/'.$new.'/notes', ['body' => 'Nota privada QA'])->assertCreated();
        $this->withToken($secondary)->postJson('/api/v1/repasse-cases/'.$old.'/notes', ['body' => 'Sem acesso'])->assertNotFound();
        $this->withToken($secondary)->patchJson('/api/v1/repasse-cases/'.$old.'/tasks/'.$task, ['status' => 'done'])->assertNotFound();
        $this->withToken($secondary)->getJson('/api/v1/repasse-cases/'.$new.'/partnerships')->assertOk();
        $this->withToken($secondary)->getJson('/api/v1/billing/overview')->assertOk()->assertJsonPath('plan.name', 'Gratuito');
        $this->withToken($secondary)->postJson('/api/v1/billing/checkout', ['plan_id' => 1])->assertForbidden();
        $this->withToken($secondary)->getJson('/api/v1/platform/workspaces')->assertForbidden();
        $this->withToken($secondary)->getJson('/api/v1/connections')->assertForbidden();
        $this->assertSame($tenant->id, DB::table('users')->where('id', $user->id)->value('tenant_id'));

        // Simulate a role/version change after middleware has authenticated the
        // request but before the service acquires its transactional lock.
        $version = (int) DB::table('workspace_memberships')->where('user_id', $user->id)->where('tenant_id', $target)->value('context_version');
        DB::table('workspace_memberships')->where('user_id', $user->id)->where('tenant_id', $target)->increment('context_version');
        request()->attributes->set('verified_tenant_id', $target);
        request()->attributes->set('verified_auth_version', (int) $user->auth_version);
        request()->attributes->set('verified_workspace_version', $version);
        try {
            DB::transaction(fn () => \App\Services\WorkspacePilot::guardSecondaryWrite($user));
            $this->fail('O contexto obsoleto não pode autorizar escrita.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(401, $e->getStatusCode());
        } finally {
            request()->attributes->remove('verified_tenant_id');
            request()->attributes->remove('verified_auth_version');
            request()->attributes->remove('verified_workspace_version');
        }
        $this->withToken($secondary)->postJson('/api/v1/repasse-cases/'.$new.'/notes', ['body' => 'Sessão obsoleta'])->assertUnauthorized();
    }
}
