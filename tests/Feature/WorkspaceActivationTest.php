<?php
namespace Tests\Feature;
use App\Models\User;
use App\Models\Role;
use App\Models\Permission;
use App\Services\ActivationMilestones;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
final class WorkspaceActivationTest extends TestCase {
    use RefreshDatabase;
    public function test_milestones_are_deduplicated_and_do_not_count_sandbox():void {
        $u=User::factory()->create();
        ActivationMilestones::record($u->tenant_id,'vehicle_created');
        $this->assertDatabaseCount('activation_milestones',0);
        $this->app->instance('env','production');
        try {
            ActivationMilestones::record($u->tenant_id,'vehicle_created');
            ActivationMilestones::record($u->tenant_id,'vehicle_created');
            $this->assertDatabaseCount('activation_milestones',1);
        } finally {$this->app->instance('env','testing');}
    }
    public function test_progress_requires_permission_and_uses_only_signed_workspace():void {
        config()->set('jwt.secret',str_repeat('activation-test-',5));
        config()->set('jwt.blacklist_enabled',true);
        $u=User::factory()->create(['password'=>'Strong-Passphrase-123!']);
        $role=Role::query()->create(['slug'=>'activation_qa','tenant_id'=>$u->tenant_id,'name'=>'Operador']);
        $role->permissions()->syncWithoutDetaching([Permission::query()->firstOrCreate(['key'=>'cases.manage'])->id]);
        $u->roles()->syncWithoutDetaching([$role->id]);
        $token=$this->postJson('/api/v1/auth/login',['email'=>$u->email,'password'=>'Strong-Passphrase-123!'])->assertOk()->json('access_token');
        $this->withToken($token)->getJson('/api/v1/auth/activation')->assertOk()->assertJsonPath('data.vehicle_recorded',false)->assertJsonPath('data.next_action','vehicle');
        $id=$this->postJson('/api/v1/repasse-cases',['title'=>'Veículo QA','plate'=>'ABC1D23'])->assertCreated()->json('data.id');
        $this->getJson('/api/v1/auth/activation')->assertOk()->assertJsonPath('data.next_action','expense');
        $this->postJson("/api/v1/repasse-cases/$id/finance/entries",['kind'=>'expense','status'=>'realized','category'=>'Oficina','description'=>'Revisão','amount_cents'=>100,'effective_on'=>'2026-12-01'])->assertCreated();
        $this->getJson('/api/v1/auth/activation')->assertOk()->assertJsonPath('data.next_action','complete');
    }
}
