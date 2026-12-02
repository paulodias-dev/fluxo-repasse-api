# Macro 02 — integração operacional do piloto

Base: 7d2b85de4f0bc7a2f3a1841034620a3788aa6083. O piloto permanece limitado a local/testing, com strict e blacklist. Não constitui cutover de produção. API expõe workspace_mode/workspace_switching_enabled em /auth/me e can_manage_members em /auth/workspaces. Expande lista fechada para portfólio, operações financeiras especificadas, evidências privadas e leitura de assinatura. Pagador secundário verificado por vínculo ativo e identidade/empresa válidas. Admin tem inventário agregado paginado de identidades únicas e vínculos registrados, sem conteúdo privado. Os clientes devem descartar dados antigos, validar o contexto retornado pelo servidor, e bloquear rotas não suportadas em espaço secundário.

Pendente: auditoria integral dos writes financeiros concorrentes, idempotência convencional, joins de membros e autoria histórica, colaboração/transferências/SSE, checkout e demais operações, papéis personalizados, revogação completa concorrente, QA. Nenhum teste ou build executado neste ambiente. Não declarar macro completa nem habilitar em produção.

Revisão: leitura de aportes existentes (sem nova regra societária), eventos, tarefas/checklists/notas e consumo; anexos do financeiro no escopo de veículo. Payer em piloto exige membership válido inclusive no primário. Aceite verifica users.manage e subconjunto de permissões atuais. Tenant::create utiliza default saas_managed=true da migration de billing; não sobrescrever cotas. Checkout permanece bloqueado. Teste adicional escrito para plano gratuito e bloqueio de cobrança.

## PRs coordenados

- API: https://github.com/paulodias-dev/fluxo-repasse-api/pull/72
- PWA: https://github.com/paulodias-dev/fluxo-repasse-app/pull/67
- Flutter: https://github.com/paulodias-dev/fluxo-repasse-flutter/pull/12
- Admin: https://github.com/paulodias-dev/fluxo-repasse-admin/pull/3

PWA: troca com recarga integral, cache descartado e bloqueio de requisições/renovação concorrentes; plano secundário somente consulta. Flutter: troca com CAS de credencial e revisão de sessão, bloqueio de navegação e eventos push secundários; testes adicionais escritos. Admin: painel de vínculos registrados e identidades únicas, sem confundir vínculo com autorização efetiva. Evidência registrada separadamente da baseline em BACKLOG.json e AUDIT-MATRIX.json; não modifica pesos, contagens ou aceite certificado.
