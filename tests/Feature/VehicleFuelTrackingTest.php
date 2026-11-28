<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use App\Support\TenantRoles;
use Database\Seeders\AdminUserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class VehicleFuelTrackingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('jwt.secret', str_repeat('fuel-tracking-qa-secret-', 5));
        $this->seed(AdminUserSeeder::class);
    }

    private function actor(string $slug, bool $admin = true): array
    {
        $tenant = Tenant::query()->create([
            'name' => 'Empresa '.$slug, 'slug' => $slug, 'is_active' => true,
        ]);
        $user = User::query()->create([
            'tenant_id' => $tenant->id, 'name' => 'Operador '.$slug,
            'email' => $slug.'@example.invalid', 'email_verified_at' => now(),
            'password' => 'Senha-Teste1234!', 'is_active' => true,
        ]);
        if ($admin) {
            $roles = TenantRoles::provision((int) $tenant->id);
            $user->roles()->sync([$roles['tenant_admin']->id]);
        }
        $token = auth('api')->login($user);
        return [$tenant, $user, $token];
    }

    private function vehicle(Tenant $tenant, User $user, array $other = []): int
    {
        return (int) DB::table('repasse_cases')->insertGetId([
            'tenant_id' => $tenant->id, 'title' => 'Veículo de teste',
            'status' => 'draft',
            'purchased_on' => '2026-11-20',
            'odometer_at_purchase_km' => 10000,
            'fuel_type' => 'flex',
            'created_by' => $user->id, 'updated_by' => $user->id,
            'created_at' => now(), 'updated_at' => now(),
            ...$other,
        ]);
    }

    private function fueling(string $jwt, int $vehicle, int $km,
        int $volume, bool $full, string $date, ?string $key = null,
        array $overrides = [])
    {
        $data = [
            'kind' => 'expense', 'status' => 'realized',
            'category' => 'Combustível', 'description' => 'Abastecimento',
            'amount_cents' => 18000, 'effective_on' => $date,
            'fuel' => ['odometer_km' => $km, 'volume_ml' => $volume, 'full_tank' => $full],
            'request_key' => $key ?? (string) Str::uuid(),
            ...$overrides,
        ];
        return $this->withToken($jwt)->postJson(
            "/api/v1/repasse-cases/{$vehicle}/finance/entries", $data);
    }

    public function test_optional_vehicle_profile_and_legacy_finance_body_still_work(): void
    {
        [$tenant, $actor, $jwt] = $this->actor('fuel-legacy');
        $vehicle = $this->vehicle($tenant, $actor, [
            'odometer_at_purchase_km' => null, 'fuel_type' => null,
        ]);
        $this->withToken($jwt)->getJson("/api/v1/repasse-cases/$vehicle")
            ->assertOk()->assertJsonPath('data.odometer_at_purchase_km', null)
            ->assertJsonPath('data.fuel_type', null);
        $this->withToken($jwt)->patchJson("/api/v1/repasse-cases/$vehicle", [
            'odometer_at_purchase_km' => 78900, 'fuel_type' => 'diesel',
        ])->assertOk()->assertJsonPath('data.odometer_at_purchase_km', 78900)
            ->assertJsonPath('data.fuel_type', 'diesel');

        $this->withToken($jwt)->postJson(
            "/api/v1/repasse-cases/$vehicle/finance/entries", [
                'kind' => 'expense', 'status' => 'realized',
                'category' => 'Geral', 'description' => 'Lavagem',
                'amount_cents' => 5000, 'effective_on' => '2026-11-22',
            ]
        )->assertCreated()->assertJsonMissingPath('created');
        $this->assertDatabaseCount('repasse_case_fuel_records', 0);
        $this->withToken($jwt)->getJson("/api/v1/repasse-cases/$vehicle/fuel")
            ->assertOk()->assertJsonPath('data.average_km_per_l_x1000', null);
    }

    public function test_mixed_full_and_partial_fillups_calculate_only_completed_intervals(): void
    {
        [$tenant, $actor, $jwt] = $this->actor('fuel-consumption');
        $vehicle = $this->vehicle($tenant, $actor);

        $first = $this->fueling($jwt, $vehicle, 10000, 40000, true, '2026-11-21')
            ->assertCreated()->assertJsonPath('created', true)->json('data.id');
        $this->fueling($jwt, $vehicle, 10150, 20000, false, '2026-11-22')
            ->assertCreated();
        $last = $this->fueling($jwt, $vehicle, 10450, 30000, true, '2026-11-23')
            ->assertCreated()->json('data.id');

        $this->withToken($jwt)->getJson("/api/v1/repasse-cases/$vehicle/fuel")
            ->assertOk()->assertJsonPath('data.records_count', 3)
            ->assertJsonPath('data.completed_intervals', 1)
            ->assertJsonPath('data.sampled_distance_km', 450)
            ->assertJsonPath('data.sampled_volume_ml', 50000)
            ->assertJsonPath('data.average_km_per_l_x1000', 9000)
            ->assertJsonPath('data.records.data.0.financial_entry_id', $last)
            ->assertJsonPath('data.records.data.0.interval_km_per_l_x1000', 9000);
        $this->assertDatabaseCount('repasse_case_financial_entries', 3);
        $this->assertDatabaseCount('repasse_case_fuel_records', 3);
        $this->assertDatabaseHas('repasse_case_fuel_records', [
            'financial_entry_id' => $first, 'tenant_id' => $tenant->id,
        ]);

        // A second partial after the last full cannot contaminate the average.
        $this->fueling($jwt, $vehicle, 10500, 10000, false, '2026-11-24')
            ->assertCreated();
        $this->withToken($jwt)->getJson("/api/v1/repasse-cases/$vehicle/fuel")
            ->assertJsonPath('data.average_km_per_l_x1000', 9000);
    }

    public function test_idempotent_retry_never_duplicates_financial_expense(): void
    {
        [$tenant, $actor, $jwt] = $this->actor('fuel-retry');
        $vehicle = $this->vehicle($tenant, $actor);
        $key = (string) Str::uuid();
        $first = $this->fueling($jwt, $vehicle, 10050, 35000, true,
            '2026-11-22', $key)->assertCreated()->json('data.id');
        $retry = $this->fueling($jwt, $vehicle, 10050, 35000, true,
            '2026-11-22', $key)->assertOk()
            ->assertJsonPath('created', false)->json('data.id');
        $this->assertSame($first, $retry);
        $this->assertDatabaseCount('repasse_case_financial_entries', 1);
        $this->assertDatabaseCount('repasse_case_fuel_records', 1);

        $this->fueling($jwt, $vehicle, 10050, 36000, true,
            '2026-11-22', $key)->assertStatus(409);
        $this->assertDatabaseCount('repasse_case_financial_entries', 1);
    }

    public function test_invalid_readings_and_wrong_finance_kind_never_create_money(): void
    {
        [$tenant, $actor, $jwt] = $this->actor('fuel-invalid');
        $vehicle = $this->vehicle($tenant, $actor);
        $this->fueling($jwt, $vehicle, 9999, 30000, true, '2026-11-21')
            ->assertUnprocessable()->assertJsonValidationErrors('fuel.odometer_km');
        $this->fueling($jwt, $vehicle, 10050, 0, true, '2026-11-21')
            ->assertUnprocessable()->assertJsonValidationErrors('fuel.volume_ml');
        $this->fueling($jwt, $vehicle, 10050, 10000, true, '2026-11-21',
            overrides: ['status' => 'planned'])->assertUnprocessable();
        $this->fueling($jwt, $vehicle, 10050, 10000, true, '2026-11-21',
            overrides: ['kind' => 'income'])->assertUnprocessable();
        $this->fueling($jwt, $vehicle, 10050, 10000, true, '2026-11-21',
            overrides: ['fuel' => [
                'odometer_km' => 10050, 'volume_ml' => 10000,
                'full_tank' => true, 'tenant_id' => 999,
            ]])->assertUnprocessable();
        $this->fueling($jwt, $vehicle, 10050, 15000, true, '2027-01-01')
            ->assertUnprocessable()->assertJsonValidationErrors('effective_on');
        $this->fueling($jwt, $vehicle, 10050, 15000, true, '2026-11-23',
            overrides: ['category' => 'Manutenção'])
            ->assertUnprocessable()->assertJsonValidationErrors('category');
        $this->withToken($jwt)->patchJson("/api/v1/repasse-cases/$vehicle", [
            'fuel_type' => 'gnv',
        ])->assertOk();
        $this->fueling($jwt, $vehicle, 10050, 15000, true, '2026-11-23')
            ->assertUnprocessable()->assertJsonValidationErrors('fuel');
        $this->withToken($jwt)->patchJson("/api/v1/repasse-cases/$vehicle", [
            'fuel_type' => 'flex',
        ])->assertOk();
        $this->assertDatabaseCount('repasse_case_financial_entries', 0);

        $this->fueling($jwt, $vehicle, 10200, 30000, true, '2026-11-23')
            ->assertCreated();
        $this->fueling($jwt, $vehicle, 10100, 10000, false, '2026-11-24')
            ->assertUnprocessable()->assertJsonValidationErrors('fuel.odometer_km');
        $this->withToken($jwt)->patchJson("/api/v1/repasse-cases/$vehicle", [
            'odometer_at_purchase_km' => 10300,
        ])->assertUnprocessable()->assertJsonValidationErrors('odometer_at_purchase_km');
    }

    public function test_voided_finance_expense_disappears_from_consumption_without_deletion(): void
    {
        [$tenant, $actor, $jwt] = $this->actor('fuel-void');
        $vehicle = $this->vehicle($tenant, $actor);
        $this->fueling($jwt, $vehicle, 10000, 30000, true, '2026-11-21')
            ->assertCreated();
        $entry = $this->fueling($jwt, $vehicle, 10200, 20000, true, '2026-11-22')
            ->assertCreated()->json('data.id');
        $this->withToken($jwt)->getJson("/api/v1/repasse-cases/$vehicle/fuel")
            ->assertJsonPath('data.completed_intervals', 1);
        $this->withToken($jwt)->postJson(
            "/api/v1/repasse-cases/$vehicle/finance/entries/$entry/void",
            ['reason' => 'Lançamento em duplicidade, estorno autorizado.']
        )->assertOk();
        $this->withToken($jwt)->getJson("/api/v1/repasse-cases/$vehicle/fuel")
            ->assertJsonPath('data.completed_intervals', 0)
            ->assertJsonPath('data.average_km_per_l_x1000', null)
            ->assertJsonPath('data.records_count', 1);
        $this->assertDatabaseCount('repasse_case_fuel_records', 2);
    }

    public function test_edit_readings_preserves_expense_and_audit_history(): void
    {
        [$tenant, $actor, $jwt] = $this->actor('fuel-correction');
        $vehicle = $this->vehicle($tenant, $actor);
        $this->fueling($jwt, $vehicle, 10000, 30000, true, '2026-11-21')
            ->assertCreated();
        $this->fueling($jwt, $vehicle, 10200, 20000, true, '2026-11-22')
            ->assertCreated();
        $fuelId = DB::table('repasse_case_fuel_records')
            ->orderByDesc('id')->value('id');

        $this->withToken($jwt)->patchJson(
            "/api/v1/repasse-cases/$vehicle/fuel/$fuelId", [
                'odometer_km' => 10300, 'volume_ml' => 25000,
                'full_tank' => true, 'reason' => 'Corrigido após conferir nota do posto.',
            ]
        )->assertOk()->assertJsonPath('changed', true);
        $this->withToken($jwt)->getJson("/api/v1/repasse-cases/$vehicle/fuel")
            ->assertJsonPath('data.sampled_distance_km', 300)
            ->assertJsonPath('data.sampled_volume_ml', 25000)
            ->assertJsonPath('data.average_km_per_l_x1000', 12000);
        $this->assertDatabaseHas('repasse_case_financial_events', [
            'event_type' => 'fuel_corrected',
        ]);
        $this->assertDatabaseCount('repasse_case_financial_entries', 2);
    }

    public function test_tenant_and_permission_isolation_and_disabled_vehicle(): void
    {
        [$tenantA, $ownerA, $jwtA] = $this->actor('fuel-alpha');
        $idA = $this->vehicle($tenantA, $ownerA);
        $this->fueling($jwtA, $idA, 10000, 30000, true, '2026-11-21')
            ->assertCreated();
        [$tenantB, $ownerB, $jwtB] = $this->actor('fuel-beta');
        $idB = $this->vehicle($tenantB, $ownerB);

        $this->withToken('invalid-token')->getJson("/api/v1/repasse-cases/$idA/fuel")->assertUnauthorized();
        $this->withToken($jwtB)->getJson("/api/v1/repasse-cases/$idA/fuel")
            ->assertNotFound();
        $this->withToken($jwtB)->getJson("/api/v1/repasse-cases/$idB/fuel")
            ->assertJsonPath('data.records_count', 0);
        $this->withToken($jwtB)->patchJson("/api/v1/repasse-cases/$idA", [
            'odometer_at_purchase_km' => 99999,
        ])->assertNotFound();

        $user = User::query()->create([
            'tenant_id' => $tenantB->id, 'name' => 'Sem permissão',
            'email' => 'fuel-no-permission@example.invalid',
            'password' => 'Senha-Teste1234!', 'email_verified_at' => now(),
            'is_active' => true,
        ]);
        $jwtNone = auth('api')->login($user);
        $this->withToken($jwtNone)->getJson("/api/v1/repasse-cases/$idB/fuel")
            ->assertForbidden();
        $this->withToken($jwtNone)->postJson(
            "/api/v1/repasse-cases/$idB/finance/entries", [
                'kind' => 'expense', 'status' => 'realized',
                'category' => 'Combustível', 'description' => 'Invasão',
                'amount_cents' => 3000, 'effective_on' => '2026-11-23',
                'fuel' => [
                    'odometer_km' => 10200, 'volume_ml' => 15000,
                    'full_tank' => true,
                ],
                'request_key' => (string) Str::uuid(),
            ]
        )->assertForbidden();
        $this->assertDatabaseCount('repasse_case_fuel_records', 1);
    }
}
