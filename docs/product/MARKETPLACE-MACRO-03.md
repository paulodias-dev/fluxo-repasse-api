# Marketplace — Macroentrega 03: governança, BI e operação

## Estado e arquitetura

Esta entrega prolonga Macro 01 (publicação, mídia, vitrine) e Macro 02 (favoritos, negociação). A API é a fonte de autorização. Admin acessa somente moderação com `moderation.read`/`moderation.write`, segundo fator conforme política e justificativa explícita (10–500 caracteres) para decisões. A foto administrativa exige consentimento, status em análise/publicado, vínculo veículo–tenant–anúncio–evidência, tipo foto de veículo, MIME permitido e existência no armazenamento privado; acesso auditado, sem URL pública de armazenamento, sem cache. Fotos revogadas ou fora desses estados não são vistas pelo moderador. Para o Veículo 360 privado valem as permissões e grants já existentes. Não se expõem placa, comprovante, caminho físico, mensagens ou dados financeiros no detalhe de moderação.

## BI e filtros

`GET /platform/marketplace/overview` usa o mesmo filtro de conjunto que as filas (empresa/anúncio/categoria veicular/UF/cidade/busca/período de criação). Status publicado = elegibilidade atual da vitrine; expirado = status persistido publicado com validade vencida; indisponível = publicação não vencida, mas inelegível. Outros status são persistidos. O período **seleciona anúncios pela criação**: visualizações são aberturas totais acumuladas, favoritos são vínculos atuais, contatos são conversas iniciadas, denúncias são registros recebidos. Não são visitantes únicos nem eventos de uma janela temporal. Drilldown de atividade retorna anúncios com atividade positiva, não indivíduos. Não há cálculo de receita ou pagamento.

## Denúncias e ciclo

Denúncia de conversa é um relato voluntário categorizado, até 500 caracteres, única por contato/participante; retries devolvem o mesmo protocolo. Não anexa/exporta mensagens ou identidade do denunciante ao console. O operador encerra ou restringe novos envios com motivo, preservando histórico para participantes. Restrição administrativa é independente de bloqueio individual e não pode ser removida pelos usuários. Reversão administrativa deliberada exige política específica posteriormente; não apagar relatos. Anúncios têm decisões/justificativas e eventos preservados. Expiração, venda, inativação e retirada revogam disponibilidade on demand; não se altera o dossiê nem se apaga o arquivo fonte. Requisições já em trânsito/arquivos baixados anteriormente não são revogáveis retroativamente.

## Política de retenção e operação

Não criar purge automático nesta entrega: registros e trilha são mantidos enquanto não houver política de prazo aprovada pelo responsável de privacidade. Minimizar dados no relato, não incluir documentos, dados bancários ou tokens. Usar fluxo existente de privacidade para solicitação e revisão; retenção legal/eliminação/anonymização específica de marketplace permanece gate jurídico/operacional. Mídia privada continua sob política de evidências; autorização comercial é apenas referência revogável. Logs e backups de acesso restrito e rotacionados conforme política do ambiente.

Rollout: backup verificado do banco e storage, staging com duas empresas e operador limitado + MFA; rodar `php artisan migrate --pretend`, revisar migration aditiva, rodar `php artisan migrate --force` somente após aprovação do responsável; não executar migrate:fresh em banco persistente. Publicar API antes dos clientes. Rollback da aplicação primeiro, sem executar down que apagaria relatos/restrições; manter schema aditivo e exportar registros sob controle de acesso antes de qualquer reversão SQL. Monitorar 403/404/409/422/429, latência das filas, revogação de mídia e logs sanitizados.

## Matriz de aderência e gates

| Área | Evidência no código | Execução |
|---|---|---|
| Administração e BI | Overview + filtros + drilldown + detalhe + preview auditado | Node: modelo BI, rotas, cliente; testes HTTP escritos |
| Moderação | ACL existente, motivo obrigatório, resolução de relato e restrição | Feature MarketplaceTest ampliado; PHP não disponível |
| React | filtros servidor, paginação candidatos/anúncios/fotos, capa/remoção e denúncia de conversa | build/lint + QA visual pendentes |
| Flutter | denúncia de conversa e proteção de sessão no gerenciamento | analyze/test/build pendentes |
| Privacidade e mídia | contrato sanitizado, filtro de evidência e Cache-Control | teste feature escrito, self-hosted não validado |
| Operação | backup, rollout reversível, aceite externo registrado | Android/iOS, MFA real, MySQL, mídia e push pendentes |

Não certificar produção nem atribuir 100% de aceite. Executar em checkout integral com dependências: `php artisan test --filter=MarketplaceTest`, suíte completa, Pint, `flutter analyze`, `flutter test`, `npm run qa:mobile-layout`, `npm run lint`, `npm run build`, Admin `npm test && npm run build`. Validar UX 320–1440px, temas, dois tenants, anúncio retirado/expirado/vendido, MFA e revogação de mídia; confirmar deep links e push em dispositivos físicos. Não criar GitHub Actions novas.

## Certificação posterior à integração

Consultar [certificação técnica de 24/12/2026](MARKETPLACE-CERTIFICACAO-2026-12-24.md) para regressões identificadas, testes efetivamente executados, bloqueios e roteiro de homologação. Não confundir o merge das três macros com aceite operacional.
