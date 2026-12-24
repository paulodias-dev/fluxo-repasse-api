# 06 — Regras de negócio

**Fluxo Repasse | Master Product Plan v1.0 | 01/12/2026**

Registro normativo derivado das decisões. IDs permanentes; detalhes de schema, estados exatos e métodos de autorização deverão ser reconciliados com o código existente na auditoria. Regras de versão futura só passam a ser exigíveis antes de ativar seu módulo. Alteração semântica exige decisão registrada. Em conflito, priorizar segurança, integridade e ressalvas expressas do usuário; não interpretar exemplos comerciais como preços aprovados.

| ID | Origem | Regra |
|---|---|---|
| IAM-01 | D-03,D-04 | Uma identidade por usuário; carteira pessoal automática na criação; empresas opcionais, sem duplicar cadastro por tenant. |
| IAM-02 | D-02,D-04 | Perfil Particular/Repassador/Lojista editável; não determina ACL, plano ou prova de profissão; não existe perfil Investidor obrigatório. |
| IAM-03 | D-04,D-17 | Solicitar dados mínimos; dados fiscais e telefone quando necessários; onboarding pode ser pulado e retomado. |
| IAM-04 | D-15,D-17 | JWT Laravel; validar identidade Google/Apple no servidor; vincular por identificador verificado e confirmação, nunca apenas por e-mail aparentemente igual. Firebase não autentica. |
| IAM-05 | D-17 | Sessões revogáveis, senhas com hash forte, recuperação temporária de uso único, rate limiting, MFA administrativo obrigatório; step-up em ações críticas. |
| TNT-01 | D-03,D-17 | Toda operação tenant-scoped valida pertencimento e autorização no servidor; contexto explícito em jobs, cache, arquivos, exportações e streams. |
| TNT-02 | D-03,D-07 | Membro de empresa, conexão, colaborador e sócio são vínculos diferentes; nenhum implica acesso a todos os recursos de outro vínculo. |
| TNT-03 | D-03,D-17 | Troca de espaço limpa/segrega estado, requisições, rascunhos e cache; respostas antigas não podem aparecer no novo espaço. |
| TNT-04 | D-03,D-14 | Administrador de espaço não concede privilégios superiores aos autorizados; operador global não é automaticamente membro de tenant. |
| VEH-01 | D-05 | Placa definitiva obrigatória no MVP; normalizar e validar formato aceito; impedir duplicidade de ficha ativa da mesma placa no mesmo tenant; compartilhamento referencia a ficha de origem. |
| VEH-02 | D-05,D-15 | FIPE ou cadastro guiado manual; identificação por placa opcional e contingência manual; guardar fonte e competência FIPE; nunca confundir referência com preço realizado. |
| VEH-03 | D-05 | Ficha 360 central; finalidade pessoal/comercial alterável; aquisição opcional inicialmente; dados incompletos não geram resultado fictício. |
| VEH-04 | D-05 | Estados patrimoniais ativo/vendido/transferido/arquivado separados de status operacional; transições explícitas, auditáveis e compatíveis; arquivamento não representa venda. |
| VEH-05 | D-05,D-07 | Transferência exige aceite do destinatário e autorização aplicável dos envolvidos; arquiva ciclo de origem e cria novo ciclo, sem somar histórico financeiro anterior; transferência é de ficha, não propriedade legal. |
| VEH-06 | D-05,D-11 | Cota de veículos considera acompanhamento ativo do titular conforme regra reconciliada; encerrados não contam; fotos ativas do veículo por categoria configurada; acesso compartilhado não duplica cota de veículo. |
| VEH-07 | D-05,D-06 | Abastecimentos, quilometragem e manutenção alimentam histórico; evitar dupla despesa quando evento já vinculado ao lançamento; consumo só com dados suficientes. |
| FIN-01 | D-06,D-17 | Valores monetários inteiros em centavos, moeda BRL; cálculos no Laravel; transações atômicas, concorrência controlada, chaves idempotentes por operação. |
| FIN-02 | D-06 | Autor do lançamento e pagador/recebedor são distintos; categoria, data, descrição, estado, veículo e comprovante privado quando aplicável. |
| FIN-03 | D-06 | Previsto e realizado separados; obrigação e pagamento/recebimento vinculados; sinal e saldo a receber não duplicam receita; baixas parciais suportadas. |
| FIN-04 | D-06 | Resultado realizado = receita de venda/operacional reconhecida menos custos reconhecidos; fluxo de caixa usa pagamentos/recebimentos efetivos por data; ambos identificados com precisão. |
| FIN-05 | D-06 | ROI sobre custo total = resultado / custo total; margem sobre venda = resultado / receita de venda; denominador zero ou dados insuficientes: indisponível. Estimativas identificadas e não contabilizadas como lucro realizado. |
| FIN-06 | D-06,D-17 | Correção financeira mediante cancelamento/estorno justificado e lançamento substituto quando necessário; registros originais e trilha preservados, sem dupla dedução. |
| FIN-07 | D-06,D-07 | Aportes de sócios não são receita operacional; restituições e distribuição de resultado não são despesas operacionais; não duplicar custo pago pelo sócio e reembolso. |
| FIN-08 | D-06,D-03 | Consolidar apenas escopo autorizado; deduplicar ficha compartilhada e seus lançamentos; não somar resultados privados de outros espaços automaticamente. |
| FIN-09 | D-05,D-06 | Compra de consulta pode ser vinculada a uma despesa do veículo por ação autorizada, com idempotência; receita do SaaS não entra no resultado do cliente. |
| COL-01 | D-02,D-07 | Compartilhar veículo com qualquer perfil; convite explícito, destinatário verificado, aceite/rejeição, expiração e revogação; sem acesso por conexão automática. |
| COL-02 | D-07,D-17 | ACL por recurso e escopo: leitura, financeiro, escrita, anexos e histórico; validar dependências; negar por padrão; titular não pode publicar/transferir contrariando direitos acordados. |
| COL-03 | D-07,D-08 | Novo colaborador não recebe histórico de chat anterior automaticamente; compartilhamento de ficha/histórico exige escopo selecionado; novos arquivos sujeitos a ACL. |
| COL-04 | D-07,D-17 | Revogação interrompe acesso futuro, inclusive streams e links temporários conforme desenho; direitos econômicos e trilha não se apagam; downloads antigos não podem ser recuperados garantidamente. |
| SOC-01 | D-07 | Sociedade é opcional por veículo, independente de colaboração operacional; participantes e percentuais registrados separadamente de autor/pagador. |
| SOC-02 | D-07 | Acordos podem ser iguais, proporcionais ao capital acordado ou personalizados; total 100%; perdas definidas; aceite dos afetados e versionamento; sem alteração unilateral. |
| SOC-03 | D-07,D-06 | Aporte, obrigação de reembolso, restituição e participação no resultado separados; alocação em centavos com regra de arredondamento determinística e soma exata. |
| SOC-04 | D-07 | Prestação de contas individual identifica aportes, custos reembolsáveis, resultado, saldo e acertos; parcial ou integral; não distribui caixa ainda não recebido como dinheiro disponível. |
| SOC-05 | D-07 | Acertos registram pagamentos externos, não executam transferências; encerramento exige tratamento de obrigações; saída/revogação não extingue direito econômico. |
| NET-01 | D-08 | Busca privada por identidade permitida, preferencialmente e-mail exato e convite; limitar enumeração; conexão requer aceite; favoritos privados. |
| NET-02 | D-08,D-17 | Chat individual e por veículo autorizado; nova mensagem, anexo e evento operacional filtrados por ACL no servidor; bloquear/denunciar, contagem de não lidas; revogação encerra acesso. |
| NET-03 | D-08,D-12 | Perfil público, descoberta e contato profissional opcionais; e-mail, documentos, carteira, finanças privados por padrão; contato exposto somente por escolha explícita. |
| NET-04 | D-08,D-13 | Reputação somente por interação elegível e contestável; publicidade, identidade verificada e reputação separados; selo não é comprável. |
| PLN-01 | D-10,D-11 | Plano gratuito permanente e planos pagos por espaço; cotas/benefícios/preços definidos no banco; segurança e colaboração básica não são premium. |
| PLN-02 | D-11 | Verificar cota no backend atomicamente na inclusão; null e zero tratados explicitamente; downgrade não apaga dados, só restringe novas inclusões incompatíveis. |
| PLN-03 | D-10,D-11 | Direitos existentes respeitam vigência, snapshot do contrato, canal e regras de renovação; preço novo não reescreve histórico; cancelamento transparente. |
| BIL-01 | D-10,D-15 | Pedido único por intenção comercial, moeda/valor/canal/snapshot imutáveis; validar pagamentos e compras no backend; nunca confiar em redirect ou cliente. |
| BIL-02 | D-15,D-17 | Webhooks autenticados, eventos deduplicados, reconciliação com provedor, transições válidas; concessão/revogação de entitlement atômica e auditada. |
| BIL-03 | D-10,D-11 | Reconhecer assinatura válida nos canais compatíveis; não duplicar compra por mudança de dispositivo; sandbox/produção isolados e preços por canal conforme políticas. |
| BIL-04 | D-10,D-13 | Separar receita confirmada, pendente, estorno, taxa, custo, MRR e GMV informado; não registrar dinheiro dos clientes como receita SaaS. |
| BIL-05 | D-10,D-12 | Benefício promocional limitado, não sacável nem transferível; evitar autoindicação e duplicidade; reembolso/estorno ajusta benefício aplicável sem apagar histórico. |
| QRY-01 | D-05,D-13 | Catálogo de consultas administrável por fornecedor, tipo, custo, margem, preço, canal, disponibilidade e cobertura; validar contrato de revenda e dados antes de oferta. |
| QRY-02 | D-05,D-15 | Executar consulta paga somente com confirmação backend ou crédito autorizado; chave idempotente; pedido rastreável; falha ambígua exige reconciliação antes de repetir. |
| QRY-03 | D-05,D-17 | Relatório privado por autorização e finalidade; armazenar origem e data; sem promessa de ausência de leilão; sem publicação automática; nova atualização é nova operação explícita. |
| QRY-04 | D-13,D-15 | Falha definitiva aciona restituição conforme canal/política; resultado válido sem registro não equivale a falha; nenhuma nova cobrança por timeout; suspender novas vendas deficitárias conforme regra. |
| DEAL-01 | D-08,D-09 | Ofertas privadas entre conexões e profissionais elegíveis; consentimento e permissão de publicação; lista de campos comerciais separada da ficha privada. |
| MKTPL-01 | D-09 | Anúncio público/privado/profissional tem ACL e ciclo próprios: rascunho, publicado, pausado, expirado, encerrado; não expor placa completa, documentos ou endereço residencial por padrão. |
| MKTPL-02 | D-09 | Preço de anúncio, proposta, FIPE e venda realizada distintos; aceitar proposta não registra pagamento nem transfere propriedade; confirmação explícita de venda no Veículo 360. |
| MKTPL-03 | D-09,D-10 | Cotas, duração, anúncios extras, destaque, vitrine e impulsionamento configuráveis; promoção identificada; não depender de comissão sobre venda externa. |
| MKTPL-04 | D-09,D-17 | Moderar anúncios e denúncias, combater spam, restringir elegibilidade profissional por verificação; publicar somente dados autorizados inclusive em veículo compartilhado. |
| SRV-01 | D-13 | Prestador é capacidade comercial opcional; categorias, elegibilidade e regiões administráveis; verificar requisitos e atividade regulada antes de disponibilizar. |
| SRV-02 | D-13,D-17 | Solicitação de orçamento voluntária, resumo mínimo antes do lead, contato liberado apenas conforme autorização, confirmação financeira e limite de distribuição. |
| SRV-03 | D-13 | Lead inválido ou duplicado não gera cobrança indevida; contestação/restituição auditada; não garantir fechamento do serviço; avaliações distinguem interação de execução comprovada. |
| ADS-01 | D-13,D-17 | Publicidade identificada, posicionamento/região/período configuráveis; não segmentar por patrimônio privado, placas ou finanças; não interromper operações essenciais. |
| GRW-01 | D-12,D-19 | Ofertas contextuais não bloqueiam ações essenciais; comunicações promocionais opcionais, preferências e frequência verificadas a cada envio; avisos essenciais separados. |
| GRW-02 | D-12 | Indicações validadas por eventos elegíveis e antifraude; limites, validade e orçamento no Admin; comissão só sobre pagamento confirmado e regras de estorno. |
| GRW-03 | D-12,D-19 | Eventos analíticos minimizados, deduplicados e sem conteúdo privado; atribuição não é identidade pública; eventos comerciais críticos vêm do backend. |
| ADM-01 | D-14,D-17 | Admin global opera dados comerciais e agregados conforme RBAC, não acesso indiscriminado a mensagens, fotos, despesas ou documentos privados; acesso excepcional justificado, temporário, limitado e auditado. |
| ADM-02 | D-14 | Alterações relevantes auditadas com ator, antes/depois sanitizados, justificativa e correlação; ações críticas exigem autenticação reforçada e aprovação quando definida. |
| ADM-03 | D-14,D-15 | Feature flags podem limitar disponibilidade, nunca substituir ACL, benefícios ou integridade; operações já pagas preservadas; sem comandos arbitrários no Admin. |
| INT-01 | D-15 | Adaptadores por domínio, segredos backend criptografados e mascarados; endpoints autorizados; ambientes separados; sem credencial privada no React/Flutter. |
| INT-02 | D-15 | Timeout, cache datado, retries idempotentes, backoff, circuit breaker, filas e reconciliação conforme risco; fornecedor externo indisponível não paralisa núcleo. |
| INT-03 | D-15,D-17 | FCM para push; notificações internas persistem, destinatários revalidados; deep links não concedem acesso, conteúdo privado minimizado na tela bloqueada. |
| INT-04 | D-15 | IA/OCR apenas sugere, usuário confirma; cálculos determinísticos do Laravel; dados enviados minimizados, custo e condições do fornecedor avaliados. |
| SEC-01 | D-17 | Privado por padrão; TLS, menor privilégio, arquivos com autorização e URLs temporárias; não indexar nem publicar documentos privados. |
| SEC-02 | D-17 | Inventário, finalidade, base legal, retenção, canal de direitos dos titulares; consentimento quando aplicável; não utilizar aceite genérico para todo tratamento. |
| SEC-03 | D-17 | Exclusão de conta revoga sessões e trata assinatura, dados próprios, registros compartilhados e obrigações legais; não apagar direitos alheios nem manter tudo indefinidamente. |
| SEC-04 | D-17 | Backups protegidos e restauração testada, incidentes classificados, contenção, investigação e comunicação quando aplicável; prazos legais verificados antes da operação. |
| SEC-05 | D-17,D-20 | Não liberar canal com vulnerabilidade crítica/alta impeditiva, vazamento, inconsistência financeira ou cobrança duplicada conhecida; segurança básica em todos os planos. |
| UX-01 | D-16 | Mobile-first, componentes compactos e acessíveis, temas claro/escuro, desktop responsivo, pt-BR UTF-8; preservar identidade visual e referência Stitch. |
| UX-02 | D-16,D-03 | Estado vazio, carregamento, erro, sucesso, sem acesso, cota e offline; rascunhos locais não são lançamentos definitivos; sincronização revalida contexto e idempotência. |
| GOV-01 | D-18,D-20 | Baseline versionada, backlog sem duplicidade, requisitos rastreáveis; novas ideias fora do MVP salvo aprovação formal de impacto. |
| GOV-02 | D-20 | Ler main e AGENTS.md; preservar alterações; PRs completos sem draft; sem merge sem autorização; Swagger/testes/seeders/documentação atualizados conforme impacto. |
| GOV-03 | D-18,D-20 | Progresso ponderado por critérios verificados; separar PR, main, homologação e publicação; não alterar denominador sem decisão registrada. |
| GOV-04 | D-20 | Sem comandos destrutivos em produção; migrate:fresh --seed apenas em ambiente descartável autorizado; regressão e compatibilidade de clientes publicados obrigatórias. |

