<?php

namespace App\Services;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

final class LookupProviderRegistry
{
    public function product(string $code): ?object
    {
        try {
            return DB::table('lookup_products')->where('code', $code)->first();
        } catch (\Throwable) {
            return null;
        }
    }

    public function provider(string $code): ?object
    {
        try {
            return DB::table('lookup_providers')->where('code', $code)->first();
        } catch (\Throwable) {
            return null;
        }
    }

    public function available(string $code): bool
    {
        $provider = $this->provider($code);
        if (! $provider || ! (bool) $provider->enabled) {
            return false;
        }

        return $this->token($provider) !== '';
    }

    public function lookup(object $product, string $value): array
    {
        $provider = $this->provider((string) $product->provider_code);
        if (! $provider || ! (bool) $provider->enabled) {
            return ['status' => 'unavailable', 'payload' => [], 'message' => 'Provedor de consulta não habilitado.'];
        }

        $token = $this->token($provider);
        if ($token === '') {
            return ['status' => 'unavailable', 'payload' => [], 'message' => 'Credencial do provedor não configurada.'];
        }

        $endpoint = str_replace('{value}', rawurlencode($value), (string) $product->endpoint);
        if (! str_contains($endpoint, rawurlencode($value))) {
            $endpoint = rtrim($endpoint, '/').'/'.rawurlencode($value);
        }
        $url = rtrim((string) $provider->base_url, '/').'/'.ltrim($endpoint, '/');

        try {
            $http = Http::acceptJson()->connectTimeout(3)->timeout(12)->withoutRedirecting();
            if ((string) $provider->driver === 'puxaplaca') {
                $http = $http->withHeaders(['token' => $token]);
            } else {
                $http = $http->withToken($token);
            }
            $response = $http->get($url);
            if ($response->status() === 404) {
                return ['status' => 'not_found', 'payload' => []];
            }
            if ($response->status() === 401 || $response->status() === 403) {
                return ['status' => 'unavailable', 'payload' => [], 'message' => 'A credencial do provedor foi rejeitada.'];
            }
            if ($response->status() === 402) {
                return ['status' => 'unavailable', 'payload' => [], 'message' => 'O saldo do provedor é insuficiente para esta consulta.'];
            }
            if ($response->status() === 429) {
                return ['status' => 'unavailable', 'payload' => [], 'message' => 'O limite de consultas do provedor foi atingido.'];
            }
            $json = $response->json();
            if (! $response->successful() || ! is_array($json)) {
                return ['status' => 'unavailable', 'payload' => [], 'message' => 'Provedor de consulta indisponível.'];
            }
            if ($this->providerReportedFailure($json)) {
                return $this->classifyProviderFailure($json);
            }

            return [
                'status' => 'matched',
                'payload' => $this->sanitize($json),
                'provider_request_id' => $response->header('x-request-id') ?: $response->header('x-correlation-id'),
            ];
        } catch (\Throwable) {
            return ['status' => 'unavailable', 'payload' => [], 'message' => 'Consulta indisponível no momento.'];
        }
    }

    public function balance(string $code): ?string
    {
        $provider = $this->provider($code);
        if (! $provider || ! (bool) $provider->enabled) {
            return null;
        }
        $token = $this->token($provider);
        if ($token === '') {
            return null;
        }

        try {
            $http = Http::acceptJson()->connectTimeout(3)->timeout(8)->withoutRedirecting();
            $http = (string) $provider->driver === 'puxaplaca'
                ? $http->withHeaders(['token' => $token])
                : $http->withToken($token);
            $response = $http->get(rtrim((string) $provider->base_url, '/').'/saldo');
            $json = $response->json();
            if (! $response->successful() || ! is_array($json) || $this->providerReportedFailure($json)) {
                return null;
            }
            $value = data_get($json, 'saldo') ?? data_get($json, 'balance') ?? data_get($json, 'data.saldo') ?? data_get($json, 'data.balance');

            return is_numeric($value) ? (string) $value : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function providerReportedFailure(array $json): bool
    {
        $error = filter_var($json['error'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $success = array_key_exists('success', $json)
            ? filter_var($json['success'], FILTER_VALIDATE_BOOLEAN)
            : true;

        return $error || ! $success;
    }

    private function classifyProviderFailure(array $json): array
    {
        $message = mb_strtolower((string) (
            data_get($json, 'message')
            ?? data_get($json, 'mensagem')
            ?? data_get($json, 'error_message')
            ?? ''
        ), 'UTF-8');

        if (preg_match('/não encontr|nao encontr|não localiz|nao localiz|sem registro|sem cadastro|inexistente|não existe|nao existe/u', $message)) {
            return ['status' => 'not_found', 'payload' => []];
        }
        if (preg_match('/saldo|balance|crédito|credito|insuficiente/u', $message)) {
            return ['status' => 'unavailable', 'payload' => [], 'message' => 'O saldo do provedor é insuficiente para esta consulta.'];
        }
        if (preg_match('/token|credencial|autoriz|unauthoriz|forbidden|acesso/u', $message)) {
            return ['status' => 'unavailable', 'payload' => [], 'message' => 'A credencial do provedor foi rejeitada.'];
        }

        return ['status' => 'unavailable', 'payload' => [], 'message' => 'O provedor recusou a consulta. Verifique a configuração e tente novamente.'];
    }

    private function token(object $provider): string
    {
        if ($provider->token_ciphertext) {
            try {
                return trim(Crypt::decryptString((string) $provider->token_ciphertext));
            } catch (\Throwable) {
                return '';
            }
        }

        // Compatibility only: the admin configuration takes precedence.
        if ((string) $provider->code === 'placaefipe') {
            return trim((string) config('services.vehicle_plate.token'));
        }

        return '';
    }

    private function sanitize(mixed $value, int $depth = 0): mixed
    {
        if ($depth > 4) {
            return null;
        }
        if (is_string($value)) {
            return mb_substr($value, 0, 500);
        }
        if (is_int($value) || is_float($value) || is_bool($value) || $value === null) {
            return $value;
        }
        if (! is_array($value)) {
            return null;
        }

        $out = [];
        $blocked = '/(?:cpf|cnpj|propriet[aá]rio|owner|nome_completo|endereco|address|telefone|phone|email)/iu';
        foreach (array_slice($value, 0, 100, true) as $key => $item) {
            if (preg_match($blocked, (string) $key)) {
                continue;
            }
            $out[(string) $key] = $this->sanitize($item, $depth + 1);
        }

        return $out;
    }
}
