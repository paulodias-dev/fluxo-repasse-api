# Macro 02 — fundação de identidade e memberships

## Escopo funcional deste PR
TNT-001/003 (parcial) e IAM-004 (parcial). Migration aditiva registra exatamente cada users.tenant_id; não classifica a propriedade de tenant legado. O e-mail e ID continuam únicos, não há clonagem de conta. Novos usuários criados pelo modelo recebem vínculo primário; fluxos oficiais de cadastro/convite/admin/Google/Apple/CLI/seed usam Eloquent. Papel permanece em role_user ligado ao tenant real do papel, sem duplicar papéis ou grants. Vínculo sozinho não concede permissão. Fechamento de conta revoga histórico de vínculos. GET /auth/workspaces retorna somente espaço da sessão e switching_enabled=false. Flag opcional adiciona gate primário ao login, refresh e middleware mantendo validação de tenant_id/av anterior. Não há API para editar vínculo ou escolher tenant arbitrário.

## Rollout
1. Backup e janela controlada: impedir processos antigos de criar usuários durante migration e deploy. Aplicar migrations normais, não migrate:fresh com dados. Conferir que workspace_memberships existe e backfill foi bem sucedido.
2. Implantar API e workers da mesma revisão; manter AUTH_REQUIRE_WORKSPACE_MEMBERSHIP=false. Não usar insert direto, quiet create ou eventos desabilitados para usuários. Se auditoria encontrar lacuna, revisar a origem e corrigir de forma autorizada; não reconstruir automaticamente vínculos revogados.
3. Executar php artisan repasse:workspaces:check --json --strict, PHPUnit e regressões MySQL/SQLite (cadastro e-mail/social, convites, admin, seed, privacy closure, JWT refresh, ACL e testes existentes). Flag só pode ser habilitada após validação em ambiente isolado, revisar todos os processos e repetir check. Limpar cache de config/reiniciar processos conforme deployment. Flag false não remove os gates legados, nem permite vínculo explicitamente revogado ou estado inválido. A única tolerância é ausência de registro durante implantação; não é solução permanente.
4. Nenhuma mudança de cliente ou Admin nesta entrega; contrato de leitura novo não representa seletor. Rollback de código antes de down; não remover tabela se já contiver vínculos históricos sem plano de recuperação.

## Cutover restante (não implementado)
- Separar escopo de identidade global de escopo de membro: BelongsToTenant/User (inclusive route-model-binding), TenantDB::users e queries diretas/joins, admin local não poderá desativar/editar identidade global de membro de outra empresa.
- Separar papel técnico global e papéis por membership; revalidar concessão e revogação, não usar role_user sync global para troca de um tenant; invalidar JWTs afetados.
- Criar carteira pessoal com regras próprias e empresas adicionais, convite autenticado para e-mail já existente, aceites e transferência de propriedade com trilha.
- Resolver JWT por membership/sessão, refresh, bloqueios de corrida, contexto de SSE e push, storage/AVATAR, cobrança/cotas e BI, auditoria/privacidade e colaboração (acesso/transferências).
- React/Flutter: limpar estado, cache, downloads, rascunhos, respostas tardias, assinatura e contexto do JWT. Admin: distinguir pessoas de memberships e totais; não expor conteúdo privado.
- Não liberar troca enquanto qualquer dependência não estiver auditada e coberta por testes de isolamento, inclusive sessões concorrentes e revogação.

## Evidência
Snapshot main 6a2ee35a58b2a9cbe4bdeeb366fd82d1172df68a. Testes novos escritos, não executados neste ambiente. Sem percentual de código certificado. Macro 02 permanece aberta. Não há autorização secundária por linha de membership, inclusive se inserida manualmente.

## Reforço da segurança dos convites legados
Na emissão e no aceite, validar novamente empresa ativa, papel do tenant, identidade do emissor, vínculo, users.manage e limites das permissões que ele possui naquele momento. Revogação usa update condicionado a não aceito/não revogado; aceite permanece em transação com lock e retry. SSE revalida vínculo primário e tenant ativo. Nenhum convite para identidade já existente é aceito nesta fase. Testes novos e regressões ampliados, não executados.

Readiness /ready exige a nova tabela, mas não certifica seus vínculos; usar o comando strict separadamente. A configuração consta no .env.example. O check strict não altera registros. O contexto primário ainda depende do tenant_id legado.
