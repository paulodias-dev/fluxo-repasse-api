# 10 — Product Backlog consolidado

> **Atualização Macro 01:** os estados iniciais deste documento são a baseline estratégica de origem. Consulte [MACRO-01-AUDITORIA.md](MACRO-01-AUDITORIA.md), [AUDIT-MATRIX.json](AUDIT-MATRIX.json) e [BACKLOG.json](BACKLOG.json) para o levantamento estático atualizado, sem certificação integral nem percentual real. Pesos continuam a definir.

**Fluxo Repasse | Master Product Plan v1.0 | 01/12/2026**

Backlog canônico derivado das 20 decisões. Os IDs substituem referências ilustrativas anteriores; mapear aliases antigos durante a auditoria, sem duplicar trabalho. Status inicial “Não verificado” para todos: não significa inexistente. A prioridade é da versão indicada; requisitos futuros não entram no denominador da 1.0. Cada item tem necessidade, critérios de aceite, regras, repositórios e dependências explícitas quando conhecidas. Dependências entre macroentregas são ordem de marcos, não impedem contratos preparatórios; por exemplo, a macro 02 prepara o contrato do ciclo veicular; a macro 03 fecha a venda junto ao núcleo financeiro. A matriz técnica deve reconciliar tais cruzamentos antes da execução.

**Legenda:** API = fluxo-repasse-api; Web = fluxo-repasse-app; Flutter = fluxo-repasse-flutter; Admin = fluxo-repasse-admin. Peso de requisito fica nulo até auditoria; não atribuir pesos retroativos arbitrários. P0 = obrigatório 1.0; P1 = expansão próxima; P2 = evolução; Release = gate externo separado. A execução só começa após aprovação da baseline técnica. As descrições abaixo são critérios iniciais, não certificações.

## Índice por versão
| Versão | Requisitos de código/planejamento | Gates de release |
|---|---:|---:|
| 1.0 | 61 | 3 |
| 1.1 | 10 | 0 |
| 1.2 | 2 | 0 |
| 2.0 | 4 | 0 |
| 2.1 | 6 | 0 |
| 3.0 | 5 | 0 |

## Versão 1.0 — MVP comercial

### CORE-001 — Auditar as quatro mains

**Prioridade:** P0 · **Macro:** 01 · **Estado:** não verificado.

**Necessidade:** Proprietário precisa de baseline verificável.

**Aceite:** Registrar SHA e data dos quatro repos; mapear requisito a arquivos, rotas e testes; classificar evidência e lacunas sem presumir conclusão.

**Regras:** GOV-01, GOV-03. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter, fluxo-repasse-admin. **Dependências específicas:** a confirmar na auditoria. **Evidência:** pendente.

### CORE-002 — Consolidar documentação e contratos

**Prioridade:** P0 · **Macro:** 01 · **Estado:** não verificado.

**Necessidade:** Equipe precisa de fonte única.

**Aceite:** Docs/product indexado; referências locais nos quatro repos; decisões e divergências legadas registradas; nenhuma regra histórica removida sem análise.

**Regras:** GOV-01, GOV-02. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter, fluxo-repasse-admin. **Dependências específicas:** a confirmar na auditoria. **Evidência:** pendente.

### IAM-001 — Cadastro e perfil progressivos

**Prioridade:** P0 · **Macro:** 02 · **Estado:** não verificado.

**Necessidade:** Usuário quer começar sem formulário longo.

**Aceite:** Identidade única e carteira automática em transação; três perfis editáveis; sem campos fiscais prematuros; retomar onboarding sem duplicidade.

**Regras:** IAM-01, IAM-02, IAM-03. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter. **Dependências específicas:** a confirmar na auditoria. **Evidência:** pendente.

### IAM-002 — Login e recuperação de conta

**Prioridade:** P0 · **Macro:** 02 · **Estado:** não verificado.

**Necessidade:** Usuário quer entrar com segurança.

**Aceite:** E-mail e Google validados no backend; Apple no iOS conforme requisitos; rejeitar token inválido, audience incorreta e vínculo inseguro; recuperação de uso único.

**Regras:** IAM-04, IAM-05. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter. **Dependências específicas:** IAM-001. **Evidência:** pendente.

### IAM-003 — Primeiro veículo e convite

**Prioridade:** P0 · **Macro:** 02 · **Estado:** não verificado.

**Necessidade:** Usuário quer ativar sem bloqueio.

**Aceite:** Pode pular cadastro de veículo; convite abre contexto autorizado; primeiro veículo e primeira despesa instrumentados; estados vazios orientam próxima ação.

**Regras:** IAM-03, UX-02. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter. **Dependências específicas:** a confirmar na auditoria. **Evidência:** pendente.

### IAM-004 — Sessões e revogação

**Prioridade:** P0 · **Macro:** 02 · **Estado:** não verificado.

**Necessidade:** Titular quer proteger sua conta.

**Aceite:** Refresh/revogação definidos e testados; logout limpa cache; recuperação e rate limiting; sessão revogada não consegue operação protegida.

**Regras:** IAM-05, SEC-03. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter, fluxo-repasse-admin. **Dependências específicas:** a confirmar na auditoria. **Evidência:** pendente.

### TNT-001 — Carteira pessoal e empresas

**Prioridade:** P0 · **Macro:** 02 · **Estado:** não verificado.

**Necessidade:** Usuário quer separar seus negócios.

**Aceite:** Criar e participar de empresas; papéis e vínculos verificáveis; tentativa de cruzar tenant rejeitada; nenhum privilégio por mera conexão.

**Regras:** TNT-01, TNT-02, TNT-04. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter, fluxo-repasse-admin. **Dependências específicas:** a confirmar na auditoria. **Evidência:** pendente.

### TNT-002 — Seletor de espaços

**Prioridade:** P0 · **Macro:** 02 · **Estado:** não verificado.

**Necessidade:** Usuário quer alternar sem novo login.

**Aceite:** Dashboard, veículos, cotas e permissões atualizam; cancelar/ignorar resposta antiga; cache e rascunho segregados; teste de corrida entre tenants.

**Regras:** TNT-01, TNT-03. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter. **Dependências específicas:** TNT-001. **Evidência:** pendente.

