# Macro 02 — pacote coordenado de integração

Base API 7d2b85de4f0bc7a2f3a1841034620a3788aa6083; PR #70 integrado. Este pacote amplia o piloto e integra interfaces; não declara cutover geral de produção.

## Contrato
- /auth/me sinaliza workspace_pilot_available e workspace_secondary; /auth/workspaces expõe can_manage_members/can_manage_roles. Sem flag não se apresentam ações de troca.
- Membros convidados podem receber um dos papéis tenant_user/tenant_admin, limitados ao poder do gestor. Atualização invalida JWT do vínculo via context_version; não modifica papéis primários, não concede platform_admin. Aceite revalida poder de concessão, recusa autenticada encerra convite. Gestor secundário não é automaticamente proprietário.
- Rotas adicionais de piloto: financeiro básico (summary/list/show/store/categories), evidências (list/upload/download) e billing overview (somente leitura). Pagador secundário validado por membership, categoria provisionada no tenant verificado. Demais rotas continuam bloqueadas. Não usar cobrança real, transferências, chats, SSE ou tarefas de outras empresas como se estivessem adaptados.
- Company 360 informa identidades primárias históricas, vínculos ativos, vínculos secundários e tipo do espaço em campos distintos; atividade histórica continua baseada em identidade primária, não em eventos de uso por membership.

## Gate de execução
AUTH_REQUIRE_WORKSPACE_MEMBERSHIP=true, AUTH_WORKSPACE_PILOT_ENABLED=true e JWT_BLACKLIST_ENABLED=true, somente local/testing. Migration do PR #70 aplicada previamente. Validar WorkspacePilotTest e regressão integral, especialmente troca durante refresh, revogação e operações simultâneas, uploads e MySQL. Não há execução de PHPUnit/build/analyze neste ambiente.

## Pendências de fechamento da macro oficial
Identidade universal sem dependência da empresa primária (inclui sessão e desativação), convite por e-mail a não cadastrado com aceite seguro, papéis customizados por vínculo, fluxos completos dos módulos legados, FIPE/veículo 360 e storage integral nos dois apps, autorização de colaboração, histórico e push por contexto, financeiro completo e assinatura, testes de corrida e migração em MySQL. Auditoria baseline e pesos pendentes. Preservar a classificação parcial da Macro 02; não contabilizar PR como main nem declarar conclusão sem evidências.
