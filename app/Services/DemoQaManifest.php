<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Read-only fixture discovery for local QA; never exports credentials or business records. */
final class DemoQaManifest
{
    public static function inspect(): array
    {
        if (!app()->environment(['local','testing'])) {
            throw new \LogicException('Manifesto DEMO indisponível fora de local/testing.');
        }
        $spaces=[];
        foreach (['alfa','beta'] as $label) {
            $slug='demo-'.$label;
            $tenant=DB::table('tenants')->where('slug',$slug)->where('is_active',true)->first(['id']);
            if (!$tenant) throw new \RuntimeException('Fixture DEMO ausente.');
            $owner=DB::table('users')->where('tenant_id',$tenant->id)->where('email','admin.'.$slug.'@example.invalid')->where('is_active',true)->first(['id']);
            $viewer=DB::table('users')->where('tenant_id',$tenant->id)->where('email','usuario.'.$slug.'@example.invalid')->where('is_active',true)->first(['id']);
            $vehicle=DB::table('repasse_cases')->where('tenant_id',$tenant->id)->where('title','Hatch em estoque — '.ucfirst($label).' DEMO')->where('status','draft')->whereNull('admin_deleted_at')->whereNull('sold_on')->first(['id','created_by']);
            if (!$owner||!$viewer||!$vehicle||(int)$vehicle->created_by!==(int)$owner->id) throw new \RuntimeException('Fixture DEMO incompleta ou alterada.');
            foreach ([[$owner,'tenant_admin'],[$viewer,'tenant_user']] as [$user,$role]) {
                if (!DB::table('role_user as ru')->join('roles as r','r.id','=','ru.role_id')->where('ru.user_id',$user->id)->where('r.tenant_id',$tenant->id)->where('r.slug',$role)->exists()) throw new \RuntimeException('Papel DEMO ausente.');
            }
            $spaces[$label]=['tenant_id'=>(int)$tenant->id,'owner_id'=>(int)$owner->id,'viewer_id'=>(int)$viewer->id,'vehicle_id'=>(int)$vehicle->id];
        }
        $ids=array_column($spaces,'tenant_id');
        if (count(array_unique($ids))!==2) throw new \RuntimeException('Espaços DEMO não distintos.');
        $plan=DB::table('saas_plans')->where('name','Profissional (DEMO)')->where('available',true)->first(['id','monthly_cents','annual_cents']);
        if (!$plan||(int)$plan->monthly_cents!==2990||(int)$plan->annual_cents!==29900) throw new \RuntimeException('Catálogo DEMO alterado.');
        if (DB::table('saas_subscriptions')->whereIn('tenant_id',$ids)->exists()||DB::table('saas_charges')->whereIn('tenant_id',$ids)->exists()) throw new \RuntimeException('Use uma base DEMO limpa, sem contratos ou cobranças.');
        return ['schema'=>'fluxo-repasse-demo-v1','environment'=>'qa','spaces'=>$spaces,
            'plan'=>['id'=>(int)$plan->id,'monthly_cents'=>2990,'annual_cents'=>29900]];
    }
}
