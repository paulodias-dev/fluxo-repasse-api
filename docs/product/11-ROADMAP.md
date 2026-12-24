# 11 — Roadmap e governança de execução

**Fluxo Repasse | Master Product Plan v1.0 | 01/12/2026**

## Versões
| Versão | Marco | Escopo |
|---|---|---|
| 1.0 | MVP comercial | Gestão veicular, financeiro, colaboração, sociedade, conexões, assinaturas, administração e canais homologados. |
| 1.1 | Inteligência veicular | Zap Car, consulta por placa quando viável, catálogo pago, pacotes, adicionais e indicação. |
| 1.2 | Negócios privados | Ofertas entre conexões, oportunidades profissionais, descoberta e perfil público opt-in. |
| 2.0 | Marketplace | Anúncios públicos, propostas, vitrines, intenção de compra e impulsionamentos. |
| 2.1 | Serviços automotivos | Prestadores, solicitações, leads, publicidade, parcerias e afiliados. |
| 3.0 | Inteligência e automação | OCR, IA, assinatura eletrônica e integrações avançadas. |

Nenhum prazo de lançamento é prometido. Ordem baseada em dependências, qualidade e valor. 1.0 não depende de consultas Zap Car, marketplace público, rede de prestadores, IA, OCR ou API pública. Zap Car pode antecipar apenas com avaliação de impacto, contrato, margem e gate de segurança. Não adicionar novas funcionalidades P2 ao MVP sem decisão formal.

## Seis macroentregas de adequação do MVP
| Macro | Peso preliminar | Escopo completo | Entrega/saída |
|---|---:|---|---|
| 01 | 10% | Auditoria, docs, replanejamento | SHAs, aderência, backlog, baseline e pesos aprovados; sem código funcional novo antes da auditoria |
| 02 | 15% | Identidade, espaços, gestão veicular | Cadastro, login, selector, ACL de membros, Veículo 360 e ciclo; preparar contrato financeiro de venda |
| 03 | 20% | Financeiro e inteligência gerencial | Despesas/receitas, previsto/realizado, caixa, estornos, rentabilidade, manutenção/abastecimento, dashboard e venda integrados |
| 04 | 20% | Colaboração, sociedades e comunicação | Convites, ACL, chat, transferência, acordos, aportes, prestação e acertos; E2E de sócios |
| 05 | 20% | Monetização e Admin | Planos, cotas, billing, entitlement, Admin/BI, MFA e métricas de ativação |
| 06 | 15% | Paridade e fechamento | UX, acessibilidade, segurança transversal, builds, Swagger, seeders, testes, docs e candidato ao release |
| Total | 100% | Código/adequação | Homologação e publicação não incluídas |

Pesos de planejamento propostos, não porcentagens atuais nem estimativas de esforço. Segurança, testes e documentação transversais a todas as macros. Dependências item a item em BACKLOG.json. A macro 02 prepara o contrato do ciclo veicular; a venda e seu aceite integrado pertencem à macro 03, quando o financeiro estiver funcional. Não criar entregas artificiais para preencher percentuais. Oportunidades de paralelismo devem preservar compatibilidade e critérios de ponta a ponta.

## Fluxo de execução
Ler `main` e `AGENTS.md` dos quatro repos → conferir mudanças do proprietário e PRs abertos → escolher macro e requisitos → análise de impacto → implementar verticalmente API, Web, Flutter, Admin conforme necessidade → testes e builds aplicáveis → atualizar Swagger, migrations, seeders e docs → PRs não draft → relatório → revisão/merge somente autorizado. Requisitos em PR não contam como integrados a main.

## Definition of Ready
Escopo, valor, regras, critérios verificáveis, versão/prioridade, dependências e impactos definidos; segurança e permissões analisadas; aprovação dentro da baseline. Se informação insuficiente, requisito não fica pronto. Não presumir endpoint ou funcionalidade.

## Definition of Done do código
Critérios completos, sem mock produtivo; regras API, testes de autorização/financeiro e regressão, temas/UX quando aplicáveis, builds, Swagger, migrations/seeders, documentação, PR não draft e evidências. Itens não aplicáveis justificados. Distinguir “entregue para revisão” de “integrado e aceito”. Falha de teste não executado não é sucesso; declarar bloqueio e impacto.

