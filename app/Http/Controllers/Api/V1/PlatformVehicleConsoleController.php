<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\MediaStorage;
use App\Services\PlatformVehicleAccess as Access;
use App\Services\PlatformClientDirectory;
use App\Services\PlatformScopes;
use App\Services\VehicleSociety;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class PlatformVehicleConsoleController extends Controller
{
    private function reply(mixed $data): JsonResponse
    {
        return response()->json($data)->header('Cache-Control', 'no-store, private');
    }

    private function filters(Request $r, array $rules = []): array
    {
        return $r->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:10000'], 'per_page' => ['sometimes', 'integer', 'min:10', 'max:100'], 'search' => ['sometimes', 'nullable', 'string', 'max:120'], ...$rules]);
    }

    public function overview(int $vehicle): JsonResponse
    {
        $row = DB::table('repasse_cases as v')->join('tenants as t', 't.id', '=', 'v.tenant_id')->leftJoin('users as u', 'u.id', '=', 'v.created_by')
            ->where('v.id', $vehicle)->firstOrFail(['v.id', 'v.tenant_id', 't.name as company_name', 'v.created_by', 'u.name as owner_name', 'v.title', 'v.plate', 'v.brand', 'v.model', 'v.model_year', 'v.vehicle_type', 'v.vehicle_version', 'v.status', 'v.operational_status', 'v.sold_on', 'v.admin_deleted_at', 'v.admin_deletion_reason', 'v.created_at', 'v.updated_at']);
        return $this->reply(['data' => $row]);
    }

    public function grant(Request $r, int $vehicle): JsonResponse
    {
        $v = Access::confirmation($r);
        return $this->reply(['data' => Access::grant($r, $vehicle, $v['reason'])]);
    }

    public function revoke(Request $r, int $vehicle): JsonResponse
    {
        Access::revoke($r, $vehicle);
        return $this->reply(['data' => ['revoked' => true]]);
    }

    public function privateOverview(Request $r, int $vehicle): JsonResponse
    {
        $v = Access::authorize($r, $vehicle, 'private_vehicle_viewed');
        $profile = Access::query($v, 'repasse_cases', 'id')->firstOrFail(['description', 'chassis', 'purchase_location', 'seller_name', 'buyer_name', 'purchased_on', 'delivered_on', 'sold_on', 'purchase_amount_cents', 'sale_amount_cents', 'odometer_at_purchase_km', 'fuel_type', 'purpose', 'fipe_code', 'fipe_reference_month', 'fipe_price_cents', 'fipe_queried_at']);
        $amounts = Access::query($v, 'repasse_case_financial_entries')->whereNull('voided_at')->selectRaw('kind, status, SUM(amount_cents) as total')->groupBy('kind', 'status')->get();
        $totals = ['expense_realized_cents' => 0, 'expense_planned_cents' => 0, 'income_realized_cents' => 0, 'income_planned_cents' => 0];
        foreach ($amounts as $amount) {
            $key = $amount->kind.'_'.$amount->status.'_cents';
            if (array_key_exists($key, $totals)) $totals[$key] = (int) $amount->total;
        }
        $purchase = $profile->purchase_amount_cents;
        $sale = $profile->sale_amount_cents;
        $totals['current_cost_cents'] = $purchase === null ? null : (int) $purchase + $totals['expense_realized_cents'];
        $totals['sale_result_cents'] = $profile->sold_on === null || $purchase === null || $sale === null ? null : (int) $sale + $totals['income_realized_cents'] - $totals['current_cost_cents'];
        $cash = Access::query($v, 'vehicle_cash_movements')->whereNull('reversed_at')->selectRaw('kind, SUM(amount_cents) as total')->groupBy('kind')->pluck('total', 'kind');
        return $this->reply(['data' => ['profile' => $profile, 'finance' => $totals, 'cash_by_kind' => $cash]]);
    }

    public function entries(Request $r, int $vehicle): JsonResponse
    {
        $v = Access::authorize($r, $vehicle, 'financial_entries_viewed');
        $f = $this->filters($r, ['kind' => ['sometimes', 'in:income,expense'], 'status' => ['sometimes', 'in:planned,realized,voided']]);
        $q = Access::query($v, 'repasse_case_financial_entries');
        if (isset($f['kind'])) $q->where('kind', $f['kind']);
        if (($f['status'] ?? null) === 'voided') $q->whereNotNull('voided_at');
        elseif (isset($f['status'])) $q->whereNull('voided_at')->where('status', $f['status']);
        PlatformClientDirectory::search($q, trim($f['search'] ?? ''), ['description', 'category']);
        $page = $q->orderByDesc('id')->paginate($f['per_page'] ?? 25, ['id', 'kind', 'status', 'category', 'description', 'amount_cents', 'effective_on', 'voided_at', 'void_reason', 'replaces_entry_id', 'created_at']);
        $documents = Access::query($v, 'repasse_case_financial_documents')->whereIn('entry_id', $page->getCollection()->pluck('id'))->selectRaw('entry_id, COUNT(*) as total')->groupBy('entry_id')->pluck('total', 'entry_id');
        $page->through(function ($entry) use ($documents) { $entry->documents_count = (int) ($documents[$entry->id] ?? 0); return $entry; });
        return $this->reply($page);
    }

    public function entryDocuments(Request $r, int $vehicle, int $entry): JsonResponse
    {
        $v = Access::authorize($r, $vehicle, 'entry_documents_viewed');
        Access::query($v, 'repasse_case_financial_entries')->where('id', $entry)->firstOrFail(['id']);
        $f = $this->filters($r);
        $q = DB::table('repasse_case_financial_documents as l')->join('repasse_case_evidence as e', function ($join): void {
            $join->on('e.id', '=', 'l.evidence_id')->on('e.tenant_id', '=', 'l.tenant_id')->on('e.repasse_case_id', '=', 'l.repasse_case_id');
        })->where('l.tenant_id', $v->tenant_id)->where('l.repasse_case_id', $vehicle)->where('l.entry_id', $entry);
        return $this->reply($q->orderByDesc('l.id')->paginate($f['per_page'] ?? 25, ['e.id', 'e.original_name', 'e.mime', 'e.size_bytes', 'e.archived_at', 'l.created_at as linked_at']));
    }

    public function cash(Request $r, int $vehicle): JsonResponse
    {
        $v = Access::authorize($r, $vehicle, 'cash_viewed');
        $f = $this->filters($r);
        return $this->reply(Access::query($v, 'vehicle_cash_movements')->orderByDesc('id')->paginate($f['per_page'] ?? 25, ['id', 'source', 'entry_id', 'kind', 'amount_cents', 'effective_on', 'reversed_at', 'reverse_reason', 'created_at']));
    }

    public function evidence(Request $r, int $vehicle): JsonResponse
    {
        $v = Access::authorize($r, $vehicle, 'evidence_list_viewed');
        $f = $this->filters($r, ['status' => ['sometimes', 'in:active,archived'], 'type' => ['sometimes', 'in:photo,document']]);
        $q = Access::query($v, 'repasse_case_evidence');
        ($f['status'] ?? 'active') === 'archived' ? $q->whereNotNull('archived_at') : $q->whereNull('archived_at');
        if (($f['type'] ?? null) === 'photo') $q->where(fn ($b) => $b->whereNull('document_type')->orWhere('document_type', 'foto_veiculo'))->where('mime', 'like', 'image/%');
        elseif (($f['type'] ?? null) === 'document') $q->where(fn ($b) => $b->where('mime', 'not like', 'image/%')->orWhere(fn ($type) => $type->whereNotNull('document_type')->where('document_type', '!=', 'foto_veiculo')));
        PlatformClientDirectory::search($q, trim($f['search'] ?? ''), ['original_name', 'document_label']);
        return $this->reply($q->orderByDesc('is_cover')->orderByDesc('id')->paginate($f['per_page'] ?? 25, ['id', 'original_name', 'mime', 'size_bytes', 'document_type', 'document_label', 'is_cover', 'archived_at', 'created_at']));
    }

    public function download(Request $r, int $vehicle, int $evidence): StreamedResponse
    {
        $v = Access::authorize($r, $vehicle, 'evidence_downloaded');
        $row = Access::query($v, 'repasse_case_evidence')->where('id', $evidence)->firstOrFail(['id', 'storage_path', 'mime']);
        $media = app(MediaStorage::class);
        abort_unless($media->exists($row->storage_path), 404);
        $types = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'application/pdf' => 'pdf'];
        $ext = $types[$row->mime] ?? 'bin';
        return $media->download($row->storage_path, 'evidencia-'.$row->id.'.'.$ext, ['Content-Type' => isset($types[$row->mime]) ? $row->mime : 'application/octet-stream', 'Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function societies(Request $r, int $vehicle): JsonResponse
    {
        $v = Access::authorize($r, $vehicle, 'societies_viewed');
        $f = $this->filters($r);
        $p = Access::query($v, 'vehicle_society_agreements', 'vehicle_id')->orderByDesc('version')->paginate($f['per_page'] ?? 25, ['id', 'version', 'state', 'mode', 'created_at']);
        $members = DB::table('vehicle_society_members as m')->join('users as u', 'u.id', '=', 'm.user_id')->where('m.tenant_id', $v->tenant_id)->whereIn('m.agreement_id', $p->getCollection()->pluck('id'))
            ->get(['m.agreement_id', 'm.user_id', 'u.name', 'm.share_bps', 'm.agreed_capital_cents', 'm.decision'])->groupBy('agreement_id');
        $p->through(function ($a) use ($members) { $a->members = $members->get($a->id, collect())->values(); return $a; });
        return $this->reply($p);
    }

    public function movements(Request $r, int $vehicle): JsonResponse
    {
        $v = Access::authorize($r, $vehicle, 'society_movements_viewed');
        $f = $this->filters($r);
        return $this->reply(Access::query($v, 'vehicle_society_movements', 'vehicle_id')->orderByDesc('id')->paginate($f['per_page'] ?? 25, ['id', 'agreement_id', 'member_id', 'kind', 'amount_cents', 'effective_on', 'state', 'reason', 'reversed_at']));
    }

    public function tasks(Request $r, int $vehicle): JsonResponse
    {
        $v = Access::authorize($r, $vehicle, 'tasks_viewed');
        $f = $this->filters($r, ['status' => ['sometimes', 'in:pending,doing,done,cancelled']]);
        $q = Access::query($v, 'repasse_case_tasks');
        if (isset($f['status'])) $q->where('status', $f['status']);
        PlatformClientDirectory::search($q, trim($f['search'] ?? ''), ['title']);
        return $this->reply($q->orderBy('due_on')->orderByDesc('id')->paginate($f['per_page'] ?? 25, ['id', 'title', 'details', 'status', 'priority', 'due_on', 'assigned_to', 'completed_at']));
    }

    public function history(Request $r, int $vehicle): JsonResponse
    {
        $v = Access::vehicle($vehicle);
        $f = $this->filters($r);
        return $this->reply(Access::query($v, 'repasse_case_events')->orderByDesc('id')->paginate($f['per_page'] ?? 25, ['id', 'event_type', 'actor_user_id', 'created_at']));
    }

    public function audit(Request $r, int $vehicle): JsonResponse
    {
        Access::authorize($r, $vehicle, 'vehicle_audit_viewed');
        $f = $this->filters($r);
        $p = DB::table('platform_client_audits as a')->leftJoin('users as u', 'u.id', '=', 'a.actor_id')->where('a.resource', 'vehicle')->where('a.resource_id', $vehicle)->orderByDesc('a.id')->paginate($f['per_page'] ?? 25, ['a.id', 'a.action', 'a.reason', 'a.before_json', 'a.after_json', 'a.created_at', 'u.name as actor_name']);
        $p->through(function ($a) { $a->before = json_decode($a->before_json, true); $a->after = json_decode($a->after_json, true); unset($a->before_json, $a->after_json); return $a; });
        return $this->reply($p);
    }

    private function write(Request $r, int $vehicle, array $rules): array
    {
        abort_unless(in_array('vehicles.private.read', PlatformScopes::keys((int) $r->user('api')->id), true), 403);
        $data = Access::confirmation($r, $rules);
        return [Access::authorize($r, $vehicle, 'vehicle_intervention_requested'), $data];
    }

    public function update(Request $r, int $vehicle): JsonResponse
    {
        [$v, $d] = $this->write($r, $vehicle, ['title' => ['required', 'string', 'min:2', 'max:180'], 'description' => ['present', 'nullable', 'string', 'max:3000'], 'expected_updated_at' => ['required', 'string', 'max:40']]);
        abort_if(mb_strlen(trim($d['title'])) < 2, 422, 'Título inválido.');
        DB::transaction(function () use ($r, $v, $d): void {
            $current = Access::lockedEditable($v);
            abort_unless((string) $current->updated_at === $d['expected_updated_at'], 409, 'Ficha alterada. Atualize antes de salvar.');
            $before = ['title' => $current->title, 'description_changed' => false];
            $after = ['title' => trim($d['title']), 'description_changed' => $current->description !== $d['description']];
            Access::query($v, 'repasse_cases', 'id')->update(['title' => $after['title'], 'description' => $d['description'], 'updated_by' => $r->user('api')->id, 'updated_at' => now()]);
            Access::audit($r, $v->id, 'vehicle_profile_corrected', $d['reason'], $before, $after);
            Access::event($r, $v, 'admin_vehicle_profile_corrected', ['reason' => trim($d['reason'])]);
        }, 3);
        return $this->reply(['data' => ['id' => $vehicle]]);
    }

    public function voidEntry(Request $r, int $vehicle, int $entry): JsonResponse
    {
        [$v, $d] = $this->write($r, $vehicle, []);
        DB::transaction(function () use ($r, $v, $d, $entry): void {
            Access::lockedEditable($v);
            $row = Access::query($v, 'repasse_case_financial_entries')->where('id', $entry)->lockForUpdate()->firstOrFail();
            abort_if($row->voided_at !== null, 409, 'Lançamento já cancelado.');
            abort_if(Access::query($v, 'vehicle_cash_movements')->where('source', 'entry')->where('entry_id', $entry)->whereNull('reversed_at')->exists(), 409, 'Estorne as baixas financeiras primeiro.');
            VehicleSociety::assertNoReimbursement((int) $v->tenant_id, (int) $v->id, $entry);
            abort_if(Access::query($v, 'repasse_case_fuel_records')->where('financial_entry_id', $entry)->exists(), 409, 'Utilize o fluxo específico de correção de abastecimento.');
            Access::query($v, 'repasse_case_financial_entries')->where('id', $entry)->update(['voided_at' => now(), 'voided_by' => $r->user('api')->id, 'void_reason' => trim($d['reason']), 'updated_at' => now()]);
            DB::table('repasse_case_financial_events')->insert(['tenant_id' => $v->tenant_id, 'repasse_case_id' => $v->id, 'entry_id' => $entry, 'actor_user_id' => $r->user('api')->id, 'event_type' => 'voided', 'details' => json_encode(['reason' => trim($d['reason'])], JSON_THROW_ON_ERROR), 'created_at' => now()]);
            Access::audit($r, $v->id, 'financial_entry_voided', $d['reason'], ['entry_id' => $entry, 'voided' => false], ['entry_id' => $entry, 'voided' => true]);
            Access::event($r, $v, 'vehicle_entry_voided', ['reason' => trim($d['reason'])]);
        }, 3);
        return $this->reply(['data' => ['id' => $entry]]);
    }

    public function replaceEntry(Request $r, int $vehicle, int $entry): JsonResponse
    {
        [$v, $d] = $this->write($r, $vehicle, [
            'description' => ['required', 'string', 'min:2', 'max:255'],
            'amount_cents' => ['required', 'integer', 'min:1', 'max:999999999999'],
            'effective_on' => ['required', 'date_format:Y-m-d'],
        ]);
        abort_if(mb_strlen(trim($d['description'])) < 2, 422, 'Descrição inválida.');
        $id = DB::transaction(function () use ($r, $v, $d, $entry): int {
            Access::lockedEditable($v);
            $old = Access::query($v, 'repasse_case_financial_entries')->where('id', $entry)->lockForUpdate()->firstOrFail();
            abort_if($old->voided_at !== null, 409, 'Lançamento já cancelado ou substituído.');
            abort_unless(in_array($old->kind, ['income', 'expense'], true) && in_array($old->status, ['planned', 'realized'], true), 409, 'Tipo de lançamento não elegível.');
            abort_if(Access::query($v, 'vehicle_cash_movements')->where('entry_id', $entry)->exists()
                || Access::query($v, 'repasse_case_fuel_records')->where('financial_entry_id', $entry)->exists()
                || Access::query($v, 'vehicle_society_movements', 'vehicle_id')->where('entry_id', $entry)->exists(), 409, 'Lançamento vinculado a caixa, abastecimento ou sociedade; use o fluxo específico de correção.');
            if ($old->category_id !== null) {
                abort_unless(DB::table('repasse_financial_categories')->where('tenant_id', $v->tenant_id)->where('id', $old->category_id)->where('kind', $old->kind)->where('is_active', true)->exists(), 409, 'Categoria original não está disponível.');
            }
            // Preserve category, nature, competence status and payer. Do not infer new financial relationships.
            $vehicle = (int) $v->id;
            $id = DB::table('repasse_case_financial_entries')->insertGetId([
                'tenant_id' => $v->tenant_id, 'repasse_case_id' => (int) $v->id,
                'kind' => $old->kind, 'status' => $old->status, 'category' => $old->category, 'category_id' => $old->category_id,
                'description' => trim($d['description']), 'amount_cents' => (int) $d['amount_cents'], 'effective_on' => $d['effective_on'],
                'paid_by_user_id' => $old->paid_by_user_id, 'replaces_entry_id' => $entry, 'created_by' => $r->user('api')->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            Access::query($v, 'repasse_case_financial_entries')->where('id', $entry)->update(['voided_at' => now(), 'voided_by' => $r->user('api')->id, 'void_reason' => trim($d['reason']), 'updated_at' => now()]);
            foreach ([[$entry, 'replaced', ['replacement_entry_id' => $id]], [$id, 'created_from_replacement', ['replaces_entry_id' => $entry]]] as [$subject, $event, $details]) {
                DB::table('repasse_case_financial_events')->insert(['tenant_id' => $v->tenant_id, 'repasse_case_id' => $vehicle, 'entry_id' => $subject, 'actor_user_id' => $r->user('api')->id, 'event_type' => $event, 'details' => json_encode([...$details, 'reason' => trim($d['reason'])], JSON_THROW_ON_ERROR), 'created_at' => now()]);
            }
            Access::audit($r, $vehicle, 'financial_entry_replaced', $d['reason'], ['entry_id' => $entry, 'amount_cents' => (int) $old->amount_cents], ['entry_id' => $id, 'amount_cents' => (int) $d['amount_cents']]);
            Access::event($r, $v, 'vehicle_entry_replaced', ['reason' => trim($d['reason'])]);
            return $id;
        }, 3);
        return $this->reply(['data' => ['id' => $id, 'replaces_entry_id' => $entry]]);
    }

    public function checklist(Request $r, int $vehicle): JsonResponse
    {
        $v = Access::authorize($r, $vehicle, 'checklist_viewed');
        $f = $this->filters($r);
        return $this->reply(Access::query($v, 'repasse_case_checklist')->orderByDesc('id')->paginate($f['per_page'] ?? 25, ['id', 'label', 'checked_at', 'checked_by', 'created_at']));
    }

    public function notes(Request $r, int $vehicle): JsonResponse
    {
        $v = Access::authorize($r, $vehicle, 'notes_viewed');
        $f = $this->filters($r);
        return $this->reply(Access::query($v, 'repasse_case_notes')->orderByDesc('id')->paginate($f['per_page'] ?? 25, ['id', 'body', 'author_id', 'created_at']));
    }

    public function fuel(Request $r, int $vehicle): JsonResponse
    {
        $v = Access::authorize($r, $vehicle, 'fuel_viewed');
        $f = $this->filters($r);
        return $this->reply(Access::query($v, 'repasse_case_fuel_records')->orderByDesc('id')->paginate($f['per_page'] ?? 25, ['id', 'financial_entry_id', 'odometer_km', 'volume_ml', 'full_tank', 'created_at']));
    }

    public function transfers(Request $r, int $vehicle): JsonResponse
    {
        $v = Access::authorize($r, $vehicle, 'external_transfers_viewed');
        $f = $this->filters($r);
        return $this->reply(Access::query($v, 'repasse_external_transfer_reports')->orderByDesc('id')->paginate($f['per_page'] ?? 25, ['id', 'amount_cents', 'transferred_on', 'reported_at', 'voided_at', 'void_reason']));
    }

    public function archiveEvidence(Request $r, int $vehicle, int $evidence): JsonResponse
    {
        [$v, $d] = $this->write($r, $vehicle, []);
        DB::transaction(function () use ($r, $v, $d, $evidence): void {
            Access::lockedEditable($v);
            $row = Access::query($v, 'repasse_case_evidence')->where('id', $evidence)->lockForUpdate()->firstOrFail();
            abort_if($row->archived_at !== null, 409, 'Evidência já arquivada.');
            // Only unlinked vehicle photos: retain financial/legal evidence and public listing media.
            abort_unless($row->document_type === 'foto_veiculo' && str_starts_with($row->mime, 'image/'), 409, 'Somente fotos de veículo elegíveis podem ser arquivadas.');
            foreach (['repasse_case_financial_documents', 'repasse_commercial_term_evidence', 'repasse_case_task_documents', 'marketplace_listing_media'] as $links) {
                // Evidence IDs are globally unique. Even inconsistent foreign links must block archive.
                abort_if(DB::table($links)->where('evidence_id', $evidence)->exists(), 409, 'Foto vinculada a outro registro.');
            }
            Access::query($v, 'repasse_case_evidence')->where('id', $evidence)->update(['archived_at' => now(), 'is_cover' => false, 'updated_at' => now()]);
            Access::audit($r, $v->id, 'vehicle_photo_archived', $d['reason'], ['evidence_id' => $evidence, 'archived' => false], ['evidence_id' => $evidence, 'archived' => true]);
            Access::event($r, $v, 'evidence_archived', ['reason' => trim($d['reason'])]);
        }, 3);
        return $this->reply(['data' => ['id' => $evidence]]);
    }
}
