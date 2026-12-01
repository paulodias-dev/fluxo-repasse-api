# 14 — Growth, aquisição e retenção

**Fluxo Repasse | Master Product Plan v1.0 | 01/12/2026**

## Posicionamento e canais
Seus veículos. Seus negócios. Seu controle. Particular: custo e organização; repassador: resultado, aportes e acertos; lojista: estoque, equipe e produtividade. Estratégia híbrida orientada a dados (Meta/Google, SEO, ASO, conteúdo, comunidades, indicações, influenciadores e B2B). Repartição inicial sugerida por público: 50% repassador, 30% particular, 20% lojista. Validar CAC, ativação, ARPA e retenção por segmento. Não vender promessa de lucro garantido.

## Plano de mídia hipotético
R$ 1.500/mês para experimentos: R$ 750 Meta, R$ 450 Google, R$ 150 remarketing se audiência elegível, R$ 150 experimentos. Não é autorização de gasto. Exclui produção e equipe. Exemplo CPC R$ 0,80 → 1.875 cliques; cadastro 25% → ~469; ativação 60% → ~281; pagantes 8% dos ativos → ~22; CAC de mídia ~R$ 68,18 (22 pagantes). Com ARPA R$ 48,90 e margem de contribuição 70%, contribuição mensal por pagante R$ 34,23; payback simplificado ~1,99 mês; churn hipotético 5% → LTV contribuição R$ 684,60 e LTV/CAC ~10,04. Não são resultados, não inclui CAC completo, pressupõe estabilidade e conversão arredondada. Recalibrar com dados reais e custos completos.

## Funil e eventos
| Etapa | Evento de referência | Denominador |
|---|---|---|
| Aquisição | account_registered | visitantes/cadastros elegíveis por origem |
| Onboarding | onboarding_completed | novos cadastros |
| Ativação | first_vehicle_created | novos cadastros em 24 h |
| Primeiro valor | first_expense_registered | novos cadastros em 7 dias |
| Colaboração | vehicle_shared, invitation_accepted | usuários/veículos elegíveis |
| Conversão | plan_limit_reached, checkout_started, subscription_activated | espaços ativos elegíveis |
| Retenção | subscription_renewed, cancelled, user_reactivated | coorte e período definidos |
| Expansão | subscription_upgraded, consultation_purchased | espaços pagantes/ativos |
| Indicação | referral_validated | convites válidos e atribuídos |

A API confirma eventos críticos, deduplica e registra timestamp, contexto mínimo, origem e versão. Não enviar placa, valores privados, conversas, CPF, documentos ou termos de sociedade a plataformas de ads. Atribuição UTM/código/deep link; definir janela e modelo antes de análise. Analytics adicional (incluindo Firebase Analytics) só mediante avaliação específica; autenticação permanece Laravel e Firebase FCM é integração-base.

## Métricas e metas sugeridas
| KPI | Definição | Hipótese inicial |
|---|---|---|
| North Star | Fichas canônicas únicas com evento operacional válido no mês | monitorar tendência |
| Onboarding | concluídos / cadastros | >= 80% |
| Ativação 24h | primeiro veículo / cadastros elegíveis | >= 70% |
| Primeiro lançamento 7d | primeiro lançamento / cadastros | >= 50% |
| Retenção D30 | coorte com atividade elegível na janela D30 definida | >= 40% |
| Conversão paga | espaços pagantes / ativos elegíveis | 5–10% |
| Churn de assinantes | perdidos / base pagante inicial, excluir novas entradas | <= 5% mensal |
| MRR | recorrência mensal normalizada | acompanhar |
| NRR | (MRR inicial + expansão − contração − churn) / MRR inicial | acompanhar |
| CAC completo | custos atribuíveis / novos pagantes | hipótese <= R$ 100 |
| LTV/CAC | LTV contribuição / CAC completo | > 3x |
| Payback | CAC / contribuição mensal por cliente | <= 6 meses |
| Origem indicação | atribuídos validados / novos clientes elegíveis | >= 20% após maturidade |

Métricas sem base suficiente devem ser indisponíveis, não zero presumido. Distinguir usuários, espaços, assinaturas, veículos, receita e GMV informado. Coortes por data de ativação/assinatura e perfil, evitar misturar denominadores. LTV simplificado usa margem e churn estáveis; indicar limitações. Metas não são benchmarks.

## PLG e fidelização
Onboarding contextual e estados vazios → primeiro veículo → primeira despesa → colaboração → oferta de upgrade quando necessidade surgir. Notificações operacionais relevantes, resumo mensal, preferências por categoria e opt-out comercial; não interromper operação essencial. Recuperação por inatividade real, não somente login. Proposta de teste premium de 7 dias sem cartão e sem renovação automática, benefícios configuráveis e sem incluir custos externos não orçados. Cancelamento transparente, motivo opcional, falha de pagamento tratada separadamente do churn voluntário. Histórico preservado após downgrade.

## Indicações e afiliados
Convite com link/código → cadastro → evento de ativação válido → antifraude → benefício limitado e auditado. Hipóteses: 1 indicado ativo = 7 dias premium; 3 = 30 dias; 5 = crédito promocional R$ 10 não sacável; condições não cumulativas salvo configuração expressa. Afiliados apenas após economia validada: hipótese 10% por até 6 meses sobre pagamentos confirmados, estorno e regras contratuais. Não remunerar cadastros falsos nem comprar avaliações. Reaproveitar atribuição e billing.

## Presença pública e conteúdo
Web/PWA com páginas públicas por perfil, planos, funcionalidades reais, privacidade e termos. SEO: meta title/description, canonical, sitemap, robots, OG, Twitter, JSON-LD, SSR/pré-render quando necessário, links e desempenho. Área privada protegida por autorização, não apenas robots. Search Console e analytics autorizados. Ferramentas públicas de lucro, ROI, combustível e sociedade sem cadastro básico (1.1). ASO por canal: ícone original, capturas reais, texto pt-BR, categoria adequada, notas de versão, avaliações voluntárias. Palavras-chave hipotéticas: controle de gastos do carro, sistema de repasse, lucro na venda, estoque automotivo, controle de sociedade, consulta FIPE/leilão quando disponível. Pesquisar volumes e concorrência antes de investir.

Conteúdo semanal proposto: segunda dica financeira, terça demonstração, quarta exemplo de revenda, quinta erros comuns, sexta colaboração, sábado ferramenta e domingo planejamento. Humanizado, pouco texto, sem depoimento fictício. Influenciadores especializados e comunidades, identificação clara de patrocínio, sem spam. B2B: prospectar, demonstrar, experimentar, onboarding, converter, expandir e reter. Nacional para gestão; marketplace e parceiros em pilotos regionais por liquidez.

## Primeiros 90 dias (calendário relativo, condicionado ao gate)
1–15: landing, materiais, eventos e seleção beta. 16–30: testes e feedback. 31–45: comercializar canal homologado e validar disposição a pagar. 46–60: otimizar aquisição/onboarding. 61–90: escalar canais eficientes, testar parcerias e monitorar coortes. Não publicar antes de gates; não vincular a data de lançamento fixa.

## Administração
Growth Intelligence reutiliza BI: funil, coortes, origem, custo, MRR, churn, campanhas, indicação e orçamento. Configurações auditáveis com limites, elegibilidade, frequência e validade. Acompanhar economia por canal e segmento; suspender campanhas deficitárias ou invasivas. Dados e projeções comerciais não substituem evidências.
