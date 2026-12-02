# Macro 13 — integridade de indicadores e exportação

FIN-003/006, VEH-002, SEC-002, UX-004: relatório agregado CSV UTF-8 usa o mesmo contrato da consulta, sem nomes de acertos, documentos ou PII, escopo JWT/cases.manage e proteção de fórmulas. Valores ausentes ficam vazios; centavos e bps identificados. Dashboard e exportação operacional excluem fichas removidas administrativamente, incluindo filhos e lançamentos; capital ativo exclui venda datada; série cronológica ordenada. Sem migration, sem habilitar piloto em produção. Testes escritos, não executados. Não certifica todos os 61 requisitos; inventário corrente separado da auditoria histórica.

Exportação operacional legada: constrói a consulta já vinculada ao tenant antes de retornar StreamedResponse; não restaura o contexto depois do middleware. Regressão lê o corpo após o retorno da resposta.
