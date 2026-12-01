# 08 — Requisitos não funcionais

**Fluxo Repasse | Master Product Plan v1.0 | 01/12/2026**

## Requisitos e evidências
| ID | Requisito | Critério de aceite/evidência |
|---|---|---|
| NFR-01 | Isolamento multi-tenant | Testes positivos e negativos em rotas, queries, jobs, cache, exportação, anexos, chat e troca de contexto; nenhuma falha impeditiva |
| NFR-02 | Autenticação e sessões | Token inválido/expirado/revogado rejeitado; MFA administrativo e rate limiting; segredos não aparecem em logs ou builds |
| NFR-03 | Integridade financeira | Centavos inteiros, transações, idempotência, concorrência, auditoria, reconciliação e testes com duplicidade e eventos fora de ordem |
| NFR-04 | Dados e arquivos privados | HTTPS, armazenamento restrito, autorização antes de URL temporária, validação de upload, retenção definida, teste de acesso cruzado |
| NFR-05 | Privacidade/LGPD | Inventário de dados, finalidade, base legal por operação, operadores, retenção, direitos, termos/política e procedimento de incidente; revisão jurídica antes da operação |
| NFR-06 | Recuperação | Backups protegidos, retenção e cópia independente; exercício de restauração documentado com integridade e tempo medido |
| NFR-07 | Disponibilidade | Objetivo inicial 99,9% do núcleo, medido por janela e critérios documentados; não é SLA garantido |
| NFR-08 | API | Objetivo P95 <= 500 ms para operação simples, sob carga e dataset definidos; externas e assíncronas medidas separadamente |
| NFR-09 | Web | LCP <= 2,5 s, INP <= 200 ms, CLS <= 0,1 como metas de referência no percentil e ambiente documentados |
| NFR-10 | Flutter | Meta de abertura até 2 s em dispositivo de referência; sessões sem crash >= 99,5%; medir build release e condições reais |
| NFR-11 | Acessibilidade | Contraste WCAG AA aplicável, texto comum 4,5:1 e grande 3:1; foco, teclado, rótulos e alternativas de gráfico; toque preferencial 48 unidades lógicas |
| NFR-12 | Responsividade | Testar 320, 375, 390, 430, 768, 1024, 1280, 1440 e 1920; temas claro/escuro, fonte ampliada, sem overflow indevido |
| NFR-13 | Observabilidade | Correlation IDs, erros sanitizados, health checks, alertas, jobs falhos, métricas por integração e ambiente; acesso administrativo limitado |
| NFR-14 | Compatibilidade | Contratos versionados, clientes antigos suportados conforme política, feature flags, plano de rollback e migrations compatíveis |
| NFR-15 | Testabilidade | Unitários, feature, integração, contrato, UI e regressão; registrar comando, ambiente, SHA, resultado e bloqueio real |
| NFR-16 | Manutenibilidade | Adaptadores por domínio, reutilização, docs atualizadas, sem duplicação de regras ou arquitetura desnecessária |
| NFR-17 | Localização | pt-BR, UTF-8, BRL, fuso explícito para eventos e exibição local; sem mensagens técnicas indiscriminadas |
| NFR-18 | Contingência | Falha FIPE, billing, FCM, e-mail, storage ou consulta tratada com estado visível, retry seguro e continuidade do núcleo quando API/DB disponíveis |
| NFR-19 | Eficiência de recursos | Paginação, miniaturas, compressão, limites de consumo por fornecedor, filas assíncronas, métricas de custo |
| NFR-20 | Integridade do release | Sem mock em fluxo essencial, PR não draft, revisão e integração explícitas, testes/builds aplicáveis e release gate por canal |

Metas quantitativas são propostas; confirmar baseline, método, ambiente e custo antes de assumir compromisso contratual. RPO alvo de 15 min e RTO alvo de 4 h são hipóteses, não capacidade já comprovada. Em qualquer caso, integridade, autorização, backup e ausência de vulnerabilidades impeditivas são gates, não metas flexíveis.

## Ameaças prioritárias
BOLA/IDOR, elevação de privilégio, enumeração de contas, mass assignment, XSS, CSRF quando cookies, CORS amplo, vazamento por cache/service worker, JWT roubado, upload malicioso, segredo em build, webhook falso/replay, dupla cobrança, race de cotas, alteração unilateral de sociedade, abuso de consulta, spam, fraude promocional, anúncio falso, compartilhamento indevido e perda de backup. Para cada ameaça: registrar ativo, ator, vetor, impacto, controle, teste, responsável e risco residual. Não liberar com risco impeditivo não tratado.

## Privacidade operacional
Classificar identificação, dados veiculares, finanças, documentos, comunicação, localização, cobrança e telemetria; nem todo dado confidencial é dado sensível na definição legal. Definir controlador/operador por finalidade, contratos, acesso, retenção e resposta a solicitações. Não persistir documentos ou conteúdo privado em plataformas publicitárias. Exclusão deve preservar registros alheios e obrigações legais, sem retenção ilimitada genérica. Verificar legislação e regulamentação aplicável antes da publicação (referências: Lei 13.709/2018, Resolução CD/ANPD 15/2024, OWASP API Security Top 10). Esta especificação não equivale a parecer jurídico.

## Runbooks mínimos
Incidente: detectar → classificar → conter → preservar evidência → corrigir → recuperar → comunicar quando aplicável → retrospectiva. Pagamento: suspender duplicidade, reconciliar provedor, corrigir entitlement auditavelmente. Fornecedor: circuit breaker, suspender novas vendas afetadas, preservar pedidos confirmados, reconciliar e restituir quando necessário. Backup: restaurar em ambiente isolado, validar integridade, registrar RPO/RTO real, aplicar procedimento de recuperação. Não incluir segredos nos runbooks públicos.
