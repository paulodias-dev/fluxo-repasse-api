<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

final class MercadoSubscriptions
{
    public static function call(string $env, string $method, string $path, array $data = [], ?string $key = null): array
    {
        $token = DB::table('saas_gateways')->where('environment',$env)->value('token');
        abort_unless($token,503,'Mercado Pago não configurado.');
        $http = Http::baseUrl('https://api.mercadopago.com')->withToken(Crypt::decryptString($token))
            ->acceptJson()->timeout(10)->connectTimeout(3)->withoutRedirecting();
        if ($key) $http = $http->withHeaders(['X-Idempotency-Key'=>$key]);
        try {
            $result = $http->{$method}($path,$data);
        } catch (ConnectionException) {
            abort(503,'Mercado Pago indisponível.');
        }
        abort_unless($result->successful() && is_array($result->json()),502,'O Mercado Pago não confirmou a operação.');
        return $result->json();
    }

    public static function notify(Request $request, string $env): void
    {
        $secret = DB::table('saas_gateways')->where('environment',$env)->value('secret');
        abort_unless($secret,403);
        // PHP normaliza pontos nos nomes da query. Validar o ID que será consultado.
        parse_str($request->server('QUERY_STRING',''),$query);
        $id = $query['data_id'] ?? '';
        abort_unless(is_string($id) && preg_match('/^[a-zA-Z0-9-]{1,128}$/D',$id),400);
        $parts = [];
        foreach (explode(',',(string)$request->header('x-signature')) as $pair) {
            [$k,$v] = array_pad(explode('=',trim($pair),2),2,'');
            $parts[$k]=$v;
        }
        $rid=$request->header('x-request-id');
        $ts=$parts['ts'] ?? '';
        abort_unless($rid && ctype_digit($ts),403);
        $manifest='id:'.strtolower($id).';request-id:'.$rid.';ts:'.$ts.';';
        abort_unless(hash_equals(hash_hmac('sha256',$manifest,Crypt::decryptString($secret)), $parts['v1'] ?? ''),403);
        $type=$request->input('type');
        $kind = in_array($type, ['subscription_preapproval', 'subscription_authorized_payment', 'payment'], true) ? $type : 'other';
        // Count authenticated deliveries only. Retries are deliveries, not unique charges.
        try {
            self::processNotification($env, $id, $kind);
        } catch (\Throwable $exception) {
            WebhookDeliveryMetrics::record($env, $kind, 'failed');
            throw $exception;
        }
        WebhookDeliveryMetrics::record($env, $kind, $kind === 'other' ? 'ignored' : 'handled');
    }

    private static function processNotification(string $env, string $id, string $type): void
    {
        if ($type === 'subscription_preapproval') {
            $remote=self::call($env,'get','/preapproval/'.$id);
            abort_unless(in_array($remote['status']??null,['pending','authorized','paused','cancelled'],true),422);
            $q=DB::table('saas_subscriptions')->where('environment',$env)->where('channel','mercado_pago')->where('provider_id',$id)->where('id',$remote['external_reference']??'');
            if($remote['status']!=='cancelled')$q->whereNotIn('status',['cancelled','expired']);
            $q->update(['status'=>$remote['status'],'updated_at'=>now(),...($remote['status']==='cancelled'?['cancelled_at'=>DB::raw('COALESCE(cancelled_at, CURRENT_TIMESTAMP)')]:[])]);
            return;
        }
        if ($type !== 'subscription_authorized_payment' && $type !== 'payment') return;
        if ($type === 'payment') {
            $list=self::call($env,'get','/authorized_payments/search',['payment_id'=>$id]);
            $invoiceId=$list['results'][0]['id'] ?? null;
            if (! $invoiceId) {
                // One-time credit purchases use Checkout Preferences and send
                // the payment directly. Recurring subscriptions keep the
                // authorized-payment path above.
                app(LookupCreditPurchaseService::class)->reconcilePayment($env, $id);
                return;
            }
        } else $invoiceId=$id;
        self::reconcileInvoice($env,(string)$invoiceId);
    }

