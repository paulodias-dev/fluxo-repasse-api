# 01 — Briefing do produto

**Fluxo Repasse | Master Product Plan v1.0 | 01/12/2026**

## Status e finalidade
Baseline estratégica aprovada em 20 decisões (20/20). Este pacote consolida o planejamento, não certifica código, contratos de terceiros, publicação ou conformidade jurídica. Os requisitos detalhados são critérios derivados do modelo aprovado; parâmetros comerciais, quantitativos e decisões de implementação não explicitamente ratificados permanecem propostas. A auditoria de aderência será executada contra os SHAs reais de `main` dos quatro projetos antes de novas implementações.

## Problema e solução
Particulares precisam entender o custo de manter um veículo; repassadores precisam apurar o resultado de uma compra e venda sem planilhas dispersas; lojistas precisam organizar carteira, equipe e capital. A colaboração hoje pode gerar registros duplicados, falta de transparência e dúvidas sobre quem pagou e o que cabe a cada sócio. O Fluxo Repasse centraliza a ficha, os fatos financeiros e as permissões, com experiência simples e rastreabilidade.

**Proposta de valor:** seus veículos, seus negócios, seu controle. Uma única identidade, carteira pessoal e espaços empresariais; Veículo 360 como núcleo; gestão e colaboração acessíveis aos três perfis. O usuário não precisa ser investidor nem contratar plano especial para receber compartilhamento básico e atuar nos limites autorizados.

## Objetivos
- Tornar o cadastro e a manutenção de dados veiculares rápidos, com FIPE e alternativa manual.
- Apurar custos, resultado realizado, estimativa, capital e acertos sem confundir competência, caixa e patrimônio.
- Permitir colaboração segura entre usuários, inclusive de tenants distintos, sem compartilhar toda a empresa.
- Viabilizar assinatura recorrente e posteriores receitas avulsas, sem depender de comissão sobre negociações realizadas fora do aplicativo.
- Operar em Web/PWA e Flutter Android/iOS, com Admin global separado e Laravel como fonte de verdade.
- Proteger dados pessoais, financeiros e documentos, com segurança básica independente do plano.

## Escopo, limites e evolução
| Versão | Marco | Escopo |
|---|---|---|
| 1.0 | MVP comercial | Gestão veicular, financeiro, colaboração, sociedade, conexões, assinaturas, administração e canais homologados. |
| 1.1 | Inteligência veicular | Zap Car, consulta por placa quando viável, catálogo pago, pacotes, adicionais e indicação. |
| 1.2 | Negócios privados | Ofertas entre conexões, oportunidades profissionais, descoberta e perfil público opt-in. |
| 2.0 | Marketplace | Anúncios públicos, propostas, vitrines, intenção de compra e impulsionamentos. |
| 2.1 | Serviços automotivos | Prestadores, solicitações, leads, publicidade, parcerias e afiliados. |
| 3.0 | Inteligência e automação | OCR, IA, assinatura eletrônica e integrações avançadas. |

Na 1.0 a carteira, abastecimento, agenda, documentos, venda/arquivo/transferência, financeiro previsto/realizado, sociedade básica, chat privado, notificações, planos e Admin precisam funcionar em conjunto. Identificação automática por placa somente se existente, validada e economicamente viável; não bloqueia cadastro manual. Zap Car é prioridade comercial da 1.1 e só pode antecipar se não atrasar ou fragilizar a 1.0. A landing page pública e atribuição mínima são preparativos do lançamento; não se exige uma operação de marketing complexa no código principal.

**Fora do escopo:** custódia, conta de pagamento, split ou transferência bancária entre usuários; comissão obrigatória sobre venda; transferência oficial de propriedade no DETRAN; financiamento, seguro ou serviço regulado operado pelo próprio SaaS; rede social de feed aberto, ERP contábil, RH, API pública antes de nova decisão. O software registra acertos externos, não movimenta o dinheiro. Serviços de terceiros não são executados nem garantidos pelo Fluxo Repasse.

## Repositórios
- [fluxo-repasse-api](https://github.com/paulodias-dev/fluxo-repasse-api)
- [fluxo-repasse-app](https://github.com/paulodias-dev/fluxo-repasse-app)
- [fluxo-repasse-flutter](https://github.com/paulodias-dev/fluxo-repasse-flutter)
- [fluxo-repasse-admin](https://github.com/paulodias-dev/fluxo-repasse-admin)

## Stakeholders e restrições
Proprietário aprova escopo, monetização e merge; equipe/agentes executam macroentregas; usuários e operadores validam jornadas; fornecedores respondem por suas integrações conforme contrato. Nenhum novo repositório é necessário para o plano. Não duplicar estruturas existentes. Português brasileiro/UTF-8, mobile-first, testes de API, Swagger, seeders e PRs completos sem draft. Produção não recebe comandos destrutivos nem seeders demonstrativos.

## Critério de sucesso
Código 1.0 completo exige requisitos de aceite aplicáveis nos quatro repos e evidências. Homologação, provisionamento de lojas, pagamentos reais, validação jurídica e publicação têm gates distintos. A comercialização Web pode anteceder a liberação mobile se a Web estiver homologada. Métrica norte: veículos efetivamente gerenciados por mês, deduplicados por identidade canônica de ficha; nenhuma atividade artificial de login conta. Definição e metas em 14-GROWTH-STRATEGY.md.

## Leitura orientada
Começar por 16-DECISION-LOG, 06-BUSINESS-RULES, 10-PRODUCT-BACKLOG e 11-ROADMAP. O documento 15-GAP-ANALYSIS é uma baseline documental, não uma auditoria de código.
