# Macro 26 — fechamento de jornadas societárias e conciliação

SOC-003/SOC-005: titular cancela declaração pendente; solicitante pode retirar estorno e contraparte pode recusá-lo, sem alterar saldo confirmado. Eventos append-only com ator, data, motivo e escopo. Histórico de acertos cancelados, recusados e reabertos paginado, visibilidade por participante. Proposta vigente e acerto ativo continuam bloqueando alterações conforme regras existentes. Nenhuma movimentação bancária.

BIL-003: conciliação native_test limitada a 1–100 contratos por execução (25 padrão), ordenação por tentativa mais antiga, lease atômico de 15 minutos, resultado mínimo sem referência de compra. Não modifica direitos se consulta falha. Sandbox continua local/testing. Não libera notificações de loja ou produção.

Migrations aditivas precedem clientes. Rollback de auditoria com eventos é bloqueado. Requisitos de homologação e cobertura estrutural não equivalem a aceite funcional. Testes de integração escritos, não certificados.

COL-002: paginação de lançamentos e documentos compartilhados (100 por página), com autorização e pisos históricos aplicados antes da contagem; consumidores antigos continuam recebendo arrays na primeira página. SOC-005: versões recusadas/canceladas podem ser consultadas pelos próprios participantes sem liberar acesso operacional. Admin expõe conciliação nativa agregada somente no sandbox habilitado.

QA-002: novos veículos demo ativos/concluídos recebem placas sintéticas locais; o registro legado sem placa permanece para QA. Teste de jornada usa seed real para aceite granular, paginação, negação financeira, revogação e ausência de cobranças. Sem alterar placas de veículos já existentes. PHP 8.4 lint confirmado em SocietyCloseout.php (blob d3349e14822535439bb87b74ce241c82e88c1dcf) e migration (c60627e33dde980e3159525632642aa62342d7b8), comparando SHA Git. Não equivale a migrations ou testes de integração executados.