    public static function reconcileInvoice(string $env,string $invoiceId,?string $expectedSubscription=null,?string $expectedPayment=null):void
    {
        abort_unless(preg_match('/^[a-zA-Z0-9-]{1,128}$/D',$invoiceId),422);
        $invoice=self::call($env,'get','/authorized_payments/'.rawurlencode($invoiceId));
        $pid=$invoice['payment']['id'] ?? null;
        if (!$pid){abort_if($expectedSubscription!==null,422,'Cobrança não vinculada a pagamento.');return;}
        abort_unless(!empty($invoice['preapproval_id']),422);
        abort_if($expectedPayment!==null && (string)$pid!==$expectedPayment,409,'Cobrança mudou de pagamento; revisão necessária.');
        DB::transaction(function () use ($env,$invoice,$pid,$invoiceId,$expectedSubscription) {
            $sub=DB::table('saas_subscriptions')->where('environment',$env)->where('channel','mercado_pago')
                ->where('provider_id',$invoice['preapproval_id'])->lockForUpdate()->first();
            if($expectedSubscription!==null)abort_unless($sub && $sub->id===$expectedSubscription,404);
            if (! $sub) {
                // A notificação pode chegar antes da resposta de criação.
                $agreement=self::call($env,'get','/preapproval/'.rawurlencode($invoice['preapproval_id']));
                $local=DB::table('saas_subscriptions')->where('id',$agreement['external_reference'] ?? '')
                    ->where('environment',$env)->where('channel','mercado_pago')->whereNull('provider_id')->exists();
                abort_if($local,503,'Assinatura em processamento.');
                return;
            }
            $payment=self::call($env,'get','/v1/payments/'.rawurlencode((string)$pid));
            $amount=(int)round(((float)($payment['transaction_amount'] ?? 0))*100);
            abort_unless((string)($payment['id']??'') === (string)$pid && ($payment['currency_id']??null)==='BRL'
                && is_string($payment['status']??null) && $amount === (int)($sub->contract_cents??$sub->monthly_cents) && ($payment['live_mode']??null) === ($env === 'production'),422);
            $previous=DB::table('saas_charges')->where('environment',$env)->where('provider_id',(string)$pid)->lockForUpdate()->first();
            abort_if($previous && ($previous->subscription_id!==$sub->id || (int)$previous->tenant_id!==(int)$sub->tenant_id || ($previous->invoice_id!==null && $previous->invoice_id!==$invoiceId)),409,'Pagamento já vinculado a outro contrato ou cobrança.');
            $cycle=$previous?->cycle_started_at ? CarbonImmutable::parse($previous->cycle_started_at,'UTC') : null;
            $until=null;
            if ($payment['status']==='approved' && (float)($payment['transaction_amount_refunded'] ?? 0) === 0.0) {
                abort_unless(!empty($invoice['debit_date']),422);
                $debit=CarbonImmutable::parse($invoice['debit_date'])->utc();
                abort_if($debit->isFuture(),422,'Ciclo de cobrança futuro; aguarde confirmação do período.');
                abort_if($cycle && $cycle->toDateTimeString()!==$debit->toDateTimeString(),409,'Data do ciclo divergente da cobrança já conciliada.');
                $cycle=$debit;
                $until=$cycle->addMonthsNoOverflow($sub->billing_period==='annual'?12:1);
                // For pre-migration records, do not silently extend a previously recorded cycle.
                abort_if($previous?->paid_until && !$previous->cycle_started_at && $until->toDateTimeString()!==$previous->paid_until,409,'Vigência histórica divergente; revisão necessária.');
            }
            $refunded=(int)round(((float)($payment['transaction_amount_refunded']??0))*100);
            abort_unless($refunded>=0&&$refunded<=$amount,422);
            DB::table('saas_charges')->upsert([['environment'=>$env,'provider_id'=>(string)$pid,'invoice_id'=>$invoiceId,'refunded_cents'=>$refunded,
                'subscription_id'=>$sub->id,'tenant_id'=>$sub->tenant_id,'status'=>$payment['status'],
                'amount_cents'=>$amount,'paid_until'=>$until,'cycle_started_at'=>$cycle?->toDateTimeString(),'provider_verified_at'=>now(),'created_at'=>now(),'updated_at'=>now()]],
                ['environment','provider_id'],['status','paid_until','invoice_id','refunded_cents','cycle_started_at','provider_verified_at','updated_at']);
            if($env==='production'&&$payment['status']==='approved'&&$refunded===0&&$until!==null)
                ActivationMilestones::record((int)$sub->tenant_id,'payment_verified');
            $untilText=$until?->toDateTimeString();
            if(!$previous || $previous->status!==$payment['status'] || (int)$previous->refunded_cents!==$refunded || $previous->paid_until!==$untilText){
                DB::table('saas_billing_audits')->insert(['actor_id'=>null,'event'=>'web_charge_reconciled','resource'=>'subscription','resource_id'=>$sub->id,
                    'before_json'=>$previous?json_encode(['status'=>$previous->status,'refunded_cents'=>(int)$previous->refunded_cents,'paid_until'=>$previous->paid_until],JSON_THROW_ON_ERROR):null,
                    'after_json'=>json_encode(['status'=>$payment['status'],'refunded_cents'=>$refunded,'paid_until'=>$untilText,'environment'=>$env],JSON_THROW_ON_ERROR),
                    'reason'=>'Consulta autenticada da cobrança ao Mercado Pago','created_at'=>now()]);
            }
            DB::table('saas_subscriptions')->where('id',$sub->id)->update([
                'paid_until'=>DB::table('saas_charges')->where('subscription_id',$sub->id)->where('tenant_id',$sub->tenant_id)->where('environment',$env)->where('status','approved')->where('refunded_cents',0)->max('paid_until'),'updated_at'=>now(),
            ]);
        });
    }

