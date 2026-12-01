# 13 — UX/UI e Design System

**Fluxo Repasse | Master Product Plan v1.0 | 01/12/2026**

## Diretriz
Experiência premium, compacta, intuitiva, mobile-first, em pt-BR e UTF-8. Preservar identidade já aprovada e referência Stitch Aero Velvet do Flutter; auditar layouts reais antes de refazer. Design tokens compartilháveis, componentes específicos de cada tecnologia, sem imposição de telas idênticas. Não criar páginas redundantes. Complexidade das regras fica no backend.

## Navegação proposta
Mobile: Início, Veículos, Criar (ações rápidas), Negócios, Perfil. Cabeçalho com espaço ativo, notificações e chat. Financeiro acessível por dashboard e Veículo 360; não esconder ações essenciais. Negócios evolui por feature flags sem anunciar marketplace indisponível. Desktop: sidebar recolhível, cards/tabelas e painéis simultâneos; Admin com módulos, filtros e tabelas de alta densidade. Validar contra navegação existente antes de mudar.

## Telas essenciais
| Tela | Critérios |
|---|---|
| Onboarding | Campos mínimos, perfil editável, pular/retomar, convite contextual, CTA primeiro veículo |
| Dashboard | Duas colunas mobile quando conteúdo permitir; quatro no desktop adaptativo; indicadores por perfil e espaço; sem valor inexistente inventado |
| Carteira | Grade compacta ou lista, filtros próprios/compartilhados/sociedade/histórico, busca e estados vazios |
| Veículo 360 | Identificação/foto, valores, ações despesa/receita, financeiro, colaboração, abastecimento, agenda, documentos, histórico; uma experiência central com detalhes progressivos |
| Despesa | Valor, descrição, categoria, estado, veículo contextual; campos opcionais recolhíveis; autor e pagador distintos; comprovante privado |
| Sociedade | Acordo, aportes, direitos, saldo, prestação e acertos; aceite explícito, não confundir direito com caixa |
| Conexões/chat | Convites, favoritos, conversas individuais e por veículo; anexos e bloqueio; privacidade contextual |
| Assinatura | Preço/benefício/cota/vigência, contratação e cancelamento claros; não interromper operação essencial |
| Admin | Dashboard executivo, Usuário/Empresa 360, comercial, billing, segurança, BI; navegação modular por RBAC |

## Tokens e componentes
Escala inicial 4/8/12/16/24/32; hierarquia tipográfica curta, cards compactos, raio e sombra discretos, animações breves, botões proporcionais (duas ações podem dividir linha ~45% cada, quando acessível). Área de toque preferencial 48 unidades lógicas mesmo com controle visual compacto. Cores semânticas sugeridas: sucesso #16a34a, erro #dc2626, atenção #d97706, informação #2563eb, colaboração #8b5cf6, neutro #64748b. Não são redefinição da marca; validar contrastes nos dois temas. Nunca depender exclusivamente da cor. Tokens de marca devem vir do layout existente. Componentes: buttons, inputs, cards, alerts, modal/bottom sheet, lista/tabela, filtros, gráficos, skeleton, empty state, upload e seletor de workspace. Temas claro/escuro/sistema completos; preferência local opcional.

## Estados e erros
Loading, vazio, sucesso, erro recuperável, indisponível, sem acesso, limite atingido, sessão expirada, offline e sincronização. Mostrar mensagem compreensível e ação possível, não stack trace. Rascunho local protegido não é lançamento confirmado. Mudança de tenant cancela requisições antigas, separa cache e protege rascunhos. Operações pagas, transferência, alteração de acordo exigem conexão. Nunca afirmar sucesso antes da confirmação da API.

## Acessibilidade e desempenho
Contraste AA aplicável, foco/teclado Web, leitor de tela, fontes ampliadas, gráficos com alternativa textual, sem overflow a 320 px; validar tablets/desktop. Metas sugeridas: primeiro veículo em até 2 min, despesa e abastecimento em até 20 s, compartilhamento em 30 s, solicitação de consulta em 45 s, publicação de ficha em 1 min (sem espera externa). Testar com usuários e condições definidas. Metas NFR-08–12, não garantias.

## Critérios de aceite de novas telas
Referência visual e tokens respeitados; estados e validação de erro; sem campos desnecessários; ACL na API; dados oficiais idênticos; responsividade, temas, acessibilidade e linguagem; ações contextuais e feedback; regressão e build; paridade documentada. Flutter aproveita câmera, galeria, biometria e compartilhamento nativo quando útil; Web e Admin adaptam ao dispositivo. Recursos de cache e offline avançados evoluem por fase. Não solicitar permissões de dispositivo sem necessidade.

## Governança do design
Manter catálogo de componentes, mapa de navegação, tokens versionados, referência Stitch e matriz de paridade. Alteração visual relevante requer análise de impacto; não trocar identidade arbitrariamente. Os protótipos do planejamento são conceituais, não assets finais nem telas atuais. Auditar capturas e dispositivos reais antes de afirmar fidelidade.
