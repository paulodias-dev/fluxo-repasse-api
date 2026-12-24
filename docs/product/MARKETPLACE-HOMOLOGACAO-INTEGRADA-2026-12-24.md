# Marketplace — homologação integrada, segunda rodada

## Base confirmada

Os PRs de certificação foram mesclados. A comparação dos respectivos heads com main retornou zero arquivos divergentes em todos os repositórios:

| Repositório | PR mesclado | SHA atual de main verificado |
|---|---|---|
| API | #116 | fd1e2577640df4dd0e5b28f21f033289d0b57738 |
| Admin | #35 | e2823f5c98f51dfb3ccb911b64a21c33a950b245 |
| APP | #105 | 4abdaad0e8f11428c3904428b5eec770a1619137 |
| Flutter | #50 | f097e5a5cfdb2e21fe04eadd93122db92cec4154 |

## Implementação

No APP, foi implementado `npm run qa:marketplace:e2e`, que complementa o smoke anônimo já existente com o fluxo HTTP autenticado de publicação, moderação, compra/interesse, negociação, denúncia, restrição, BI, pausa e revogação de mídia. Valida contas sintéticas, separação de três empresas, origem loopback, fixture sem anúncio anterior e opt-in explícito de escrita. Não cria nova regra de negócio, endpoint, migration nem dependência. Não acessa produção.

A preparação detalhada e as variáveis estão em `fluxo-repasse-app/docs/MARKETPLACE-HOMOLOGACAO-HTTP.md`. Os JWTs, senha e MFA devem ser obtidos localmente pelo fluxo existente; não versionar nem compartilhar credenciais. O runner não cria usuários ou bypass de autorização; preserva os registros sintéticos para auditoria, e tenta pausar somente o anúncio criado se houver falha depois da publicação.

## Evidência desta rodada (snapshots relevantes das mains acima + alteração proposta)

| Gate | Resultado |
|---|---|
| APP: Node, qa-marketplace*.test.mjs | 11/11 passaram (cinco novos testes do runner; transporte simulado). |
| APP: npm run qa:release | 95 passaram; dois arquivos não carregaram por ausência de TypeScript (97 entradas reportadas). Os 11 acima estão incluídos. |
| Admin: npm test | 31/31 passaram. |
| API: Python, test_release_code_check/test_release_environment | 10/10 passaram; apenas auxiliares de preparação/segurança, sem PHP. |
| Flutter: Python, test_ios_target | 5/5 passaram; somente auxiliar de configuração iOS. |
| API: qa/run-local.sh e scripts/qa-preflight.sh | Bloqueados: PHP CLI/Composer/vendor e configuração de teste indisponíveis. |
| HTTP: npm run qa:marketplace | Serviço local indisponível no health. |
| HTTP autenticado: npm run qa:marketplace:e2e | Bloqueado preventivamente sem opt-in e fixtures reais. Nenhuma escrita efetuada. |
| Builds, lint, PHPunit/Pint, analyze/test Flutter, MySQL real e QA visual | Não executados. |

## Como fechar os gates sem duplicar a infraestrutura

1. Usar os quatro clones oficiais limpos, atualizados, sem configuração de produção. O orquestrador existente `python3 qa/release_code_check.py --root DIRETORIO_DOS_QUATRO_CLONES --execute` executa lint/test/build conforme os locks já instalados. Para dependências ausentes, ver a opção `--prepare` e as salvaguardas do próprio runner; builds nativos requerem `--native-builds` e SDKs (iOS em macOS). Este gate de código não implica homologação.
2. API: seguir `qa/README_LOCAL_MYSQL.md` e `docs/QA.md`. `bash qa/run-local.sh` usa SQLite em memória por padrão; `QA_MODE=mysql bash qa/run-local.sh` exige schema separado `*_qa`. PHPUnit RefreshDatabase pode recriar tabelas; usar um schema exclusivo de testes, nunca o schema de HTTP E2E com fixtures que devam ser mantidas. Executar Pint e suíte completa.
3. Subir a API HTTP em IP loopback usando MySQL e storage descartáveis separados dos testes PHPUnit. Preparar os quatro usuários, as três empresas, o veículo, foto e MFA conforme documentação do APP. Executar os dois smokes; exigir resultado HTTP real `ok:true` sem resíduos de publicação/favorito. Confirmar a pausa e trilha no Admin. Não executar E2E sobre servidor que use dados reais.
4. Utilizar a mesma API de QA nos clientes React/Admin/Flutter para homologação visual real, com duas contas em sessões/dispositivos distintos, terceira conta sem acesso. Exercitar os estados de erro e carregamento, revogação ao vivo, expiração, venda, reclassificação de foto, push, deep links, tema, perda de conexão e troca de sessão. O runner HTTP não demonstra paridade visual ou notificação.
5. Somente após aprovação dos gates, verificar backup e restauração, mídias privadas, migrations aditivas, deploy API antes dos clientes e checklist de rollback. Nenhum deploy/merge automático nesta rodada.

## Status

100% dos pesos de implementação das três macroentregas do Marketplace estão integrados; correções de certificação anteriores também mescladas. Homologação continua **bloqueada** pelos gates reais de infraestrutura. Os testes simulados do roteiro não são evidência de execução autenticada no MySQL. O percentual global do produto não é inferível deste recorte.