    /** Recheck known invoices only; no checkout, charge creation, cancellation or discovery. */
    public static function reconcileKnown(string $env, int $limit = 25): array
    {
        abort_unless(in_array($env, ['production','test'], true) && $limit >= 1 && $limit <= 100, 422);
        abort_unless(DB::table('saas_gateways')->where('environment',$env)->whereNotNull('token')->exists(),503);
        $cutoff=now()->subMinutes(15);
        $rows=DB::table('saas_charges as c')->join('saas_subscriptions as s','s.id','=','c.subscription_id')
            ->where('c.environment',$env)->where('s.environment',$env)->where('s.channel','mercado_pago')
            ->whereColumn('c.tenant_id','s.tenant_id')->whereNotNull('c.invoice_id')
            ->where(fn($q)=>$q->where('c.paid_until','>',now())->orWhere('c.created_at','>=',now()->subDays(30)))
            ->where(fn($q)=>$q->whereNull('c.reconcile_attempted_at')->orWhere('c.reconcile_attempted_at','<=',$cutoff))
            ->orderByRaw('CASE WHEN c.reconcile_attempted_at IS NULL THEN 0 ELSE 1 END')
            ->orderBy('c.reconcile_attempted_at')->orderBy('c.id')->limit($limit)
            ->get(['c.id','c.invoice_id','c.subscription_id','c.provider_id']);
        $result=['selected'=>$rows->count(),'checked'=>0,'failed'=>0,'skipped'=>0];
        foreach($rows as $row){
            // Atomic claim prevents concurrent scheduled/manual batches from repeatedly hitting the same invoice.
            $claimed=DB::table('saas_charges')->where('id',$row->id)->where('environment',$env)
                ->where(fn($q)=>$q->whereNull('reconcile_attempted_at')->orWhere('reconcile_attempted_at','<=',$cutoff))
                ->update(['reconcile_attempted_at'=>now()]);
            if(!$claimed){$result['skipped']++;continue;}
            try{self::reconcileInvoice($env,$row->invoice_id,$row->subscription_id,$row->provider_id);$result['checked']++;}
            catch(\Throwable){$result['failed']++;}
        }
        return $result;
    }
}