## Medição de progresso
Progresso = 100 × soma(peso × fração de critérios de código atendidos) / soma(pesos do escopo 1.0). Fixar pesos e marcos objetivos antes de implementar; não ponderar pelo número de commits. Estados 0/25/50/75/100 só com marcos de aceite definidos; caso contrário usar fração de critérios ponderados ou marcar não verificado. Requisito sem evidência não é confirmado como 100%. Não transformar não verificado em diagnóstico de 0% real. Informar cobertura auditada e progresso comprovado; quando baseline incompleta, não divulgar um percentual total fictício. Calcular separadamente progresso em main e contribuição potencial de PRs, sem somar duas vezes. Guardar histórico de alterações de denominador, motivo e aprovação. Correção de regressão pode recuperar progresso sem adicionar funcionalidade.

## Gates por canal
| Gate | Evidências | Contabilização |
|---|---|---|
| Código 1.0 | Todos requisitos de código aplicáveis, testes/builds e docs; integrações implementadas e testadas em ambiente controlado | Desenvolvimento |
| Homologação comum | Segurança, isolamento, jornadas, restauração real, privacidade, termos, suporte, rollback, ambiente | Homologação |
| Web/PWA | Checkout e cancelamento reais, domínio/TLS, páginas públicas, monitoramento e deploy | Homologação/publicação Web |
| Android | Dispositivo físico, login, push, compras elegíveis, política de loja, build assinado e aprovação | Homologação/publicação Android |
| iOS | Dispositivo físico, login elegível, push, compras elegíveis, política de loja, build assinado e aprovação | Homologação/publicação iOS |

Web pode comercializar antes da aprovação mobile desde que gates comuns e Web atendidos. Não chamar produto comercialmente pronto sem evidência do canal. Requisitos específicos de loja e billing devem ser confirmados nas políticas vigentes na homologação.

## Lançamento progressivo
Alpha interno (5–10), beta (30–50), comercial controlado (100–300), expansão pública após indicadores e ausência de bloqueios. Números ilustrativos, não metas de prazo. Validar com os três perfis, coletar feedback, corrigir erros críticos e medir disposição a pagar. Não forçar crescimento antes de suportar operação.

## Convenções Git
`main` estável; `feature/macro-XX-descricao`, `fix/descricao`, `hotfix/descricao`, `docs/descricao`, `release/vX.Y.Z` quando necessário. Ler AGENTS existente, não sobrescrever sem revisão. PR: objetivo, IDs, critérios, escopo, migrations, contratos, testes, riscos, rollback e links de PRs dependentes. Sem merge automático. Versionamento técnico semântico para contratos compatíveis; marcos comerciais podem divergir do número de build. Mudanças incompatíveis exigem versionamento, janela de transição ou atualização obrigatória justificada. Evitar renomear/excluir API usada por app publicado sem plano.

## Relatório de macroentrega (modelo)
- Macro e baseline (versão, data, SHAs anteriores/atuais); requisitos concluídos, parciais e não aplicáveis com evidência.
- Repositórios afetados e links dos PRs não draft; distinguir aberto/revisado/mesclado.
- Testes e builds: comando, ambiente, resultado, falhas e não executados.
- Alterações de banco, seeders, Swagger, env, implantação e rollback; dependências externas.
- Riscos e bloqueios com responsável; código em main antes/depois e pontos percentuais, potencial em PR separado; homologação/publicação por canal.
- Próxima macroentrega resumida, sem expansão silenciosa de escopo.

## Governança
Proprietário aprova escopo, baseline de pesos, novas fontes de receita, mudanças arquiteturais e merge. Equipe executa e produz evidência. Priorização P0/P1/P2/P3; segurança e integridade acima de RICE. Para hipóteses opcionais, RICE = alcance × impacto × confiança / esforço, com unidade de esforço comparável. Revisar incidentes semanalmente, prioridades quinzenalmente, métricas comerciais mensalmente, roadmap trimestralmente. Cadências sugeridas. Alterações de escopo registradas no Decision Log e backlog.

### Marketplace — governança (Macroentrega 03)
Consultar [matriz de aderência, implementação e gates](MARKETPLACE-MACRO-03.md). Homologação e publicação permanecem pendentes.
