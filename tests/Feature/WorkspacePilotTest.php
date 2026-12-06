<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use App\Support\TenantRoles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class WorkspacePilotTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('jwt.secret', str_repeat('workspace-pilot-qa-', 4));
        config()->set('jwt.blacklist_enabled', true);
        config()->set('auth.require_workspace_membership', true);
        config()->set('auth.workspace_pilot_enabled', true);
    }

    private function actor(string $slug): array
    {
        $tenant = Tenant::query()->create(['name' => $slug, 'slug' => $slug, 'is_active' => true]);
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'password' => 'Senha-Forte-123!']);
        $roles = TenantRoles::provision((int) $tenant->id);
        $user->roles()->sync([$roles['tenant_admin']->id]);
        return [$tenant, $user];
    }

    private function login(User $user): string
    {
        return $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'Senha-Forte-123!'])
            ->assertOk()->json('access_token');
    }

    private function workspace(string $token, string $kind, ?string $name = null, ?string $key = null): int
    {
        return $this->withToken($token)->postJson('/api/v1/auth/workspaces', [
            'kind' => $kind, 'name' => $name, 'request_key' => $key ?? (string) Str::uuid(),
        ])->assertOk()->json('data.id');
    }

    private function switchTo(string $token, int $workspace): string
    {
        return $this->withToken($token)->postJson('/api/v1/auth/workspaces/switch', ['workspace_id' => $workspace])
            ->assertOk()->assertJsonPath('workspace_id', $workspace)->json('access_token');
    }

    public function test_secondary_owner_manages_only_current_workspace_sandbox_billing(): void
    {
        [$primary,$owner]=$this->actor('commercial-owner');
        $token=$this->login($owner);
        $workspace=$this->workspace($token,'company','Comercial QA');
        $secondary=$this->switchTo($token,$workspace);
        $this->withToken($secondary)->getJson('/api/v1/billing/overview')->assertOk()
            ->assertJsonPath('workspace_id',$workspace)->assertJsonPath('can_manage_subscription',true)->assertJsonPath('web_checkout_test_only',true);
        $plan=DB::table('saas_plans')->insertGetId(['name'=>'Comercial QA','monthly_cents'=>2990]);
        DB::table('saas_gateways')->where('environment','production')->update(['active'=>true,'token'=>\Illuminate\Support\Facades\Crypt::encryptString('fake'),'secret'=>\Illuminate\Support\Facades\Crypt::encryptString('fake'),'return_url'=>'https://example.invalid']);
        $this->postJson('/api/v1/billing/checkout',['plan_id'=>$plan])->assertStatus(503);
        DB::table('saas_gateways')->where('environment','test')->update(['active'=>true,'token'=>\Illuminate\Support\Facades\Crypt::encryptString('fake'),'secret'=>\Illuminate\Support\Facades\Crypt::encryptString('fake'),'return_url'=>'https://example.invalid']);
        \Illuminate\Support\Facades\Http::fake(['*/preapproval/search*'=>\Illuminate\Support\Facades\Http::response(['results'=>[]]),'*/preapproval'=>fn($r)=>\Illuminate\Support\Facades\Http::response(['id'=>'secondary-sandbox','external_reference'=>$r['external_reference'],'init_point'=>'https://sandbox.mercadopago.com.br/checkout'])]);
        $payload=['plan_id'=>$plan,'request_key'=>(string)Str::uuid(),'expected_contract_cents'=>2990];
        $this->postJson('/api/v1/billing/checkout',$payload+['tenant_id'=>$primary->id])->assertUnprocessable();
        $id=$this->postJson('/api/v1/billing/checkout',$payload)->assertOk()->json('id');
        $this->assertDatabaseHas('saas_subscriptions',['id'=>$id,'tenant_id'=>$workspace,'environment'=>'test']);
        $this->getJson('/api/v1/billing/history')->assertOk()->assertJsonPath('data.0.id',$id);
        $primaryJwt=$this->switchTo($secondary,(int)$primary->id);
        $this->withToken($primaryJwt)->getJson('/api/v1/billing/history')->assertOk()->assertJsonCount(0,'data');
        $this->postJson('/api/v1/billing/subscriptions/'.$id.'/cancel')->assertNotFound();
        $this->withToken($secondary)->postJson('/api/v1/billing/checkout',$payload)->assertUnauthorized();
    }

    public function test_distinct_spaces_and_jwt_context_isolate_vehicle_records_and_refresh(): void
    {
        [$a, $owner] = $this->actor('pilot-owner');
        [$b, $stranger] = $this->actor('pilot-stranger');
        $token = $this->login($owner);
        $wallet = $this->workspace($token, 'personal');
        $this->assertSame($wallet, $this->workspace($token, 'personal'));
        $key = (string) Str::uuid();
        $company = $this->workspace($token, 'company', 'Empresa QA', $key);
        $this->assertSame($company, $this->workspace($token, 'company', 'Empresa QA', $key));
        $this->assertNotSame($wallet, $company);
        $this->assertSame($a->id, $owner->fresh()->tenant_id);
        $this->withToken($token)->postJson('/api/v1/auth/workspaces/switch', ['workspace_id' => $b->id])->assertNotFound();
        $this->withToken($token)->getJson('/api/v1/auth/workspaces')->assertOk()->assertJsonCount(3, 'data');
        $originalVehicle = $this->withToken($token)->postJson('/api/v1/repasse-cases', [
            'title' => 'Somente primário', 'plate' => 'ABC1234',
        ])->assertCreated()->json('data.id');

        $originalParty = $this->withToken($token)->postJson('/api/v1/parties',['type'=>'person','name'=>'Contato primário'])->assertCreated()->json('data.id');
        $secondary = $this->switchTo($token, $company);
        $this->withToken($token)->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->withToken($secondary)->getJson('/api/v1/auth/me')->assertOk()
            ->assertJsonPath('data.tenant_id', $company)->assertJsonPath('data.roles.0', 'tenant_admin');
        $this->withToken($secondary)->getJson('/api/v1/repasse-cases/'.$originalVehicle)->assertNotFound();
        $secondaryVehicle = $this->withToken($secondary)->postJson('/api/v1/repasse-cases', [
            'title' => 'Somente empresa', 'plate' => 'ABC1234',
        ])->assertCreated()->json('data.id');
        $this->assertDatabaseHas('repasse_cases', ['id' => $secondaryVehicle, 'tenant_id' => $company]);
        $this->withToken($secondary)->getJson('/api/v1/auth/workspaces')->assertOk()->assertJsonPath('workspace_parties_enabled',true);
        $this->getJson('/api/v1/parties/'.$originalParty)->assertNotFound();
        $this->getJson('/api/v1/parties')->assertOk()->assertJsonCount(0,'data');
        $party = $this->postJson('/api/v1/parties',['type'=>'company','name'=>'Fornecedor secundário','is_supplier'=>true])->assertCreated()->json('data.id');
        $related = $this->postJson('/api/v1/parties',['type'=>'person','name'=>'Contato secundário'])->assertCreated()->json('data.id');
        $this->assertDatabaseHas('parties',['id'=>$party,'tenant_id'=>$company]);
        $this->patchJson('/api/v1/parties/'.$party,['name'=>'Fornecedor atualizado'])->assertOk();
        $this->postJson('/api/v1/parties/'.$party.'/links',['related_party_id'=>$originalParty,'description'=>'Inválido'])->assertUnprocessable();
        $link=$this->postJson('/api/v1/parties/'.$party.'/links',['related_party_id'=>$related,'description'=>'Contato'])->assertCreated()->json('data.id');
        $this->patchJson('/api/v1/parties/'.$party.'/links/'.$link,['is_active'=>false])->assertOk();
        $this->getJson('/api/v1/parties/'.$party.'/events')->assertOk();
        $this->postJson('/api/v1/repasse-cases/'.$secondaryVehicle.'/parties',['party_id'=>$originalParty])->assertUnprocessable();
        $this->postJson('/api/v1/repasse-cases/'.$secondaryVehicle.'/parties',['party_id'=>$party,'description'=>'Fornecedor de peças'])->assertCreated()
            ->assertJsonPath('data.party_management.editable',true)->assertJsonPath('data.parties.0.is_supplier',true)->assertJsonPath('data.parties.0.description','Fornecedor de peças');
        $this->deleteJson('/api/v1/repasse-cases/'.$secondaryVehicle.'/parties/'.$party)->assertOk();
        $this->patchJson('/api/v1/parties/'.$party.'/status',['is_active'=>false])->assertOk();
        $this->withToken($secondary)->getJson('/api/v1/repasse-cases/'.$secondaryVehicle.'/finance/categories')->assertOk();
        $this->withToken($secondary)->postJson('/api/v1/repasse-cases/'.$secondaryVehicle.'/finance/entries', [
            'kind' => 'expense', 'status' => 'realized', 'category' => 'Geral', 'description' => 'Despesa QA',
            'amount_cents' => 1234, 'effective_on' => now()->toDateString(),
        ])->assertCreated();
        $this->withToken($secondary)->getJson('/api/v1/repasse-cases/'.$secondaryVehicle.'/finance/summary')
            ->assertOk()->assertJsonPath('data.expense_realized_cents', 1234);
        $this->withToken($secondary)->getJson('/api/v1/repasse-cases/'.$originalVehicle.'/finance/summary')->assertNotFound();
        $this->withToken($secondary)->getJson('/api/v1/repasse-cases/'.$secondaryVehicle.'/evidence')->assertOk();
        $this->withToken($secondary)->getJson('/api/v1/repasse-cases/'.$originalVehicle.'/evidence')->assertNotFound();
        $this->withToken($secondary)->getJson('/api/v1/operations/dashboard')->assertOk()
            ->assertJsonPath('stats.cases_total', 1)->assertJsonPath('recent_cases.0.id', $secondaryVehicle);
        $date = now()->toDateString();
        $calendar = '/api/v1/operations/calendar';
        $this->withToken($secondary)->getJson('/api/v1/operations/assignees')->assertOk()->assertJsonFragment(['id' => $owner->id, 'name' => $owner->name])->assertDontSee($stranger->name);
        $payload = ['repasse_case_id' => $secondaryVehicle, 'title' => 'Manutenção QA', 'kind' => 'appointment', 'due_on' => $date, 'start_time' => '10:00', 'assigned_to' => $owner->id];
        $this->postJson($calendar, array_replace($payload, ['assigned_to' => $stranger->id]))->assertUnprocessable();
        $this->postJson($calendar, array_replace($payload, ['repasse_case_id' => $originalVehicle]))->assertNotFound();
        $task = $this->postJson($calendar, $payload)->assertCreated()->assertJsonPath('data.assignee_name', $owner->name)->json('data.id');
        $this->getJson($calendar.'?from='.$date.'&to='.$date)->assertOk()->assertJsonPath('data.0.id', $task);
        $this->patchJson($calendar.'/'.$task, ['start_time' => null])->assertUnprocessable();
        $this->patchJson($calendar.'/'.$task, ['status' => 'done'])->assertOk()->assertJsonPath('data.status', 'done');
        $sets = '/api/v1/repasse-cases/'.$secondaryVehicle.'/checklists';
        $draft = ['title' => 'Preparação', 'status' => 'draft', 'items' => [['label' => 'Revisar veículo', 'group_name' => 'Preparação', 'assigned_to' => $owner->id]]];
        $set = $this->postJson($sets, $draft)->assertCreated()->json('data.id');
        $item = $this->getJson($sets.'/'.$set)->assertOk()->assertJsonPath('data.items.0.assignee_name', $owner->name)->json('data.items.0.id');
        $this->patchJson($sets.'/'.$set.'/items/'.$item, ['checked' => true])->assertUnprocessable();
        $this->putJson($sets.'/'.$set, array_replace($draft,['status'=>'active']))->assertOk();
        $item=$this->getJson($sets.'/'.$set)->assertOk()->json('data.items.0.id');
        $this->patchJson($sets.'/'.$set.'/items/'.$item, ['checked'=>true])->assertOk();
        $this->getJson('/api/v1/repasse-cases/'.$originalVehicle.'/checklists')->assertNotFound();
        $this->getJson('/api/v1/operations/tasks/'.$task)->assertOk();
        $reportUrl = '/api/v1/operations/native-bi?from='.now()->toDateString().'&to='.now()->toDateString();
        $this->withToken($secondary)->getJson($reportUrl)->assertOk()
            ->assertJsonPath('data.period_entries.expense_realized_cents', 1234)
            ->assertJsonPath('data.sold_count', 0)->assertJsonPath('data.roi_bps', null)
            ->assertJsonPath('data.settlements', null);
        $exportUrl = str_replace('native-bi?', 'native-bi/export?', $reportUrl);
        $csv = $this->withToken($secondary)->get($exportUrl)->assertOk()->getContent();
        $this->assertStringContainsString('lancamentos;expense_realized_cents;1234;centavos', $csv);
        $this->withToken($secondary)->getJson('/api/v1/billing/overview')->assertOk();
        $this->withToken($secondary)->getJson('/api/v1/admin/users')->assertForbidden();
        $this->withToken($secondary)->getJson('/api/v1/platform/users')->assertForbidden();
        $refresh = $this->withToken($secondary)->postJson('/api/v1/auth/refresh')->assertOk()->json('access_token');
        $this->withToken($refresh)->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.tenant_id', $company);
        $primary = $this->switchTo($refresh, (int) $a->id);
        $this->withToken($primary)->getJson('/api/v1/operations/calendar/'.$task)->assertNotFound();
        $this->getJson('/api/v1/operations/tasks/'.$task)->assertNotFound();
        $this->withToken($primary)->getJson($reportUrl)->assertOk()->assertJsonPath('data.period_entries.expense_realized_cents', 0);
        $this->assertStringContainsString('lancamentos;expense_realized_cents;0;centavos', $this->get($exportUrl)->assertOk()->getContent());
        $this->withToken($primary)->getJson('/api/v1/repasse-cases/'.$secondaryVehicle)->assertNotFound();
        $this->withToken($primary)->getJson('/api/v1/repasse-cases/'.$originalVehicle)->assertOk();
    }

    public function test_existing_identity_accepts_invitation_and_revocation_blocks_secondary_token(): void
    {
        [$home, $owner] = $this->actor('pilot-inviter');
        [$recipientHome, $recipient] = $this->actor('pilot-recipient');
        $ownerToken = $this->login($owner);
        $company = $this->workspace($ownerToken, 'company', 'Empresa compartilhada');
        $ownerToken = $this->switchTo($ownerToken, $company);
        $this->withToken($ownerToken)->postJson('/api/v1/auth/workspaces/invitations', ['email' => $recipient->email])
            ->assertAccepted();
        $recipientToken = $this->login($recipient);
        $invite = $this->withToken($recipientToken)->getJson('/api/v1/auth/workspaces/invitations')
            ->assertOk()->assertJsonCount(1, 'data')->json('data.0.id');
        $this->withToken($ownerToken)->postJson('/api/v1/auth/workspaces/invitations/'.$invite.'/accept')->assertNotFound();
        $this->withToken($recipientToken)->postJson('/api/v1/auth/workspaces/invitations/'.$invite.'/accept')->assertOk();
        $memberId = DB::table('workspace_memberships')->where('user_id', $recipient->id)
            ->where('tenant_id', $company)->value('id');
        $secondary = $this->switchTo($recipientToken, $company);
        $this->withToken($secondary)->getJson('/api/v1/auth/me')->assertOk()
            ->assertJsonPath('data.tenant_id', $company)->assertJsonPath('data.roles.0', 'tenant_user');
        $this->withToken($secondary)->getJson('/api/v1/auth/workspaces/members')->assertForbidden();
        $this->withToken($secondary)->patchJson('/api/v1/auth/workspaces/members/'.$memberId.'/role', ['role' => 'tenant_admin'])->assertForbidden();
        $this->withToken($ownerToken)->patchJson('/api/v1/auth/workspaces/members/'.$memberId.'/role', ['role' => 'platform_admin'])->assertUnprocessable();
        $this->withToken($ownerToken)->patchJson('/api/v1/auth/workspaces/members/'.$memberId.'/role', ['role' => 'tenant_admin'])->assertOk();
        $this->withToken($secondary)->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->withToken($ownerToken)->deleteJson('/api/v1/auth/workspaces/members/'.$memberId)->assertOk();
        $this->withToken($secondary)->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->withToken($secondary)->postJson('/api/v1/auth/refresh')->assertUnauthorized();
        $newPrimary = $this->login($recipient);
        $this->withToken($newPrimary)->getJson('/api/v1/auth/me')->assertOk()
            ->assertJsonPath('data.tenant_id', $recipientHome->id);
        $this->assertDatabaseHas('workspace_memberships', ['id' => $memberId, 'state' => 'revoked']);
        $this->assertSame(1, User::query()->where('email', $recipient->email)->count());
        $version = (int) DB::table('workspace_memberships')->where('id', $memberId)->value('context_version');
        $this->withToken($ownerToken)->postJson('/api/v1/auth/workspaces/invitations', ['email' => $recipient->email])->assertAccepted();
        $this->assertDatabaseHas('workspace_memberships', ['id' => $memberId, 'state' => 'revoked']);
        $reinvite = $this->withToken($newPrimary)->getJson('/api/v1/auth/workspaces/invitations')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.rejoining', true)->json('data.0.id');
        $this->assertNotSame($invite, $reinvite);
        $this->postJson('/api/v1/auth/workspaces/invitations/'.$invite.'/accept')->assertNotFound();
        $this->postJson('/api/v1/auth/workspaces/invitations/'.$reinvite.'/accept')->assertOk();
        $this->assertDatabaseHas('workspace_memberships', ['id' => $memberId, 'state' => 'active', 'context_version' => $version + 1, 'revoked_at' => null]);
        $this->withToken($secondary)->getJson('/api/v1/auth/me')->assertUnauthorized();
        $newSecondary = $this->switchTo($newPrimary, $company);
        $this->withToken($newSecondary)->getJson('/api/v1/auth/me')->assertOk()
            ->assertJsonPath('data.roles', ['tenant_user']);

    }

    public function test_manager_cancels_pending_invitation_without_disclosing_account_or_granting_access(): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        [$home, $owner] = $this->actor('pilot-cancel-owner');
        [$otherHome, $recipient] = $this->actor('pilot-cancel-recipient');
        $token = $this->login($owner);
        $company = $this->workspace($token, 'company', 'Empresa de cancelamento');
        $token = $this->switchTo($token, $company);
        $path = '/api/v1/auth/workspaces/invitations';
        $this->withToken($token)->postJson($path, ['email' => $recipient->email])->assertAccepted();
        $recipientToken = $this->login($recipient);
        $invite = $this->withToken($recipientToken)->getJson($path)->assertOk()->json('data.0.id');
        $this->withToken($token)->postJson($path.'/cancel', ['email' => $recipient->email])->assertAccepted();
        $this->withToken($token)->postJson($path.'/cancel', ['email' => 'missing@example.test'])->assertAccepted();
        $this->assertDatabaseHas('workspace_member_invitations', ['id' => $invite, 'state' => 'cancelled']);
        $this->withToken($recipientToken)->getJson($path)->assertOk()->assertJsonCount(0, 'data');
        $this->postJson($path.'/'.$invite.'/accept')->assertNotFound();
        $this->assertDatabaseMissing('workspace_memberships', ['tenant_id' => $company, 'user_id' => $recipient->id]);
        $this->withToken($token)->postJson($path, ['email' => $recipient->email])->assertAccepted();
        $newInvite = $this->withToken($recipientToken)->getJson($path)->assertOk()->assertJsonCount(1, 'data')->json('data.0.id');
        $this->assertNotSame($invite, $newInvite);
        $this->postJson($path.'/'.$invite.'/accept')->assertNotFound();
        $this->postJson($path.'/'.$newInvite.'/accept')->assertOk();
        $result = app(\App\Services\WorkspaceMembershipRegistry::class)->inspect();
        $this->assertTrue($result['registry_consistent_with_secondary']);
        $this->assertFalse($result['production_switching_ready']);
        $this->assertFalse($result['primary_registry_ready']);
    }

    public function test_invite_before_registration_requires_verified_matching_identity_and_explicit_acceptance(): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        [$home, $owner] = $this->actor('pilot-external-owner');
        [$otherHome, $other] = $this->actor('pilot-external-other');
        $token = $this->login($owner);
        $company = $this->workspace($token, 'company', 'Empresa de convites');
        $token = $this->switchTo($token, $company);
        $email = 'novo-membro@example.test';
        $this->withToken($token)->postJson('/api/v1/auth/workspaces/invitations', ['email' => $email])->assertAccepted();
        $this->withToken($token)->postJson('/api/v1/auth/workspaces/invitations', ['email' => $email])->assertAccepted();
        $this->assertDatabaseMissing('users', ['email' => $email]);
        $invite = DB::table('workspace_member_invitations')->where('tenant_id', $company)->whereNull('recipient_id')->first();
        $this->assertNotNull($invite);
        $this->assertSame(1, DB::table('workspace_member_invitations')->where('tenant_id', $company)->count());
        \Illuminate\Support\Facades\Notification::assertSentOnDemandTimes(\App\Notifications\WorkspaceInvitationNotification::class, 1);
        $this->withToken($token)->getJson('/api/v1/auth/workspaces')->assertOk()->assertJsonPath('external_invitations_enabled', true);
        DB::table('workspace_member_invitations')->where('id', $invite->id)->update(['updated_at' => now()->subMinutes(6)]);
        $this->withToken($token)->postJson('/api/v1/auth/workspaces/invitations', ['email' => $email])->assertAccepted();
        \Illuminate\Support\Facades\Notification::assertSentOnDemandTimes(\App\Notifications\WorkspaceInvitationNotification::class, 2);
        $this->assertSame($invite->expires_at, DB::table('workspace_member_invitations')->where('id', $invite->id)->value('expires_at'));
        $otherToken = $this->login($other);
        $this->withToken($otherToken)->getJson('/api/v1/auth/workspaces/invitations')->assertOk()->assertJsonCount(0, 'data');
        $this->withToken($otherToken)->postJson('/api/v1/auth/workspaces/invitations/'.$invite->id.'/accept')->assertNotFound();
        [$newHome, $new] = $this->actor('pilot-external-new');
        $new->update(['email' => $email, 'email_verified_at' => null]);
        $this->assertDatabaseMissing('workspace_memberships', ['tenant_id' => $company, 'user_id' => $new->id]);
        // Even a valid JWT may not accept a workspace invitation before email verification.
        $unverifiedToken = auth('api')->login($new->fresh());
        $this->withToken($unverifiedToken)->postJson('/api/v1/auth/workspaces/invitations/'.$invite->id.'/accept')->assertForbidden();
        $new->update(['email_verified_at' => now()]);
        $newToken = $this->login($new);
        $this->withToken($newToken)->getJson('/api/v1/auth/workspaces/invitations')->assertOk()->assertJsonPath('data.0.id', $invite->id);
        $this->withToken($newToken)->postJson('/api/v1/auth/workspaces/invitations/'.$invite->id.'/accept')->assertOk();
        $this->assertDatabaseHas('workspace_member_invitations', ['id' => $invite->id, 'state' => 'accepted', 'resolved_by_id' => $new->id]);
        $this->assertDatabaseHas('workspace_memberships', ['tenant_id' => $company, 'user_id' => $new->id, 'state' => 'active']);
        $this->withToken($newToken)->postJson('/api/v1/auth/workspaces/invitations/'.$invite->id.'/accept')->assertNotFound();
        $secondary = $this->switchTo($newToken, $company);
        $this->withToken($secondary)->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.roles.0', 'tenant_user');
        $this->assertSame($newHome->id, $new->fresh()->tenant_id);
    }

    public function test_login_and_refresh_use_independent_authorized_workspace_when_origin_is_disabled(): void
    {
        [$origin, $user] = $this->actor('pilot-independent');
        $primary = $this->login($user);
        $company = $this->workspace($primary, 'company', 'Empresa independente');
        $wallet = $this->workspace($primary, 'personal');
        $secondary = $this->switchTo($primary, $company);
        $origin->update(['is_active' => false]);
        $this->withToken($secondary)->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.tenant_id', $company);
        $fresh = $this->login($user);
        $this->withToken($fresh)->getJson('/api/v1/auth/me')->assertOk()
            ->assertJsonPath('data.tenant_id', $wallet)->assertJsonPath('data.workspace_secondary', true);
        $this->withToken($fresh)->getJson('/api/v1/auth/workspaces')->assertOk()
            ->assertJsonPath('primary_workspace_available', false)->assertJsonCount(2, 'data');
        $this->withToken($fresh)->postJson('/api/v1/auth/workspaces/switch', ['workspace_id' => $origin->id])->assertNotFound();
        $fresh = $this->switchTo($fresh, $company);
        $refreshed = $this->withToken($fresh)->postJson('/api/v1/auth/refresh')->assertOk()->json('access_token');
        $this->withToken($refreshed)->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.tenant_id', $company);
        $this->assertSame($origin->id, $user->fresh()->tenant_id);
        config()->set('auth.workspace_pilot_enabled', false);
        $this->withToken($refreshed)->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'Senha-Forte-123!'])->assertForbidden();
        config()->set('auth.workspace_pilot_enabled', true);
        $user->update(['is_active' => false]);
        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'Senha-Forte-123!'])->assertUnauthorized();
    }

    public function test_revoked_origin_does_not_restore_access_and_secondary_revocation_blocks_login(): void
    {
        [$origin, $owner] = $this->actor('pilot-origin-revoked');
        $primary = $this->login($owner);
        $company = $this->workspace($primary, 'company', 'Empresa válida');
        DB::table('workspace_memberships')->where('user_id', $owner->id)->where('tenant_id', $origin->id)
            ->update(['state' => 'revoked', 'revoked_at' => now()]);
        $this->withToken($primary)->getJson('/api/v1/auth/me')->assertUnauthorized();
        $secondary = $this->login($owner);
        $this->withToken($secondary)->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.tenant_id', $company);
        $this->withToken($secondary)->postJson('/api/v1/auth/workspaces/switch', ['workspace_id' => $origin->id])->assertNotFound();
        DB::table('workspace_memberships')->where('user_id', $owner->id)->where('tenant_id', $company)
            ->update(['state' => 'revoked', 'revoked_at' => now(), 'context_version' => DB::raw('context_version + 1')]);
        $this->withToken($secondary)->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->withToken($secondary)->postJson('/api/v1/auth/refresh')->assertUnauthorized();
        $this->postJson('/api/v1/auth/login', ['email' => $owner->email, 'password' => 'Senha-Forte-123!'])->assertForbidden();
    }

    public function test_custom_role_is_scoped_and_changes_invalidate_member_token(): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        [$home, $owner] = $this->actor('pilot-rbac-owner');
        [$recipientHome, $recipient] = $this->actor('pilot-rbac-recipient');
        $ownerToken = $this->login($owner);
        $other = $this->workspace($ownerToken, 'company', 'Outro espaço');
        $company = $this->workspace($ownerToken, 'company', 'Empresa RBAC');
        $ownerToken = $this->switchTo($ownerToken, $other);
        $foreign = $this->withToken($ownerToken)->postJson('/api/v1/auth/workspaces/roles', ['name' => 'Outro cargo', 'permissions' => ['cases.manage']])->assertCreated()->json('data.slug');
        $ownerToken = $this->switchTo($ownerToken, $company);
        $this->withToken($ownerToken)->postJson('/api/v1/auth/workspaces/roles', ['name' => 'Elevação', 'permissions' => ['roles.manage']])->assertUnprocessable();
        $role = $this->withToken($ownerToken)->postJson('/api/v1/auth/workspaces/roles', ['name' => 'Somente operação', 'permissions' => ['cases.manage']])->assertCreated()->json('data.slug');
        $this->withToken($ownerToken)->getJson('/api/v1/auth/workspaces/roles')->assertOk()->assertJsonFragment(['slug' => $role])->assertJsonMissing(['slug' => $foreign]);
        $this->withToken($ownerToken)->postJson('/api/v1/auth/workspaces/invitations', ['email' => $recipient->email])->assertAccepted();
        $token = $this->login($recipient);
        $invite = $this->withToken($token)->getJson('/api/v1/auth/workspaces/invitations')->assertOk()->json('data.0.id');
        $this->withToken($token)->postJson('/api/v1/auth/workspaces/invitations/'.$invite.'/accept')->assertOk();
        $member = DB::table('workspace_memberships')->where('tenant_id', $company)->where('user_id', $recipient->id)->value('id');
        $secondary = $this->switchTo($token, $company);
        $this->withToken($secondary)->postJson('/api/v1/auth/workspaces/roles', ['name' => 'Indevido', 'permissions' => []])->assertForbidden();
        $this->withToken($ownerToken)->patchJson('/api/v1/auth/workspaces/members/'.$member.'/role', ['role' => $foreign])->assertNotFound();
        $this->withToken($ownerToken)->patchJson('/api/v1/auth/workspaces/members/'.$member.'/role', ['role' => $role])->assertOk();
        $this->withToken($secondary)->getJson('/api/v1/auth/me')->assertUnauthorized();
        $token = $this->login($recipient);
        $secondary = $this->switchTo($token, $company);
        $this->withToken($secondary)->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.roles.0', $role)->assertJsonPath('data.permissions', ['cases.manage']);
        $this->withToken($secondary)->getJson('/api/v1/repasse-cases')->assertOk();
        $vehicle=$this->withToken($ownerToken)->postJson('/api/v1/repasse-cases',['title'=>'Ficha restrita','plate'=>'ABC1234'])->assertCreated()->json('data.id');
        $party=$this->postJson('/api/v1/parties',['name'=>'Fornecedor restrito','type'=>'company','is_supplier'=>true])->assertCreated()->json('data.id');
        $this->postJson('/api/v1/repasse-cases/'.$vehicle.'/parties',['party_id'=>$party])->assertCreated();
        $this->withToken($secondary)->getJson('/api/v1/repasse-cases/'.$vehicle)->assertOk()->assertJsonPath('data.party_management.visible',false)->assertJsonCount(0,'data.parties');
        $this->postJson('/api/v1/repasse-cases/'.$vehicle.'/parties',['party_id'=>999999])->assertForbidden();
        $this->deleteJson('/api/v1/repasse-cases/'.$vehicle.'/parties/'.$party)->assertForbidden();
        $this->withToken($secondary)->getJson('/api/v1/auth/workspaces/roles')->assertForbidden();
        $this->withToken($secondary)->getJson('/api/v1/admin/users')->assertForbidden();
        $this->assertDatabaseHas('users', ['id' => $recipient->id, 'tenant_id' => $recipientHome->id]);
        $custom=DB::table('roles')->where('tenant_id',$company)->where('slug',$role)->value('id');
        $forbidden=DB::table('permissions')->where('key','roles.manage')->value('id');
        DB::table('permission_role')->insert(['role_id'=>$custom,'permission_id'=>$forbidden]);
        $this->withToken($secondary)->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->assertGreaterThan(0,app(\App\Services\WorkspaceMembershipRegistry::class)->inspect()['issues']['invalid_secondary_role_links']);
        DB::table('permission_role')->where('role_id',$custom)->where('permission_id',$forbidden)->delete();
        $admin=DB::table('roles')->where('tenant_id',$company)->where('slug','tenant_admin')->value('id');
        DB::table('workspace_membership_roles')->insert(['tenant_id'=>$company,'user_id'=>$recipient->id,'role_id'=>$admin]);
        $this->withToken($secondary)->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->assertGreaterThan(0,app(\App\Services\WorkspaceMembershipRegistry::class)->inspect()['issues']['multiple_secondary_roles']);
    }

    public function test_default_disabled_and_production_environment_do_not_enable_pilot(): void
    {
        [$tenant, $user] = $this->actor('pilot-disabled');
        $token = $this->login($user);
        config()->set('auth.workspace_pilot_enabled', false);
        $this->withToken($token)->getJson('/api/v1/auth/workspaces')->assertOk()->assertJsonPath('switching_enabled', false);
        $this->withToken($token)->postJson('/api/v1/auth/workspaces', ['kind' => 'personal', 'request_key' => (string) Str::uuid()])
            ->assertNotFound();
        config()->set('auth.workspace_pilot_enabled', true);
        $this->app->instance('env', 'production');
        try {
            $this->assertFalse(\App\Services\WorkspacePilot::enabled());
        } finally {
            $this->app->instance('env', 'testing');
        }
    }
}
