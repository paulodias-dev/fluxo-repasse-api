# 12 — Arquitetura técnica

**Fluxo Repasse | Master Product Plan v1.0 | 01/12/2026**

## Arquitetura-alvo
Monólito modular Laravel API + MySQL compartilhado com isolamento por tenant. React Web/PWA, Flutter Android/iOS e React Admin consomem contratos da mesma API. Sem microserviços obrigatórios, sem banco por empresa e sem regras financeiras duplicadas. JWT Laravel; Google/Apple validados pelo backend; Firebase FCM não autentica. Preservar bibliotecas existentes (React/Vite/Metronic quando confirmado; Flutter Riverpod, GoRouter, Dio identificados na documentação). Versões reais e estrutura devem ser lidas antes de alterações.

```mermaid
flowchart TD
    W[React Web / PWA] --> A[Laravel API]
    F[Flutter Android / iOS] --> A
    D[React Admin] --> A
    A --> DB[(MySQL)]
    A --> Q[Filas e cache]
    A --> S[Storage privado]
    A --> I[Adaptadores por domínio]
    I --> P[Mercado Pago / Apple / Google]
    I --> V[FIPE / Zap Car]
    I --> N[FCM / E-mail]
```

## Repositórios e responsabilidades
- [fluxo-repasse-api](https://github.com/paulodias-dev/fluxo-repasse-api)
- [fluxo-repasse-app](https://github.com/paulodias-dev/fluxo-repasse-app)
- [fluxo-repasse-flutter](https://github.com/paulodias-dev/fluxo-repasse-flutter)
- [fluxo-repasse-admin](https://github.com/paulodias-dev/fluxo-repasse-admin)

API: identidade, tenant, veículos, ACL, finanças, sociedades, chat, billing, integrações, auditoria e métricas. Web: páginas públicas SEO, PWA, gestão e produtividade desktop. Flutter: experiência nativa, secure storage, câmera, deep links, push, compras de loja. Admin: operação global, catálogo, cobrança, BI e RBAC; não contabilidade privada do cliente. `docs/product` na API será referência central proposta; demais repos referenciam versão e SHA, sem cópias divergentes.

## Modelo lógico (não migration pronta)
| Domínio | Entidades conceituais | Invariantes |
|---|---|---|
| IAM/TNT | user, social_identity, session, workspace, membership, role, permission | identidade única, membership explícito, escopo autorizado |
| VEH | vehicle/cycle, photo, document, fipe_reference, agenda, fuel_event | ficha canônica, placa ativa única no tenant, histórico e origem |
| FIN | transaction, payment/receipt, category, attachment, reversal | centavos, autor/pagador, previsto/realizado, idempotência |
| COL/SOC | share, invitation, vehicle_acl, partnership, agreement_version, participant, contribution, settlement | ACL e direito econômico separados, aceite, soma 100%, trilha |
| NET | connection, favorite, conversation, participant, message, attachment, report | aceite, histórico delimitado, acesso por conversa |
| Billing | plan/version, entitlement, subscription, order, payment, refund, provider_event | snapshots, vigência, eventos únicos, reconciliação |
| Admin/BI | admin_role, audit_event, feature_flag, product_event, metric | mínimo privilégio, dados agregados, sem segredos |
| Consultas | provider, product, consultation_order, report | custo/preço, execução paga, privacidade, origem |
| Marketplace/serviços | listing, offer, provider_profile, lead, acquisition, campaign | publicação minimizada, negociação externa, consentimento |

Nomes acima são conceituais. Não criar tabelas paralelas a estruturas existentes; na auditoria mapear models, migrations, FKs, unique constraints e invariantes concorrentes. Decidir estratégia de locks e índices com o schema real. Não inferir um relacionamento por coluna sem conferir código e testes.

## Contratos de API
JWT, autorização por recurso via Policies/Gates, tenant explícito, paginação, validação de DTOs/requests, respostas JSON consistentes, erros pt-BR com código estável, Swagger/L5 atualizado. Eventos financeiros e comerciais confirmados no backend. Evitar mass assignment e campos retornados sem autorização. Idempotency key vinculada a identidade, contexto e operação; mesmo payload reutiliza resultado, payload incompatível rejeitado; persistir evidência. Para integrações pagas, reconciliação antes de repetir efeito externo. Não confiar em UI, redirect ou webhook isolado sem validação. Controlar compatibilidade dos aplicativos antigos.

## Integrações
| Serviço | Versão | Contingência/controle |
|---|---|---|
| FIPE terceiro | 1.0 | cache datado, competência, manual; identificar fornecedor/condições |
| Google/Apple OAuth | 1.0 | validar issuer/audience/exp/identidade; recuperação segura |
| Mercado Pago | 1.0 Web | confirmação backend, webhook assinado, conciliação, preservar direito pago |
| Play Billing/StoreKit | 1.0 por canal | validação servidor, restauração, catálogo, políticas e provisionamento |
| FCM | 1.0 | notificação interna persistente, retry, tokens revogados |
| E-mail | 1.0 | fila, links temporários e retry; evitar duplicação |
| Storage | 1.0 | abstração Laravel, privado, S3 compatível se adequado; uploads em fila e falha explícita |
| Zap Car | 1.1 | contrato, catálogo, custo, saldo, idempotência, falha reconciliada, restituição |
| Consulta por placa | 1.1 ou 1.0 se validada | custo e cota, FIPE/manual |
| CEP/localidades/geolocalização | expansão | input manual, localização pontual e autorizada |
| OCR/IA/assinatura/WhatsApp | 3.0 | avaliação fornecedor, privacidade, custo, revisão humana |

Aplicar timeout, backoff, circuit breaker, cache, jobs falhos, correlation ID e rate limit conforme risco. Segredos backend criptografados, endpoints allowlisted, configuração administrativa mascarada e auditada. Sandbox separado. Não construir adaptador universal que misture pagamentos, FIPE e notificação. Não tratar custos de referência como vigentes. A integração com Zap Car depende de contrato e documentação real; link oficial: https://www.zapcarconsulta.com.br/api-integradores.

## Fluxos críticos
Pagamento → pedido com snapshot → validação provedor → registro evento único → entitlement atômico → reconciliação → estorno/revogação conforme regra. Consulta → pedido confirmado → fila → fornecedor → webhook validado → resultado privado ou falha conciliada. Compartilhamento → convite → aceite → ACL → autorização em cada operação → revogação e invalidação de sessão/recurso aplicável. Notificação → evento → destinatários autorizados → registro interno → fila push → deep link revalida ACL. Transferência → aceite → validações econômicas/placa → transação arquiva origem e cria destino → histórico opcional autorizado, sem somar finanças.

## ADRs a consolidar
ADR-001 Laravel central; 002 banco compartilhado multi-tenant; 003 identidade universal; 004 JWT; 005 login social validado; 006 FCM sem autenticação; 007 centavos inteiros; 008 ACL de veículo; 009 billing multicanal; 010 adaptadores; 011 storage privado; 012 Design System; 013 monólito modular; 014 feature flags. Cada ADR documenta contexto, alternativas, decisão, consequências e estado. Não assumir que todos já existam.

## Implantação e operação
Separar dev/test/sandbox/produção; `.env.example` sem segredos, migrations não destrutivas, workers e scheduler, TLS, backup/restore, métricas, logs sanitizados, rollback e saúde. Build Flutter assinado e provisionado pelo proprietário; credenciais externas não serão geradas por suposição. Aplicativos recebem feature flags e contratos compatíveis. Seeders completos apenas para desenvolvimento/QA descartável. Gate por canal em 11-ROADMAP.md.
