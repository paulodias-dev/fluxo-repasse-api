# 16 — Decision Log

**Fluxo Repasse | Master Product Plan v1.0 | 01/12/2026**

## Registro das decisões
Todas as 20 decisões estratégicas foram aprovadas na opção C em 01/12/2026, com ressalvas explícitas nas decisões 02 e 05. Este registro consolida o entendimento, não reproduz integralmente as mensagens. As alternativas e exemplos anteriores não constituem compromissos não aprovados.

| ID | Tema | Decisão C aprovada | Condições e ressalvas |
|---|---|---|---|
| D-01 | Posicionamento | Ecossistema de negócios automotivos | Gestão é o núcleo; expansão modular, sem tornar marketplace uma dependência do MVP. |
| D-02 | Público | Particular, Repassador e Lojista | Todos podem compartilhar veículos e lançar despesas/receitas quando autorizados. Não criar perfil de investidor. |
| D-03 | Contas | Identidade universal e múltiplos espaços | Carteira pessoal automática; empresas opcionais; vínculo de membro distinto de ACL de veículo; plano por espaço de trabalho. |
| D-04 | Onboarding | Inteligente e progressivo | Cadastro mínimo, escolha editável de perfil, primeiro veículo opcional, convites contextualizados; dados adicionais somente quando necessários. |
| D-05 | Veículos | Veículo 360 e consultas pagas | Placa obrigatória, FIPE ou cadastro guiado, ciclo de vida flexível. Histórico de leilão e outras consultas via fornecedor, preço definido pelo Admin; Zap Car inicial. |
| D-06 | Financeiro | Gerencial, inteligente e colaborativo | Autor e pagador distintos; previsto e realizado separados; cálculos centralizados, cancelamento/estorno auditável; sem movimentação bancária. |
| D-07 | Sociedades | Colaboração universal e sociedade opcional | Participação econômica não decorre de acesso. Aportes, percentuais aceitos, lucros/prejuízos, restituição e acertos externos; sem custódia. |
| D-08 | Conexões | Rede híbrida | Privado por padrão; descoberta opt-in, conexão aceita, favoritos privados, chat individual e por veículo; reputação somente quando elegível. |
| D-09 | Marketplace | Híbrido integrado | Anúncios públicos, oportunidades profissionais e privadas, ofertas e integração ao Veículo 360. Publicação explícita. Não depender de comissão sobre venda. |
| D-10 | Monetização | Híbrida e modular | Freemium, assinatura, adicionais, consultas, visibilidade, parceiros e publicidade; colaboração básica gratuita; pagamento confirmado no backend; preços hipotéticos. |
| D-11 | Planos | Escaláveis e configuráveis | Free permanente; cotas, benefícios, preços, vigências e disponibilidade no banco via Admin. Preservar históricos no downgrade. |
| D-12 | Retenção | Product-Led Growth | Ativação, upgrade contextual, notificações relevantes, indicação, coortes, cancelamento transparente. |
| D-13 | Receitas complementares | Ecossistema de serviços e parceiros | Consultas próprias/pagas, diretório, orçamentos, leads e publicidade; sem depender de confirmação de serviço externo. |
| D-14 | Admin | Central modular com BI | Controle de SaaS, usuários, empresas, billing, catálogo, fornecedores, growth, segurança e operação; não criar ERP empresarial. |
| D-15 | Integrações | Arquitetura modular gerenciável | Adaptadores Laravel, cache, filas, resiliência, idempotência e custos; Firebase somente notificações como base aprovada, JWT Laravel; avaliar outras funções separadamente. |
| D-16 | UX/UI | Design System unificado e experiências adaptativas | Mobile-first, widgets compactos, temas, responsividade desktop; preservar layout aprovado e Stitch Aero Velvet; não impor UI idêntica. |
| D-17 | Segurança | Privacy/Security by Design orientadas ao risco | Isolamento, autorização granular, MFA administrativo, dados privados, integridade, privacidade e recuperação; não cobrar pela segurança básica. |
| D-18 | Lançamento | MVP comercial robusto e expansão progressiva | Versões 1.0–3.0; seis macroentregas de adequação, homologação e publicação separadas; Web pode lançar primeiro. |
| D-19 | Marketing | Estratégia híbrida baseada em dados | Tráfego pago, SEO, ASO, conteúdo, indicações, influenciadores, B2B; orçamento e metas experimentais. |
| D-20 | Governança | Ágil orientada por produto e macroentregas | Backlog único, docs vivos, auditoria, ADRs, critérios, PR sem draft, sem merge sem autorização; progresso por evidência. |

## Resolução de conflitos e precedência
- D-02 elimina perfil obrigatório de investidor; participação e colaboração disponíveis aos três perfis.
- D-05 torna consulta de leilão e outras consultas pagas requisito do produto, com custos/preços definidos no Admin. D-18 aloca a entrega padrão na 1.1, com antecipação excepcional controlada; não cancelar o requisito nem bloquear o MVP por padrão.
- D-06/07/09/10 excluem custódia e intermediação financeira de veículos; “repasse”, “acerto” e “venda” são registros gerenciais; cobrança SaaS é separada.
- D-08 e D-09 separam rede privada, perfil opt-in e anúncio público; relacionamento não concede ACL. D-18 reserva descoberta/perfil comercial para 1.2 e marketplace público para 2.0.
- D-11 aprova mecanismo de planos, não preços; Free/Plus/Pro/Business e limites numéricos são referência. D-13 amplia receitas sem transformar prestador em quarto perfil obrigatório.
- D-15 mantém Laravel JWT; Firebase para FCM como base aprovada. Analytics adicional necessita avaliação separada, não altera autenticação.
- D-16 preserva experiência existente; wireframes e paletas das conversas são conceituais.
- D-17 segurança por design prevalece sobre qualquer conveniência de marketing ou administração.
- D-18 distingue 100% de código, homologação e publicação. D-20 exige progresso baseado em evidências, sem merge não autorizado.

## Parâmetros e decisões pendentes de validação
| ID | Assunto | Encaminhamento |
|---|---|---|
| V-01 | Preços, cotas de fotos/equipe/sociedade, benefícios, anualidade e descontos | validar economia unitária e aprovar configuração comercial |
| V-02 | Custos, cobertura, revenda, armazenamento e direitos Zap Car | validar contrato e catálogo autenticado antes de vender |
| V-03 | Canal de cobrança digital, taxas, login social e políticas de loja | confirmar no lançamento por canal |
| V-04 | Provedor FIPE, consulta de placa, cache e custo | identificar atual e verificar condições |
| V-05 | Infraestrutura, RPO/RTO e disponibilidade | aferir capacidade/custos e restaurar backup |
| V-06 | LGPD, termos, retenção, incidentes e atividades reguladas | avaliação jurídica da operação real |
| V-07 | Layouts, tokens, navegação, paridade e metas UX | auditoria de interfaces existentes e teste de usabilidade |
| V-08 | Percentual real de código, pesos, esforço e prazo | Macro 01, evidências por SHA |
| V-09 | Orçamento, conversão, CAC, mix, campanhas e metas | validar por experimento, sem autorização de gasto |
| V-10 | Política de verificação comercial, antifraude e moderação | detalhar antes de abrir módulos futuros |

## Controle de mudanças
Nova decisão: ID sequencial D-21+, data, proponente, problema, alternativas, decisão, aprovador, escopo impactado, regras/requisitos, versão, consequências, atualização de peso se necessária. Não sobrescrever decisão histórica; registrar a substituição e razão. ADRs técnicos seguem fluxo equivalente. Priorizar segurança e integridade; nenhum exemplo econômico autoriza cobrança ou compra.