### TNT-003 — Membros e permissões

**Prioridade:** P0 · **Macro:** 02 · **Estado:** não verificado.

**Necessidade:** Gestor quer delegar tarefas.

**Aceite:** Convites, gestão e revogação de membros; impedir escalada de privilégio; usuário externo recebe somente ACL específica.

**Regras:** TNT-01, TNT-04. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter, fluxo-repasse-admin. **Dependências específicas:** TNT-001. **Evidência:** pendente.

### VEH-001 — Cadastro por FIPE e guiado

**Prioridade:** P0 · **Macro:** 02 · **Estado:** não verificado.

**Necessidade:** Usuário quer adicionar veículo rapidamente.

**Aceite:** Placa normalizada e obrigatória; unicidade de ativo por tenant em concorrência; FIPE ou manual; referência datada; alternativa manual sem fornecedor.

**Regras:** VEH-01, VEH-02, VEH-03. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter. **Dependências específicas:** TNT-001, INT-001. **Evidência:** pendente.

### VEH-002 — Carteira e Veículo 360

**Prioridade:** P0 · **Macro:** 02 · **Estado:** não verificado.

**Necessidade:** Usuário quer concentrar informações.

**Aceite:** Lista/grade com filtros próprios/compartilhados/histórico; ficha central e ações contextuais; finalidade editável sem duplicar ficha.

**Regras:** VEH-03, VEH-04, UX-01. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter. **Dependências específicas:** VEH-001. **Evidência:** pendente.

### VEH-003 — Ciclo de vida e venda

**Prioridade:** P0 · **Macro:** 03 · **Estado:** não verificado.

**Necessidade:** Usuário quer encerrar operação.

**Aceite:** Ativo/vendido/arquivo distintos; venda registra receita apenas uma vez; histórico preservado; encerrado deixa de consumir cota; reabertura autorizada e auditada.

**Regras:** VEH-04, VEH-06, FIN-04. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter. **Dependências específicas:** VEH-002, FIN-001. **Evidência:** pendente.

### VEH-004 — Fotos e documentos privados

**Prioridade:** P0 · **Macro:** 02 · **Estado:** não verificado.

**Necessidade:** Usuário quer anexar arquivos.

**Aceite:** Upload validado, miniatura, cota por categoria, URLs privadas; acesso negado a terceiro; documento não vira anúncio público por padrão.

**Regras:** SEC-01, VEH-06. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter. **Dependências específicas:** INT-004, VEH-002. **Evidência:** pendente.

### VEH-005 — Abastecimento e consumo

**Prioridade:** P0 · **Macro:** 03 · **Estado:** não verificado.

**Necessidade:** Usuário quer acompanhar uso.

**Aceite:** Odômetro e abastecimentos validados; consumo só com dados suficientes; vínculo financeiro sem duplicidade; relatório por período.

**Regras:** VEH-07, FIN-03. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter. **Dependências específicas:** a confirmar na auditoria. **Evidência:** pendente.

### VEH-006 — Agenda, manutenção e checklist

**Prioridade:** P0 · **Macro:** 03 · **Estado:** não verificado.

**Necessidade:** Usuário quer lembrar compromissos.

**Aceite:** CRUD de tarefas e estados; lembrete autorizado; evento ligado a veículo; lançamento financeiro vinculado sem duplicar despesa.

**Regras:** VEH-07, GRW-01. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter. **Dependências específicas:** a confirmar na auditoria. **Evidência:** pendente.

### FIN-001 — Despesas e receitas

**Prioridade:** P0 · **Macro:** 03 · **Estado:** não verificado.

**Necessidade:** Usuário quer registrar movimentação.

**Aceite:** Categoria, data, valor em centavos, autor e pagador; comprovante privado; validação e idempotência; refletir valores da API.

**Regras:** FIN-01, FIN-02, FIN-06. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter. **Dependências específicas:** VEH-002. **Evidência:** pendente.

### FIN-002 — Contas a pagar e receber

**Prioridade:** P0 · **Macro:** 03 · **Estado:** não verificado.

**Necessidade:** Usuário quer distinguir compromisso de caixa.

**Aceite:** Previsto, baixa parcial e integral; saldo correto; sinal não duplica receita; caixa por data efetiva.

**Regras:** FIN-03, FIN-04. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter. **Dependências específicas:** FIN-001. **Evidência:** pendente.

### FIN-003 — Rentabilidade e capital

**Prioridade:** P0 · **Macro:** 03 · **Estado:** não verificado.

**Necessidade:** Repassador quer apurar resultado.

**Aceite:** Custo, capital, lucro, ROI e margem calculados no backend; cenários numéricos da regra testados; FIPE/estimativa identificadas; dado ausente indisponível.

**Regras:** FIN-04, FIN-05, VEH-03. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter. **Dependências específicas:** FIN-001, FIN-002. **Evidência:** pendente.

### FIN-004 — Simulação comercial

**Prioridade:** P0 · **Macro:** 03 · **Estado:** não verificado.

**Necessidade:** Usuário quer estimar preço de venda.

**Aceite:** Simular preço, custos e lucro sem criar receita; separar hipótese e realizado; denominador zero tratado.

**Regras:** FIN-05, FIN-04. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter. **Dependências específicas:** FIN-003. **Evidência:** pendente.

### FIN-005 — Cancelamento e estorno

**Prioridade:** P0 · **Macro:** 03 · **Estado:** não verificado.

**Necessidade:** Usuário quer corrigir sem ocultar histórico.

**Aceite:** Justificativa e ator obrigatórios; registro original preservado; estorno idempotente; relatório e totais corrigidos.

**Regras:** FIN-06, FIN-01. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter. **Dependências específicas:** FIN-001. **Evidência:** pendente.

### FIN-006 — Dashboard financeiro e relatórios

**Prioridade:** P0 · **Macro:** 03 · **Estado:** não verificado.

**Necessidade:** Gestor quer visão consolidada.

**Aceite:** Filtro período e espaço; deduplicar compartilhados; previsto/realizado/caixa separados; exportação autorizada, sem expor outro tenant.

