# Macro 32 — Execução reproduzível dos gates de código

O runner v3 separa Composer, regressões shell, guardas MySQL, estados nativos, Pint e PHPUnit. Falha de estilo não esconde o resultado funcional. Adiciona lint Web e teste do scaffold SwiftPM. Os builds utilizam origem reservada, ambiente sanitizado; API usa SQLite em memória, chaves efêmeras e recusa dotenv real no checkout de certificação. Não reutilize diretórios com dados reais.

Pré-requisitos: quatro clones oficiais irmãos, árvore limpa, PHP/Composer, Node 22, Flutter 3.50.x, Android SDK e macOS/Xcode para iOS. Não use .env ou .env.testing no clone API destinado a este gate. Não há GitHub Actions. A opção --prepare explicitamente instala dependências pelos locks existentes (Composer install, npm ci, Pub enforce-lockfile); nunca faz update de versões, não regenera lock nativo incompleto e não publica.

```sh
python3 qa/test_release_environment.py
python3 qa/test_release_code_check.py
python3 qa/release_code_check.py --root /caminho/repos
python3 qa/release_code_check.py --root /caminho/repos --prepare --execute --native-builds > /tmp/fluxo-release-code.json
```

O lock Flutter ainda precisa ser resolvido em branch própria com SDK real: `bash tool/resolve_native_lock.sh --resolve`, revisar e versionar somente diff legítimo, sem inventar hashes. Uma falha de preparação não impede os demais canais de rodar, mas bloqueia o aceite global. O relatório não equivale a homologação, nem autorização de publicação. Os PRs de configuração Web/Admin preservam layout; Flutter corrige hardening incompatível com SwiftPM. Não modificar denominador histórico ou classificar o código como certificado sem gates reais.

## Evidência executada

21 testes independentes aprovados, dez blobs com hash idêntico ao publicado. Runner completo executado em preflight bloqueado (exit 1), sem instalação ou build. Evidências e cobertura revalidada: `MVP-EVIDENCE-MACRO-32.json`. Os 188/189 caminhos permanecem em main e revisão; BIL-001 Flutter continua N/A proposto, não aprovado. A preparação corrige bloqueios do processo e não certifica o código. Não prosseguir com expansão do MVP até obter execução real.
