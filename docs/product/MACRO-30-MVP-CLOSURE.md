# Macro 30 — Fechamento de código e evidência por canal

BIL-002/TNT-003: corrigida a allowlist de recuperação nativa no workspace secundário e igualdade estrita do snapshot independente da ordenação JSON. QA-002: seeders continuam exclusivamente na API; manifesto read-only local/testing de duas empresas DEMO, IDs de papéis/veículo e catálogo, recusando dados incompletos e qualquer contrato/cobrança. Seeder recusa conta de e-mail de demonstração vinculada a outro tenant antes de conceder papel. Testes feature escritos.

Aplicabilidade proposta, não alteração unilateral da baseline: BIL-001 Flutter é N/A (Mercado Pago Web); QA-002 app/Flutter/Admin consomem o manifesto da API, sem seeder local. Preservar denominador histórico 189 até decisão do proprietário. Cobertura de arquivos não significa aceite funcional. Não liberar sandbox/piloto produtivo nem declarar 100% de código certificado sem execução.

Em base local descartável de QA já migrada e populada com DatabaseSeeder, exporte: `php artisan repasse:qa:demo-manifest > /tmp/fluxo-demo-qa.json`. O manifesto contém apenas IDs fictícios, não senhas. Use os consumidores QA dos três clientes com credenciais de teste definidas separadamente. Não executar em produção nem em cópia de dados reais.