**Regras:** FIN-08, TNT-01. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter. **Dependências específicas:** FIN-003, FIN-005. **Evidência:** pendente.

### COL-001 — Compartilhamento e convite externo

**Prioridade:** P0 · **Macro:** 04 · **Estado:** não verificado.

**Necessidade:** Titular quer colaborar com parceiro.

**Aceite:** Convite com prazo, destinatário e escopo; aceita/rejeita; usuário novo pode criar conta e aceitar; acesso só à ficha autorizada.

**Regras:** COL-01, COL-02, TNT-02. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter. **Dependências específicas:** TNT-003, VEH-002. **Evidência:** pendente.

### COL-002 — Matriz de acesso por veículo

**Prioridade:** P0 · **Macro:** 04 · **Estado:** não verificado.

**Necessidade:** Titular quer controlar leitura e escrita.

**Aceite:** Permissões separadas para financeiro, lançamentos, documentos e histórico; negar por padrão; verificar API em todos os endpoints e anexos.

**Regras:** COL-02, COL-03. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter. **Dependências específicas:** COL-001. **Evidência:** pendente.

### COL-003 — Revogação segura

**Prioridade:** P0 · **Macro:** 04 · **Estado:** não verificado.

**Necessidade:** Titular quer encerrar colaboração.

**Aceite:** Acesso e streams revogados; links privados limitados; registro anterior preservado; direitos financeiros não apagados; tentativa offline posterior rejeitada.

**Regras:** COL-04, SOC-05. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter. **Dependências específicas:** COL-002. **Evidência:** pendente.

### COL-004 — Transferência de ficha

**Prioridade:** P0 · **Macro:** 04 · **Estado:** não verificado.

**Necessidade:** Titular quer entregar acompanhamento.

**Aceite:** Aceite explícito, autorização societária aplicável; ciclo origem arquivado, destino ativo sem somar histórico; idempotência e rejeição de conflito de placa.

**Regras:** VEH-05, COL-02. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter. **Dependências específicas:** COL-002, VEH-003. **Evidência:** pendente.

### SOC-001 — Ativar sociedade opcional

**Prioridade:** P0 · **Macro:** 04 · **Estado:** não verificado.

**Necessidade:** Parceiros querem formalizar participação.

**Aceite:** Separar ACL e direito econômico; acordo igual/proporcional/personalizado; total 100%; aceite dos envolvidos e condições de prejuízo.

**Regras:** SOC-01, SOC-02. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter. **Dependências específicas:** COL-002. **Evidência:** pendente.

### SOC-002 — Versionar acordos

**Prioridade:** P0 · **Macro:** 04 · **Estado:** não verificado.

**Necessidade:** Sócio quer evitar mudança unilateral.

**Aceite:** Acordo vigente imutável; nova versão pendente até aceites; histórico e auditoria preservados; rejeitar percentuais inválidos.

**Regras:** SOC-02, ADM-02. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter. **Dependências específicas:** SOC-001. **Evidência:** pendente.

### SOC-003 — Aportes e reembolsos

**Prioridade:** P0 · **Macro:** 04 · **Estado:** não verificado.

**Necessidade:** Sócio quer saber quanto investiu.

**Aceite:** Aporte não é receita; custo e reembolso não duplicam; autor/pagador distintos; saldo individual reconciliado.

**Regras:** SOC-03, FIN-07. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter. **Dependências específicas:** SOC-002, FIN-001. **Evidência:** pendente.

### SOC-004 — Distribuir resultado gerencial

**Prioridade:** P0 · **Macro:** 04 · **Estado:** não verificado.

**Necessidade:** Sócio quer saber seu direito.

**Aceite:** Testar exemplo de 65 mil e aportes desiguais; arredondar sem resíduo perdido; separar caixa disponível de direito; tratar prejuízo conforme acordo.

**Regras:** SOC-03, SOC-04, FIN-05. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter. **Dependências específicas:** SOC-003, FIN-003. **Evidência:** pendente.

### SOC-005 — Prestação de contas e acertos

**Prioridade:** P0 · **Macro:** 04 · **Estado:** não verificado.

**Necessidade:** Sócio quer fechar operação.

**Aceite:** Extrato por participante e saldo; acertos externos parciais/integral com comprovante; impedimento de encerramento indevido; nenhuma transferência bancária.

**Regras:** SOC-04, SOC-05. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter. **Dependências específicas:** SOC-004, FIN-002. **Evidência:** pendente.

### NET-001 — Conexões, busca e favoritos

**Prioridade:** P0 · **Macro:** 04 · **Estado:** não verificado.

**Necessidade:** Usuário quer localizar parceiro.

**Aceite:** Busca exata e anti-enumeração; convites aceitos/rejeitados; favoritos privados; não conceder ACL automaticamente.

**Regras:** NET-01, COL-01. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter. **Dependências específicas:** a confirmar na auditoria. **Evidência:** pendente.

### NET-002 — Chat individual e por veículo

**Prioridade:** P0 · **Macro:** 04 · **Estado:** não verificado.

**Necessidade:** Usuário quer conversar em contexto seguro.

**Aceite:** Texto/anexo privado, não lidas, SSE ou transporte existente validado; novo membro sem histórico anterior automático; revogação encerra canal.

**Regras:** NET-02, COL-03, COL-04. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter. **Dependências específicas:** NET-001, COL-002. **Evidência:** pendente.

### NET-003 — Bloqueio e denúncia

**Prioridade:** P0 · **Macro:** 04 · **Estado:** não verificado.

**Necessidade:** Usuário quer se proteger.

**Aceite:** Bloquear abordagens elegíveis e denunciar; moderação com acesso mínimo; não apagar obrigações financeiras; auditoria.

**Regras:** NET-02, SEC-01. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter. **Dependências específicas:** NET-002. **Evidência:** pendente.

### PLN-001 — Catálogo de planos e cotas

**Prioridade:** P0 · **Macro:** 05 · **Estado:** não verificado.

**Necessidade:** Operador quer definir benefícios dinamicamente.

**Aceite:** Free permanente e planos pagos; valores/cotas banco; null e zero distintos; atomicidade e testes de limite; direitos por espaço.

