<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

final class CrossTenantCollaborationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('jwt.secret', str_repeat('cross-tenant-vehicle-secret-', 4));
        config()->set('jwt.blacklist_enabled', true);
        Mail::fake();
        Storage::fake('local');
    }

    private function account(?int $tenant = null, bool $manageCases = true, ?string $email = null): array
    {
        request()->attributes->remove('verified_tenant_id');
        $u = User::factory()->create([
            'password' => 'Strong-Passphrase-123!',
            ...($tenant ? ['tenant_id' => $tenant] : []),
            ...($email ? ['email' => $email] : []),
        ]);
        if ($manageCases) {
            $role = Role::query()->firstOrCreate(
                ['tenant_id' => $u->tenant_id, 'slug' => 'collaboration_qa'],
                ['name' => 'Operador de colaboração']
            );
            $permission = Permission::query()->firstOrCreate(['key' => 'cases.manage']);
            $role->permissions()->syncWithoutDetaching([$permission->id]);
            $u->roles()->syncWithoutDetaching([$role->id]);
        }
        $jwt = $this->postJson('/api/v1/auth/login', [
            'email' => $u->email, 'password' => 'Strong-Passphrase-123!',
        ])->assertOk()->json('access_token');

        return [$u, $jwt];
    }

    public function test_connection_reporting_is_private_idempotent_and_does_not_revoke_vehicle_rights(): void
    {
        [$owner, $jwt] = $this->account();
        [$partner, $other] = $this->account();
        [$outsider, $outside] = $this->account();
        $this->withToken($jwt)->postJson('/api/v1/connections', ['email' => $partner->email])->assertCreated();
        $connection = DB::table('user_connections')->where('requested_by', $owner->id)->value('id');
        $this->withToken($other)->postJson("/api/v1/connections/$connection/respond", ['accept' => true])->assertOk();
        $chat = DB::table('collab_conversations')->where('connection_id', $connection)->value('id');
        $case = $this->vehicle($jwt);
        $invite = $this->invite($jwt, $case, $partner->email, true, true);
        $grant = $this->withToken($other)->postJson("/api/v1/connections/invitations/$invite/respond", ['accept' => true])->assertOk()->json('data.grant_id');
        $path = "/api/v1/connections/$connection/report";
        $this->withToken($outside)->postJson($path, ['category' => 'spam'])->assertNotFound();
        $this->withToken($jwt)->postJson($path, ['category' => 'invalid'])->assertUnprocessable();
        $report = $this->withToken($jwt)->postJson($path, ['category' => 'spam'])->assertCreated()->json('data.id');
        $this->withToken($jwt)->postJson($path, ['category' => 'spam'])->assertOk()->assertJsonPath('data.id', $report);
        $this->withToken($jwt)->postJson($path, ['category' => 'fraud'])->assertConflict();
        $this->withToken($jwt)->getJson('/api/v1/platform/moderation/reports')->assertForbidden();
        $this->withToken($jwt)->deleteJson("/api/v1/connections/$connection")->assertOk();
        $this->withToken($other)->getJson('/api/v1/connections/search?email='.urlencode($owner->email))->assertOk()->assertJsonPath('data', null);
        $this->withToken($other)->postJson('/api/v1/connections', ['email' => $owner->email])->assertNotFound();
        $this->withToken($other)->getJson("/api/v1/connections/chats/$chat/messages")->assertNotFound();
        $this->withToken($other)->getJson("/api/v1/shared-vehicles/$grant")->assertOk();
        $this->assertDatabaseCount('connection_reports', 1);
    }

    private function vehicle(string $jwt): int
    {
        return $this->withToken($jwt)->postJson('/api/v1/repasse-cases', [
            'title' => 'Toyota Corolla compartilhável',
            'plate' => 'ABC1D23', 'brand' => 'Toyota', 'model' => 'Corolla',
            'purchase_amount_cents' => 2000000,
        ])->assertCreated()->json('data.id');
    }

    private function invite(string $jwt, int $case, string $email, bool $history, bool $write,
        string $kind = 'share'): int
    {
        return $this->withToken($jwt)->postJson("/api/v1/vehicles/$case/collaboration/invite", [
            'email' => $email, 'kind' => $kind,
            'include_history' => $history, 'allow_write' => $write,
            'confirm_history' => true, 'confirm_permissions' => true,
        ])->assertCreated()->json('data.id');
    }

    public function test_granular_access_requires_exact_consent_and_denies_ungranted_operations(): void
    {
        [$owner,$token]=$this->account();[$partner,$other]=$this->account();$case=$this->vehicle($token);
        $invite=$this->withToken($token)->postJson("/api/v1/vehicles/$case/collaboration/invite",[
            'email'=>$partner->email,'kind'=>'share','include_history'=>true,'allow_write'=>false,
            'scopes'=>['finance_read','finance_write'],'confirm_history'=>true,'confirm_permissions'=>true,
        ])->assertCreated()->json('data.id');
        $path="/api/v1/connections/invitations/$invite/respond";
        $this->withToken($other)->postJson($path,['accept'=>true])->assertUnprocessable();
        $inbox=$this->getJson('/api/v1/connections/invitations')->assertOk();
        $digest=$inbox->json('incoming.0.scope_digest');
        $this->assertIsString($digest);
        $this->postJson($path,['accept'=>true,'scope_digest'=>str_repeat('0',64)])->assertUnprocessable();
        $grant=$this->postJson($path,['accept'=>true,'scope_digest'=>$digest])->assertOk()->json('data.grant_id');
        $shared="/api/v1/shared-vehicles/$grant";
        $this->getJson($shared)->assertOk()->assertJsonPath('data.can_edit',false)->assertJsonPath('data.scopes',['finance_read','finance_write'])->assertJsonPath('data.photo_id',null);
        $this->patchJson($shared,['title'=>'Não autorizado'])->assertForbidden();
        $this->getJson("$shared/documents")->assertForbidden();
        $this->getJson("$shared/documents/999")->assertForbidden();
        $this->postJson("$shared/documents",[])->assertForbidden();
        $entry=['kind'=>'expense','status'=>'planned','category'=>'Oficina','description'=>'Revisão autorizada','amount_cents'=>1234,'effective_on'=>'2026-12-03','request_key'=>(string)Str::uuid()];
        $this->postJson("$shared/finance",$entry)->assertCreated();
        $this->postJson("$shared/finance",$entry)->assertOk();
        $this->getJson($shared)->assertOk()->assertJsonCount(1,'data.entries')->assertJsonPath('data.entries_pagination.total',1);
        $this->getJson($shared.'?entries_page=2')->assertOk()->assertJsonCount(0,'data.entries')->assertJsonPath('data.entries_pagination.current_page',2);
        $this->getJson($shared.'?entries_page=0')->assertUnprocessable();
        $this->withToken($token)->postJson("/api/v1/vehicles/$case/collaboration/invite",[
            'email'=>$partner->email,'kind'=>'share','include_history'=>true,'allow_write'=>false,
            'scopes'=>['documents_write'],'confirm_history'=>true,'confirm_permissions'=>true,
        ])->assertUnprocessable();
        $restricted=$this->postJson("/api/v1/vehicles/$case/collaboration/invite",[
            'email'=>$partner->email,'kind'=>'share','include_history'=>false,'allow_write'=>false,'scopes'=>['documents_read'],'confirm_history'=>true,'confirm_permissions'=>true,
        ])->assertCreated()->json('data.id');
        $digest=$this->withToken($other)->getJson('/api/v1/connections/invitations')->assertOk()->json('incoming.0.scope_digest');
        $this->postJson("/api/v1/connections/invitations/$restricted/respond",['accept'=>true,'scope_digest'=>$digest])->assertOk()->assertJsonPath('data.grant_id',$grant);
        $this->getJson($shared)->assertOk()->assertJsonCount(0,'data.entries');
        $this->getJson("$shared/documents")->assertOk();
        $this->postJson("$shared/finance",$entry)->assertForbidden();
    }

    public function test_invitation_cannot_be_accepted_after_recipient_address_changes(): void
    {
        [$owner,$token]=$this->account();[$partner,$other]=$this->account();$case=$this->vehicle($token);
        $invite=$this->invite($token,$case,$partner->email,true,true);
        $partner->update(['email'=>'changed-'.Str::random(12).'@example.test','email_verified_at'=>now()]);
        $this->withToken($other)->postJson("/api/v1/connections/invitations/$invite/respond",['accept'=>true])->assertNotFound();
        $this->assertDatabaseMissing('vehicle_access_grants',['vehicle_id'=>$case,'recipient_id'=>$partner->id,'status'=>'active']);
    }

    public function test_society_requires_consent_and_preserves_economic_rights_after_revocation(): void
    {
        [$owner,$token]=$this->account();
        [$partner,$other]=$this->account();
        [$outsider,$outside]=$this->account();
        $case=$this->vehicle($token);
        $base="/api/v1/societies/$case";
        $input=['mode'=>'equal','request_key'=>(string) Str::uuid(),'members'=>[['user_id'=>$owner->id],['user_id'=>$partner->id]]];
        $this->withToken($token)->postJson("$base/agreements",$input)->assertUnprocessable();
        $invite=$this->invite($token,$case,$partner->email,true,true);
        $grant=$this->withToken($other)->postJson("/api/v1/connections/invitations/$invite/respond",['accept'=>true])->assertOk()->json('data.grant_id');
        $agreement=$this->withToken($token)->postJson("$base/agreements",$input)->assertCreated()->json('data.agreement_id');
        $this->withToken($token)->getJson($base)->assertOk()->assertJsonPath('data.active',null);
        $this->withToken($outside)->getJson($base)->assertNotFound();
        $this->withToken($outside)->postJson("$base/agreements/$agreement/respond",['accept'=>true])->assertNotFound();
        $this->withToken($other)->postJson("$base/agreements/$agreement/respond",['accept'=>true])->assertOk();
        $this->withToken($token)->getJson($base)->assertJsonPath('data.active.members.0.share_bps',5000);
        $movement=['member_id'=>$partner->id,'kind'=>'contribution','amount_cents'=>100001,'effective_on'=>'2026-11-16','reason'=>'Aporte inicial','request_key'=>(string) Str::uuid()];
        $id=$this->withToken($token)->postJson("$base/movements",$movement)->assertCreated()->json('data.movement_id');
        $this->withToken($token)->postJson("$base/movements",$movement)->assertCreated()->assertJsonPath('data.movement_id',$id);
        $this->withToken($other)->postJson("$base/movements/$id/respond",['accept'=>true])->assertOk();
        $this->withToken($token)->deleteJson("/api/v1/vehicles/$case/collaboration/grants/$grant")->assertOk();
        $this->withToken($other)->getJson("/api/v1/shared-vehicles/$grant")->assertNotFound();
        $this->withToken($other)->getJson($base)->assertOk()->assertJsonPath('data.balances.0.capital_balance_cents',100001);
        $this->withToken($token)->postJson("$base/movements/$id/reverse",['reason'=>'Corrigir aporte'])->assertOk();
        $this->withToken($other)->postJson("$base/movements/$id/reverse",['reason'=>'Concordo com estorno'])->assertOk();
        $this->withToken($other)->getJson($base)->assertJsonPath('data.balances.0.capital_balance_cents',0);
        $this->assertSame([1=>34,2=>33,3=>33], \App\Services\VehicleSociety::allocate(100,[1=>1,2=>1,3=>1]));
        $this->assertSame([1=>-34,2=>-33,3=>-33], \App\Services\VehicleSociety::allocate(-100,[1=>1,2=>1,3=>1]));
    }

    public function test_society_disputed_reversal_can_be_resolved_without_erasing_audit_or_balance(): void
    {
        [$owner,$jwt]=$this->account();[$partner,$other]=$this->account();[$outsider,$outside]=$this->account();
        $case=$this->vehicle($jwt);$base="/api/v1/societies/$case";
        $invite=$this->invite($jwt,$case,$partner->email,true,true);
        $this->withToken($other)->postJson("/api/v1/connections/invitations/$invite/respond",['accept'=>true])->assertOk();
        $agreement=$this->withToken($jwt)->postJson("$base/agreements",['mode'=>'equal','request_key'=>(string)Str::uuid(),'members'=>[['user_id'=>$owner->id],['user_id'=>$partner->id]]])->assertCreated()->json('data.agreement_id');
        $this->withToken($other)->postJson("$base/agreements/$agreement/respond",['accept'=>true])->assertOk();
        $input=['member_id'=>$partner->id,'kind'=>'contribution','amount_cents'=>12345,'effective_on'=>now()->toDateString(),'reason'=>'Aporte declarado','request_key'=>(string)Str::uuid()];
        $id=$this->withToken($jwt)->postJson("$base/movements",$input)->assertCreated()->json('data.movement_id');
        $resolve="$base/movements/$id/resolve";
        $cancel=['action'=>'cancel_pending','reason'=>'Declaração incorreta'];
        $this->withToken($outside)->postJson($resolve,$cancel)->assertNotFound();
        $this->withToken($other)->postJson($resolve,$cancel)->assertForbidden();
        $this->withToken($jwt)->postJson($resolve,$cancel)->assertOk();
        $this->withToken($other)->postJson("$base/movements/$id/respond",['accept'=>true])->assertConflict();
        $input['request_key']=(string)Str::uuid();
        $id=$this->withToken($jwt)->postJson("$base/movements",$input)->assertCreated()->json('data.movement_id');
        $resolve="$base/movements/$id/resolve";
        $this->withToken($other)->postJson("$base/movements/$id/respond",['accept'=>true])->assertOk();
        $this->withToken($jwt)->postJson("$base/movements/$id/reverse",['reason'=>'Solicitar revisão'])->assertOk();
        $decline=['action'=>'decline_reversal','reason'=>'Valor confirmado correto'];
        $this->withToken($jwt)->postJson($resolve,$decline)->assertForbidden();
        $this->withToken($other)->postJson($resolve,$decline)->assertOk();
        $this->getJson($base)->assertOk()->assertJsonPath('data.balances.0.capital_balance_cents',12345)->assertJsonPath('data.movements.data.0.reversal_requested_by',null)->assertJsonPath('data.movements.data.0.resolution_events.0.event','decline_reversal');
        $this->withToken($jwt)->postJson("$base/movements/$id/reverse",['reason'=>'Nova revisão'])->assertOk();
        $this->postJson($resolve,['action'=>'withdraw_reversal','reason'=>'Retirar solicitação'])->assertOk();
        $this->withToken($outside)->getJson($base)->assertNotFound();
    }

    public function test_final_society_closeout_requires_full_cash_and_unanimous_consent(): void
    {
        [$owner,$jwt]=$this->account();[$partner,$other]=$this->account();[$outsider,$outside]=$this->account();
        $case=$this->vehicle($jwt);$base="/api/v1/societies/$case";
        $invite=$this->invite($jwt,$case,$partner->email,true,true);
        $this->withToken($other)->postJson("/api/v1/connections/invitations/$invite/respond",['accept'=>true])->assertOk();
        $agreement=$this->withToken($jwt)->postJson("$base/agreements",['mode'=>'equal','request_key'=>(string)Str::uuid(),'members'=>[['user_id'=>$owner->id],['user_id'=>$partner->id]]])->assertCreated()->json('data.agreement_id');
        $this->withToken($other)->postJson("$base/agreements/$agreement/respond",['accept'=>true])->assertOk();
        $this->withToken($jwt)->getJson("$base/closeout/preview")->assertUnprocessable();
        DB::table('repasse_cases')->where('id',$case)->update(['status'=>'archived','operational_status'=>'sold','sale_amount_cents'=>2500000,'sold_on'=>now()->toDateString()]);
        $this->withToken($jwt)->getJson("$base/closeout/preview")->assertUnprocessable();
        foreach(['purchase'=>2000000,'sale'=>2500000] as $source=>$amount){
            $this->withToken($jwt)->postJson("/api/v1/repasse-cases/$case/finance/cash",['source'=>$source,'amount_cents'=>$amount,'effective_on'=>now()->toDateString(),'request_key'=>(string)Str::uuid()])->assertCreated();
        }
        $preview=$this->withToken($jwt)->getJson("$base/closeout/preview")->assertOk()->assertJsonPath('data.snapshot.result_cents',500000)->json('data');
        $this->withToken($outside)->getJson("$base/closeout/preview")->assertNotFound();
        $body=['expected_sha256'=>$preview['sha256'],'reason'=>'Acerto externo confirmado','request_key'=>(string)Str::uuid(),'external_settlement_acknowledged'=>true];
        $id=$this->withToken($jwt)->postJson("$base/closeout",$body)->assertCreated()->json('data.closeout_id');
        $this->withToken($jwt)->postJson("$base/closeout",$body)->assertCreated()->assertJsonPath('data.closeout_id',$id);
        $this->withToken($outside)->postJson("$base/closeout/$id/respond",['accept'=>true,'external_settlement_acknowledged'=>true])->assertNotFound();
        $this->withToken($other)->getJson($base)->assertOk()->assertJsonCount(1,'data.closeout.lines')->assertJsonPath('data.closeout.lines.0.net_cents',250000);
        $this->withToken($other)->postJson("$base/closeout/$id/respond",['accept'=>true])->assertUnprocessable();
        $this->withToken($other)->postJson("$base/closeout/$id/respond",['accept'=>true,'external_settlement_acknowledged'=>true])->assertOk();
        $this->withToken($jwt)->getJson($base)->assertJsonPath('data.closeout.state','confirmed');
        $cashId=DB::table('vehicle_cash_movements')->where('repasse_case_id',$case)->where('source','sale')->value('id');
        $this->withToken($jwt)->postJson("/api/v1/repasse-cases/$case/finance/cash/$cashId/reverse",['reason'=>'Revisar acerto'])->assertUnprocessable();
        $this->withToken($jwt)->postJson("$base/closeout/$id/reopen",['accept'=>true,'reason'=>'Revisar acerto externo'])->assertOk();
        $this->withToken($other)->postJson("$base/closeout/$id/reopen",['accept'=>true])->assertOk();
        $this->withToken($jwt)->getJson($base)->assertJsonPath('data.closeout.state','reversed')->assertJsonPath('data.closeout_history.data.0.id',$id);
        $this->withToken($other)->getJson($base)->assertJsonCount(1,'data.closeout_history.data.0.lines');
        $this->withToken($jwt)->postJson("/api/v1/repasse-cases/$case/finance/cash/$cashId/reverse",['reason'=>'Revisar acerto'])->assertOk();
    }

    public function test_friendship_requires_consent_and_does_not_grant_vehicle_access(): void
    {
        [$a, $jwtA] = $this->account();
        [$b, $jwtB] = $this->account();
        [$outsider, $jwtOutside] = $this->account();
        $case = $this->vehicle($jwtA);

        $this->getJson('/api/v1/connections')->assertUnauthorized();
        $found = $this->withToken($jwtA)->getJson('/api/v1/connections/search?email='.urlencode($b->email))
            ->assertOk()->assertJsonPath('data.id', $b->id);
        $this->assertSame($b->id, $found->json('data.id'));
        $this->withToken($jwtA)->postJson('/api/v1/connections', ['user_id' => $b->id])
            ->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->withToken($jwtA)->postJson('/api/v1/connections', ['email' => $b->email])
            ->assertCreated();
        $this->withToken($jwtB)->getJson('/api/v1/connections')
            ->assertJsonPath('data.0.incoming', true);
        $id = $this->withToken($jwtB)->getJson('/api/v1/connections')->json('data.0.id');
        $this->withToken($jwtA)->postJson("/api/v1/connections/$id/respond", ['accept' => true])
            ->assertUnprocessable();
        $this->withToken($jwtB)->postJson("/api/v1/connections/$id/respond", ['accept' => true])
            ->assertOk();
        $this->withToken($jwtB)->patchJson("/api/v1/connections/$id/favorite", [
            'favorite' => true,
        ])->assertOk();
        $this->withToken($jwtB)->getJson('/api/v1/connections')
            ->assertJsonPath('data.0.favorite', true);

        // Mesmo amigo de outro tenant NÃO pode usar as rotas tenant-scoped.
        $this->withToken($jwtB)->getJson("/api/v1/repasse-cases/$case")->assertNotFound();
        $this->withToken($jwtB)->getJson('/api/v1/connections/invitations')
            ->assertJsonCount(0, 'shared');

        $chat = $this->withToken($jwtA)->postJson('/api/v1/connections/chats/direct', [
            'connection_id' => $id,
        ])->assertOk()->json('data.id');
        $key = (string) Str::uuid();
        $this->withToken($jwtA)->postJson("/api/v1/connections/chats/$chat/messages", [
            'body' => 'Vamos avaliar o veículo?', 'request_key' => $key,
        ])->assertCreated()->assertJsonPath('data.created', true);
        $this->withToken($jwtA)->postJson("/api/v1/connections/chats/$chat/messages", [
            'body' => 'Vamos avaliar o veículo?', 'request_key' => $key,
        ])->assertOk()->assertJsonPath('data.created', false);
        $this->assertDatabaseCount('collab_messages', 1);
        $this->withToken($jwtB)->getJson("/api/v1/connections/chats/$chat/messages")
            ->assertJsonPath('data.0.body', 'Vamos avaliar o veículo?');
        $this->withToken($jwtOutside)->getJson("/api/v1/connections/chats/$chat/messages")
            ->assertNotFound();
        $this->withToken($jwtB)->deleteJson("/api/v1/connections/$id")->assertOk();
        $this->withToken($jwtA)->getJson("/api/v1/connections/chats/$chat/messages")
            ->assertNotFound();
        $this->assertNotSame($a->id, $outsider->id);
    }

    public function test_share_requires_explicit_history_and_write_decisions_and_grant_acceptance(): void
    {
        [$owner, $jwtOwner] = $this->account();
        [$partner, $jwtPartner] = $this->account();
        [$stranger, $jwtStranger] = $this->account();
        $case = $this->vehicle($jwtOwner);
        $old = DB::table('repasse_case_financial_entries')->insertGetId([
            'tenant_id' => $owner->tenant_id, 'repasse_case_id' => $case,
            'kind' => 'expense', 'status' => 'realized',
            'category' => 'Oficina', 'description' => 'Histórico anterior privado',
            'amount_cents' => 80000, 'effective_on' => '2026-11-01',
            'created_by' => $owner->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->withToken($jwtOwner)->postJson("/api/v1/vehicles/$case/collaboration/invite", [
            'email' => $partner->email, 'kind' => 'share', 'include_history' => false,
            'allow_write' => true,
        ])->assertUnprocessable()->assertJsonValidationErrors(['confirm_history', 'confirm_permissions']);

        $invitation = $this->invite($jwtOwner, $case, $partner->email, false, true);
        $this->withToken($jwtStranger)->postJson("/api/v1/connections/invitations/$invitation/respond", [
            'accept' => true,
        ])->assertNotFound();
        $this->withToken($jwtPartner)->getJson('/api/v1/connections/invitations')
            ->assertJsonPath('incoming.0.id', $invitation)
            ->assertJsonCount(0, 'shared');
        $accepted = $this->withToken($jwtPartner)->postJson(
            "/api/v1/connections/invitations/$invitation/respond", ['accept' => true]
        )->assertOk()->assertJsonPath('data.kind', 'share');
        $grant = $accepted->json('data.grant_id');
        $chat = $accepted->json('data.chat_id');

        $this->withToken($jwtStranger)->getJson("/api/v1/shared-vehicles/$grant")->assertNotFound();
        $this->withToken($jwtPartner)->getJson("/api/v1/shared-vehicles/$grant")
            ->assertOk()->assertJsonPath('data.can_edit', true)
            ->assertJsonPath('data.include_history', false)->assertJsonCount(0, 'data.entries');
        $this->withToken($jwtPartner)->postJson("/api/v1/shared-vehicles/$grant/finance", [
            'kind' => 'expense', 'status' => 'realized', 'category' => 'Lavagem',
            'description' => 'Lavagem paga pelo parceiro', 'amount_cents' => 4000,
            'effective_on' => '2026-11-20', 'paid_by_user_id' => $partner->id,
            'request_key' => (string) Str::uuid(),
        ])->assertCreated();

        $this->withToken($jwtPartner)->getJson("/api/v1/shared-vehicles/$grant")
            ->assertJsonCount(1, 'data.entries')
            ->assertJsonPath('data.entries.0.paid_by_user_id', $partner->id)
            ->assertJsonPath('data.entries.0.description', 'Lavagem paga pelo parceiro');
        $this->assertDatabaseHas('repasse_case_financial_entries', [
            'id' => $old, 'description' => 'Histórico anterior privado',
        ]);
        $this->withToken($jwtPartner)->getJson("/api/v1/connections/chats/$chat/messages")->assertOk();
        $this->withToken($jwtOwner)->deleteJson("/api/v1/vehicles/$case/collaboration/grants/$grant")
            ->assertOk();
        $this->withToken($jwtPartner)->getJson("/api/v1/shared-vehicles/$grant")
            ->assertNotFound();
        $this->withToken($jwtPartner)->getJson("/api/v1/connections/chats/$chat/messages")
            ->assertNotFound();
    }

    public function test_read_only_partner_cannot_edit_finance_or_read_prior_history(): void
    {
        [, $ownerJwt] = $this->account();
        [$partner, $partnerJwt] = $this->account();
        $vehicle = $this->vehicle($ownerJwt);
        $request = $this->invite($ownerJwt, $vehicle, $partner->email, false, false);
        $grant = $this->withToken($partnerJwt)->postJson("/api/v1/connections/invitations/$request/respond", [
            'accept' => true,
        ])->assertOk()->json('data.grant_id');
        $this->withToken($partnerJwt)->patchJson("/api/v1/shared-vehicles/$grant", [
            'title' => 'Não autorizado',
        ])->assertForbidden();
        $this->withToken($partnerJwt)->postJson("/api/v1/shared-vehicles/$grant/finance", [
            'kind' => 'expense',
        ])->assertForbidden();
        $this->withToken($partnerJwt)->getJson("/api/v1/repasse-cases/$vehicle")
            ->assertNotFound();
    }

    public function test_transfer_preflight_and_acceptance_recheck_economic_rights_and_destination_permission(): void
    {
        [$owner, $jwt] = $this->account();
        [$partner, $other] = $this->account();
        [$restricted, $restrictedJwt] = $this->account(null, false);
        $vehicle = $this->vehicle($jwt);
        $base = "/api/v1/vehicles/$vehicle/collaboration";
        $this->withToken($jwt)->getJson($base)->assertOk()->assertJsonPath('transfer_preflight.allowed', true);
        $invite = $this->invite($jwt, $vehicle, $restricted->email, true, true, 'transfer');
        $this->withToken($restrictedJwt)->postJson("/api/v1/connections/invitations/$invite/respond", ['accept' => true])->assertForbidden();
        $next = $this->invite($jwt, $vehicle, $partner->email, true, true, 'transfer');
        // A sale recorded after issuance must prevent the transfer from archiving a sold cycle.
        DB::table('repasse_cases')->where('id', $vehicle)->update(['sold_on' => now()->toDateString()]);
        $this->withToken($jwt)->getJson($base)->assertOk()->assertJsonPath('transfer_preflight.allowed', false)
            ->assertJsonPath('transfer_preflight.reasons.0', 'vehicle_not_active');
        $this->withToken($other)->postJson("/api/v1/connections/invitations/$next/respond", ['accept' => true])->assertUnprocessable();
        $this->assertDatabaseCount('vehicle_ownership_transfers', 0);
        $this->assertDatabaseHas('repasse_cases', ['id' => $vehicle, 'status' => 'draft']);
    }

    public function test_legacy_participation_blocks_transfer_without_destroying_investment(): void
    {
        [$owner, $jwt] = $this->account();
        [$partner, $other] = $this->account();
        $vehicle = $this->vehicle($jwt);
        $invite = $this->invite($jwt, $vehicle, $partner->email, true, true, 'transfer');
        $party = DB::table('parties')->insertGetId([
            'tenant_id' => $owner->tenant_id, 'type' => 'person', 'name' => 'Participante QA',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $participation = DB::table('repasse_case_partnerships')->insertGetId([
            'tenant_id' => $owner->tenant_id, 'repasse_case_id' => $vehicle, 'party_id' => $party,
            'amount_cents' => 120000, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->withToken($jwt)->getJson("/api/v1/vehicles/$vehicle/collaboration")->assertOk()
            ->assertJsonPath('transfer_preflight.allowed', false)->assertJsonPath('transfer_preflight.reasons.0', 'legacy_partnership');
        $this->withToken($other)->postJson("/api/v1/connections/invitations/$invite/respond", ['accept' => true])->assertUnprocessable();
        $this->assertDatabaseHas('repasse_case_partnerships', ['id' => $participation, 'amount_cents' => 120000]);
        $this->assertDatabaseCount('vehicle_ownership_transfers', 0);
    }

    public function test_revocation_cancels_existing_pending_invitation_but_allows_new_consent(): void
    {
        [$owner, $jwt] = $this->account();
        [$partner, $other] = $this->account();
        $vehicle = $this->vehicle($jwt);
        $invite = $this->invite($jwt, $vehicle, $partner->email, true, true);
        $grant = $this->withToken($other)->postJson("/api/v1/connections/invitations/$invite/respond", ['accept' => true])->assertOk()->json('data.grant_id');
        $pending = $this->invite($jwt, $vehicle, $partner->email, true, true);
        $this->withToken($jwt)->deleteJson("/api/v1/vehicles/$vehicle/collaboration/grants/$grant")->assertOk();
        $this->assertDatabaseHas('vehicle_collaboration_requests', ['id' => $pending, 'status' => 'revoked']);
        $this->withToken($other)->postJson("/api/v1/connections/invitations/$pending/respond", ['accept' => true])->assertUnprocessable();
        $this->getJson("/api/v1/shared-vehicles/$grant")->assertNotFound();
        $new = $this->invite($jwt, $vehicle, $partner->email, false, false);
        $this->withToken($other)->postJson("/api/v1/connections/invitations/$new/respond", ['accept' => true])->assertOk();
        $this->getJson("/api/v1/shared-vehicles/$grant")->assertOk()->assertJsonPath('data.can_edit', false);
    }

    public function test_transfer_preserves_original_audit_and_shares_history_only_if_authorized(): void
    {
        [$owner, $jwtOwner] = $this->account();
        [$partner, $jwtPartner] = $this->account();
        $source = $this->vehicle($jwtOwner);
        $request = $this->invite($jwtOwner, $source, $partner->email, true, true, 'transfer');
        $result = $this->withToken($jwtPartner)->postJson(
            "/api/v1/connections/invitations/$request/respond", ['accept' => true]
        )->assertOk()->assertJsonPath('data.kind', 'transfer');
        $dest = $result->json('data.vehicle_id');

        $this->assertNotSame($source, $dest);
        $this->assertDatabaseHas('repasse_cases', [
            'id' => $source, 'tenant_id' => $owner->tenant_id, 'status' => 'archived',
        ]);
        $this->assertDatabaseHas('repasse_cases', [
            'id' => $dest, 'tenant_id' => $partner->tenant_id, 'status' => 'draft',
        ]);
        $history = DB::table('vehicle_ownership_transfers')
            ->where('source_vehicle_id', $source)->first();
        $this->withToken($jwtPartner)->getJson("/api/v1/collaboration-transfers/$history->id/history")
            ->assertOk()->assertJsonPath('data.historical_purchase_amount_cents', 2000000);
        $this->withToken($jwtOwner)->getJson("/api/v1/collaboration-transfers/$history->id/history")
            ->assertNotFound();
        $this->withToken($jwtOwner)->patchJson("/api/v1/repasse-cases/$source", [
            'status' => 'draft',
        ])->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->assertDatabaseCount('vehicle_ownership_transfers', 1);
    }

    public function test_chat_idempotency_key_rejects_a_different_message(): void
    {
        [$owner, $jwtOwner] = $this->account();
        [$partner, $jwtPartner] = $this->account();
        $this->withToken($jwtOwner)->postJson('/api/v1/connections', [
            'email' => $partner->email,
        ])->assertCreated();
        $connection = $this->withToken($jwtPartner)->getJson('/api/v1/connections')
            ->assertOk()->json('data.0.id');
        $this->withToken($jwtPartner)->postJson(
            "/api/v1/connections/$connection/respond", ['accept' => true]
        )->assertOk();
        $chat = $this->withToken($jwtOwner)->postJson('/api/v1/connections/chats/direct', [
            'connection_id' => $connection,
        ])->assertOk()->json('data.id');
        $key = (string) Str::uuid();

        $this->withToken($jwtOwner)->postJson("/api/v1/connections/chats/$chat/messages", [
            'body' => 'Primeira mensagem', 'request_key' => $key,
        ])->assertCreated();
        $this->withToken($jwtOwner)->postJson("/api/v1/connections/chats/$chat/messages", [
            'body' => 'Mensagem diferente', 'request_key' => $key,
        ])->assertConflict();
        $this->assertDatabaseCount('collab_messages', 1);
        $this->withToken($jwtOwner)->postJson("/api/v1/connections/chats/$chat/messages", [
            'body' => 'Primeira mensagem', 'request_key' => $key,
        ])->assertOk()->assertJsonPath('data.created', false);
    }

    public function test_inactive_partner_cannot_be_attributed_as_actual_payer(): void
    {
        [$owner, $jwtOwner] = $this->account();
        [$partner, $jwtPartner] = $this->account();
        $vehicle = $this->vehicle($jwtOwner);
        $request = $this->invite($jwtOwner, $vehicle, $partner->email, false, true);
        $grant = $this->withToken($jwtPartner)->postJson(
            "/api/v1/connections/invitations/$request/respond", ['accept' => true]
        )->assertOk()->json('data.grant_id');
        DB::table('users')->where('id', $owner->id)->update(['is_active' => false]);

        $this->withToken($jwtPartner)->postJson("/api/v1/shared-vehicles/$grant/finance", [
            'kind' => 'expense', 'status' => 'realized', 'category' => 'Lanternagem',
            'description' => 'Serviço no carro', 'amount_cents' => 25000,
            'effective_on' => '2026-11-20', 'paid_by_user_id' => $owner->id,
            'request_key' => (string) Str::uuid(),
        ])->assertUnprocessable()->assertJsonValidationErrors('paid_by_user_id');

        $this->assertDatabaseCount('repasse_case_financial_entries', 0);
    }

    public function test_same_tenant_restricted_invite_is_revalidated_after_role_changes(): void
    {
        [$owner, $jwtOwner] = $this->account();
        [$partner, $jwtPartner] = $this->account((int) $owner->tenant_id, false);
        $vehicle = $this->vehicle($jwtOwner);
        $invitation = $this->invite($jwtOwner, $vehicle, $partner->email, false, false);

        $role = Role::query()->firstOrCreate([
            'tenant_id' => $owner->tenant_id, 'slug' => 'late_vehicle_operator',
        ], ['name' => 'Operador concedido depois do convite']);
        $grant = Permission::query()->firstOrCreate(['key' => 'cases.manage']);
        $role->permissions()->syncWithoutDetaching([$grant->id]);
        $partner->roles()->syncWithoutDetaching([$role->id]);

        $this->withToken($jwtPartner)->postJson(
            "/api/v1/connections/invitations/$invitation/respond", ['accept' => true]
        )->assertUnprocessable()->assertJsonValidationErrors('invitation');
        $this->assertDatabaseCount('vehicle_access_grants', 0);
        $this->assertDatabaseHas('vehicle_collaboration_requests', [
            'id' => $invitation, 'status' => 'pending',
        ]);
    }

    public function test_transfer_history_uses_cursors_instead_of_silently_truncating(): void
    {
        [$owner, $jwtOwner] = $this->account();
        [$partner, $jwtPartner] = $this->account();
        $vehicle = $this->vehicle($jwtOwner);
        for ($i = 1; $i <= 51; $i++) {
            DB::table('repasse_case_financial_entries')->insert([
                'tenant_id' => $owner->tenant_id, 'repasse_case_id' => $vehicle,
                'kind' => 'expense', 'status' => 'realized', 'category' => 'Oficina',
                'description' => "Despesa histórica $i", 'amount_cents' => $i * 100,
                'effective_on' => '2026-11-01', 'created_by' => $owner->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('repasse_case_evidence')->insert([
                'tenant_id' => $owner->tenant_id, 'repasse_case_id' => $vehicle,
                'original_name' => "documento-$i.pdf",
                'storage_path' => "test/collab/history-$vehicle-$i.pdf",
                'mime' => 'application/pdf', 'size_bytes' => 100,
                'sha256' => str_repeat('a', 64),
                'document_type' => 'outros', 'document_label' => 'Histórico',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $request = $this->invite($jwtOwner, $vehicle, $partner->email, true, true, 'transfer');
        $this->withToken($jwtPartner)->postJson(
            "/api/v1/connections/invitations/$request/respond", ['accept' => true]
        )->assertOk();
        $transfer = DB::table('vehicle_ownership_transfers')
            ->where('source_vehicle_id', $vehicle)->value('id');
        $url = "/api/v1/collaboration-transfers/$transfer/history";

        $first = $this->withToken($jwtPartner)->getJson($url)->assertOk()
            ->assertJsonCount(50, 'data.entries')->assertJsonCount(50, 'data.documents')
            ->assertJsonPath('data.entries_more', true)
            ->assertJsonPath('data.documents_more', true);
        $second = $this->withToken($jwtPartner)->getJson($url
            .'?before_entry='.$first->json('data.entries_cursor')
            .'&before_document='.$first->json('data.documents_cursor'))->assertOk()
            ->assertJsonCount(1, 'data.entries')->assertJsonCount(1, 'data.documents')
            ->assertJsonPath('data.entries_more', false)
            ->assertJsonPath('data.documents_more', false);
        $this->assertNotSame($first->json('data.entries.49.id'), $second->json('data.entries.0.id'));
    }
}
