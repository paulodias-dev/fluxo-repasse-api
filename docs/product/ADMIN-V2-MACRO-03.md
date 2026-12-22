# Admin 2.0 — Macro 03: BI, comercial e central de pendências

Aditiva, sem alterar contratos privados PWA/Flutter. Fontes únicas: tabelas existentes de SaaS, atividade, veículos e métricas de webhook; não existe um segundo financeiro.

## Contratos e métricas
- /platform/analytics/overview: ambiente production/test/native_test, séries de cadastro e cobrança, MRR por contrato efetivo renovável e vigente de empresa ativa. Exclui contratos cancelados, substituídos e em conflito. Não reclassifica cobrança como pagamento bancário. Receita = coorte de criação de cobranças aprovadas menos estornos, não data real de recebimento.
- /platform/analytics/drilldown: filtros idênticos aos KPIs de uso. Além de analytics.read exige companies.read, identities.read ou vehicles.read conforme o recurso. Paginação real 10–100 e lista mínima de identificação.
- /platform/console/commercial/{summary,subscriptions,charges,accounts}: commercial.read. Produção, sandbox Web e sandbox lojas não se misturam. Summary usa 30 dias por padrão; períodos opcionais 1–366 dias. MRR/recorrência/vigência atuais e cotas sempre de produção. Filtros de data em contratos/cobrança são de criação. A lista de cobrança permite reconciliação pelo fluxo Mercado Pago existente, que confirma vínculo/ambiente/valor no provedor; não autoriza baixa manual.
- Cotas: contrato pago vigente por tenant (snapshot, inclusive NULL como ilimitado), plano base ou gratuito padrão; estoque draft não vendido nem removido e máximo de fotos não arquivadas por veículo não removido. Cota igual a zero bloqueia novas inclusões. Contas inativas não entram em oportunidades/limites atingidos. Atividade é última observação de usuários primários ativos não encerrados, sem inferir atividade secundária nem DAU/MAU. Conversão = atividade nos últimos 30 dias, conta gerenciada ativa, sem contrato vigente de produção. Heurística, não previsão de venda.

## Central de pendências
- /platform/console/pending: operations.read. Consulta paginada de condições atuais: conta sem atividade 15 dias, oportunidade de conversão, limite de estoque/fotos atingido, recorrência vencendo em até 7 dias, cobranças pending/in_process há 24 horas ou mais, falhas de webhook por dia/ambiente em 7 dias.
- /platform/console/pending/history: trilha append-only de revisão, também quando a condição deixou de existir.
- /platform/console/pending/review: operations.read + operations.write, MFA efetivo, senha, justificativa, revisão esperada, lock e transação; rejeita fonte ausente ou edição concorrente. Tracking aberto/em acompanhamento/revisado; revisado não é resolvido e segue visível enquanto a fonte estiver ativa. A revisão se vincula ao tipo/ambiente/recurso; se a mesma condição voltar, é possível reabrir manualmente. Nenhuma baixa, concessão de plano, estorno, disparo de contato ou reprocessamento automático. Histórico guarda apenas referência, operador, estado, revisão, justificativa e data.
- Operadores restritos devem receber explicitamente os novos escopos por política existente. Operadores globais legados preservam o comportamento da política, mas nova escrita exige MFA inclusive no rollout opcional.

## Deploy / QA
- Migration aditiva das tabelas platform_pending_reviews e platform_pending_review_events. Não executar em produção durante QA.
- Seis testes feature novos abrangem escopos, segregação de ambiente, recorrência, cotas, filtros, revisão, concorrência otimista, webhook e drilldown. PHPUnit, MySQL, Pint, build React e QA visual exigem ambiente próprio e não foram executados neste workspace. OpenAPI atualizado para os oito endpoints novos.
- API parte da árvore da Macro 02 já mesclada na branch Macro 01, mas ainda não na main; PR para main transporta Macro 02 e Macro 03. Admin depende das macros 01/02 ainda abertas. Nenhum merge automático.
