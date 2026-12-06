# Macro 28 — Recuperação comercial nativa (sandbox)

- Titular autorizado do espaço solicita recuperação após expirar a reserva, sem informar tenant ou token. Solicitação idempotente; enquanto aberta, bloqueia nova preparação, mas não restauração.
- Operador global com MFA quando exigido e escopos commercial.read/commercial.write consulta a fila e arquiva somente com senha, justificativa e confirmação. Não é confirmação de ausência de cobrança: apenas sandbox, sem direitos manuais.
- Arquivamento preserva oferta, vínculo por hash e auditoria. Uma nova intenção recebe outro token. Comprovante tardio é consultado diretamente no provedor, recupera condições originais e não consome a intenção nova. Conflitos não concedem dupla vigência.
- Não exponha snapshot, token ou referência de compra na fila. Não habilite o fluxo em produção.
- Validar em SQLite/MySQL, com restauração concorrente, mudança de catálogo, escopos, isolamento e sandbox Apple/Google antes de liberar. O teste automatizado escrito cobre reserva vigente, idempotência, autorização, confirmação, histórico e recibo tardio.
- Lockfile Flutter e notificações de loja continuam gates independentes. Não considerar homologação executada.
- Se comprovante tardio conflitar com uma nova intenção, a confirmação não concede direitos até que o novo bloqueio seja resolvido. Arquivar a nova intenção não revoga contrato existente; checkout continua bloqueado por assinatura em andamento. A regressão escrita cobre esse cenário.
