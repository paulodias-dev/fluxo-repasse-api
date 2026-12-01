# Macro 02 — incremento funcional: cadastro progressivo e perfil de utilização

Escopo parcial da Macro 02 (IAM-001). Cadastro por e-mail aceita ausência de company_name e provisiona o ambiente inicial isolado em transação com o nome do usuário. Clientes legados que enviam company_name preservam o comportamento. Não é ainda o modelo completo de carteira pessoal + memberships. O perfil opcional (particular, repassador, lojista) é editável pelo titular em PATCH /api/v1/auth/usage-profile, retornado em /auth/me, não concede papéis, planos ou acesso. Usuários existentes e sociais continuam com perfil nulo até escolha explícita. Migration aditiva sem backfill inventado; executar migrations normais antes de ativar clientes.

Testes feature escritos: ProgressiveRegistrationTest; execução pendente por falta de checkout/dependências. Não declarar a Macro 02 concluída. Pendem identidade universal/memberships, contexto JWT por sessão com revisão de todos os escopos User, convites de identidades existentes, criação de empresas, paridade Apple e vínculo seguro Google, instrumentação, veículo/placa/finalidade, revisão de documentos/storage e demais aceites. Não alterar tenant_id do usuário para simular seleção. API primeiro, clientes depois; rollback da coluna exige reverter código antes da migration. Não acessar produção.

Percentual real do código permanece não determinado; não contar alteração de PR como implementação integrada nem classificação parcial como progresso.

## Integração e privacidade
O modal de perfil React pode salvar usage_profile junto com os dados existentes (POST /auth/profile); Flutter usa PATCH específico. O encerramento de conta remove usage_profile junto dos demais dados de perfil. A ausência de escolha não é preenchida por inferência. PRs React #63 e Flutter #10 dependem da API #67. Sem alteração do Admin: não criar segmento comercial baseado em dado de perfil ainda sem contrato de BI. Não atualizar a baseline main antes de confirmação de merge/testes.
