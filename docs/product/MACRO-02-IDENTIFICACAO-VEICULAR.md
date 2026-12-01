# Macro 02 — identificação veicular e finalidade

VEH-001/VEH-002: nova ficha exige placa; replay exato de request_key antigo preservado. Unicidade ativa usa status draft, sold_on nulo e admin_deleted_at nulo. Legados sem placa podem manter histórico/editar dados e regularizar; reativar e transferir exige placa. Não remover placa existente. Transferência mantém ficha original e não presume finalidade do novo titular. Campo purpose personal/commercial é anulável para legados e editável no mesmo ID, sem efeito financeiro ou ACL. API primeiro e migration antes dos clientes. Nenhuma mudança na autenticação/multiworkspace. Tests feature escritos e fixtures ajustadas; testes/build não executados. Macro 02 não concluída, não certificar percentual.

## PRs relacionados
- React: https://github.com/paulodias-dev/fluxo-repasse-app/pull/64
- Flutter: https://github.com/paulodias-dev/fluxo-repasse-flutter/pull/11

Deploy coordenado: integrar API, aplicar migration aditiva em ambiente controlado, validar testes e então publicar os clientes. Clientes Web antigos que enviem placa nula para um novo cadastro recebem 422; não permitir bypass para manter compatibilidade. O campo purpose permanece opcional, inclusive em novos registros, e não é inferido pelo perfil; requisito de obrigatoriedade de finalidade ainda não está imposto. O modelo multiworkspace permanece bloqueado e não foi simulado. A baseline anterior permanece histórica. Sem acesso a produção, sem merge automático.