## Exemplos normativos de cálculo
Aquisição R$ 45.000 + preparação R$ 3.500 + custos da venda R$ 1.200 = custo R$ 49.700. Venda R$ 58.000, lucro R$ 8.300, ROI sobre custo 16,70%, margem sobre venda 14,31%. Se o sinal recebido foi R$ 5.000, recebível R$ 53.000; receita de venda não é R$ 63.000. Não considerar estimativa FIPE como venda.

Sociedade: aquisição 50.000, A aporta 35.000 e paga despesa reembolsável 2.000, B aporta 15.000 e paga despesa 1.000; custo 53.000. Venda integralmente recebida 65.000, resultado 12.000. Acordo igualitário: lucro 6.000 para cada, restituição/reembolso 37.000 e 16.000, acertos totais 43.000 e 22.000. Total 65.000; não somar aportes novamente ao custo. Caso haja caixa insuficiente, indicar saldo e obrigação, não simular transferência. Prejuízo segue acordo aceito e exige tratamento de insuficiência conforme regras definidas. Arredondar em centavos com método determinístico que preserve total; documentar algoritmo e testar resíduos.

## Máquinas de estado conceituais
- Veículo: ativo → vendido/transferido/arquivado. Correção de transição exige autorização e auditoria; não reabrir ciclo de transferência de forma a duplicar ficha ativa. Status operacionais como manutenção, disponível, preparação, negociação e reservado são independentes; definir combinações compatíveis.
- Convite: pendente → aceito/recusado/expirado/cancelado; acesso aceito → revogado; aceite repetido é idempotente.
- Movimentação: prevista → baixada parcialmente/realizada → estornada quando aplicável; cancelamento de previsão sem movimento de caixa; estorno rastreável. Não alterar valor realizado silenciosamente.
- Sociedade: rascunho → aceite pendente → ativa → acertos pendentes → encerrada; nova versão de acordo requer aceite, sem reescrever versão anterior.
- Pedido: pendente → confirmado → em execução → concluído ou falha reconciliada → restituição pendente → restituído. Estado financeiro e entrega separados; eventos fora de ordem não podem regredir estado confirmado.
- Assinatura: base gratuita, pendente, vigente, cancelada com vigência residual, expirada; falha de renovação não autoriza revogar período já pago. Estados de gateway mapeados explicitamente.
- Anúncio: rascunho → moderação quando aplicável → publicado → pausado/expirado/encerrado; proposta não altera ficha automaticamente.

### Marketplace — decisão de moderação e BI
Moderação exige justificativa explícita, preserva histórico e não libera dossiê privado. Denúncia comercial limita-se ao relato voluntário; a restrição administrativa de envio independe do bloqueio individual. Métricas por coorte de anúncios, sem visitantes únicos. Política e operação: [Macroentrega 03](MARKETPLACE-MACRO-03.md).
