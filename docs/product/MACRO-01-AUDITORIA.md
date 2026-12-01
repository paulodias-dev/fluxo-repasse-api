# Macroentrega 01 — auditoria estática inicial e baseline parcial

Data 01/12/2026. Estado: **parcial, não certificada**. Escopo documental; nenhum código funcional alterado. Esta é uma auditoria dirigida, não uma inspeção integral nem homologação.

## Snapshots imutáveis
- [fluxo-repasse-api @ 6509462478d23557683dbf4a4e9b829bf42cc1af](https://github.com/paulodias-dev/fluxo-repasse-api/tree/6509462478d23557683dbf4a4e9b829bf42cc1af)
- [fluxo-repasse-app @ 23d13560fe00f8be601d10af906c5066dd07e942](https://github.com/paulodias-dev/fluxo-repasse-app/tree/23d13560fe00f8be601d10af906c5066dd07e942)
- [fluxo-repasse-flutter @ 5afcad4471debf37600b628c887566cc4e2ed38e](https://github.com/paulodias-dev/fluxo-repasse-flutter/tree/5afcad4471debf37600b628c887566cc4e2ed38e)
- [fluxo-repasse-admin @ 7199bb007ed4564281d76871ba49fed847f404c1](https://github.com/paulodias-dev/fluxo-repasse-admin/tree/7199bb007ed4564281d76871ba49fed847f404c1)

Inventários recursivos completos (arquivos/blob): API 393, React 3193, Flutter 193, Admin 23. AGENTS API, React e Flutter consultados; Admin retornou 404. A quantidade de arquivos não mede completude. Repositórios foram consultados por conector; checkout Git no ambiente local falhou por DNS. Não executados PHPUnit/MySQL, lint/build React, Flutter analyze/test ou testes Admin. Testes citados são **fontes escritas**, não resultados aprovados. Nenhum acesso a produção.

## Conflitos e prioridades confirmadas
- P0 identidade: PublicRegistrationService cria uma empresa por conta e rejeita convite para e-mail existente. AuthController retorna tenant_id único; AGENTS atuais proíbem seleção. Decisão 03 exige memberships, carteira pessoal e seleção autorizada pelo servidor. Não confiar tenant_id arbitrário.
- P0 ACL: CollaborationAccess e SharedVehicleController usam allow_write/include_history, não as permissões independentes acordadas. Manter o isolamento e não conceder privilégios por conexão.
- P0 integridade: VehicleFinanceController:159 exige UUID só para fuel e proíbe sem fuel; SharedVehicleController exige UUID. Generalizar idempotência sem duplicar entradas.
- P0 sociedades: VehiclePartnershipController calcula participação e projeção da venda por aportes, destrói linha de parceria. Não confundir com acordo versionado, aceite, distribuição do lucro/prejuízo e direitos após revogação. Acertos existentes são declarações externas, nunca transferências bancárias.
- P0 cobrança: CompanyBillingController:61 possui somente recorrência mensal; BillingApi Flutter só consulta overview. API Apple já possui challenge/login, mas Flutter auth_http_service/pubspec examinados não demonstram Apple. Não presumir homologação de lojas.
- P0 Admin: PlatformOperator valida apenas platform_admin; login Admin sem fluxo MFA identificado. PlatformVehicleController:160-175 disponibiliza foto ao operador global; requisito de acesso privado por padrão exige revisão e justificativa/auditoria específica. client.js guarda JWT no localStorage no modo lembrar; avaliar alternativa e risco XSS.
- P0 placa: RepasseCaseController:348 aceita ausência/null; Flutter exige placa no fluxo novo. Preservar legados e tornar regra de criação coerente.
- Reaproveitar: rotas FIPE/placa, frota, financeiro, fuel, controle de repasse, compartilhamento, chat, catálogo/billing Mercado Pago, BI, FCM e privacidade existentes, sujeitos a critérios e testes.

## Matriz de código MVP — leitura dirigida ampliada
61 requisitos (inclui auditoria/documentação); 3 gates externos e 27 futuros excluídos. Consolidação conservadora: Divergente se qualquer componente demonstra conflito; Parcial se algum componente contém evidência de cobertura parcial; Não verificado se insuficiente; nenhum requisito certificado integralmente. Contagem atualizada: {"Parcial":39,"Divergente":22}. Por célula (295 incluindo futuros e gates): {"Parcial":87,"Divergente":37,"Não verificado":77,"Futuro":94}. Células de código/adequação MVP: 189, {"Parcial":87,"Divergente":37,"Não verificado":65}. Esta classificação não é percentual de implementação.

| Macro | Total | Parcial | Divergente | Não verificado |
|---|---:|---:|---:|---:|
| 01 | 2 | 1 | 1 | 0 |
| 02 | 12 | 6 | 6 | 0 |
| 03 | 10 | 8 | 2 | 0 |
| 04 | 14 | 9 | 5 | 0 |
| 05 | 12 | 7 | 5 | 0 |
| 06 | 11 | 8 | 3 | 0 |

| ID | Macro | Requisito | Classificação | Referências consultadas ou inventariadas (ver nível na matriz JSON) |
|---|---|---|---|---|
| CORE-001 | 01 | Auditar as quatro mains | Parcial | api: routes/api.php / app: AGENTS.md; src/app/routing/PrivateRoutes.tsx / flutter: AGENTS.md; lib/app/router.dart / admin: src/main.jsx; src/client.js |
| CORE-002 | 01 | Consolidar documentação e contratos | Divergente | api: AGENTS.md / app: AGENTS.md / flutter: AGENTS.md / admin: src/main.jsx |
| IAM-001 | 02 | Cadastro e perfil progressivos | Divergente | api: app/Services/PublicRegistrationService.php; app/Http/Controllers/Api/V1/AuthController.php / app: src/app/modules/auth/components/Registration.tsx:15-59 / flutter: lib/features/auth/presentation/registration_page.dart:61-83 |
| IAM-002 | 02 | Login e recuperação de conta | Divergente | api: routes/api.php; app/Http/Controllers/Api/V1/AuthController.php:37-161; tests/Feature/AppleNativeAuthTest.php / app: src/app/modules/auth/components/Login.tsx; src/app/modules/auth/components/ForgotPassword.tsx / flutter: lib/features/auth/data/auth_http_service.dart:19-144; pubspec.yaml |
| IAM-003 | 02 | Primeiro veículo e convite | Parcial | app: src/app/routing/AppRoutes.tsx:23-61; src/app/modules/repasse/VehicleCreateWizard.tsx:35-162 / flutter: lib/features/auth/presentation/registration_page.dart; lib/features/operations/presentation/vehicle_form_page.dart |
| IAM-004 | 02 | Sessões e revogação | Parcial | api: app/Http/Controllers/Api/V1/AuthController.php:135-172; routes/api.php; AGENTS.md / flutter: AGENTS.md; lib/core/network/jwt_refresh_coordinator.dart; test/core/jwt_refresh_coordinator_test.dart |
| TNT-001 | 02 | Carteira pessoal e empresas | Divergente | api: app/Services/PublicRegistrationService.php; app/Services/CollaborationAccess.php:17-30 / app: AGENTS.md / flutter: AGENTS.md / admin: src/main.jsx; src/plans.jsx |
| TNT-002 | 02 | Seletor de espaços | Divergente | api: routes/api.php; app/Http/Controllers/Api/V1/AuthController.php:161-173 / app: AGENTS.md / flutter: AGENTS.md; lib/app/router.dart |
| TNT-003 | 02 | Membros e permissões | Divergente | api: app/Services/PublicRegistrationService.php; routes/api.php / app: src/app/modules/repasse/AccessRolesPage.tsx; src/app/modules/auth/components/InvitationAccept.tsx / flutter: lib/features/collaboration/presentation/invite_token_page.dart / admin: src/companies.jsx; src/company360.jsx |
| VEH-001 | 02 | Cadastro por FIPE e guiado | Divergente | api: app/Http/Controllers/Api/V1/RepasseCaseController.php:338-440; app/Services/VehicleLookupService.php:18-39 / app: src/app/modules/repasse/VehicleCreateWizard.tsx:35-162 / flutter: AGENTS.md; lib/app/router.dart:204-245; test/features/operations/vehicle_form_purchase_test.dart |
| VEH-002 | 02 | Carteira e Veículo 360 | Parcial | api: app/Http/Controllers/Api/V1/RepasseCaseController.php:34-64; routes/api.php / app: src/app/routing/PrivateRoutes.tsx:52-59 / flutter: lib/app/router.dart:114-121; lib/features/operations/presentation/vehicle_detail_page.dart |
| VEH-003 | 03 | Ciclo de vida e venda | Parcial | api: app/Http/Controllers/Api/V1/RepasseCaseController.php:198-309; app/Services/CompanyPlan.php / app: AGENTS.md; src/app/modules/repasse/VehicleCloseoutDialog.tsx / flutter: lib/features/operations/presentation/vehicle_detail_page.dart; lib/features/operations/domain/vehicle_status.dart |
| VEH-004 | 02 | Fotos e documentos privados | Parcial | api: app/Http/Controllers/Api/V1/CaseEvidenceController.php:46-144; app/Services/MediaStorage.php:17-157 / app: src/app/modules/repasse/VehicleDetailPage.tsx; src/app/modules/repasse/VehiclePhotoMini.tsx / flutter: lib/features/collaboration/presentation/documents_page.dart; lib/features/collaboration/presentation/private_file.dart |
| VEH-005 | 03 | Abastecimento e consumo | Divergente | api: app/Services/VehicleFuelTracking.php:34-212; app/Http/Controllers/Api/V1/VehicleFinanceController.php:146-208; tests/Feature/VehicleFuelTrackingTest.php / app: src/app/modules/repasse/VehicleFinance360Panel.tsx; src/app/modules/repasse/VehicleDetailPage.tsx; src/app/modules/repasse/financeApi.ts / flutter: AGENTS.md; lib/app/router.dart:244-253; test/features/operations/fuel_tracking_test.dart |
| VEH-006 | 03 | Agenda, manutenção e checklist | Parcial | api: app/Http/Controllers/Api/V1/VehicleAgendaController.php:20-151; app/Http/Controllers/Api/V1/ChecklistWorkspaceController.php:21-185 / app: src/app/modules/repasse/AgendaPage.tsx; src/app/modules/repasse/ChecklistPage.tsx / flutter: lib/features/operations/data/operations_api.dart:158-265 |
| FIN-001 | 03 | Despesas e receitas | Divergente | api: app/Http/Controllers/Api/V1/VehicleFinanceController.php:46-56,146-169; app/Http/Controllers/Api/V1/SharedVehicleController.php:111-128 / app: src/app/modules/repasse/VehicleFinance360Panel.tsx:19-46,127-211,397-429 / flutter: AGENTS.md; lib/features/operations/presentation/finance_entry_page.dart |
| FIN-002 | 03 | Contas a pagar e receber | Parcial | api: app/Http/Controllers/Api/V1/VehicleFinanceController.php:284-330; app/Services/VehicleFinanceWorkspace.php:136-149 / app: src/app/modules/repasse/VehicleFinance360Panel.tsx:19-46,142-161 / flutter: lib/features/operations/presentation/finance_entry_page.dart |
| FIN-003 | 03 | Rentabilidade e capital | Parcial | api: app/Http/Controllers/Api/V1/VehiclePortfolioController.php:24-76; app/Http/Controllers/Api/V1/NativeBiController.php:14-55 / app: src/app/modules/repasse/VehicleFinance360Panel.tsx / flutter: lib/features/operations/domain/operations_models.dart |
| FIN-004 | 03 | Simulação comercial | Parcial | api: app/Services/ScenarioPlanner.php:65-146,182-222; app/Http/Controllers/Api/V1/VehiclePortfolioController.php:70-76 / app: src/app/modules/repasse/financeApi.ts:59-87; src/app/modules/repasse/VehicleDetailPage.tsx:28,238-250 / flutter: lib/features/operations/presentation/vehicle_detail_page.dart |
| FIN-005 | 03 | Cancelamento e estorno | Parcial | api: app/Http/Controllers/Api/V1/VehicleFinanceController.php:230-266 / app: src/app/modules/repasse/VehicleFinance360Panel.tsx:9,49,142,386-429 / flutter: lib/features/operations/presentation/finance_entry_page.dart |
| FIN-006 | 03 | Dashboard financeiro e relatórios | Parcial | api: app/Http/Controllers/Api/V1/VehiclePortfolioController.php:24-76; app/Services/VehicleFinanceWorkspace.php:136-208; app/Http/Controllers/Api/V1/VehicleFinanceController.php:368-404 / app: src/app/pages/dashboard/DashboardWrapper.tsx:82-129 / flutter: lib/features/home/presentation/home_page.dart:46-58,199-211,305-311 |
| COL-001 | 04 | Compartilhamento e convite externo | Parcial | api: app/Http/Controllers/Api/V1/VehicleCollaborationController.php:22-116; tests/Feature/CrossTenantCollaborationTest.php:126-179 / app: src/app/routing/PrivateRoutes.tsx:54-58 / flutter: lib/app/router.dart:160-217 |
| COL-002 | 04 | Matriz de acesso por veículo | Divergente | api: app/Services/CollaborationAccess.php:39-54; app/Http/Controllers/Api/V1/SharedVehicleController.php:28-72; app/Http/Controllers/Api/V1/VehicleCollaborationController.php:91-100 / app: src/app/modules/repasse/VehicleCollaborationPanel.tsx; AGENTS.md / flutter: lib/app/router.dart:177-209 |
| COL-003 | 04 | Revogação segura | Parcial | api: routes/api.php; tests/Feature/CrossTenantCollaborationTest.php:177-203; app/Services/CollaborationAccess.php:57-88 / app: src/app/modules/repasse/VehicleCollaborationPanel.tsx; src/app/modules/repasse/ConnectionsPage.tsx / flutter: lib/features/collaboration/presentation/vehicle_collaborators_page.dart; lib/features/collaboration/data/chat_stream.dart |
| COL-004 | 04 | Transferência de ficha | Parcial | api: app/Http/Controllers/Api/V1/VehicleCollaborationController.php:91-116; tests/Feature/CrossTenantCollaborationTest.php:204-217 / app: src/app/modules/repasse/TransferredHistoryPage.tsx / flutter: lib/features/collaboration/presentation/transfer_history_page.dart |
| SOC-001 | 04 | Ativar sociedade opcional | Divergente | api: app/Http/Controllers/Api/V1/VehiclePartnershipController.php / app: src/app/modules/repasse/VehiclePartnershipPanel.tsx:65-116 / flutter: lib/app/router.dart |
| SOC-002 | 04 | Versionar acordos | Divergente | api: app/Http/Controllers/Api/V1/VehiclePartnershipController.php / app: src/app/modules/repasse/VehiclePartnershipPanel.tsx:75-83 / flutter: lib/features/operations/presentation/vehicle_detail_page.dart |
| SOC-003 | 04 | Aportes e reembolsos | Divergente | api: app/Http/Controllers/Api/V1/VehiclePartnershipController.php; app/Services/CollaborationAccess.php:131-145 / app: src/app/modules/repasse/VehiclePartnershipPanel.tsx:65-116 / flutter: lib/features/operations/presentation/vehicle_detail_page.dart |
| SOC-004 | 04 | Distribuir resultado gerencial | Divergente | api: app/Http/Controllers/Api/V1/VehiclePartnershipController.php / app: src/app/modules/repasse/VehiclePartnershipPanel.tsx:105-117 / flutter: lib/features/operations/domain/operations_models.dart |
| SOC-005 | 04 | Prestação de contas e acertos | Parcial | api: app/Services/ControlledRepasseService.php:66-142; app/Http/Controllers/Api/V1/VehicleAccountabilityController.php:29-63,184-204 / app: AGENTS.md; src/app/modules/repasse/ControlledRepasseWorkspace.tsx / flutter: lib/features/operations/presentation/vehicle_detail_page.dart |
| NET-001 | 04 | Conexões, busca e favoritos | Parcial | api: app/Http/Controllers/Api/V1/ConnectionsController.php:17-32,62-150; tests/Feature/CrossTenantCollaborationTest.php:72-110 / app: src/app/routing/PrivateRoutes.tsx:54-56 / flutter: lib/app/router.dart:160-169 |
| NET-002 | 04 | Chat individual e por veículo | Parcial | api: app/Http/Controllers/Api/V1/ConversationsController.php:84-232; routes/api.php / app: src/app/modules/repasse/ConnectionsPage.tsx; src/app/modules/repasse/collaborationApi.ts / flutter: lib/app/router.dart:168-169; AGENTS.md |
| NET-003 | 04 | Bloqueio e denúncia | Parcial | api: app/Http/Controllers/Api/V1/ConnectionsController.php:62-83,152-159; routes/api.php / app: src/app/routing/PrivateRoutes.tsx / flutter: lib/app/router.dart |
| PLN-001 | 05 | Catálogo de planos e cotas | Parcial | api: app/Services/CompanyPlan.php:12-47; app/Http/Controllers/Api/V1/PlatformBillingController.php:68-94; tests/Feature/PlatformBillingTest.php:32-66 / app: src/app/modules/repasse/BillingPanel.tsx:5-70 / flutter: lib/features/auth/data/billing_api.dart:13-24 / admin: src/plans.jsx:42-107 |
| PLN-002 | 05 | Upgrade, downgrade e cancelamento | Divergente | api: app/Http/Controllers/Api/V1/CompanyBillingController.php:27-83; app/Services/CompanyPlan.php / app: src/app/modules/repasse/BillingPanel.tsx:26-70 / flutter: lib/features/auth/data/billing_api.dart |
| PLN-003 | 05 | Oferta contextual e comparação | Parcial | api: app/Services/CompanyPlan.php / app: src/app/modules/repasse/BillingPanel.tsx:10-70 / flutter: lib/features/auth/data/billing_api.dart |
| BIL-001 | 05 | Mercado Pago Web | Divergente | api: app/Http/Controllers/Api/V1/CompanyBillingController.php:27-68; app/Services/MercadoSubscriptions.php:30-89; tests/Feature/PlatformBillingTest.php:45-66 / app: src/app/modules/repasse/BillingPanel.tsx:42-70 / admin: src/plans.jsx:54-107 |
| BIL-002 | 05 | Compras e assinaturas nativas | Divergente | api: routes/billing.php / flutter: lib/features/auth/data/billing_api.dart; pubspec.yaml |
| BIL-003 | 05 | Reconciliação e histórico comercial | Parcial | api: app/Services/MercadoSubscriptions.php:55-89; app/Http/Controllers/Api/V1/PlatformBillingController.php:157-161 / app: src/app/modules/repasse/BillingPanel.tsx / flutter: lib/features/auth/data/billing_api.dart / admin: src/company360.jsx; src/management.jsx |
| ADM-001 | 05 | RBAC e MFA administrativo | Divergente | api: app/Http/Middleware/PlatformOperator.php:10-13; routes/billing.php / admin: src/main.jsx:74,182-189 |
| ADM-002 | 05 | Usuário 360 e Empresa 360 | Divergente | api: app/Http/Controllers/Api/V1/PlatformBillingController.php:12-42; app/Http/Controllers/Api/V1/PlatformVehicleController.php:160-175; routes/billing.php / admin: src/main.jsx:5-8; src/company360.jsx; src/activity.jsx |
| ADM-003 | 05 | Configuração comercial e gateways | Parcial | api: app/Http/Controllers/Api/V1/PlatformBillingController.php:68-94,128-151; routes/billing.php / admin: src/plans.jsx:54-107; src/gateways.jsx |
| ADM-004 | 05 | Feature flags e saúde básica | Parcial | api: routes/api.php / admin: src/management.jsx:27-45; src/main.jsx:5-8 |
| BI-001 | 05 | Dashboard SaaS e métricas básicas | Parcial | api: app/Http/Controllers/Api/V1/PlatformAnalyticsController.php:60-112,155-211 / admin: src/main.jsx:5; src/dashboard.jsx; test/biMetrics.test.js |
| BI-002 | 03 | Dashboard adaptativo do cliente | Parcial | api: app/Http/Controllers/Api/V1/NativeBiController.php:11-55 / app: src/app/pages/dashboard/DashboardWrapper.tsx:82-129 / flutter: lib/features/home/presentation/home_page.dart:46-58,199-211,305-311 |
| INT-001 | 02 | FIPE resiliente | Parcial | api: app/Services/VehicleLookupService.php:14-39,107-135,248-316 / app: src/app/modules/repasse/vehicleCatalogApi.ts / flutter: lib/features/operations/data/operations_api.dart |
| INT-002 | 04 | Notificação interna e push | Parcial | api: routes/api.php; app/Services/CollaborationAccess.php:123-145; app/Services/NativePushDelivery.php / app: src/app/modules/repasse/collaborationApi.ts / flutter: AGENTS.md; lib/features/mobile/application/mobile_push_controller.dart; lib/core/platform/invite_links.dart |
| INT-003 | 04 | E-mail transacional | Parcial | api: app/Services/PublicRegistrationService.php |
| INT-004 | 02 | Storage privado | Parcial | api: app/Services/MediaStorage.php:17-157; app/Http/Controllers/Api/V1/CaseEvidenceController.php:46-144 / app: src/app/modules/repasse/VehicleDetailPage.tsx / flutter: lib/features/collaboration/presentation/private_file.dart |
| SEC-001 | 06 | Privacidade e direitos | Parcial | api: routes/api.php; app/Services/PublicRegistrationService.php; app/Services/PrivacyProfileClosure.php / app: src/app/modules/profile/components/account/Account.tsx / flutter: lib/features/auth/data/auth_http_service.dart / admin: src/main.jsx |
| SEC-002 | 06 | Auditoria de segurança transversal | Divergente | api: app/Services/CollaborationAccess.php; tests/Feature/CrossTenantCollaborationTest.php; tests/Feature/SaasTenantIsolationTest.php / app: src/app/routing/PermissionRoute.tsx; src/app/modules/auth/core/Auth.tsx / flutter: lib/core/security/token_vault.dart; lib/core/network/jwt_refresh_coordinator.dart / admin: src/client.js:38-62; src/main.jsx:74,182-189 |
| SEC-003 | 06 | Resiliência e incidentes | Parcial | api: app/Http/Controllers/Api/V1/ReadinessController.php:13-43; routes/api.php / admin: src/management.jsx |
| UX-001 | 06 | Design System e navegação | Parcial | app: AGENTS.md; src/app/routing/PrivateRoutes.tsx / flutter: AGENTS.md; lib/core/theme/app_theme.dart / admin: src/style.css; src/bi.css |
| UX-002 | 06 | Estados de interface e rascunhos | Parcial | app: src/app/modules/repasse/VehicleCreateWizard.tsx:43-162; src/app/modules/repasse/VehicleFinance360Panel.tsx:159-186,397-429 / flutter: lib/core/widgets/async_state.dart:3-58 |
| UX-003 | 06 | Acessibilidade, localização e desempenho | Parcial | app: src/app/modules/auth/components/Registration.tsx:140-202; AGENTS.md / flutter: AGENTS.md; lib/features/auth/presentation/registration_page.dart:61-83,145-173 / admin: src/style.css |
| UX-004 | 06 | Paridade funcional por canal | Divergente | app: src/app/routing/PrivateRoutes.tsx / flutter: lib/app/router.dart; lib/features/operations/data/operations_api.dart; lib/features/auth/data/billing_api.dart |
| GRW-001 | 05 | Instrumentar ativação e cobrança | Parcial | api: app/Services/PublicRegistrationService.php; app/Http/Controllers/Api/V1/PlatformAnalyticsController.php / app: src/app/modules/auth/components/Registration.tsx / flutter: lib/features/auth/presentation/registration_page.dart / admin: src/dashboard.jsx |
| MKT-001 | 06 | Presença pública e ASO inicial | Divergente | app: src/app/routing/AppRoutes.tsx:44-65 / flutter: lib/app/router.dart |
| QA-001 | 06 | Testes automatizados e contratos | Parcial | api: tests/Feature/CrossTenantCollaborationTest.php; tests/Feature/PlatformBillingTest.php / flutter: test/features/operations/fuel_tracking_test.dart; test/core/jwt_refresh_coordinator_test.dart / admin: test/client.test.js; test/biMetrics.test.js |
| QA-002 | 06 | Seeders de demonstração | Parcial | api: database/seeders/DatabaseSeeder.php:9-18; database/seeders/SaasDemoSeeder.php:24-97,121-160 |
| QA-003 | 06 | Fechamento do código | Parcial | api: docs/openapi.yaml:1-18,74-91,1671-1716; AGENTS.md / app: AGENTS.md / flutter: AGENTS.md / admin: src/main.jsx |

## Percentual de código
**Não determinado com evidência suficiente.** Pesos por requisito continuam nulos, conforme baseline. 0/61 certificados pelo Definition of Done neste ambiente não equivale a 0% de código implementado. Não usar quantidade de arquivos, PRs, presença de controller ou classificação parcial como percentual. Após leitura integral e execução de testes, fixar marcos objetivos e pesos antes de aplicar fórmula ponderada; reportar baseline main separadamente do código em PR. Não considerar homologação externa no percentual de código.

## Próxima ação obrigatória
Completar auditoria dos fluxos e testes com checkout autorizado (sem produção), registrar resultados por SHA, aprovar pesos por requisito, reconciliar dependências e recalibrar macroentregas. Priorizar Macro 02 identidade/tenant/placa antes de sociedades e cobrança; não iniciar implementação funcional nesta PR. Preservar regras legadas de segurança até novo contrato implementado, migrado e testado. Escopo futuro permanece desabilitado.


## Complemento de evidências
- Web AppRoutes.tsx 23–61 preserva convite por token, porém rotas públicas levam à autenticação; páginas comerciais aprovadas não foram identificadas na rota principal.
- Cadastro Web Registration.tsx exige company_name, Flutter registration_page envia companyName. API valida placa opcional, com proteção de duplicidade quando presente (RepasseCaseController 338–440).
- MediaStorage abstrai disco, fallback, mirror e hash; CaseEvidenceController valida arquivos/cota e download protegido. A revisão de exceção administrativa permanece necessária.
- VehicleFinanceController realize 284–330 muda previsto para realizado integral; VehicleFinanceWorkspace reporta ambos. VehiclePortfolioController/NativeBiController calculam resultados conhecidos e projetados. Não confundir venda com recebimento efetivo.
- ConnectionsController remove (152–159) marca blocked, embora denúncia/moderação ainda não demonstradas. Não classificar bloqueio como inexistente.
- API/Flutter já possuem abastecimentos; Web VehicleFinance360Panel, VehicleDetailPage e financeApi consultados não contêm referências ao contrato fuel. Manter despesa única e acrescentar paridade somente em macro funcional autorizada.
- SaasDemoSeeder gera empresas e participantes fictícios, DatabaseSeeder restringe demo a local/testing; não executar seed em produção. Swagger presente, cobertura integral pendente.
- Foram consultados os check-runs dos quatro commits: total_count=0 em todos. Não há evidência de execução CI nesses endpoints, e nenhum teste foi executado por esta auditoria. Não confundir com inexistência de testes escritos.

## PRs documentais
- API #66: https://github.com/paulodias-dev/fluxo-repasse-api/pull/66
- Web #62: https://github.com/paulodias-dev/fluxo-repasse-app/pull/62
- Flutter #9: https://github.com/paulodias-dev/fluxo-repasse-flutter/pull/9
- Admin #2: https://github.com/paulodias-dev/fluxo-repasse-admin/pull/2
Todos abertos, não draft, sem merge. Baseline de código permanece nos SHAs auditados; documento em PR não conta como integração na main.