**Regras:** PLN-01, PLN-02. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter, fluxo-repasse-admin. **Dependências específicas:** a confirmar na auditoria. **Evidência:** pendente.

### PLN-002 — Upgrade, downgrade e cancelamento

**Prioridade:** P0 · **Macro:** 05 · **Estado:** não verificado.

**Necessidade:** Cliente quer ajustar assinatura.

**Aceite:** Preservar históricos e vigência; impedir novas inclusões acima de cota; ação clara sem retenção obrigatória; cancelar no canal adequado.

**Regras:** PLN-02, PLN-03, VEH-06. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter. **Dependências específicas:** PLN-001, BIL-003. **Evidência:** pendente.

### PLN-003 — Oferta contextual e comparação

**Prioridade:** P0 · **Macro:** 05 · **Estado:** não verificado.

**Necessidade:** Usuário quer entender benefício.

**Aceite:** Aviso no limite e comparação dinâmica; sem interromper operação essencial; preço e vigência antes de contratar.

**Regras:** GRW-01, PLN-01. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter. **Dependências específicas:** a confirmar na auditoria. **Evidência:** pendente.

### BIL-001 — Mercado Pago Web

**Prioridade:** P0 · **Macro:** 05 · **Estado:** não verificado.

**Necessidade:** Cliente quer assinar com segurança.

**Aceite:** Mensal/anual elegível; checkout, confirmação servidor, webhook autenticado, reconciliação, idempotência; ambiente e dados de teste isolados.

**Regras:** BIL-01, BIL-02, BIL-03. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter, fluxo-repasse-admin. **Dependências específicas:** PLN-001. **Evidência:** pendente.

### BIL-002 — Compras e assinaturas nativas

**Prioridade:** P0 · **Macro:** 05 · **Estado:** não verificado.

**Necessidade:** Cliente mobile quer direitos reconhecidos.

**Aceite:** Integração Play/Apple conforme estratégia e políticas verificadas; backend valida recibos/tokens; restauração de compras, renovação, estorno; não duplicar assinatura por dispositivo.

**Regras:** BIL-01, BIL-02, BIL-03. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter, fluxo-repasse-admin. **Dependências específicas:** PLN-001. **Evidência:** pendente.

### BIL-003 — Reconciliação e histórico comercial

**Prioridade:** P0 · **Macro:** 05 · **Estado:** não verificado.

**Necessidade:** Operador quer acompanhar cobrança.

**Aceite:** Pedidos, estados, taxas e restituição separados; simular evento fora de ordem e duplicado; conciliar falha sem perder direito vigente.

**Regras:** BIL-02, BIL-04, PLN-03. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter, fluxo-repasse-admin. **Dependências específicas:** BIL-001, BIL-002. **Evidência:** pendente.

### ADM-001 — RBAC e MFA administrativo

**Prioridade:** P0 · **Macro:** 05 · **Estado:** não verificado.

**Necessidade:** Proprietário quer delegar sem exposição.

**Aceite:** Papéis e permissões granulares, MFA obrigatório, negação de escalada e acesso privado; auditoria de ações críticas.

**Regras:** ADM-01, TNT-04, IAM-05. **Repos:** fluxo-repasse-api, fluxo-repasse-admin. **Dependências específicas:** a confirmar na auditoria. **Evidência:** pendente.

### ADM-002 — Usuário 360 e Empresa 360

**Prioridade:** P0 · **Macro:** 05 · **Estado:** não verificado.

**Necessidade:** Suporte quer conhecer relação comercial.

**Aceite:** Usuários, vínculos, status, consumo, assinatura e eventos autorizados; não expor documentos, chats ou finanças privadas; filtros e paginação.

**Regras:** ADM-01, PLN-01. **Repos:** fluxo-repasse-api, fluxo-repasse-admin. **Dependências específicas:** a confirmar na auditoria. **Evidência:** pendente.

### ADM-003 — Configuração comercial e gateways

**Prioridade:** P0 · **Macro:** 05 · **Estado:** não verificado.

**Necessidade:** Operador quer alterar preços e cotas.

**Aceite:** CRUD validado; snapshot de contrato preservado; credencial mascarada; sandbox separado; histórico antes/depois sem segredo.

**Regras:** ADM-02, INT-01, BIL-03. **Repos:** fluxo-repasse-api, fluxo-repasse-admin. **Dependências específicas:** a confirmar na auditoria. **Evidência:** pendente.

### ADM-004 — Feature flags e saúde básica

**Prioridade:** P0 · **Macro:** 05 · **Estado:** não verificado.

**Necessidade:** Operador quer controlar disponibilidade.

**Aceite:** Flags por escopo, sem alterar ACL; health checks, filas, webhooks e alertas básicos; preservar pedidos pagos; sem comandos arbitrários.

**Regras:** ADM-03, INT-02. **Repos:** fluxo-repasse-api, fluxo-repasse-admin. **Dependências específicas:** a confirmar na auditoria. **Evidência:** pendente.

### BI-001 — Dashboard SaaS e métricas básicas

**Prioridade:** P0 · **Macro:** 05 · **Estado:** não verificado.

**Necessidade:** Proprietário quer acompanhar negócio.

**Aceite:** MRR normalizado, receita recebida, estornos, planos, utilização e contagem de ativos com definição; métricas sem eventos suficientes marcadas indisponíveis.

**Regras:** BIL-04, GRW-03. **Repos:** fluxo-repasse-api, fluxo-repasse-admin. **Dependências específicas:** BIL-003. **Evidência:** pendente.

### BI-002 — Dashboard adaptativo do cliente

**Prioridade:** P0 · **Macro:** 03 · **Estado:** não verificado.

**Necessidade:** Usuário quer indicadores úteis.

**Aceite:** Três perfis com prioridade visual distinta; mesmos dados autorizados; custo, consumo ou resultado conforme dados; sem cálculo divergente no cliente.

**Regras:** FIN-05, FIN-08. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter. **Dependências específicas:** a confirmar na auditoria. **Evidência:** pendente.

### INT-001 — FIPE resiliente

**Prioridade:** P0 · **Macro:** 02 · **Estado:** não verificado.

**Necessidade:** Usuário quer consultar referência.

