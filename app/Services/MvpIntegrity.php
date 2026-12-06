<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Count-only integrity diagnostics. No identifiers, credentials, mutation or certification. */
final class MvpIntegrity
{
    private function caseMismatch(string $table): int
    {
        return DB::table($table.' as x')->leftJoin('repasse_cases as c','c.id','=','x.repasse_case_id')
            ->where(fn($q)=>$q->whereNull('c.id')->orWhereColumn('x.tenant_id','!=','c.tenant_id'))->count();
    }

    public function inspect(): array
    {
        $badSets=DB::table('repasse_case_checklist as i')->join('repasse_case_checklist_sets as s','s.id','=','i.checklist_set_id')
            ->where(fn($q)=>$q->whereColumn('i.tenant_id','!=','s.tenant_id')->orWhereColumn('i.repasse_case_id','!=','s.repasse_case_id'))->count();
        $draftProgress=DB::table('repasse_case_checklist as i')->join('repasse_case_checklist_sets as s','s.id','=','i.checklist_set_id')
            ->where('s.status','draft')->whereNotNull('i.checked_at')->count();
        $agenda=DB::table('repasse_case_tasks')->where(fn($q)=>$q
            ->where(fn($a)=>$a->where('kind','appointment')->where(fn($b)=>$b->whereNull('due_on')->orWhereNull('start_time')))
            ->orWhere(fn($a)=>$a->whereNotNull('end_time')->where(fn($b)=>$b->whereNull('start_time')->orWhereColumn('end_time','<=','start_time'))))->count();
        $overlap=DB::table('saas_subscriptions')->where('environment','production')->where('paid_until','>',now())
            ->select('tenant_id')->groupBy('tenant_id')->havingRaw('COUNT(*) > 1');
        $badSocieties=DB::table('vehicle_society_agreements as a')->leftJoin('vehicle_society_members as m',function($j){
            $j->on('a.id','=','m.agreement_id')->on('a.tenant_id','=','m.tenant_id');
        })->whereIn('a.state',['pending','active'])->groupBy('a.id')->select('a.id')
            ->havingRaw('COALESCE(SUM(m.share_bps),0) <> 10000 OR COUNT(m.id) < 2');
        $badCharges=DB::table('saas_charges as c')->join('saas_subscriptions as s','s.id','=','c.subscription_id')
            ->where(fn($q)=>$q->whereColumn('c.tenant_id','!=','s.tenant_id')->orWhereColumn('c.environment','!=','s.environment'))->count();
        $checks=[
            'party_link_tenant_mismatch'=>DB::table('party_links as l')->leftJoin('parties as p','p.id','=','l.party_id')->leftJoin('parties as r','r.id','=','l.related_party_id')->where(fn($q)=>$q->whereNull('p.id')->orWhereNull('r.id')->orWhereColumn('l.tenant_id','!=','p.tenant_id')->orWhereColumn('l.tenant_id','!=','r.tenant_id'))->count(),
            'case_party_tenant_mismatch'=>DB::table('repasse_case_parties as l')->leftJoin('repasse_cases as c','c.id','=','l.repasse_case_id')->leftJoin('parties as p','p.id','=','l.party_id')->where(fn($q)=>$q->whereNull('c.id')->orWhereNull('p.id')->orWhereColumn('l.tenant_id','!=','c.tenant_id')->orWhereColumn('l.tenant_id','!=','p.tenant_id'))->count(),
            'invalid_party_link'=>DB::table('party_links')->where(fn($q)=>$q->whereColumn('party_id','related_party_id')->orWhereRaw('LENGTH(TRIM(description)) < 2'))->count(),
            'duplicate_case_party'=>DB::query()->fromSub(DB::table('repasse_case_parties')->select('tenant_id','repasse_case_id','party_id')->groupBy('tenant_id','repasse_case_id','party_id')->havingRaw('COUNT(*) > 1'),'duplicates')->count(),
            'finance_document_scope_mismatch'=>DB::table('repasse_case_financial_documents as l')->leftJoin('repasse_case_financial_entries as f','f.id','=','l.entry_id')->leftJoin('repasse_case_evidence as e','e.id','=','l.evidence_id')->where(fn($q)=>$q->whereNull('f.id')->orWhereNull('e.id')->orWhereColumn('l.tenant_id','!=','f.tenant_id')->orWhereColumn('l.tenant_id','!=','e.tenant_id')->orWhereColumn('l.repasse_case_id','!=','f.repasse_case_id')->orWhereColumn('l.repasse_case_id','!=','e.repasse_case_id'))->count(),
            'finance_event_scope_mismatch'=>DB::table('repasse_case_financial_events as e')->leftJoin('repasse_case_financial_entries as f','f.id','=','e.entry_id')->where(fn($q)=>$q->whereNull('f.id')->orWhereColumn('e.tenant_id','!=','f.tenant_id')->orWhereColumn('e.repasse_case_id','!=','f.repasse_case_id'))->count(),
            'financial_entry_tenant_mismatch'=>$this->caseMismatch('repasse_case_financial_entries'),
            'task_tenant_mismatch'=>$this->caseMismatch('repasse_case_tasks'),
            'document_tenant_mismatch'=>$this->caseMismatch('repasse_case_evidence'),
            'cash_tenant_mismatch'=>$this->caseMismatch('vehicle_cash_movements'),
            'checklist_set_mismatch'=>$badSets,
            'draft_checklist_completed_items'=>$draftProgress,
            'invalid_agenda_intervals'=>$agenda,
            'invalid_granular_grant'=>DB::table('vehicle_access_grants')->whereNotNull('scope_json')->select('id','scope_json','allow_write')->lazyById(200)->filter(fn($r)=>!VehicleGrantScopes::valid($r))->count(),
            'active_grant_vehicle_mismatch'=>DB::table('vehicle_access_grants as g')->leftJoin('repasse_cases as v','v.id','=','g.vehicle_id')
                ->where('g.status','active')->where(fn($q)=>$q->whereNull('v.id')->orWhereColumn('g.owner_tenant_id','!=','v.tenant_id'))->count(),
            'transfer_cycle_mismatch'=>DB::table('vehicle_ownership_transfers as t')->leftJoin('repasse_cases as s','s.id','=','t.source_vehicle_id')->leftJoin('repasse_cases as d','d.id','=','t.target_vehicle_id')
                ->where(fn($q)=>$q->whereNull('s.id')->orWhereNull('d.id')->orWhereColumn('s.tenant_id','!=','t.source_tenant_id')->orWhereColumn('d.tenant_id','!=','t.target_tenant_id')->orWhereColumn('s.id','d.id')->orWhere('s.status','!=','archived'))->count(),
            'society_resolution_scope_mismatch'=>DB::table('vehicle_society_resolution_events as e')->leftJoin('vehicle_society_movements as m','m.id','=','e.movement_id')->where(fn($q)=>$q->whereNull('m.id')->orWhereColumn('e.tenant_id','!=','m.tenant_id')->orWhereColumn('e.vehicle_id','!=','m.vehicle_id'))->count(),
            'invalid_society_shares'=>DB::query()->fromSub($badSocieties,'bad')->count(),
            'overlapping_production_rights'=>DB::query()->fromSub($overlap,'overlap')->count(),
            'billing_charge_mismatch'=>$badCharges,
            'invalid_paid_charge'=>DB::table('saas_charges')->whereNotNull('paid_until')->where(fn($q)=>$q->where('status','!=','approved')->orWhere('refunded_cents','>',0))->count(),
            'native_paid_rights_overlap'=>DB::query()->fromSub(DB::table('saas_subscriptions')->whereIn('environment',['production','test','native_test'])->where('paid_until','>',now())->whereNotIn('status',['superseded','conflict'])->groupBy('tenant_id')->select('tenant_id')->havingRaw("SUM(CASE WHEN environment = 'native_test' THEN 1 ELSE 0 END) > 0 AND COUNT(*) > 1"),'overlap')->count(),
            'invalid_native_replacement'=>DB::table('saas_subscriptions as a')->leftJoin('saas_subscriptions as b','b.id','=','a.superseded_by_subscription_id')
                ->whereNotNull('a.superseded_by_subscription_id')->where(fn($q)=>$q->whereNull('b.id')->orWhereColumn('a.id','b.id')->orWhereColumn('a.tenant_id','!=','b.tenant_id')->orWhereColumn('a.environment','!=','b.environment')->orWhere('a.channel','!=','google_play')->orWhere('b.channel','!=','google_play')->orWhere('a.status','!=','superseded')->orWhereNotNull('a.paid_until'))->count(),
            'native_contract_in_production'=>DB::table('saas_subscriptions')->where('environment','production')->whereIn('channel',['apple','google_play'])->count(),
            'revoked_fcm_tokens_retained'=>DB::table('fcm_devices')->whereNotNull('revoked_at')->whereNotNull('token_ciphertext')->count(),
        ];
        return ['status'=>'observed','as_of'=>now()->toIso8601String(),'checks'=>$checks,'violations'=>array_sum($checks)];
    }
}
