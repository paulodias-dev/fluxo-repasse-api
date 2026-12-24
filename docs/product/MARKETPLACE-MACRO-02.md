# Marketplace — Macroentrega 02

- Favoritos únicos por identidade/anúncio. Remoção idempotente inclusive após indisponibilidade; conteúdo indisponível não é retornado.
- O autor do consentimento de publicação é o destinatário comercial explícito. Deve ter vínculo primário ativo, pertencer à empresa e ter cases.manage. Não usar administrador arbitrário como substituto.
- Interesse explícito inicia conversa separada com mensagem neutra e notificação. Repetição retorna o mesmo chat por anúncio/comprador/destinatário. Limite de 20 novos contatos em 24h e throttle existente. Não cria amizade nem acesso ao veículo.
- Negociação somente texto; sem anexos ou dados de dossiê. Nomes pessoais do participante remoto não são retornados no chat.
- Pausa, expiração, venda ou mudança do destinatário tornam o histórico somente leitura. Bloqueio de qualquer participante impede novos envios; somente seu autor remove o próprio bloqueio. Não transferir histórico a outro anunciante.
- Alertas reutilizam collab_notifications e push genérico existente conforme consentimento/dispositivo (sem conteúdo privado no push). FCM não certificado.
- Métricas: detail_views = total de aberturas bem-sucedidas desde a migration, inclusive repetidas; não são visitantes únicos. Favoritos = ativos; contatos = conversas iniciadas. Sem IP/cookies. Nenhum dado financeiro.
- Denúncia de anúncio permanece no fluxo existente; bloqueio comercial é individual. Fila de denúncias de conversas é uma pendência de governança.
- Migração aditiva; backup e revisão de retenção antes do rollback. Não usar migrate:fresh persistente.
- QA obrigatório: MarketplaceTest, CrossTenantCollaborationTest, PHPUnit/Pint, MySQL QA, apps e push em dispositivos. Não confundir testes escritos com executados.
