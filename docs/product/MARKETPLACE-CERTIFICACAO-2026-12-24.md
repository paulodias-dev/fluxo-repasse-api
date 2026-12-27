# Marketplace — certificação técnica e regressões (24/12/2026)

## Linha de base e abrangência

As três macroentregas do plano de 24/12/2026 estão integradas em main. Esta rodada não amplia o produto nem implica homologação. Foram auditados os pontos de integração relevantes e os testes existentes dos quatro repositórios, em snapshots dos seguintes commits:

| Repositório | Macro 03 mesclada | Commit main auditado |
|---|---:|---|
| fluxo-repasse-api | #115 | ad494e085fe0bdd1022e20df61a6a1e9065909a9 |
| fluxo-repasse-admin | #34 | aa38dc82a22a8892ede87f873dd79da6dfaf9262 |
| fluxo-repasse-app | #104 | 20dce6ea21bb8501d2c00acffa527e89db9ed9ad |
| fluxo-repasse-flutter | #49 | b0a0a21ce2d50d1abe587a3ed67390b285d036b1 |

## Regressões tratadas na rodada

- React/PWA: só exibir mensagens após contexto e leitura autorizados; HTTP 401/403/404 ou SSE revoked elimina histórico local, rascunho, anexo, relato e contexto, interrompe polling/SSE e remove o resumo local da conversa; respostas tardias e downloads não restauram dados. Revalidar contexto comercial no polling. HTTP 409 continua significando restrição de escrita, não revogação de leitura.
- Flutter: reconhecer ApiFailure convertido pela camada guard do cliente SSE, invalidar geração de operações, limpar histórico, metadados, rascunho, anexo e chave de tentativa, revalidar contexto no retorno ao app e periodicamente. Conflito comercial preserva leitura. Não confundir correção de consumo com mudança de contrato.
- Admin: associar resultados a sessão, fila, filtro, página e revisão; evitar renderizar o payload de overview como array de denúncias/anúncios, misturar decisões de filas ou reaproveitar foto após revisão. API permanece fonte de autorização.
- API: impedir retry de interesse com membership removido, excluir contatos revogados da listagem e tornar o restante somente leitura se um participante perder ACL. Ampliar MarketplaceTest com isolamento do contexto/stream, retry idempotente, reutilização indevida de chave, anexos proibidos, restrição comercial e revogação do membership. Preserva contrato e migrations; endurece a autorização sem alterar registros existentes.

## Execução real

| Gate | Resultado local |
|---|---|
| Admin — npm test | 31/31 passaram (30 na linha de base + 1 regressão). |
| React — npm run qa:release | 90 testes passaram; dois arquivos não carregaram por ausência de TypeScript (92 entradas reportadas). |
| React — node --experimental-strip-types --test scripts/qa-marketplace*.test.mjs | 6/6 passaram, incluídos nos 90 acima; testes de lógica/contrato e transporte simulado, não browser/E2E. |
| React — npm run qa:marketplace | Bloqueado no GET health, não há serviço local acessível. |
| API — bash scripts/qa-preflight.sh | Bloqueado: PHP, Composer, APP_KEY/.env e vendor ausentes. Feature PHPUnit não executada. |
| Flutter — python -m unittest -v test_ios_target (em tool/) | 5/5 passaram; somente ferramenta de alvo iOS, não Dart, dispositivo ou build. |
| React/Admin — npm ci --offline --ignore-scripts --no-audit --no-fund | Bloqueado pelo cache incompleto (sem dependências para build). |
| Flutter analyze/test/build; API PHPUnit/Pint; web lint/typecheck/build; integração real e dispositivos | Não executados. |

## Reprodução e critérios de saída

Usar checkouts integrais, ambiente descartável sem dados reais e dependências instaladas pelos lockfiles. No backend, configurar .env de teste, chave de app e JWT, banco e storage próprios; revisar migrations aditivas e executar o preflight. Não usar banco de produção, migrate:fresh ou credenciais reais.

1. API: executar php artisan test --filter=MarketplaceTest, suíte completa, Pint em modo check e testes de concorrência com MySQL. Confirmar inclusão de JWT, MFA e permissões de moderador.
2. React: npm ci, npm run qa:release, npm run lint e npm run build. Com API local: QA_MARKETPLACE_BASE_URL=http://127.0.0.1:8000 npm run qa:marketplace. O smoke anônimo faz somente GET de health/readiness/vitrine/filtros/rotas protegidas, valida allowlist de campos e rejeita origem externa. Não substitui a suíte autenticada; uma vitrine vazia não comprova fotos ou anúncios existentes.
3. Admin: npm ci, npm test, npm run build. Navegar entre indicadores e filas rapidamente; validar filtros, fotos consentidas, motivos e autorização real, revisão e denúncias.
4. Flutter: flutter pub get, flutter analyze, flutter test e build no ambiente de release. Testar em Android e iOS físicos, temas claro/escuro, retorno de background, troca de sessão, bloqueio, revogação, deep link e push.
5. Integração: duas empresas proprietária/compradora, terceira empresa sem ACL e moderador; veículo e foto sintéticos. Criar rascunho, anexar foto, enviar, aprovar, buscar em ambos os clientes, favoritar duas vezes, iniciar interesse duas vezes, enviar e repetir chave, impedir anexo, denunciar, restringir, conferir histórico somente leitura, pausar e testar 404 de anúncio/foto. Revogar membership e confirmar que todas as interfaces e SSE descartam dados e não restauram respostas atrasadas. Verificar métricas, trilha e ausência de grants/acesso financeiro. Validar expiração, venda, foto reclassificada e storage self-hosted.
6. Rollout: backup verificável de MySQL e storage, migrations revisadas, API antes dos clientes, rollback de aplicação preservando registros/auditoria. Nenhum merge automático, deploy ou mudança externa nesta rodada.

## Evolução

Planejamento da iniciativa: 45% + 35% + 20% = 100% das macroentregas de código integradas; não equivale a 100% dos critérios de aceite, nem do produto global. Correções de certificação propostas em branches separadas. Status de homologação: BLOQUEADA pelos gates acima, sem índice fictício de prontidão. Próxima etapa: executar gates no ambiente equipado e homologação cross-platform, sem antecipar novas funcionalidades.

## Continuidade após merge

A [rodada de homologação integrada](MARKETPLACE-HOMOLOGACAO-INTEGRADA-2026-12-24.md) registra a linha de base pós-merge, o novo runner HTTP autenticado e as evidências reais/bloqueios. Reutilizar os gates existentes sem misturar o banco PHPUnit com o banco HTTP de QA.
