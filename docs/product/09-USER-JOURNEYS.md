# 09 — Jornadas e fluxos de usuário

**Fluxo Repasse | Master Product Plan v1.0 | 01/12/2026**

As jornadas são cenários de aceite ponta a ponta. A UI deve permitir retorno, estados de erro, ausência de acesso, carregamento e retomada, sem duplicidade. O backend é a fonte de verdade. Perfis não restringem colaboração.

## J01 — Cadastro e ativação (1.0)
Pré-condição: visitante sem conta. E-mail/Google/Apple elegível → termos e informações essenciais → perfil editável → carteira pessoal → escolher FIPE ou manual → placa obrigatória → confirmar ficha → primeira despesa. Pode pular veículo e retomar. Se convite, preservar intenção e abrir apenas escopo aceito. Erro: token inválido, placa duplicada, FIPE indisponível, sessão expirada. Resultado: conta única, ficha ativa sem duplicação, eventos de ativação válidos. IAM, TNT, VEH, GRW.

## J02 — Veículo particular (1.0)
Abrir carteira → Veículo 360 → abastecer/manutenção → valor, odômetro, data e comprovante → confirmar → consumo e gasto atualizados pela API. Agendar revisão, receber aviso permitido. Se rede cair, rascunho não é lançamento; sincronizar após revalidar ACL. Se dado de consumo insuficiente, mostrar indisponível. VEH, FIN, UX.

## J03 — Compra e revenda (1.0)
Adicionar veículo comercial → informar aquisição → registrar preparação e custos → simular venda → registrar venda e sinal → registrar recebimentos parciais → encerrar ciclo. Exemplo: R$ 45.000 + 3.500 + 1.200 de custos, venda 58.000; lucro 8.300, ROI 16,70%; sinal 5.000 deixa recebível 53.000. Arquivo sem venda não gera receita. FIN, VEH.

## J04 — Colaboração externa (1.0)
Titular escolhe veículo e escopo (leitura, despesas, receitas, histórico, anexos) → convida identidade exata → convidado aceita (pode criar conta Free) → recebe apenas ficha → lança despesa com autor/pagador separados → titular vê registro único. Revogar impede novos acessos e uploads; histórico financeiro necessário preservado. Testar conta em outro tenant, convite expirado, concorrência, revogação durante chat/rascunho. COL, TNT, NET.

## J05 — Sociedade e acertos (1.0)
Gestor ativa sociedade opcional → define participantes, regra de capital, divisão de lucros e perdas → aceita versão do acordo → registra aportes e custos reembolsáveis → venda e recebimentos → prestação de contas → registra acertos externos parciais → encerra após tratar obrigações. Cenário A/B: 35k/15k aportados, despesas 2k/1k, venda recebida 65k, lucro 12k, divisão igual, acertos 43k/22k. Alteração unilateral rejeitada; revogação operacional não extingue direito econômico; nenhuma transferência bancária. SOC, FIN.

## J06 — Lojista multiempresa (1.0)
Criar empresa → convidar membros com papéis → selecionar espaço → cadastrar estoque → gestor consulta resultados autorizados → trocar para carteira pessoal. Respostas antigas e cache não atravessam espaço. Colaborador não concede papel superior. Empresa paga sua própria assinatura; identidade pode ter outras empresas. TNT, PLN, ADM.

## J07 — Conexões, chat e transferência (1.0)
Busca privada por e-mail exato → convite → aceite → favorito privado → chat; grupo do veículo com ACL. Novo membro não recebe mensagens antigas automaticamente. Anexo temporário e notificação protegidos; bloqueio/denúncia disponíveis. Transferência distinta de compartilhamento: convite e aceite, validação de direitos, ciclo origem encerrado, destino cria ficha ativa; histórico autorizado separado; não altera propriedade legal. NET, COL, VEH.

## J08 — Contratar ou cancelar assinatura (1.0)
Cota atingida → oferta contextual → comparar preço/benefício/vigência → checkout do canal → aguardar confirmação backend → entitlement por espaço → uso. Falha ou redirect sem confirmação não libera benefício. Downgrade preserva dados; cancelamento sem formulário obrigatório, direitos vigentes até término conforme canal. Duplicidade, estorno e compra restaurada são testados. PLN, BIL.

## J09 — Administração (1.0)
Operador com MFA e RBAC entra → seleciona produção/sandbox → consulta BI, usuários e Empresa 360 → ajusta limite ou preço → valida impacto → salva com auditoria → cliente consulta configuração. Operador sem permissão é negado no backend. Não expor finanças do veículo, chat ou credenciais. ADM, BI.

## J10 — Consulta de procedência (1.1)
Central independente ou Veículo 360 → selecionar tipo e placa → informar cobertura/preço → pagar/usar crédito válido → fila → fornecedor → webhook validado → relatório privado. Se timeout, reconciliar; falha definitiva restitui segundo canal; resultado válido sem registro identificado não garante ausência de ocorrência. Vincular relatório ou despesa só quando autorizado, sem duplicar lançamento. QRY, BIL.

## J11 — Oferta privada e anúncio (1.2/2.0)
Titular autorizado seleciona ficha → escolhe público privado/profissional/público conforme versão → revisa campos e fotos comerciais → moderação → publica → recebe proposta → negocia → confirma eventual venda separadamente. Sem exposição de custo, lucro, documentos e placa completa por padrão. Destaque é serviço de visibilidade, não garantia de venda. DEAL, MKTPL.

## J12 — Solicitar serviço (2.1)
Usuário escolhe categoria/região → define dados mínimos e autoriza contato → prestadores elegíveis veem resumo → adquirem acesso válido → contato liberado conforme autorização → negociação externa. Limite de prestadores, contestação de lead inválido, avaliações qualificadas. Sem cobrança por execução presumida. SRV, PTR.

## J13 — Direitos do titular (1.0)
Conta → privacidade → escolher preferências, solicitar acesso/correção/exclusão → verificar identidade → executar procedimento e comunicar resultado → revogar sessões quando aplicável. Tratar assinatura, registros compartilhados e retenção necessária; não apagar dados de terceiros. SEC, IAM.

## J14 — OCR e IA (3.0)
Fotografar comprovante → extrair sugestões → conferir e editar → confirmar lançamento → API valida e registra uma única vez. Sem confirmação, nenhuma movimentação definitiva; se falha, formulário manual. IA explica resultado já apurado, não recalcula verdade financeira. AI, FIN.