**Aceite:** Identificar fonte real; cache com competência e data; contingência manual; timeout/retry conforme risco; sem alegar API oficial sem comprovação.

**Regras:** INT-01, INT-02, VEH-02. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter. **Dependências específicas:** a confirmar na auditoria. **Evidência:** pendente.

### INT-002 — Notificação interna e push

**Prioridade:** P0 · **Macro:** 04 · **Estado:** não verificado.

**Necessidade:** Colaborador quer receber avisos relevantes.

**Aceite:** Persistir interna; FCM sem autenticar; preferências e ACL na entrega; deep link protegido; revogar token/sessão; fallback sem FCM.

**Regras:** INT-03, NET-02. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter. **Dependências específicas:** a confirmar na auditoria. **Evidência:** pendente.

### INT-003 — E-mail transacional

**Prioridade:** P0 · **Macro:** 04 · **Estado:** não verificado.

**Necessidade:** Usuário quer receber convites e recuperação.

**Aceite:** Envio em fila, template pt-BR, link temporário, sem duplicidade; falha observável e reprocessamento controlado.

**Regras:** INT-01, INT-02, COL-01. **Repos:** fluxo-repasse-api. **Dependências específicas:** a confirmar na auditoria. **Evidência:** pendente.

### INT-004 — Storage privado

**Prioridade:** P0 · **Macro:** 02 · **Estado:** não verificado.

**Necessidade:** Usuário quer guardar arquivos com segurança.

**Aceite:** Laravel storage abstraído; arquivos privados por padrão; autorização e links curtos; validar tipo/tamanho e acesso cruzado.

**Regras:** SEC-01, INT-01. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter. **Dependências específicas:** a confirmar na auditoria. **Evidência:** pendente.

### SEC-001 — Privacidade e direitos

**Prioridade:** P0 · **Macro:** 06 · **Estado:** não verificado.

**Necessidade:** Titular quer controlar dados.

**Aceite:** Inventário, política, termos versionados, preferências, canal de direitos, exportação e exclusão com retenção fundamentada; sem apagar direitos de terceiros.

**Regras:** SEC-02, SEC-03. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter, fluxo-repasse-admin. **Dependências específicas:** a confirmar na auditoria. **Evidência:** pendente.

### SEC-002 — Auditoria de segurança transversal

**Prioridade:** P0 · **Macro:** 06 · **Estado:** não verificado.

**Necessidade:** Proprietário quer evitar vazamento.

**Aceite:** Testar IDOR/BOLA, mass assignment, cache, ACL, jobs, streams, arquivos e sessões; corrigir falhas impeditivas; evidência por requisito.

**Regras:** SEC-01, SEC-05, TNT-01. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter, fluxo-repasse-admin. **Dependências específicas:** a confirmar na auditoria. **Evidência:** pendente.

### SEC-003 — Resiliência e incidentes

**Prioridade:** P0 · **Macro:** 06 · **Estado:** não verificado.

**Necessidade:** Operador quer recuperar operação.

**Aceite:** Documentar backup e restore, runbook, classificação, responsáveis e alertas; testes locais de recuperação; restauração real é gate de homologação.

**Regras:** SEC-04, ADM-02. **Repos:** fluxo-repasse-api, fluxo-repasse-admin. **Dependências específicas:** a confirmar na auditoria. **Evidência:** pendente.

### UX-001 — Design System e navegação

**Prioridade:** P0 · **Macro:** 06 · **Estado:** não verificado.

**Necessidade:** Usuário quer experiência consistente.

**Aceite:** Auditar Stitch e layouts reais; tokens e componentes reutilizados, temas, mobile duas colunas quando viável, desktop adaptado; sem redesign arbitrário.

**Regras:** UX-01, UX-02. **Repos:** fluxo-repasse-app, fluxo-repasse-flutter, fluxo-repasse-admin. **Dependências específicas:** a confirmar na auditoria. **Evidência:** pendente.

### UX-002 — Estados de interface e rascunhos

**Prioridade:** P0 · **Macro:** 06 · **Estado:** não verificado.

**Necessidade:** Usuário quer não perder trabalho.

**Aceite:** Loading, vazio, erro, sucesso, cota, permissão; preservar rascunho seguro quando viável, sem contabilizar antes da confirmação; limpar ao trocar contexto.

**Regras:** UX-02, TNT-03. **Repos:** fluxo-repasse-app, fluxo-repasse-flutter. **Dependências específicas:** a confirmar na auditoria. **Evidência:** pendente.

### UX-003 — Acessibilidade, localização e desempenho

**Prioridade:** P0 · **Macro:** 06 · **Estado:** não verificado.

**Necessidade:** Usuário quer utilizar com conforto.

**Aceite:** pt-BR UTF-8, rótulos, contraste AA aplicável, teclado web, zoom/fonte, sem overflow; metas medidas em perfil definido, resultados documentados.

**Regras:** UX-01. **Repos:** fluxo-repasse-app, fluxo-repasse-flutter, fluxo-repasse-admin. **Dependências específicas:** a confirmar na auditoria. **Evidência:** pendente.

### UX-004 — Paridade funcional por canal

**Prioridade:** P0 · **Macro:** 06 · **Estado:** não verificado.

**Necessidade:** Proprietário quer evitar divergência.

**Aceite:** Matriz por requisito e canal; contratos compatíveis e cenários iguais; diferenças nativas documentadas; nenhum mock essencial em produção.

**Regras:** GOV-02, UX-01. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter, fluxo-repasse-admin. **Dependências específicas:** a confirmar na auditoria. **Evidência:** pendente.

### GRW-001 — Instrumentar ativação e cobrança

**Prioridade:** P0 · **Macro:** 05 · **Estado:** não verificado.

**Necessidade:** Proprietário quer medir uso real.

**Aceite:** Eventos idempotentes backend, onboarding, primeiro veículo/despesa, upgrade, assinatura; definição de coorte e origem; sem conteúdo privado.

**Regras:** GRW-01, GRW-03. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter, fluxo-repasse-admin. **Dependências específicas:** a confirmar na auditoria. **Evidência:** pendente.

### MKT-001 — Presença pública e ASO inicial

