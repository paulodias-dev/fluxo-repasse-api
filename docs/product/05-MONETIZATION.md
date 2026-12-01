# 05 — Monetização e economia unitária

**Fluxo Repasse | Master Product Plan v1.0 | 01/12/2026**

## Diretrizes aprovadas
Freemium permanente, assinaturas por espaço, planos escaláveis, cotas e benefícios dinâmicos, compras avulsas e receitas por valor entregue. Colaboração básica gratuita para convidado; o titular responde pela cota da ficha de origem, evitando duplicação. Limites avançados de criação de sociedades/equipe e relatórios serão configuráveis conforme decisão comercial. Não depender de comissão de venda, nem custodiar dinheiro. Não usar créditos promocionais como moeda sacável ou transferível.

## Tabela de referência (não são preços definitivos)
| Plano | Mensalidade ilustrativa | Veículos ativos | Proposta de valor |
|---|---:|---:|---|
| Free | R$ 0,00 | 3 | Gestão básica, FIPE, colaboração básica |
| Plus | R$ 29,90 | 15 | Carteira ampliada, financeiro e benefícios adicionais |
| Pro | R$ 59,90 | 50 | Operação profissional, inteligência e recursos avançados |
| Business | R$ 129,90 | 150 | Empresas, equipe e gestão ampliada |

Cotas de foto por veículo, assentos, sociedades, anúncios, relatórios e benefícios: **a definir** no Admin, sem hardcode. `null` ilimitado e `0` bloqueia novas inclusões nos limites em que a API existente usa essa semântica; estender com tipos/validações explícitos. Gratuidade não implica consultas externas pagas ilimitadas. O catálogo comercial só pode prometer recursos efetivamente liberados. Anualidade, descontos e teste premium sem renovação automática são propostas sujeitas à economia unitária. Não oferecer vitalício.

## Billing e direitos
Pedido/snapshot de preço e moeda/canal → confirmação verificável no backend → entitlement por espaço → vigência → renovação, cancelamento ou estorno conciliado. Redirect e sucesso visual não provam pagamento. Reutilizar Mercado Pago Web e avaliar StoreKit/Play Billing conforme políticas aplicáveis ao produto e território antes de publicação. Reconhecer direitos válidos entre canais sem cobrar duas vezes, observando regras das lojas. Alterações de preço não reescrevem contratos anteriores; novas condições/renovações requerem política e comunicação aplicáveis. Cancelamento não apaga histórico e respeita vigência paga; downgrade bloqueia novas inclusões acima da cota sem apagar registros existentes. Cancelamento de compra não elimina evidência financeira. Nenhuma atualização de plano concede privilégios de outro tenant.

## Produtos avulsos e exemplos
| Produto | Custo de referência | Venda sugerida |
|---|---:|---:|
| Consulta básica | R$ 5,98 | R$ 9,90 |
| Histórico de leilão | R$ 19,99 | R$ 29,90 |
| Fotos de leilão | R$ 4,59 | R$ 9,90 |
| Quilometragem | R$ 2,99 | R$ 7,90 |
| Roubo/furto | R$ 5,99 | R$ 9,90 |
| Gravames | R$ 6,99 | R$ 12,90 |
| RENAJUD | R$ 6,99 | R$ 12,90 |
| Débitos | R$ 6,99 | R$ 12,90 |
| Débitos/multas | R$ 9,99 | R$ 16,90 |
| Consulta veicular | R$ 24,99 | R$ 39,90 |
| Consulta completa | R$ 36,00 | R$ 49,90 |

Todos os custos acima são referências de simulação das discussões anteriores, não catálogo verificado nesta consolidação. Validar serviço, cobertura, preço autenticado, licenciamento, revenda, armazenamento e relatório com [Zap Car](https://www.zapcarconsulta.com.br/api-integradores). Admin controla custo, preço por canal, saldo, margem mínima, ativação, orçamento e histórico. Pedido guarda snapshots. Consulta válida sem ocorrência pode ser cobrada se cobertura e condições forem claras; falha definitiva exige restituição conforme política e canal; timeout não autoriza nova compra; nova consulta com atualização é uma operação distinta. Relatório adquirido permanece acessível conforme direitos e retenção. Não republicar relatório privado automaticamente.

## Economia unitária
`contribuição = preço - custo fornecedor - taxas - tributos variáveis - outros custos variáveis atribuídos`; `margem = contribuição / preço`. Com taxas proporcionais t e margem alvo m, preço mínimo = custo fixo unitário / (1 − t − m); se denominador <= 0, cenário inviável. Exemplo de leilão R$ 29,90, custo R$ 19,99, taxas 5%, tributos 6%: contribuição R$ 6,62 (22,14%), preço mínimo para 20% R$ 28,98. Taxas reais variam por canal e contrato. Não confundir contribuição com lucro líquido.

## Projeção recorrente
Mix ilustrativo 60% Plus, 30% Pro, 10% Business, ARPA R$ 48,90. Contagem é de espaços pagantes, não pessoas; assinatura anual normalizada mensalmente. Exemplo:
| Espaços ativos | Conversão | Pagantes | MRR | ARR anualizado |
|---:|---:|---:|---:|---:|
| 1.000 | 8% | 80 | R$ 3.912 | R$ 46.944 |
| 5.000 | 8% | 400 | R$ 19.560 | R$ 234.720 |
| 10.000 | 10% | 1.000 | R$ 48.900 | R$ 586.800 |
| 50.000 | 12% | 6.000 | R$ 293.400 | R$ 3.520.800 |

ARR não é receita anual efetivamente recebida. Mix, taxas e preços são hipóteses. MRR considera assinatura elegível normalizada, não pagamento pontual. Receita confirmada, estornos, custos e competência/caixa separados.

## Receitas complementares — cenário de maturidade hipotético
| Receita | Quantidade mensal | Ticket | Bruto | Custo direto unitário ilustrativo |
|---|---:|---:|---:|---:|
| Consultas | 600 | R$ 29,90 | R$ 17.940 | R$ 19,99 |
| Acessos a leads | 800 | R$ 5,90 | R$ 4.720 | R$ 0,50 |
| Assinaturas de parceiros | 100 | R$ 49,90 | R$ 4.990 | R$ 5,00 |
| Publicidade | 20 | R$ 399,90 | R$ 7.998 | R$ 30,00 |
| Impulsionamentos | 150 | R$ 29,90 | R$ 4.485 | R$ 1,00 |
| Serviços digitais | 200 | R$ 9,90 | R$ 1.980 | R$ 1,00 |
| Total | | | R$ 42.113 | |

Custos diretos ilustrativos: R$ 13.844; deduções adicionais de 11% do bruto: R$ 4.632,43; contribuição estimada: R$ 23.636,57 (56,13%). Não soma indiscriminadamente assinaturas, leads incluídos e pacotes já vendidos; deduplicar reconhecimentos. Exclui despesas fixas, suporte e outros custos. Não constitui previsão.

## Políticas por versão
1.0: Free, assinatura mensal/anual e direitos por canal. 1.1: catálogo pago, Zap Car, adicionais e pacotes. 1.2: benefícios comerciais privados. 2.0: anúncios/destaques/vitrines, publicidade identificada. 2.1: assinatura de prestadores, leads (ex.: R$ 5,90, hipótese), publicidade e comissão de indicação comprovada. 3.0: processamento de IA, OCR e documentos. Evitar venda dupla de uma mesma cota ou lead. Comissões de afiliados somente com pagamento confirmado e regras de estorno. Todos os parâmetros comerciais ficam configuráveis, com auditoria e validação de margem.
