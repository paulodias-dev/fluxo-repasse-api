# Admin 2.0 — Macroentrega 04: governança e fechamento de escopo

## Contratos e segurança

- Sete novas rotas de governança/triagem: visão geral, lista, histórico e alteração de política, auditoria central, histórico e registro de triagem. Governança usa escopos explícitos; todas as 90 rotas administrativas não-isentas possuem mapeamento.
- A alteração de política só restringe outro operador global ativo, por operador integral ativo e distinto. A revisão otimista usa `scope_sha`, bloqueia autoalteração e delegação de `governance.write`, requer dependências, MFA, senha e razão (10–250). Revoga JWT por incremento de auth_version, grants MFA e acessos privados. A restauração integral continua CLI, com confirmação e preservação do último operador integral.
- MFA efetivo passa a ser obrigatório para TODAS as mutações administrativas, inclusive contratos legados. A leitura legada pode continuar opcional quando a configuração e a política permitem. Em rollout, atualizar API e Admin conjuntamente e cadastrar os operadores; nenhum acesso privado é concedido por leitura opcional.
- A concessão privada fica vinculada ao JWT e ao token MFA em uso. Grants legados sem novo hash não autorizam downloads. Bloqueio e renovação MFA expiram concessões anteriores. Foto legada exige concessão e tipo explícito; histórico legado não devolve JSON de eventos.
- Moderação de conexões e marketplace exige senha, MFA e justificativa de 10–500 caracteres. Alterações auditadas e verificações de mídia/tenant reforçadas. Não suspende conta por denúncia de conexão.
- Triagem de privacidade registra decisão de revisão/acompanhamento apensada ao histórico, com snapshot de estado e impedimentos. Não executa encerramento, não cancela, não altera o estado nem representa autorização legal.
- Auditoria central agrega seis origens com metadados, sem payload, senha, justificativa ou identidade direta. A trilha de política e privacidade específica conserva histórico detalhado com escopo correspondente. Registros históricos antigos de denúncia não são retroativamente inventados.
- Ledger da empresa seleciona explicitamente um ambiente (produção por padrão), incluindo sandbox nativo separado, e não expõe ID do provedor.

## Implantação e regressão

Migração aditiva `2026_12_22_150000_add_platform_governance.php`, sem rollback destrutivo. Aplicar exclusivamente em ambiente controlado antes de disponibilizar o Admin correspondente. Execute PHPUnit SQLite e MySQL (incluindo PlatformGovernanceTest, PlatformScopesTest, PlatformMfaTest, PlatformVehicleConsoleTest, MarketplaceTest e PlatformBillingTest), Pint, validação OpenAPI e smoke reproduzível com operadores reais de teste. Não execute contra produção sem plano de rollout.

Nesta entrega: mapeamento estático de 90 rotas e parse YAML verificados; PHP/Composer indisponíveis no executor, portanto PHPUnit/Pint pendentes. Build e QA visual/Admin dependem de instalação das dependências. A macro fecha implementação planejada, não certificação operacional nem homologação.