**Prioridade:** P0 · **Macro:** 06 · **Estado:** não verificado.

**Necessidade:** Visitante quer entender produto.

**Aceite:** Página pública, perfis, planos e cadastro; SEO técnico indexável, OG/JSON-LD, privacidade; ASO usa recursos reais e capturas; sem anunciar módulos futuros como disponíveis.

**Regras:** GRW-03, UX-01. **Repos:** fluxo-repasse-app, fluxo-repasse-flutter. **Dependências específicas:** a confirmar na auditoria. **Evidência:** pendente.

### QA-001 — Testes automatizados e contratos

**Prioridade:** P0 · **Macro:** 06 · **Estado:** não verificado.

**Necessidade:** Equipe quer evitar regressão.

**Aceite:** Testes unitários, feature, contrato e UI das jornadas críticas; build afetado; matriz evidência por SHA; falhas impeditivas resolvidas.

**Regras:** GOV-02, SEC-05. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter, fluxo-repasse-admin. **Dependências específicas:** a confirmar na auditoria. **Evidência:** pendente.

### QA-002 — Seeders de demonstração

**Prioridade:** P0 · **Macro:** 06 · **Estado:** não verificado.

**Necessidade:** Equipe quer homologar cenários.

**Aceite:** Criar perfis, tenants, veículos, finanças, sócios, convites, planos e histórico BI; cenários cross-tenant; não usar dados reais ou produção.

**Regras:** GOV-02, GOV-04. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter, fluxo-repasse-admin. **Dependências específicas:** a confirmar na auditoria. **Evidência:** pendente.

### QA-003 — Fechamento do código

**Prioridade:** P0 · **Macro:** 06 · **Estado:** não verificado.

**Necessidade:** Proprietário quer versão candidata.

**Aceite:** Swagger, instalação, env exemplo sem segredos, release notes e backlog atualizados; PRs não draft; código integrado contabilizado separadamente; evidências e próximos passos.

**Regras:** GOV-02, GOV-03. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter, fluxo-repasse-admin. **Dependências específicas:** a confirmar na auditoria. **Evidência:** pendente.

### REL-001 — Homologação funcional e segurança

**Prioridade:** Release · **Macro:** REL · **Estado:** não verificado.

**Necessidade:** Proprietário quer liberar com confiança.

**Aceite:** Executar E2E, restore real, teste de carga e ambiente, dispositivos físicos por canal; sem falha impeditiva; validação jurídica/privacidade registrada.

**Regras:** SEC-05, GOV-03. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter, fluxo-repasse-admin. **Dependências específicas:** a confirmar na auditoria. **Evidência:** pendente.

### REL-002 — Homologação financeira e publicação

**Prioridade:** Release · **Macro:** REL · **Estado:** não verificado.

**Necessidade:** Proprietário quer comercializar canal pronto.

**Aceite:** Pagamento real e cancelamento/estorno, provisionamento, termos, suporte, rollback, lojas quando aplicável; release gate por canal; Web independente quando pronta.

**Regras:** BIL-03, GOV-03. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter, fluxo-repasse-admin. **Dependências específicas:** a confirmar na auditoria. **Evidência:** pendente.

### REL-003 — Alpha, beta e lançamento controlado

**Prioridade:** Release · **Macro:** REL · **Estado:** não verificado.

**Necessidade:** Proprietário quer validar produto.

**Aceite:** Registrar coortes e feedback; tratar erros críticos; observar ativação e disposição a pagar; expandir por evidências, não por data rígida.

**Regras:** GOV-03, GRW-03. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter, fluxo-repasse-admin. **Dependências específicas:** a confirmar na auditoria. **Evidência:** pendente.


## Versão 1.1 — Inteligência veicular

### QRY-001 — Catálogo Zap Car e fornecedor

**Prioridade:** P1 · **Macro:** V11 · **Estado:** não verificado.

**Necessidade:** Operador quer definir oferta sustentável.

**Aceite:** Contrato de revenda e retenção validado; catálogo autenticado, snapshots de custos, margem e saldo; credenciais protegidas e ambiente separado.

**Regras:** QRY-01, INT-01. **Repos:** fluxo-repasse-api, fluxo-repasse-admin. **Dependências específicas:** a confirmar na auditoria. **Evidência:** pendente.

### QRY-002 — Compra e processamento de consulta

**Prioridade:** P1 · **Macro:** V11 · **Estado:** não verificado.

**Necessidade:** Usuário quer consultar procedência.

**Aceite:** Preço e cobertura claros; pagamento validado antes da execução; fila, idempotência, webhook/reconciliação e estado visível; sem nova cobrança por timeout.

**Regras:** QRY-02, BIL-01, BIL-02. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter, fluxo-repasse-admin. **Dependências específicas:** QRY-001, BIL-003. **Evidência:** pendente.

### QRY-003 — Relatório privado e vínculo ao veículo

**Prioridade:** P1 · **Macro:** V11 · **Estado:** não verificado.

**Necessidade:** Usuário quer consultar antes da compra.

**Aceite:** Central independente e Veículo 360; data, fonte, cobertura, acesso e retenção; PDF/JSON só se permitido; vínculo e despesa opcionais sem duplicidade.

**Regras:** QRY-03, FIN-09. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter. **Dependências específicas:** QRY-002. **Evidência:** pendente.

### QRY-004 — Falhas e restituição

**Prioridade:** P1 · **Macro:** V11 · **Estado:** não verificado.

**Necessidade:** Usuário quer solução se consulta falhar.

**Aceite:** Reconciliar falha ambígua; falha definitiva restitui conforme política; resultado válido sem registro tratado distintamente; histórico e alertas de margem.

**Regras:** QRY-04, ADM-02. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter, fluxo-repasse-admin. **Dependências específicas:** QRY-002. **Evidência:** pendente.

### INT-005 — Consulta por placa

**Prioridade:** P1 · **Macro:** V11 · **Estado:** não verificado.

**Necessidade:** Usuário quer agilizar cadastro.

**Aceite:** Fornecedor e custo confirmados; cota administrável, dados confirmados pelo usuário; fallback FIPE/manual; não acessar procedência sem compra.

