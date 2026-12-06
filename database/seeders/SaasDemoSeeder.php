<?php

namespace Database\Seeders;

use App\Models\Tenant;
use App\Models\User;
use App\Services\CommercialTermsService;
use App\Services\DistributionTemplateService;
use App\Services\ScenarioPlanner;
use App\Support\TenantRoles;
use Illuminate\Database\Seeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Dados FICTIONAIS para testar TODOS os tenants sem criar pagamentos falsos.
 * Somente local/testing. Instalação limpa: php artisan migrate:fresh --seed
 * A senha das contas criadas é aleatória e exibida uma vez no terminal.
 */
final class SaasDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->command?->warn('Demonstração desabilitada fora de local/testing.');

            return;
        }

        $password = Str::password(20, symbols: true);
        $createdUsers = false;

        $companies = [
            [
                'slug' => 'demo-alfa', 'name' => 'Revenda Alfa — DEMONSTRAÇÃO',
                'label' => 'Alfa',
            ],
            [
                'slug' => 'demo-beta', 'name' => 'Repasse Beta — DEMONSTRAÇÃO',
                'label' => 'Beta',
            ],
        ];

        foreach ($companies as $company) {
            DB::transaction(function () use (
                $company, $password, &$createdUsers
            ): void {
                $tenant = Tenant::query()->firstOrCreate(
                    ['slug' => $company['slug']],
                    ['name' => $company['name'], 'is_active' => true]
                );
                $roles = TenantRoles::provision((int) $tenant->id);
                $adminRole = $roles['tenant_admin'];
                $userRole = $roles['tenant_user'];
                $slug = $company['slug'];
                $adminEmail = 'admin.'.$slug.'@example.invalid';
                $userEmail = 'usuario.'.$slug.'@example.invalid';

                $admin = User::query()->firstOrCreate(
                    ['email' => $adminEmail],
                    [
                        'tenant_id' => $tenant->id,
                        'name' => 'Administrador '.$company['label'].' (DEMO)',
                        'password' => Hash::make($password),
                        'is_active' => true,
                        'email_verified_at' => now(),
                    ]
                );
                if ($admin->wasRecentlyCreated) {
                    $createdUsers = true;
                }
                if ((int) $admin->tenant_id !== (int) $tenant->id) throw new \RuntimeException('Conta DEMO já vinculada a outro espaço.');
                $admin->roles()->syncWithoutDetaching([$adminRole->id]);

                $user = User::query()->firstOrCreate(
                    ['email' => $userEmail],
                    [
                        'tenant_id' => $tenant->id,
                        'name' => 'Operador '.$company['label'].' (DEMO)',
                        'password' => Hash::make($password),
                        'is_active' => true,
                        'email_verified_at' => now(),
                    ]
                );
                if ($user->wasRecentlyCreated) {
                    $createdUsers = true;
                }
                if ((int) $user->tenant_id !== (int) $tenant->id) throw new \RuntimeException('Conta DEMO já vinculada a outro espaço.');
                $user->roles()->syncWithoutDetaching([$userRole->id]);

                $this->populateTenant((int) $tenant->id, $company['label'], $admin, $user);
            });
        }

        $this->populateMvpFixtures();

        if ($createdUsers) {
            $this->command?->warn('=== CONTAS SOMENTE DE DEMONSTRAÇÃO ===');
            $this->command?->line('admin.demo-alfa@example.invalid  |  usuario.demo-alfa@example.invalid');
            $this->command?->line('admin.demo-beta@example.invalid  |  usuario.demo-beta@example.invalid');
            $this->command?->line('Senha gerada nesta execução: '.$password);
            $this->command?->warn('Troque as senhas e NÃO use estes usuários em produção.');
        }
    }

    /** Local-only, append-only fixtures. Never fabricate a paid charge or send external messages. */
    private function populateMvpFixtures(): void
    {
        DB::transaction(function (): void {
            $a=DB::table('tenants')->where('slug','demo-alfa')->lockForUpdate()->firstOrFail();
            $b=DB::table('tenants')->where('slug','demo-beta')->lockForUpdate()->firstOrFail();
            $owner=DB::table('users')->where('tenant_id',$a->id)->where('email','admin.demo-alfa@example.invalid')->firstOrFail();
            $partner=DB::table('users')->where('tenant_id',$b->id)->where('email','admin.demo-beta@example.invalid')->firstOrFail();
            $now=now();
            $free=DB::table('saas_plans')->where('default_free',true)->firstOrFail();
            $plan=DB::table('saas_plans')->where('name','Profissional (DEMO)')->first();
            if (!$plan) DB::table('saas_plans')->insert(['name'=>'Profissional (DEMO)','monthly_cents'=>2990,'annual_cents'=>29900,'vehicle_limit'=>20,'photo_limit'=>15,'available'=>true,'default_free'=>false]);
            foreach ([$a,$b] as $tenant) {
                if ($tenant->saas_plan_id===null) DB::table('tenants')->where('id',$tenant->id)->update(['saas_managed'=>true,'saas_plan_id'=>$free->id]);
            }
            foreach ([$owner->id=>'lojista',$partner->id=>'repassador'] as $id=>$profile) {
                DB::table('users')->where('id',$id)->whereNull('usage_profile')->update(['usage_profile'=>$profile]);
            }
            DB::table('users')->where('email','usuario.demo-alfa@example.invalid')->where('tenant_id',$a->id)->whereNull('usage_profile')->update(['usage_profile'=>'particular']);
            $vehicle=DB::table('repasse_cases')->where('tenant_id',$a->id)->where('title','Hatch em estoque — Alfa DEMO')->whereNull('admin_deleted_at')->where('status','draft')->first();
            if (!$vehicle || (int)$vehicle->created_by!==(int)$owner->id) return;
            $low=min($owner->id,$partner->id);$high=max($owner->id,$partner->id);
            if (!DB::table('user_connections')->where('user_low_id',$low)->where('user_high_id',$high)->exists()) {
                DB::table('user_connections')->insert(['user_low_id'=>$low,'user_high_id'=>$high,'requested_by'=>$owner->id,'status'=>'accepted','created_at'=>$now,'updated_at'=>$now]);
            }
            // These explicit fictional grants are scoped only to the existing demo vehicle.
            if (!DB::table('vehicle_access_grants')->where('vehicle_id',$vehicle->id)->where('recipient_id',$partner->id)->exists()) {
                DB::table('vehicle_access_grants')->insert(['owner_tenant_id'=>$a->id,'vehicle_id'=>$vehicle->id,'recipient_id'=>$partner->id,'include_history'=>true,'allow_write'=>false,'status'=>'active','created_at'=>$now,'updated_at'=>$now]);
                // Only on a new fictional grant; a rerun never restores removed chat members.
                app(\App\Services\CollaborationAccess::class)->vehicleGroup((int)$vehicle->id,(int)$a->id,(int)$owner->id,(int)$partner->id);
            }
            $grant=DB::table('vehicle_access_grants')->where('vehicle_id',$vehicle->id)->where('recipient_id',$partner->id)->where('status','active')->whereNull('revoked_at')->where('include_history',true)->first();
            if ($grant && !DB::table('repasse_case_partnerships')->where('tenant_id',$a->id)->where('repasse_case_id',$vehicle->id)->exists() && !DB::table('vehicle_society_agreements')->where('vehicle_id',$vehicle->id)->exists()) {
                $key=(string)Str::uuid();
                $members=[['user_id'=>(int)$owner->id,'share_bps'=>6000,'agreed_capital_cents'=>null],['user_id'=>(int)$partner->id,'share_bps'=>4000,'agreed_capital_cents'=>null]];
                usort($members,fn($a,$b)=>$a['user_id']<=>$b['user_id']);
                $intent=[$vehicle->id,'custom',$members];
                $agreement=DB::table('vehicle_society_agreements')->insertGetId(['tenant_id'=>$a->id,'vehicle_id'=>$vehicle->id,'version'=>1,'state'=>'pending','mode'=>'custom','created_by'=>$owner->id,'request_key'=>$key,'intent_sha256'=>hash('sha256',json_encode($intent,JSON_THROW_ON_ERROR)),'created_at'=>$now,'updated_at'=>$now]);
                foreach ([$owner->id=>6000,$partner->id=>4000] as $id=>$bps) DB::table('vehicle_society_members')->insert(['tenant_id'=>$a->id,'agreement_id'=>$agreement,'user_id'=>$id,'share_bps'=>$bps,'decision'=>$id==$owner->id?'accepted':'pending','decided_at'=>$id==$owner->id?$now:null]);
            }
            $recipient=DB::table('users')->where('tenant_id',$b->id)->where('email','usuario.demo-beta@example.invalid')->firstOrFail();
            if (!DB::table('vehicle_collaboration_requests')->where('vehicle_id',$vehicle->id)->where('recipient_id',$recipient->id)->exists()) {
                DB::table('vehicle_collaboration_requests')->insert(['owner_tenant_id'=>$a->id,'vehicle_id'=>$vehicle->id,'sender_id'=>$owner->id,'recipient_id'=>$recipient->id,'recipient_email'=>$recipient->email,'kind'=>'share','include_history'=>false,'allow_write'=>false,'scope_json'=>json_encode(['documents_read','documents_write'],JSON_THROW_ON_ERROR),'status'=>'pending','expires_at'=>$now->copy()->addDays(7),'created_at'=>$now,'updated_at'=>$now]);
            }
            $set=DB::table('repasse_case_checklist_sets')->where('tenant_id',$a->id)->where('repasse_case_id',$vehicle->id)->where('title','Preparação do estoque (DEMO)')->first();
            if (!$set) {
                $setId=DB::table('repasse_case_checklist_sets')->insertGetId(['tenant_id'=>$a->id,'repasse_case_id'=>$vehicle->id,'title'=>'Preparação do estoque (DEMO)','status'=>'active','created_by'=>$owner->id,'created_at'=>$now,'updated_at'=>$now]);
                DB::table('repasse_case_checklist')->insert(['tenant_id'=>$a->id,'repasse_case_id'=>$vehicle->id,'checklist_set_id'=>$setId,'label'=>'Conferir documentação fictícia','group_name'=>'Documentação','created_by'=>$owner->id,'created_at'=>$now,'updated_at'=>$now]);
            }
        },3);
    }

    private function firstId(string $table, int $tenantId, array $unique, array $values): int
    {
        $query = DB::table($table)->where('tenant_id', $tenantId);
        foreach ($unique as $key => $value) {
            $query->where($key, $value);
        }
        $id = $query->value('id');
        if ($id !== null) {
            return (int) $id;
        }

        return (int) DB::table($table)->insertGetId([
            'tenant_id' => $tenantId,
            ...$unique, ...$values,
        ]);
    }

    private function populateTenant(int $tenantId, string $label, User $admin, User $user): void
    {
        $now = now();
        $partyIds = [];
        $parties = [
            ['person', 'Proprietário '.$label.' (DEMO)'],
            ['person', 'Sócio 1 '.$label.' (DEMO)'],
            ['person', 'Sócio 2 '.$label.' (DEMO)'],
            ['person', 'Intermediador '.$label.' (DEMO)'],
            ['company', 'Fornecedor '.$label.' (DEMO)'],
        ];
        foreach ($parties as [$type, $name]) {
            $partyIds[] = $this->firstId('parties', $tenantId,
                ['name' => $name], [
                    'type' => $type, 'is_active' => true,
                    'is_supplier' => $type === 'company',
                    'created_at' => $now, 'updated_at' => $now,
                ]);
        }

        $link = DB::table('party_links')
            ->where('tenant_id', $tenantId)->where('party_id', $partyIds[0])
            ->where('related_party_id', $partyIds[1])->first();
        if (! $link) {
            DB::table('party_links')->insert([
                'tenant_id' => $tenantId,
                'party_id' => $partyIds[0],
                'related_party_id' => $partyIds[1],
                'description' => 'Participação societária fictícia',
                'is_active' => true,
                'created_by' => $admin->id, 'updated_by' => $admin->id,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        $cats = [];
        foreach ([
            ['expense', 'Oficina', 'oficina'],
            ['expense', 'Documentação', 'documentacao'],
            ['income', 'Receita extra', 'receita-extra'],
        ] as [$kind, $name, $slug]) {
            $cats[$slug] = $this->firstId(
                'repasse_financial_categories', $tenantId,
                ['kind' => $kind, 'slug' => $slug],
                ['name' => $name, 'is_active' => true,
                    'created_by' => $admin->id, 'created_at' => $now, 'updated_at' => $now]
            );
        }

        // Estoque, venda e veículo concluído, representando o fluxo do MVP.
        // Placas e empresas são FICTÍCIAS e não correspondem a veículos reais.
        // Plates below are synthetic fixtures, never fetched from a real registry. Keep one legacy vehicle without a plate for regularization QA.
        $demoPlatePrefix=$label==='Alfa'?'QAA':'QAB';
        $vehicles = [
            [
                'title' => 'Hatch em estoque — '.$label.' DEMO',
                'status' => 'draft', 'brand' => 'Modelo exemplo',
                'model' => 'Hatch fictício', 'plate' => $demoPlatePrefix.'0A01',
                'purpose'=>'commercial','operational_status'=>'ready_for_sale',
                'purchase_amount_cents' => 4200000, 'sale_amount_cents' => null,
                'purchased_on' => '2026-11-02', 'sold_on' => null,
            ],
            [
                'title' => 'Sedã vendido — '.$label.' DEMO',
                'status' => 'draft', 'brand' => 'Modelo exemplo',
                'model' => 'Sedã fictício', 'plate' => null,
                'purchase_amount_cents' => 5750000, 'sale_amount_cents' => 6700000,
                'purchased_on' => '2026-10-10', 'sold_on' => '2026-11-12',
            ],
            [
                'title' => 'SUV concluído — '.$label.' DEMO',
                'status' => 'archived', 'brand' => 'Modelo exemplo',
                'model' => 'SUV fictício', 'plate' => $demoPlatePrefix.'0A03',
                'purpose'=>'commercial','operational_status'=>'sold',
                'purchase_amount_cents' => 7800000, 'sale_amount_cents' => 9100000,
                'purchased_on' => '2026-09-15', 'sold_on' => '2026-10-30',
            ],
        ];

        $firstDraft = null;
        foreach ($vehicles as $index => $vehicle) {
            $id = $this->firstId('repasse_cases', $tenantId,
                ['title' => $vehicle['title']], [
                    ...$vehicle, 'created_by' => $admin->id,
                    'updated_by' => $admin->id, 'created_at' => $now, 'updated_at' => $now,
                ]);
            if ($index === 0) {
                $firstDraft = $id;
            }

            foreach (array_slice($partyIds, 0, 4) as $partyId) {
                $this->firstId('repasse_case_parties', $tenantId, [
                    'repasse_case_id' => $id, 'party_id' => $partyId,
                ], [
                    'description' => 'Participante de demonstração',
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }

            $this->firstId('repasse_case_tasks', $tenantId, [
                'repasse_case_id' => $id, 'title' => 'Conferir documentos (DEMO)',
            ], [
                'status' => $index === 2 ? 'done' : 'pending',
                'priority' => 'normal', 'assigned_to' => $user->id,
                'created_by' => $admin->id,
                'completed_at' => $index === 2 ? $now : null,
                'created_at' => $now, 'updated_at' => $now,
            ]);

            // Notas internas de exemplo: texto de treinamento, não fato bancário.
            $this->firstId('repasse_case_notes', $tenantId, [
                'repasse_case_id' => $id,
                'body' => 'Acompanhar revisão documental e custos — EXEMPLO DEMO '.$label,
            ], [
                'author_id' => $admin->id, 'created_at' => $now,
            ]);

            $this->firstId('repasse_case_checklist', $tenantId, [
                'repasse_case_id' => $id, 'label' => 'Conferir dados cadastrais (DEMO)',
            ], [
                'created_by' => $admin->id,
                'checked_by' => $index === 2 ? $admin->id : null,
                'checked_at' => $index === 2 ? $now : null,
                'created_at' => $now, 'updated_at' => $now,
            ]);

            // As entradas são exclusivamente de demonstração gerencial.
            $this->firstId('repasse_case_financial_entries', $tenantId, [
                'repasse_case_id' => $id,
                'description' => 'Serviço de oficina (DEMO)',
            ], [
                'kind' => 'expense', 'status' => 'realized',
                'category' => 'Oficina', 'category_id' => $cats['oficina'],
                'amount_cents' => 85000 + ($index * 20000),
                'effective_on' => '2026-11-04',
                'created_by' => $admin->id, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->firstId('repasse_case_financial_entries', $tenantId, [
                'repasse_case_id' => $id,
                'description' => 'Despesa futura de documentação (DEMO)',
            ], [
                'kind' => 'expense', 'status' => 'planned',
                'category' => 'Documentação', 'category_id' => $cats['documentacao'],
                'amount_cents' => 35000,
                'created_by' => $user->id, 'created_at' => $now, 'updated_at' => $now,
            ]);
            if ($index === 1) {
                $this->firstId('repasse_case_financial_entries', $tenantId, [
                    'repasse_case_id' => $id,
                    'description' => 'Receita acessória (DEMO)',
                ], [
                    'kind' => 'income', 'status' => 'realized',
                    'category' => 'Receita extra', 'category_id' => $cats['receita-extra'],
                    'amount_cents' => 12000, 'effective_on' => '2026-11-13',
                    'created_by' => $admin->id, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }

        if ($firstDraft === null) {
            return;
        }

        // Usa os MESMOS serviços da API para gerar hashes e versões válidas,
        // sem inserir minutas ou históricos artificiais inconsistentes.
        $seedRequest = Request::create('/demo/seed', 'POST');
        $seedRequest->setUserResolver(static fn (?string $guard = null) => $admin);
        request()->attributes->set('verified_tenant_id', $tenantId);
        try {
            $referenceHex = md5('fluxo-repasse:'.$tenantId.':'.$firstDraft);
            $reference = sprintf('%s-%s-4%s-a%s-%s',
                substr($referenceHex, 0, 8), substr($referenceHex, 8, 4),
                substr($referenceHex, 13, 3), substr($referenceHex, 17, 3),
                substr($referenceHex, 20, 12));
            if (! DB::table('repasse_scenarios')
                ->where('tenant_id', $tenantId)->where('client_reference', $reference)->exists()) {
                app(ScenarioPlanner::class)->create([
                    'case_id' => $firstDraft,
                    'client_reference' => $reference,
                    'title' => 'Simulação 60/40 — DEMO',
                    'description' => 'Exemplo hipotético, não gera dívida',
                    'gross_amount_cents' => 1000000,
                    'source_party_id' => $partyIds[0],
                    'allocations' => [
                        ['party_id' => $partyIds[1], 'amount_cents' => 600000, 'memo' => null],
                        ['party_id' => $partyIds[2], 'amount_cents' => 400000, 'memo' => null],
                    ],
                ], $seedRequest);
            }

            $template = DB::table('repasse_distribution_templates')
                ->where('tenant_id', $tenantId)
                ->where('repasse_case_id', $firstDraft)
                ->where('name', 'Modelo demonstrativo 60/40')->first();
            if (! $template) {
                $saved = app(DistributionTemplateService::class)->create(
                    $firstDraft,
                    [
                        'name' => 'Modelo demonstrativo 60/40',
                        'description' => 'Somente uma sugestão demonstrativa, sem obrigação financeira',
                        'source_party_id' => $partyIds[0],
                        'lines' => [
                            ['party_id' => $partyIds[1], 'basis_points' => 6000, 'memo' => null],
                            ['party_id' => $partyIds[2], 'basis_points' => 4000, 'memo' => null],
                        ],
                    ],
                    $seedRequest
                );
                $templateId = (int) $saved['id'];
            } else {
                $templateId = (int) $template->id;
            }

            $existingTerm = DB::table('repasse_commercial_terms')
                ->where('tenant_id', $tenantId)
                ->where('repasse_case_id', $firstDraft)
                ->where('title', 'Condições ilustrativas — DEMO')->exists();
            if (! $existingTerm) {
                app(CommercialTermsService::class)->create(
                    $firstDraft,
                    [
                        'title' => 'Condições ilustrativas — DEMO',
                        'description' => 'Exemplo de formulário comercial, não aprovado para pagamento',
                        'template_id' => $templateId, 'template_revision' => 1,
                        'reference_cents' => 1000000,
                        'conditions' => [
                            'event_trigger' => 'Venda do veículo (exemplo)',
                            'calculation_basis' => 'R$ 10.000 informados, apenas simulação',
                            'authorization' => 'Exige confirmação de usuário autorizado',
                            'banking' => 'Pagamento realizado fora do SaaS',
                        ],
                    ],
                    $seedRequest
                );
            }
        } finally {
            request()->attributes->remove('verified_tenant_id');
        }
    }
}
