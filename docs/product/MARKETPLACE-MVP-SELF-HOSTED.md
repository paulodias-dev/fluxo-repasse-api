# Marketplace MVP self-hosted

## Objetivo

Publicar veículos da carteira do Fluxo Repasse em uma vitrine controlada, sem criar uma camada de pagamento, sem expor o dossiê privado e sem depender de serviço pago externo.

Este MVP é uma antecipação controlada do escopo de marketplace do roadmap, autorizada para validar a operação self-hosted. Propostas, chat, impulsionamento e intenção de compra permanecem fora desta entrega.

## Fluxo operacional

1. O operador com `cases.manage` cria um rascunho a partir de um veículo ativo e não vendido.
2. Informa título, descrição, localização e preço de anúncio separado do financeiro privado.
3. Autoriza explicitamente fotos já classificadas como `foto_veiculo`.
4. Confirma a divulgação e envia o anúncio para `pending_review`.
5. O operador da plataforma aprova, recusa ou suspende pelo Admin React.
6. Somente anúncios aprovados, não expirados, de empresas ativas e veículos ainda disponíveis aparecem na API pública.
7. Qualquer usuário autenticado pode denunciar uma publicação; a denúncia entra na fila de moderação.

Estados: `draft`, `pending_review`, `published`, `paused` e `rejected`.

## Limites deliberados do MVP

- Não há checkout, pagamento, escrow, conciliação, comissão ou criação automática de obrigação financeira.
- Não há chat ou contato público direto no anúncio; isso evita exposição de e-mail/telefone até existir uma política de contato aprovada.
- Placa, chassi, documentos, custo de compra e `sale_amount_cents` não são retornados pela vitrine pública.
- A mídia pública é servida pela API a partir do armazenamento local configurado no Laravel; apenas imagens autorizadas entram no anúncio.
- A expiração é aplicada na consulta pública, portanto não exige worker, Redis ou serviço externo.

## Requisitos WHM/cPanel

- PHP 8.3+, MySQL 8+ e HTTPS para o domínio da API.
- Composer/SSH no servidor ou `vendor/` produzido em ambiente compatível e enviado com o release.
- Diretório `storage/` gravável pelo usuário da aplicação. O `MediaStorage` continua privado; a API faz o streaming controlado das fotos públicas.
- Variáveis usuais do Laravel (`APP_KEY`, `DB_*`, `APP_URL`, `API_BASE_URL`) e `MEDIA_DISK=local` quando essa opção existir no ambiente.
- Cron do cPanel para `php artisan schedule:run` continua recomendado para tarefas gerais do sistema, mas não é requisito para esconder anúncios expirados.

## Publicação segura

Aplicar a migration `2026_12_10_100000_create_marketplace_module.php` com `php artisan migrate --force` em janela controlada e após backup do banco. A migration é aditiva e não deve ser substituída por `migrate:fresh`, `refresh` ou comandos de limpeza em produção.

Após o release:

- validar `GET /api/v1/marketplace/listings`;
- criar um rascunho com um usuário autorizado;
- autorizar uma foto, enviar para análise e aprovar pelo Admin;
- confirmar a publicação e a mídia pelo endpoint público;
- testar denúncia e resolução na fila de moderação;
- conferir `storage` e os logs do Laravel sem registrar tokens ou documentos.
