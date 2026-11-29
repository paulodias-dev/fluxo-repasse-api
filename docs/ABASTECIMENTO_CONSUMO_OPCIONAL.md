# Abastecimentos opcionais — contrato seguro e cálculo de consumo

Data: 28/11/2026. Este documento complementa o cadastro e o Financeiro 360, **sem alterar as rotas/JSON legados do React Web** quando o recurso não é usado.

## Dados novos

- `repasse_cases.odometer_at_purchase_km` — inteiro anulável (0..9.999.999).
- `repasse_cases.fuel_type` — enum de string anulável (gasolina/etanol/flex/diesel/gnv/hibrido/eletrico/outro).
- `repasse_case_fuel_records` — tabela tenant-scoped com FK **única** para `repasse_case_financial_entries`, quilometragem, volume_ml, full_tank, request_key UUID, hash de intenção, autor e timestamps.
- Migração `2026_11_28_010000_add_vehicle_fuel_tracking.php` é **aditiva**. Registros legados ficam nulos; nenhum dado é criado automaticamente.

## Registrar abastecimento

Reutilizar o POST original `/api/v1/repasse-cases/{case}/finance/entries`. Os campos opcionais adicionais são:

```json
{
  "kind": "expense",
  "status": "realized",
  "category": "Combustível",
  "description": "Abastecimento",
  "amount_cents": 18500,
  "effective_on": "2026-11-27",
  "request_key": "f8d0b4a0-2e2d-4cd1-a2ca-cf6e58df9274",
  "fuel": {
    "odometer_km": 78500,
    "volume_ml": 35500,
    "full_tank": true
  }
}
```

A despesa e a medição são inseridas NA MESMA transação. Em retry com a mesma chave/conteúdo, retorna 200 e `created=false` com o ID original; em primeiro envio, 201 e `created=true`. UUID reutilizado com conteúdo diferente retorna 409. Se não houver `fuel`, o contrato antigo continua igual, e `request_key` continua reservado para abastecimentos.

`volume_ml=35500` significa **35,500 litros**. A API **não** usa número real/flutuante. O posto, combustível específico de cada tanque e dados financeiros do veículo não são preenchidos por IA. GNV e elétricos ficam fora deste cálculo em litros; demandam unidade própria.

## Consultar, calcular e corrigir

- GET `/api/v1/repasse-cases/{case}/fuel?page=N` devolve `records_count`, `total_volume_ml`, `total_cost_cents`, `completed_intervals`, `sampled_distance_km`, `sampled_volume_ml`, `average_km_per_l_x1000` (anulável) e `records` paginados a cada 20, sem dados de outros tenants.
- PATCH `/api/v1/repasse-cases/{case}/fuel/{fuelRecord}` permite corrigir `odometer_km`, `volume_ml`, `full_tank` com `reason` obrigatório (5..500 caracteres). A despesa NÃO é alterada; cria evento `fuel_corrected` com antes/depois e motivo.
- Registros cujos lançamentos financeiros foram estornados/substituídos saem da média e do total de abastecimentos ativos, mas permanecem na trilha de auditoria financeira.

**Regra de cálculo:** a primeira medição `full_tank=true` é somente referência inicial. Até o próximo `full_tank=true`, somar todos os volumes parciais e o volume do fechamento. `km/L = (km_final - km_inicial) / (litros_parciais + litros_fechamento)`. Agregar distância/volume de intervalos completos, sem média das médias. Armazenar a média em `km/L x 1000` inteiro (ex. 9,00 km/L = 9000). Sem dois cheios e distância positiva, retornar null, nunca 0 ou um palpite. O hodômetro nunca pode retroceder na sequência cronológica.

**Exemplo:** compra aos 10.000 km, cheio aos 10.000 km (40 L, apenas baseline), parcial aos 10.150 km (20 L), cheio aos 10.450 km (30 L) = 450 / 50 = 9,00 km/L. Um parcial posterior não entra na média até fechar outro intervalo.

## Preservação do React Web

O React continua usando exatamente os mesmos endpoints e payloads de despesas, categorias e veículos. Campos opcionais extras na resposta do GET de veículo são aditivos; não alteram os existentes. Sem migração executada e sem testes de regressão no React/API, NÃO realizar merge/deploy na base que está atendendo o PWA.

## Gates e limitações

- PHPUnit feature: casos legados com campo ausente, coerência por veículo, parcial+cheio, retry UUID, 409, 422, estorno, retificação de leitura, 401/403/404 e dois tenants distintos. **Testes escritos, não executados neste executor**.
- Composer/Pint, QA SQLite e MySQL 8, N+1/volume histórico, refresh da Web e Flutter, permissões e idempotência sob concorrência são gates antes de produção.
- **A correção do valor financeiro via `replace` invalida o lançamento anterior e retira sua medição da média**, preservando histórico. Caso essa operação seja desejada para abastecimentos, a próxima entrega deve criar uma UI/contrato explícito de retificação conjunta (sem transferir metadados de outro gasto silenciosamente).
- Não há cálculo para combustível misto por tanque, GNV, kWh, custo por km, alerta automático de manutenção ou previsão de autonomia nesta macro. Esses são módulos posteriores para não inflar o MVP.