**Regras:** VEH-02, INT-02. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter. **Dependências específicas:** a confirmar na auditoria. **Evidência:** pendente.

### PLN-004 — Adicionais e pacotes

**Prioridade:** P1 · **Macro:** V11 · **Estado:** não verificado.

**Necessidade:** Cliente quer ampliar sem trocar plano.

**Aceite:** Produto e validade configuráveis; consumo atômico, histórico e regras de estorno; sem dupla cobrança por item incluso.

**Regras:** PLN-01, BIL-05. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter, fluxo-repasse-admin. **Dependências específicas:** a confirmar na auditoria. **Evidência:** pendente.

### GRW-002 — Indicação, cupons e experimentação

**Prioridade:** P1 · **Macro:** V11 · **Estado:** não verificado.

**Necessidade:** Usuário quer recomendar o produto.

**Aceite:** Código e eventos elegíveis, antifraude, orçamento/limites/validade; teste sem renovação não autorizada; crédito não sacável.

**Regras:** GRW-02, BIL-05. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter, fluxo-repasse-admin. **Dependências específicas:** a confirmar na auditoria. **Evidência:** pendente.

### GRW-003 — Resumos, preferências e automações

**Prioridade:** P1 · **Macro:** V11 · **Estado:** não verificado.

**Necessidade:** Usuário quer comunicação útil.

**Aceite:** Campanhas segmentadas e frequência; respeitar opt-out; resumo autorizado; recuperação não dificulta cancelamento.

**Regras:** GRW-01, GRW-03. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter, fluxo-repasse-admin. **Dependências específicas:** a confirmar na auditoria. **Evidência:** pendente.

### BI-003 — Growth e economia unitária

**Prioridade:** P1 · **Macro:** V11 · **Estado:** não verificado.

**Necessidade:** Proprietário quer medir retenção.

**Aceite:** Coortes, CAC completo vs mídia, LTV estimado, churn e NRR; DRE gerencial com custos e margens; não inventar dados ausentes.

**Regras:** BIL-04, GRW-03. **Repos:** fluxo-repasse-api, fluxo-repasse-admin. **Dependências específicas:** a confirmar na auditoria. **Evidência:** pendente.

### MKT-002 — Calculadoras públicas e conteúdo

**Prioridade:** P1 · **Macro:** V11 · **Estado:** não verificado.

**Necessidade:** Visitante quer resolver problema real.

**Aceite:** Ferramentas de ROI/combustível/sociedade sem exigir cadastro; SEO indexável, dados não persistidos sem necessidade; CTA gratuito.

**Regras:** GRW-03. **Repos:** fluxo-repasse-flutter. **Dependências específicas:** a confirmar na auditoria. **Evidência:** pendente.


## Versão 1.2 — Negócios privados

### NET-004 — Perfil e descoberta opt-in

**Prioridade:** P1 · **Macro:** V12 · **Estado:** não verificado.

**Necessidade:** Profissional quer ser encontrado.

**Aceite:** Opt-in revogável; cidade e contato autorizados, informações privadas ocultas; bloqueio e anti-enumeração; verificação não comercializada.

**Regras:** NET-03, NET-04. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter. **Dependências específicas:** a confirmar na auditoria. **Evidência:** pendente.

### DEAL-001 — Oportunidades privadas e profissionais

**Prioridade:** P1 · **Macro:** V12 · **Estado:** não verificado.

**Necessidade:** Parceiro quer divulgar repasse.

**Aceite:** Publicação autorizada em público restrito; aceite ou proposta sem pagamento; dados comerciais independentes da ficha; moderação e disponibilidade.

**Regras:** DEAL-01, MKTPL-02. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter, fluxo-repasse-admin. **Dependências específicas:** NET-004. **Evidência:** pendente.


## Versão 2.0 — Marketplace

### MKTPL-001 — Anúncio público e moderação

**Prioridade:** P2 · **Macro:** V20 · **Estado:** não verificado.

**Necessidade:** Vendedor quer publicar oportunidade.

**Aceite:** Consentimento explícito, mídia autorizada, campos minimizados, fluxo de estado e expiração, moderação e denúncia; não divulgar finanças privadas.

**Regras:** MKTPL-01, MKTPL-04. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter, fluxo-repasse-admin. **Dependências específicas:** DEAL-001. **Evidência:** pendente.

### MKTPL-002 — Busca, propostas e contrapropostas

**Prioridade:** P2 · **Macro:** V20 · **Estado:** não verificado.

**Necessidade:** Comprador quer negociar veículo.

**Aceite:** Filtros, conversa contextual, proposta e contraproposta; aceite não gera transferência/receita; confirmação explícita no Veículo 360.

**Regras:** MKTPL-02, DEAL-01. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter. **Dependências específicas:** MKTPL-001. **Evidência:** pendente.

### MKTPL-003 — Vitrines, cotas e impulsionamento

**Prioridade:** P2 · **Macro:** V20 · **Estado:** não verificado.

**Necessidade:** Anunciante quer visibilidade.

**Aceite:** Duração e preço dinâmicos, pagamento validado, indicação de patrocínio; não garantir venda; expiração e relatório de entrega.

**Regras:** MKTPL-03, BIL-01. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter, fluxo-repasse-admin. **Dependências específicas:** MKTPL-001. **Evidência:** pendente.

### MKTPL-004 — Intenção de compra e reputação

**Prioridade:** P2 · **Macro:** V20 · **Estado:** não verificado.

**Necessidade:** Comprador quer encontrar oferta.

**Aceite:** Intenção voluntária, alertas limitados, avaliação elegível e contestável, antifraude; separar verificação de publicidade.

**Regras:** MKTPL-04, NET-04. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter, fluxo-repasse-admin. **Dependências específicas:** a confirmar na auditoria. **Evidência:** pendente.


## Versão 2.1 — Serviços automotivos

### SRV-001 — Diretório e perfil comercial

**Prioridade:** P2 · **Macro:** V21 · **Estado:** não verificado.

**Necessidade:** Prestador quer divulgar serviço.

**Aceite:** Categoria/região, verificação e documentos privados, ativação moderada; capacidade opcional, não novo perfil obrigatório.

