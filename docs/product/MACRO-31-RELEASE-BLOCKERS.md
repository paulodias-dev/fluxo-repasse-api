# Macro 31 — Bloqueios de release: estados de loja e fronteiras de sessão

BIL-002/BIL-003: distinguir estado conhecido de resposta incompleta. Google pending pode não trazer expiryTime; não atribuir direitos. Estados desconhecidos e datas inválidas interrompem a conciliação, preservando o contrato até consulta válida. Apple exige estado, renovação e vigência de graça assinada quando aplicável. Revogação confirmada continua removendo direitos. Somente sandbox.

Regressão independente de Laravel: php qa/native-store-state.test.php. Integrada ao runner existente. Referências: https://developers.google.com/android-publisher/api-ref/rest/v3/purchases.subscriptionsv2 e https://developer.apple.com/documentation/appstoreserverapi/status. Não equivale a teste de provedor ou PHPUnit integrado. SDK Flutter/Composer ausentes no ambiente de edição; lockfile e builds ainda bloqueados. Sem liberação de piloto em produção ou novas features. 
