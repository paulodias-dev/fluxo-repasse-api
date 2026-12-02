<?php

namespace App\Console\Commands;

use App\Services\WorkspaceMembershipRegistry;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

final class WorkspaceRegistryCheck extends Command
{
    protected $signature = 'repasse:workspaces:check {--json} {--strict}';
    protected $description = 'Verificar vínculos primários e papéis sem alterar registros nem liberar troca de contexto';

    public function handle(WorkspaceMembershipRegistry $registry): int
    {
        if (! Schema::hasTable('workspace_memberships')) {
            $result = [
                'schema' => 'fluxo-repasse-workspace-registry-v1',
                'primary_registry_ready' => false,
                'switching_ready' => false,
                'error' => 'migration_required',
            ];
        } else {
            $result = $registry->inspect();
        }

        if ($this->option('json')) {
            $this->line(json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        } else {
            $this->info($result['primary_registry_ready'] ? 'Registro primário consistente.' : 'Registro primário requer revisão.');
            $this->line('Consistência incluindo vínculos secundários: '.(($result['registry_consistent_with_secondary'] ?? false) ? 'sim' : 'não'));
            $this->line('Troca de espaço em produção: não certificada.');
            foreach ($result['issues'] ?? [] as $key => $count) {
                $this->line($key.': '.$count);
            }
        }

        return $this->option('strict') && ! $result['primary_registry_ready']
            ? self::FAILURE : self::SUCCESS;
    }
}