**Regras:** SRV-01, ADM-01. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter, fluxo-repasse-admin. **Dependências específicas:** a confirmar na auditoria. **Evidência:** pendente.

### SRV-002 — Orçamentos e distribuição de leads

**Prioridade:** P2 · **Macro:** V21 · **Estado:** não verificado.

**Necessidade:** Cliente quer receber propostas.

**Aceite:** Solicitação autorizada, resumo mínimo, limite de prestadores, pagamento/consumo de acesso, liberação consentida, contestação de inválidos.

**Regras:** SRV-02, SRV-03. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter, fluxo-repasse-admin. **Dependências específicas:** SRV-001. **Evidência:** pendente.

### PTR-001 — Planos de parceiros e painel

**Prioridade:** P2 · **Macro:** V21 · **Estado:** não verificado.

**Necessidade:** Prestador quer gerir oportunidades.

**Aceite:** Catálogo, presença e visibilidade, indicadores de lead e custo; assinaturas distintas das de gestão; sem garantia de fechamento.

**Regras:** SRV-01, BIL-04. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter, fluxo-repasse-admin. **Dependências específicas:** SRV-001, SRV-002. **Evidência:** pendente.

### ADS-001 — Publicidade contextual

**Prioridade:** P2 · **Macro:** V21 · **Estado:** não verificado.

**Necessidade:** Parceiro quer anunciar.

**Aceite:** Campanha com posicionamento, período, orçamento, região e categoria; identificada; dados privados não segmentam; métricas agregadas e limites.

**Regras:** ADS-01, NET-04. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter, fluxo-repasse-admin. **Dependências específicas:** a confirmar na auditoria. **Evidência:** pendente.

### PTR-002 — Afiliados e comissões

**Prioridade:** P2 · **Macro:** V21 · **Estado:** não verificado.

**Necessidade:** Parceiro quer indicar clientes.

**Aceite:** Atribuição e pagamento confirmado; cálculo contratual, estorno, antifraude, aprovação de comissão; sem pagar por cadastro falso.

**Regras:** GRW-02, BIL-05. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter, fluxo-repasse-admin. **Dependências específicas:** a confirmar na auditoria. **Evidência:** pendente.

### BI-004 — BI de parceiros e mercado

**Prioridade:** P2 · **Macro:** V21 · **Estado:** não verificado.

**Necessidade:** Proprietário quer avaliar expansão.

**Aceite:** Leads, campanhas, propostas, anúncios, qualidade e margem; GMV informado separado da receita; sem expor conteúdo privado.

**Regras:** BIL-04, SRV-03. **Repos:** fluxo-repasse-api, fluxo-repasse-admin. **Dependências específicas:** a confirmar na auditoria. **Evidência:** pendente.


## Versão 3.0 — Inteligência e automação

### AI-001 — OCR de comprovantes

**Prioridade:** P2 · **Macro:** V30 · **Estado:** não verificado.

**Necessidade:** Usuário quer reduzir digitação.

**Aceite:** Extração sugere valor/data/categoria; confirmação antes do lançamento, custo e privacidade controlados; não executar automaticamente.

**Regras:** INT-04, FIN-01. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter, fluxo-repasse-admin. **Dependências específicas:** a confirmar na auditoria. **Evidência:** pendente.

### AI-002 — Assistência inteligente

**Prioridade:** P2 · **Macro:** V30 · **Estado:** não verificado.

**Necessidade:** Usuário quer compreender dados.

**Aceite:** IA explica cálculo determinístico, sugere anúncio e checklist; minimizar contexto e validar autorização; cotas, custos, erros e revisão humana.

**Regras:** INT-04, SEC-02. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter, fluxo-repasse-admin. **Dependências específicas:** a confirmar na auditoria. **Evidência:** pendente.

### INT-006 — Assinatura eletrônica e documentos

**Prioridade:** P2 · **Macro:** V30 · **Estado:** não verificado.

**Necessidade:** Parceiros querem formalizar acordo.

**Aceite:** Fornecedor avaliado; documento e aceite auditáveis, preço claro, sem substituir transferência oficial; armazenamento autorizado.

**Regras:** INT-01, SEC-02. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter, fluxo-repasse-admin. **Dependências específicas:** a confirmar na auditoria. **Evidência:** pendente.

### INT-007 — Comunicação e automação avançadas

**Prioridade:** P2 · **Macro:** V30 · **Estado:** não verificado.

**Necessidade:** Usuário quer comunicações úteis.

**Aceite:** WhatsApp API oficial quando contratado; consentimento e opt-out, custo e rate limiting; não substituir chat privado.

**Regras:** INT-02, GRW-01. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter, fluxo-repasse-admin. **Dependências específicas:** a confirmar na auditoria. **Evidência:** pendente.

### UX-005 — Offline avançado

**Prioridade:** P2 · **Macro:** V30 · **Estado:** não verificado.

**Necessidade:** Usuário quer trabalhar com rede instável.

**Aceite:** Fila idempotente, conflitos explícitos, revogação revalidada, cache protegido; não executar compra ou transferência offline.

**Regras:** UX-02, TNT-03. **Repos:** fluxo-repasse-api, fluxo-repasse-app, fluxo-repasse-flutter. **Dependências específicas:** a confirmar na auditoria. **Evidência:** pendente.

## Controle de mudanças e status
Estados de execução: backlog → pronto → em execução → em revisão → integrado → aceito no código. Homologação e publicação em trilhas próprias. Estado de aderência: implementado, parcial, pendente, divergente, redundante, futuro, não verificado, não aplicável (justificado). Não confundir estado de PR com main. A cada macroentrega registrar SHA, arquivos, critérios, comandos/resultados e pendências. Não usar quantidade de commits como progresso.

O arquivo `BACKLOG.json` contém os mesmos IDs, versão, macro, regras, critérios e dependências em formato estruturado para importação futura; não cria issues no GitHub. Não editar separadamente de forma divergente.

### Marketplace — aceite técnico pendente
Governança, denúncias, BI e paridade incremental propostas em Macroentrega 03; ver [matriz e gates](MARKETPLACE-MACRO-03.md). Não considerar teste escrito ou merge como homologação.
