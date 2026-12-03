# Macro 18 — contratação por espaço e reconciliação

## Entrega de código
- Autoridade comercial separada do tenant de origem: autorização pela sessão verificada, vínculo, papel e titular do espaço secundário. Para primário, preservado o administrador atual. Escritas revalidam identidade e versão sob lock; backend rejeita IDs arbitrários no payload. Contratos secundários Mercado Pago só no gateway test; não cancelar produção pelo piloto. Contexto de checkout e nova validação após persistir intenção.
- Compras nativas sandbox do titular secundário; restauração vinculada ao UUID opaco do espaço. Google linkedPurchaseToken: predecessor conhecido e do mesmo espaço, provedor confirma término, nova vigência validada, registro anterior mantém snapshot e vínculo para o novo, status superseded irreversível. Não reaproveitar token anterior, não gerar receita fictícia. Compra pendente não retira direitos de contrato anterior; conflito não anula incumbente por mero registro pendente.
- React, Flutter e Admin integram autorização, status e mensagens. Diagnóstico somente leitura de cadeia inválida e coluna exigida em readiness.
- Corrige regressão do teste de checklist rascunho da Macro 17.

## Referência técnica
Google Play: https://developers.google.com/android-publisher/api-ref/rest/v3/purchases.subscriptionsv2 ; https://developer.android.com/google/play/billing/subscriptions . Reconsulta autenticada; linkedPurchaseToken isoladamente não comprova término. Não oferece mudança antecipada de plano no app.

## Limites explícitos
- Piloto local/testing permanece. Produção multiworkspace não habilitada; falta auditar rotas legadas não allowlisted, colaboração e privacidade por contexto, migração explícita de ownership, testes concorrentes e rollout. Não inferir titular legado.
- Apple: troca de SKU no mesmo originalTransactionId ainda não tratada; validação de cadeia/revogação com biblioteca apropriada, eventos server-to-server e credenciais/produto reais pendentes. Google RTDN não implementado; consulta periódica continua. Requer lockfile Flutter resolvido, testes SDK, configuração real e revisão de políticas antes da publicação.
- Casos de múltiplas contratações externas podem exigir suporte; não é promessa de ausência de cobrança duplicada. Não efetuar estornos na loja.
- Substituição Google exige predecessor registrado e término verificável; caso não encontrado/expirado fora da janela da API, suporte/reconciliação manual. Não migrar dados sem confirmação.
- Testes escritos, não executados. Não houve homologação nem ativação de flags.

## Revisão
`php artisan migrate` somente em ambiente controlado; `php artisan test --filter='WorkspacePilotTest|PlatformBillingTest|PlatformObservabilityTest|ReadinessTest'` e `php artisan repasse:mvp:integrity --strict --json`. Rodar composer test/lint, builds Web/Admin e Flutter pub get/analyze/test. Validar concorrência MySQL, revogação, repetição, sandbox e restauração entre espaços. Sem mudança de pesos de progresso: inventário Macro 17 continua estrutural; conclusão funcional total não determinada.
