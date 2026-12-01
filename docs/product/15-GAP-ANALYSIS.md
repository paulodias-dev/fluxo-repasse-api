# 15 — Gap Analysis e plano de auditoria

> **Atualização Macro 01:** os estados iniciais deste documento são a baseline estratégica de origem. Consulte [MACRO-01-AUDITORIA.md](MACRO-01-AUDITORIA.md), [AUDIT-MATRIX.json](AUDIT-MATRIX.json) e [BACKLOG.json](BACKLOG.json) para o levantamento estático atualizado, sem certificação integral nem percentual real. Pesos continuam a definir.

**Fluxo Repasse | Master Product Plan v1.0 | 01/12/2026**

## Estado desta análise
Baseline documental retrospectiva. A fase atual não realizou nova leitura integral dos quatro códigos, não verificou os SHAs atuais, não executou testes e não certificou funcionalidades. Percentual real de código: **não determinado**. Homologação e publicação: **não certificadas nesta etapa**. Todas as linhas do backlog começam “Não verificado”, inclusive quando existe indício documental de implementação.

## Evidências documentais anteriormente identificadas
| Área | Indício (não certificação) | Verificação necessária |
|---|---|---|
| API JWT, Google, multiempresa | README e estrutura anterior | token, sessão, identidade universal, tenant, Policies e testes de negação |
| Gestão e Veículo 360 | Base API, React e Flutter descrita | ciclo, placa, cadastro FIPE/manual, documentos, quotas, paridade |
| Financeiro | Controllers/serviços e documentação anterior | cálculo, previsto/realizado, autor/pagador, estorno, concorrência, acertos |
| Colaboração | API docs/MACRO_60_CONEXOES_COLABORACAO.md | ACL, convites, SSE, transferência, histórico, revogação, isolamento |
| Sociedades | Estruturas identificadas; documentação anterior apontava acertos como evolução | ler main e validar versões de acordo, aportes, saldos e prestação; não presumir ausência |
| Planos | API docs/API_PLANOS_ASSINATURAS.md | cota ativo/foto, null/zero, Free, ciclo anual, benefícios, grandfathering |
| Mercado Pago | Documentação anterior de checkout/webhook | reconciliação, assinatura real, estorno, ambiente, idempotência e entitlement |
| BI | API docs/MACRO_61_PLATFORM_BI.md | MRR vs confirmado, eventos históricos, agregação, sandbox e autorização |
| Flutter | README/docs/ROADMAP.md | build real, paridade, OAuth, FCM, secure storage, iOS/Android e lojas |
| Admin | README e src/plans.jsx anteriormente identificados | RBAC, MFA, cotas, BI, auditoria, credenciais, feature flags |
| Zap Car | Novo requisito estratégico | validar se já existe trabalho recente; contrato e catálogo não verificados |
| Marketplace/serviços | Escopo futuro aprovado | preservar stand-by histórico como referência, confrontar com versão atual; não ativar antes do marco |

Referências documentais anteriormente consultadas (confirmar paths e conteúdo em main atual):
- https://github.com/paulodias-dev/fluxo-repasse-api/blob/main/docs/API_PLANOS_ASSINATURAS.md
- https://github.com/paulodias-dev/fluxo-repasse-api/blob/main/docs/MACRO_60_CONEXOES_COLABORACAO.md
- https://github.com/paulodias-dev/fluxo-repasse-api/blob/main/docs/MACRO_61_PLATFORM_BI.md
- https://github.com/paulodias-dev/fluxo-repasse-flutter/blob/main/docs/ROADMAP.md
- https://github.com/paulodias-dev/fluxo-repasse-admin/blob/main/README.md
- https://github.com/paulodias-dev/fluxo-repasse-admin/blob/main/src/plans.jsx

## Roteiro obrigatório da Macro 01
1. Confirmar acesso e branch default/main, SHA, data, AGENTS.md, README, docs, PRs abertos, mudanças do proprietário e configurações sem ler segredos. Registrar referência exata.
2. API: percorrer rotas, migrations/models, controllers/requests/services/policies, jobs/events, webhooks, resources, seeders, testes, Swagger, composer e configuração. Mapear contratos reais, não inventar endpoints.
3. Web: rotas, estado/tenant, chamadas API, interceptor, permissões, Design System, PWA/service worker, builds, testes e páginas públicas. Verificar funcionalidades pelo fluxo, não só por nome de arquivo.
4. Flutter: rotas, providers, Dio, modelos, telas, secure storage, notificações, deep links, platform config, paridade e testes. Provisão externa separada.
5. Admin: auth/RBAC, gestão usuários/empresas/planos, billing, indicadores, configurações, auditoria, UX e builds. Sem acesso indiscriminado a dados privados.
6. Cruzar cada ID do backlog com arquivo/linha/SHA, testes e comportamento; classificar por repo e integração ponta a ponta; marcar não aplicável com justificativa. Reconciliar requisitos antigos/duplicados, preservar histórico e registrar divergências.
7. Executar testes/builds disponíveis no ambiente permitido, relatar comandos e resultados reais. Não executar produção, reset de banco real ou merge. Validar dados fictícios em ambiente descartável quando autorizado.
8. Definir peso dos requisitos e marcos de aceite, dependências e esforço restante; calcular baseline comprovada de main e cobertura auditada. Não estimar por quantidade de arquivos. Propor macroentregas e aprovar alterações de escopo antes de execução.

## Matriz a preencher (formato)
| ID | Repo | SHA | Arquivo/linha | Teste/resultado | Aderência | Critério faltante | Risco | Ação | Peso aprovado |
|---|---|---|---|---|---|---|---|---|---|
| Exemplo FIN-001 | API | A preencher | A preencher | Não executado | Não verificado | A verificar | A avaliar | Auditar | A definir |

A matriz `AUDIT-MATRIX.json` inicia uma entrada para cada requisito × repositório aplicável com evidências nulas. Estados: implementado, parcial, pendente, divergente, redundante, futuro, não verificado, não aplicável. “Implementado” exige evidência de critérios, não apenas arquivo; “Não verificado” não significa 0% real. Distinguir estado em main, em PR e em produção. Não divulgar percentual oficial até existir baseline suficiente.

## Riscos de aderência prioritários
- Regras de conta universal versus estruturas legadas de empresa e planos.
- Semântica de quotas e grandfathering; preservar dados acima de limite.
- Sociedade financeira pode ter estrutura existente mas não toda prestação de contas; conferir sem reconstruir.
- Cálculo de receita, caixa, custo, aporte, estorno e transferência; testar números de referência.
- Paridade Flutter/React, Google nativo e FCM; publicação depende de credenciais e lojas.
- Documentação anterior de marketplace em stand-by versus roadmap aprovado agora; não antecipar implementação.
- Gateway Web e cobrança digital mobile: política vigente, provisionamento, validação real e margem por canal.
- Privacidade de arquivos, caches, SSE, API, Admin e logs; LGPD depende de operação real.
- Dependências externas (FIPE, Zap Car, storage, e-mail) e contratos ainda não validados nesta etapa.

## Saída esperada da auditoria
Relatório por repo, matriz preenchida, lista de lacunas e redundâncias, backlog reconciliado, baseline ponderada, macroentregas com dependências e aceites, riscos e gates externos. Nenhum código funcional alterado por esta consolidação. O pacote documental é a entrada da auditoria, não seu resultado.
