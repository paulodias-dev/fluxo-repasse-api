# Macro 17 — Integridade transversal do MVP

## Alterações
- API: readiness de tabelas/colunas das macros recentes, isolamento do checklist legado, rascunho sem execução, reenvio idempotente de conclusão, invariantes da agenda e diagnóstico agregado de 12 verificações.
- Seeder local: perfis, plano demonstrativo mensal/anual, conexão, compartilhamento restrito a uma ficha, convite pendente, sociedade pendente 60/40 e checklist. Sem cobrança fictícia, sem envio externo. Não executar em produção.
- React/Flutter: descarte de respostas atrasadas ao trocar seleção, bloqueio de rascunhos e horários inválidos; correção de paginação Flutter.
- Admin: contagens agregadas, sem IDs privados, diagnóstico sem mutação.

## Verificação local após merge
```sh
php artisan repasse:mvp:integrity --strict --json
php artisan test --filter='ChecklistAgendaWorkspaceTest|DatabaseSeederTest|ReadinessTest|PlatformObservabilityTest|PlatformBillingTest'
composer test
composer lint
``
Executar em ambiente isolado, com migrations e dependências instaladas, nunca apontar testes para produção. Para Flutter: `flutter pub get`, regenerar lockfile, `flutter analyze` e `flutter test`; para React/Admin usar scripts existentes de build e QA. Nenhum desses comandos foi executado nesta entrega. A CLI somente consulta registros: violações podem se sobrepor, e zero não certifica isolamento ou aceite integral.

## Evidências
Inventário: 61/61 requisitos têm ao menos um caminho candidato confirmado; 183/189 células requisito/canal têm candidatos. O índice é estrutural, não funcional. Os quatro SHAs de main e os quatro SHAs de PR anteriores à documentação constam em MVP-INVENTORY-2026-12-03.json. O backlog original e pesos não foram alterados. Homologação excluída. As lacunas de produção multiworkspace e compras nativas continuam abertas; não há percentual de conclusão funcional verificável. Não afirmar encerramento do MVP.
