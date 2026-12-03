<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\CollaborationAccess;
use App\Services\VehicleGrantScopes as Scopes;
use App\Support\TenantContext;
use App\Support\TenantDB;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class VehicleCollaborationController extends Controller
{
    public function __construct(private readonly CollaborationAccess $access) {}

    public function index(Request $request): JsonResponse
    {
        $actor = $this->access->actor($request);
        $incoming = DB::table('vehicle_collaboration_requests as r')
            ->join('repasse_cases as v', function ($j) {
                $j->on('v.id', '=', 'r.vehicle_id')->on('v.tenant_id', '=', 'r.owner_tenant_id');
            })
            ->join('tenants as origin', 'origin.id', '=', 'r.owner_tenant_id')->where('origin.is_active', true)
            ->where('v.status', 'draft')
            ->where('r.recipient_email',mb_strtolower($actor->email))
            ->where(function ($q) use ($actor) {
                $q->where('r.recipient_id', $actor->id)->orWhereNull('r.recipient_id');
            })
            ->whereNull('v.admin_deleted_at')
            ->where('r.status', 'pending')->where('r.expires_at', '>', now())
            ->select('r.id', 'r.kind', 'r.include_history', 'r.allow_write',
                'r.created_at', 'r.expires_at', 'v.title as vehicle_title', 'v.plate', 'r.scope_json')
            ->orderByDesc('r.id')->limit(50)->get();
        $shared = DB::table('vehicle_access_grants as g')
            ->join('repasse_cases as v', function ($j) {
                $j->on('v.id', '=', 'g.vehicle_id')->on('v.tenant_id', '=', 'g.owner_tenant_id');
            })
            ->join('tenants as owner_tenant', 'owner_tenant.id', '=', 'g.owner_tenant_id')->where('owner_tenant.is_active', true)
            ->where('g.recipient_id', $actor->id)->where('g.status', 'active')
            ->whereNull('g.revoked_at')
            ->where('v.status','draft')->whereNull('v.admin_deleted_at')
            ->select('g.id', 'g.vehicle_id', 'g.include_history', 'g.allow_write',
                'v.title', 'v.plate', 'v.brand', 'v.model', 'v.status','g.scope_json')
            ->selectSub(
                DB::table('repasse_case_evidence as photo')
                    ->select('photo.id')
                    ->whereColumn('photo.repasse_case_id', 'v.id')
                    ->whereColumn('photo.tenant_id', 'v.tenant_id')
                    ->whereNull('photo.archived_at')
                    ->where(fn($q)=>$q->whereNull('g.scope_json')->orWhere('g.include_history',true)->orWhereColumn('photo.id','>','g.document_floor_id'))
                    ->where('photo.mime', 'like', 'image/%')
                    ->where(function ($inner): void {
                        $inner->where('photo.document_type', 'foto_veiculo')->orWhereNull('photo.document_type');
                    })
                    ->orderByDesc('photo.is_cover')
                    ->orderByDesc('photo.document_type')
                    ->orderBy('photo.id')
                    ->limit(1),
                'image_document_id'
            )
            ->orderByDesc('g.id')->get();
        $transfers = DB::table('vehicle_ownership_transfers')
            ->where('recipient_id', $actor->id)->where('target_tenant_id', TenantContext::requireId())->where('include_history', true)
            ->orderByDesc('id')->get(['id', 'source_vehicle_id', 'target_vehicle_id', 'created_at']);

        $incoming=$incoming->map(fn($r)=>Scopes::present($r));
        $shared=$shared->map(function($r){if(!Scopes::allows($r,'documents_read'))$r->image_document_id=null;return Scopes::present($r);});
        return response()->json(['incoming' => $incoming, 'shared' => $shared, 'transfers' => $transfers])
            ->header('Cache-Control', 'no-store, private');
    }

    public function forVehicle(Request $request, int $vehicle): JsonResponse
    {
        $actor = $this->access->actor($request);
        $owned = $this->access->ownedVehicle($vehicle);
        abort_unless((int) $owned->created_by === (int) $actor->id, 403);
        $tenant = TenantContext::requireId();
        $grants = DB::table('vehicle_access_grants as g')
            ->join('users as u', 'u.id', '=', 'g.recipient_id')
            ->where('g.vehicle_id', $vehicle)->where('g.owner_tenant_id', $tenant)
            ->select('g.id', 'g.recipient_id', 'u.name', 'u.email', 'g.status',
                'g.include_history', 'g.allow_write', 'g.created_at','g.scope_json')->orderByDesc('g.id')->get();
        $outgoing = DB::table('vehicle_collaboration_requests')
            ->where('owner_tenant_id', $tenant)->where('vehicle_id', $vehicle)
            ->where('status', 'pending')->orderByDesc('id')->limit(30)
            ->get(['id', 'recipient_email', 'kind', 'include_history', 'allow_write', 'expires_at','scope_json']);

        return response()->json(['grants' => $grants->map(fn($r)=>Scopes::present($r)), 'outgoing' => $outgoing->map(fn($r)=>Scopes::present($r)),
            'transfer_preflight' => $this->transferPreflight($owned)])
            ->header('Cache-Control', 'no-store, private');
    }

    /** Advisory for the owner; the same source checks are repeated under lock at acceptance. */
    private function transferPreflight(object $vehicle): array
    {
        $tenant = (int) $vehicle->tenant_id;
        $id = (int) $vehicle->id;
        $reasons = [];
        if ($vehicle->status !== 'draft' || $vehicle->sold_on !== null || $vehicle->admin_deleted_at !== null) {
            $reasons[] = 'vehicle_not_active';
        }
        if (\App\Services\VehicleLookupService::normalizePlate($vehicle->plate) === null) {
            $reasons[] = 'plate_required';
        }
        if (DB::table('vehicle_society_agreements')->where('tenant_id', $tenant)->where('vehicle_id', $id)
            ->whereIn('state', ['pending', 'active'])->exists()) {
            $reasons[] = 'society_unresolved';
        }
        if (DB::table('repasse_case_partnerships')->where('tenant_id', $tenant)->where('repasse_case_id', $id)->exists()) {
            $reasons[] = 'legacy_partnership';
        }
        if (DB::table('repasse_settlements')->where('tenant_id', $tenant)->where('repasse_case_id', $id)
            ->where('status', '!=', 'cancelled')->exists()) {
            $reasons[] = 'settlement_unresolved';
        }
        if (DB::table('vehicle_ownership_transfers')->where('source_vehicle_id', $id)->exists()) {
            $reasons[] = 'already_transferred';
        }
        return ['allowed' => $reasons === [], 'reasons' => $reasons];
    }

    private function assertTransferable(object $vehicle): void
    {
        $preflight = $this->transferPreflight($vehicle);
        if (! $preflight['allowed']) {
            $messages = [
                'vehicle_not_active' => 'Somente fichas ativas e não vendidas podem ser transferidas.',
                'plate_required' => 'Regularize a placa antes de transferir a ficha.',
                'society_unresolved' => 'A transferência exige resolução explícita da sociedade.',
                'legacy_partnership' => 'A ficha possui participação societária legada. A transferência exige revisão dos direitos econômicos; não exclua registros para contornar o bloqueio.',
                'settlement_unresolved' => 'Existe repasse financeiro não cancelado. Resolva o repasse antes da transferência.',
                'already_transferred' => 'Veículo já transferido.',
            ];
            throw ValidationException::withMessages(['vehicle' => array_map(fn ($reason) => $messages[$reason], $preflight['reasons'])]);
        }
    }

    public function invite(Request $request, int $vehicle): JsonResponse
    {
        $actor = $this->access->actor($request);
        $data = $request->validate([
            'email' => ['required', 'email:rfc', 'max:255'],
            'kind' => ['required', Rule::in(['share', 'transfer'])],
            'include_history' => ['required', 'boolean'],
            'allow_write' => ['required', 'boolean'],
            'scopes' => ['sometimes','array','max:5'],
            'scopes.*' => ['string','distinct',Rule::in(Scopes::KEYS)],
            'confirm_history' => ['required', 'accepted'],
            'confirm_permissions' => ['required', 'accepted'],
        ]);
        $explicit=array_key_exists('scopes',$data);
        if($explicit){
            abort_unless($data['kind']==='share',422,'Transferência não usa escopos de compartilhamento.');
            $data['scopes']=Scopes::normalize($data['scopes']);
            $data['allow_write']=count($data['scopes'])===count(Scopes::KEYS);
        }
        $email = mb_strtolower(trim($data['email']));
        if ($email === mb_strtolower($actor->email)) {
            throw ValidationException::withMessages(['email' => 'Escolha outro usuário.']);
        }
        if ($data['kind'] === 'transfer' && ! $data['allow_write']) {
            throw ValidationException::withMessages(['allow_write' => 'A transferência concede a titularidade ao destinatário.']);
        }
        $recipient = DB::table('users')->whereRaw('LOWER(email) = ?', [$email])
            ->where('is_active', true)->first(['id', 'email', 'tenant_id']);
        if ($recipient && (int) $recipient->tenant_id === TenantContext::requireId()) {
            if ($data['kind'] === 'transfer' && ! $data['include_history']) {
                throw ValidationException::withMessages(['include_history' => 'Nesta empresa a transferência sem histórico não pode garantir isolamento por usuário.']);
            }
            if ($data['kind'] === 'share' &&
                (! $data['include_history'] || ! $data['allow_write'])) {
                $recipientUser = User::query()->find($recipient->id);
                if ($recipientUser && $recipientUser->hasPermission('cases.manage')) {
                    throw ValidationException::withMessages(['email' => 'Este usuário já possui acesso operacional a todos os veículos da empresa pelo papel atual. Para restringir histórico ou edição, ajuste primeiro as permissões do usuário.']);
                }
            }
        }
        $token = Str::random(64);
        $id = DB::transaction(function () use ($actor, $vehicle, $data, $email, $recipient, $token) {
            $owner = TenantDB::table('repasse_cases')->where('id', $vehicle)
                ->lockForUpdate()->firstOrFail();
            abort_unless((int)$owner->created_by===(int)$actor->id && $owner->admin_deleted_at===null,403);
            if ($owner->status !== 'draft') {
                throw ValidationException::withMessages(['vehicle' => 'Somente veículos ativos podem ser compartilhados.']);
            }
            if ($data['kind'] === 'transfer') {
                $this->assertTransferable($owner);
            }
            $pending = DB::table('vehicle_collaboration_requests')
                ->where('owner_tenant_id', TenantContext::requireId())->where('vehicle_id', $vehicle)
                ->where('recipient_email', $email)->where('status', 'pending')
                ->where('expires_at', '>', now())->exists();
            if ($pending) {
                throw ValidationException::withMessages(['email' => 'Já existe um convite pendente para este endereço.']);
            }

            return DB::table('vehicle_collaboration_requests')->insertGetId([
                'owner_tenant_id' => TenantContext::requireId(), 'vehicle_id' => $vehicle,
                'sender_id' => $actor->id, 'recipient_id' => $recipient?->id,
                'recipient_email' => $email, 'token_hash' => hash('sha256', $token),
                'kind' => $data['kind'], 'include_history' => $data['include_history'],
                'allow_write' => $data['allow_write'], 'scope_json'=>isset($data['scopes'])?json_encode($data['scopes'],JSON_THROW_ON_ERROR):null, 'status' => 'pending',
                'expires_at' => now()->addDays(7), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }, 3);
        if ($recipient) {
            $this->access->notify((int) $recipient->id, 'vehicle_invitation', [
                'request_id' => $id, 'kind' => $data['kind'],
            ]);
        }
        DB::table('repasse_case_events')->insert([
            'tenant_id' => TenantContext::requireId(), 'repasse_case_id' => $vehicle,
            'actor_user_id' => $actor->id, 'event_type' => 'collaboration_invited',
            'created_at' => now(),
        ]);
        $url = rtrim((string) config('app.frontend_url'), '/').'/conexoes/convite?token='.urlencode($token);
        // Email de convite funciona inclusive para parceiros não cadastrados.
        try {
            Mail::raw(
                'Você recebeu um convite de colaboração no Fluxo Repasse. '
                .'Entre na plataforma ou crie sua conta e acesse: '.$url
                .' . Convite válido por 7 dias. Permissões e histórico dependem do aceite.',
                fn ($message) => $message->to($email)->subject('Convite de veículo — Fluxo Repasse')
            );
            $sent = true;
        } catch (\Throwable $e) {
            report($e);
            $sent = false;
        }

        return response()->json(['data' => ['id' => $id, 'email_sent' => $sent],
            'message' => $sent ? 'Convite enviado.' : 'Convite registrado, mas o e-mail não pôde ser enviado.'], 201)
            ->header('Cache-Control', 'no-store, private');
    }

    public function decide(Request $request, int $invitation): JsonResponse
    {
        $actor = $this->access->actor($request);
        $data = $request->validate(['accept' => ['required', 'boolean'],'scope_digest'=>['sometimes','string','size:64']]);
        $out = DB::transaction(function () use ($actor, $invitation, $data) {
            // Serialize decisions with revocation, transfer and invitation issuance on the vehicle row.
            $candidate = DB::table('vehicle_collaboration_requests')->where('id', $invitation)->firstOrFail();
            DB::table('repasse_cases')->where('id', $candidate->vehicle_id)->where('tenant_id', $candidate->owner_tenant_id)
                ->lockForUpdate()->firstOrFail();
            $invite = DB::table('vehicle_collaboration_requests')
                ->where('id', $invitation)->lockForUpdate()->firstOrFail();
            abort_unless(mb_strtolower($invite->recipient_email) === mb_strtolower($actor->email)
                && ($invite->recipient_id === null || (int)$invite->recipient_id === (int)$actor->id),404);
            if ($invite->status !== 'pending' || $invite->expires_at <= now()) {
                throw ValidationException::withMessages(['invitation' => 'Convite expirado ou respondido.']);
            }
            if (! $data['accept']) {
                DB::table('vehicle_collaboration_requests')->where('id', $invite->id)->update([
                    'status' => 'declined', 'resolved_at' => now(), 'updated_at' => now(),
                ]);
                $this->access->notify($invite->sender_id, 'vehicle_declined', ['request_id' => $invite->id]);

                return ['status' => 'declined'];
            }
            $digest=Scopes::digest($invite);
            if($digest!==null && !hash_equals($digest,(string)($data['scope_digest']??'')))
                throw ValidationException::withMessages(['scope_digest'=>'Abra o convite na lista de Conexões e confirme as permissões detalhadas.']);
            $vehicle = DB::table('repasse_cases')->where('id', $invite->vehicle_id)
                ->where('tenant_id', $invite->owner_tenant_id)->whereNull('admin_deleted_at')
                ->lockForUpdate()->firstOrFail();
            abort_unless($actor->email_verified_at !== null,403,'Confirme seu e-mail.');
            $issuer = User::withoutGlobalScope('tenant')->whereKey($invite->sender_id)->first();
            abort_unless($issuer && (int)$vehicle->created_by===(int)$issuer->id && (int)$issuer->tenant_id===(int)$invite->owner_tenant_id && \App\Services\WorkspacePilot::allowsSession($issuer,(int)$invite->owner_tenant_id,null),403);
            // Check origin role directly: the recipient context cannot evaluate the issuer's role.
            abort_unless(DB::table('role_user as ru')->join('roles as r','r.id','=','ru.role_id')->join('permission_role as pr','pr.role_id','=','r.id')->join('permissions as p','p.id','=','pr.permission_id')->where('ru.user_id',$issuer->id)->where('r.tenant_id',$invite->owner_tenant_id)->where('p.key','cases.manage')->exists(),403);
            if ($vehicle->status !== 'draft') {
                throw ValidationException::withMessages(['vehicle' => 'O veículo não está mais disponível.']);
            }
            // A permissão do destinatário pode mudar nos sete dias do convite.
            // Revalidar no aceite para não oferecer leitura restrita fictícia a
            // alguém que já possui cases.manage irrestrito dentro do tenant.
            if ($invite->kind === 'share' &&
                (int) $invite->owner_tenant_id === (int) $actor->tenant_id &&
                (! $invite->include_history || ! $invite->allow_write) &&
                $actor->hasPermission('cases.manage')) {
                throw ValidationException::withMessages(['invitation' => 'Este usuário já possui acesso irrestrito aos veículos da empresa. Ajuste seu papel antes de aceitar compartilhamento limitado.']);
            }
            if ($invite->kind === 'transfer') {
                // A recipient needs operational authority in the destination; an invitation does not grant a role.
                abort_unless($actor->hasPermission('cases.manage'), 403, 'O destinatário precisa de acesso à gestão de veículos no espaço de destino.');
                $result = $this->completeTransfer($invite, $vehicle, $actor);
            } else {
                $result = $this->completeShare($invite, $vehicle, $actor);
            }
            DB::table('vehicle_collaboration_requests')->where('id', $invite->id)->update([
                'status' => 'accepted', 'recipient_id' => $actor->id,
                'resolved_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('repasse_case_events')->insert([
                'tenant_id' => $invite->owner_tenant_id, 'repasse_case_id' => $invite->vehicle_id,
                'actor_user_id' => $actor->id, 'event_type' => 'collaboration_accepted',
                'created_at' => now(),
            ]);
            $this->access->notify($invite->sender_id, 'vehicle_accepted', [
                'request_id' => $invite->id, 'kind' => $invite->kind,
            ]);

            return $result;
        }, 3);

        return response()->json(['data' => $out])->header('Cache-Control', 'no-store, private');
    }

    public function acceptByToken(Request $request): JsonResponse
    {
        $actor = $this->access->actor($request);
        $data = $request->validate([
            'token' => ['required', 'string', 'size:64'],
            'accept' => ['required', 'boolean'],
        ]);
        $invite = DB::table('vehicle_collaboration_requests')
            ->where('token_hash', hash('sha256', $data['token']))->first();
        abort_unless($invite && mb_strtolower($invite->recipient_email) === mb_strtolower($actor->email), 404);
        $request->merge(['accept' => $data['accept']]);

        return $this->decide($request, (int) $invite->id);
    }

    private function completeShare(object $invite, object $vehicle, object $actor): array
    {
        $entryFloor = (int) DB::table('repasse_case_financial_entries')
            ->where('tenant_id', $invite->owner_tenant_id)->where('repasse_case_id', $vehicle->id)->max('id');
        $docFloor = (int) DB::table('repasse_case_evidence')
            ->where('tenant_id', $invite->owner_tenant_id)->where('repasse_case_id', $vehicle->id)->max('id');
        $existing = DB::table('vehicle_access_grants')->where('vehicle_id', $vehicle->id)
            ->where('recipient_id', $actor->id)->lockForUpdate()->first();
        $payload = [
            'owner_tenant_id' => $invite->owner_tenant_id,
            'vehicle_id' => $vehicle->id, 'recipient_id' => $actor->id,
            'include_history' => $invite->include_history,
            'allow_write' => $invite->allow_write, 'scope_json'=>$invite->scope_json, 'entry_floor_id' => $entryFloor,
            'document_floor_id' => $docFloor, 'status' => 'active',
            'revoked_at' => null, 'updated_at' => now(),
        ];
        if ($existing) {
            DB::table('vehicle_access_grants')->where('id', $existing->id)->update($payload);
            $grant = $existing->id;
        } else {
            $grant = DB::table('vehicle_access_grants')->insertGetId([
                ...$payload, 'created_at' => now(),
            ]);
        }
        $ownerUser = (int) $vehicle->created_by ?: (int) $invite->sender_id;
        $chat = $this->access->vehicleGroup((int) $vehicle->id,
            (int) $invite->owner_tenant_id, $ownerUser, (int) $actor->id);

        return ['status' => 'accepted', 'kind' => 'share', 'grant_id' => $grant, 'chat_id' => $chat];
    }

    private function completeTransfer(object $invite, object $vehicle, object $actor): array
    {
        $this->assertTransferable($vehicle);
        $plate = \App\Services\VehicleLookupService::normalizePlate($vehicle->plate);
        // A new cycle retains no financial ledger, regardless of historical read consent.
        if (! $invite->include_history && (int) $invite->owner_tenant_id === (int) $actor->tenant_id) {
            throw ValidationException::withMessages(['include_history' => 'Transferência sem histórico entre usuários da mesma empresa exige isolamento individual ainda indisponível.']);
        }
        $tenantIds = array_unique([(int) $invite->owner_tenant_id, (int) $actor->tenant_id]);
        sort($tenantIds);
        foreach ($tenantIds as $tenantId) {
            abort_unless(DB::table('tenants')->where('id', $tenantId)->where('is_active', true)->lockForUpdate()->first(), 403);
        }
        DB::table('repasse_cases')->where('id', $vehicle->id)
            ->where('tenant_id', $invite->owner_tenant_id)
            ->update(['status' => 'archived', 'updated_at' => now()]);
        if (DB::table('repasse_cases')
            ->where('tenant_id', $actor->tenant_id)->where('status', 'draft')
            ->whereNull('sold_on')->whereNull('admin_deleted_at')
            ->where('plate', $plate)->exists()) {
            throw ValidationException::withMessages(['plate' => 'Já existe um veículo ativo com esta placa no destino.']);
        }
        $profile = [
            'tenant_id' => $actor->tenant_id, 'title' => $vehicle->title,
            'description' => $vehicle->description, 'status' => 'draft',
            'created_by' => $actor->id, 'updated_by' => $actor->id,
            'plate' => $plate, 'chassis' => $vehicle->chassis,
            'brand' => $vehicle->brand, 'model' => $vehicle->model,
            'model_year' => $vehicle->model_year, 'vehicle_type' => $vehicle->vehicle_type,
            'vehicle_version' => $vehicle->vehicle_version,
            'created_at' => now(), 'updated_at' => now(),
        ];
        \App\Services\CompanyPlan::checkTenant((int)$actor->tenant_id);
        $target = DB::table('repasse_cases')->insertGetId($profile);
        DB::table('vehicle_ownership_transfers')->insert([
            'request_id' => $invite->id, 'source_tenant_id' => $invite->owner_tenant_id,
            'source_vehicle_id' => $vehicle->id, 'target_tenant_id' => $actor->tenant_id,
            'target_vehicle_id' => $target, 'recipient_id' => $actor->id,
            'include_history' => $invite->include_history, 'created_at' => now(),
        ]);
        DB::table('vehicle_access_grants')->where('vehicle_id', $vehicle->id)
            ->where('owner_tenant_id', $invite->owner_tenant_id)->where('status', 'active')
            ->update(['status' => 'revoked', 'revoked_at' => now(), 'updated_at' => now()]);
        DB::table('collab_conversation_members')->whereIn('conversation_id',
            DB::table('collab_conversations')->where('vehicle_id', $vehicle->id)->select('id'))
            ->update(['removed_at' => now(), 'updated_at' => now()]);
        DB::table('vehicle_collaboration_requests')->where('vehicle_id', $vehicle->id)
            ->where('status', 'pending')->where('id', '<>', $invite->id)
            ->update(['status' => 'revoked', 'resolved_at' => now(), 'updated_at' => now()]);
        DB::table('repasse_case_events')->insert([
            ['tenant_id' => $invite->owner_tenant_id, 'repasse_case_id' => $vehicle->id,
                'actor_user_id' => $actor->id, 'event_type' => 'ownership_transferred', 'created_at' => now()],
            ['tenant_id' => $actor->tenant_id, 'repasse_case_id' => $target,
                'actor_user_id' => $actor->id, 'event_type' => 'ownership_received', 'created_at' => now()],
        ]);

        return ['status' => 'accepted', 'kind' => 'transfer', 'vehicle_id' => $target,
            'history_available' => (bool) $invite->include_history];
    }

    public function revoke(Request $request, int $vehicle, int $grantId): JsonResponse
    {
        $actor=$this->access->actor($request);
        abort_unless((int)$this->access->ownedVehicle($vehicle)->created_by===(int)$actor->id,403);
        DB::transaction(function () use ($vehicle, $grantId,$actor) {
            $owned = TenantDB::table('repasse_cases')->where('id',$vehicle)->lockForUpdate()->firstOrFail();
            abort_unless((int) $owned->created_by === (int) $actor->id && $owned->admin_deleted_at === null, 403);
            $grant = DB::table('vehicle_access_grants')->where('id', $grantId)
                ->where('owner_tenant_id', TenantContext::requireId())
                ->where('vehicle_id', $vehicle)->where('status', 'active')->lockForUpdate()->firstOrFail();
            DB::table('vehicle_access_grants')->where('id', $grant->id)->update([
                'status' => 'revoked', 'revoked_at' => now(), 'updated_at' => now(),
            ]);
            // Pending invitations issued before revocation must not silently restore access.
            $email = DB::table('users')->where('id', $grant->recipient_id)->value('email');
            DB::table('vehicle_collaboration_requests')->where('owner_tenant_id', $grant->owner_tenant_id)
                ->where('vehicle_id', $vehicle)->where('status', 'pending')
                ->where(function ($q) use ($grant, $email): void {
                    $q->where('recipient_id', $grant->recipient_id);
                    if ($email !== null) $q->orWhere(fn ($external) => $external->whereNull('recipient_id')->where('recipient_email', mb_strtolower($email)));
                })->update(['status' => 'revoked', 'resolved_at' => now(), 'updated_at' => now()]);
            $chat = DB::table('collab_conversations')->where('vehicle_id', $vehicle)->first();
            if ($chat) {
                DB::table('collab_conversations')->where('id',$chat->id)->lockForUpdate()->firstOrFail();
                DB::table('collab_conversation_members')
                    ->where('conversation_id', $chat->id)->where('user_id', $grant->recipient_id)
                    ->update(['removed_at' => now(), 'updated_at' => now()]);
            }
            DB::table('repasse_case_events')->insert([
                'tenant_id' => $grant->owner_tenant_id, 'repasse_case_id' => $vehicle,
                'actor_user_id' => $actor->id, 'event_type' => 'collaboration_revoked',
                'created_at' => now(),
            ]);
            $this->access->notify((int) $grant->recipient_id, 'vehicle_revoked', ['vehicle_id' => $vehicle]);
        }, 3);

        return response()->json(['message' => 'Acesso revogado e conversa encerrada para o participante.']);
    }

    public function resend(Request $request, int $vehicle, int $id): JsonResponse
    {
        $actor=$this->access->actor($request);
        abort_unless((int)$this->access->ownedVehicle($vehicle)->created_by===(int)$actor->id,403);
        $token = Str::random(64);
        $invite = DB::transaction(function () use ($id, $vehicle, $token, $actor) {
            $owned = TenantDB::table('repasse_cases')->where('id', $vehicle)->lockForUpdate()->firstOrFail();
            abort_unless((int) $owned->created_by === (int) $actor->id && $owned->admin_deleted_at === null && $owned->status === 'draft', 403);
            $row = DB::table('vehicle_collaboration_requests')->where('id', $id)
                ->where('owner_tenant_id', TenantContext::requireId())
                ->where('vehicle_id', $vehicle)->where('status', 'pending')
                ->lockForUpdate()->firstOrFail();
            if ($row->kind === 'transfer') $this->assertTransferable($owned);
            DB::table('vehicle_collaboration_requests')->where('id', $row->id)->update([
                'token_hash' => hash('sha256', $token),
                'expires_at' => now()->addDays(7), 'updated_at' => now(),
            ]);

            return $row;
        });
        $url = rtrim((string) config('app.frontend_url'), '/').'/conexoes/convite?token='.urlencode($token);
        try {
            Mail::raw(
                'Você recebeu um convite de colaboração no Fluxo Repasse. '
                .'Faça login ou crie sua conta e acesse: '.$url.' . Convite válido por 7 dias.',
                fn ($message) => $message->to($invite->recipient_email)
                    ->subject('Convite de veículo — Fluxo Repasse')
            );
            $sent = true;
        } catch (\Throwable $e) {
            report($e);
            $sent = false;
        }

        return response()->json(['email_sent' => $sent,
            'message' => $sent ? 'Convite reenviado.' : 'O convite foi renovado, mas o e-mail falhou.'])
            ->header('Cache-Control', 'no-store, private');
    }

    public function cancelInvitation(Request $request, int $vehicle, int $id): JsonResponse
    {
        $actor=$this->access->actor($request);
        abort_unless((int)$this->access->ownedVehicle($vehicle)->created_by===(int)$actor->id,403);
        $updated = DB::table('vehicle_collaboration_requests')->where('id', $id)
            ->where('owner_tenant_id', TenantContext::requireId())
            ->where('vehicle_id', $vehicle)->where('status', 'pending')
            ->update(['status' => 'revoked', 'resolved_at' => now(), 'updated_at' => now()]);
        abort_unless($updated, 404);

        return response()->json(['message' => 'Convite cancelado.']);
    }
}
