<?php

namespace App\Services;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

final class LookupProviderRegistry
{
    public const PLACA_FIPE_DRIVER = 'legacy_placaefipe';

    public const PLACA_FIPE_BASE_URL = 'https://api.placafipe.com.br';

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

    /**
     * Retorna a rota compatível com o tipo de consulta e o provedor escolhido.
     * A rota é uma regra interna da integração; o administrador escolhe apenas
     * a fonte da consulta e não precisa conhecer detalhes técnicos da API.
     */
    public function endpointForProduct(string $productCode, object $provider, ?string $configuredEndpoint = null): string
    {
        $templates = [
            'puxaplaca' => [
                'plate_registration' => '/consulta/{value}',
                'chassis' => '/consulta_chassi/{value}',
                'motor' => '/consulta_motor/{value}',
                'recall' => '/recall/{value}',
                'auction_history' => '/historico_leilao/{value}',
            ],
        ];
        $driver = (string) $provider->driver;
        if (isset($templates[$driver][$productCode])) {
            return $templates[$driver][$productCode];
        }

        $candidate = trim((string) $configuredEndpoint);
        $candidate = trim($candidate, '/');
        if ($candidate !== ''
            && preg_match('/^(?:\{value\}|[A-Za-z0-9_\/-]+(?:\{value\})?)$/', $candidate)) {
            return '/'.$candidate;
        }

        return '/{value}';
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

        $endpoint = str_replace(
            '{value}',
            rawurlencode($value),
            $this->endpointForProduct((string) $product->code, $provider, (string) $product->endpoint),
        );
        $url = rtrim((string) $provider->base_url, '/').'/'.ltrim($endpoint, '/');

        try {
            $http = Http::acceptJson()->connectTimeout(3)->timeout(12)->withoutRedirecting();
            $driver = (string) $provider->driver;
            if ($driver === self::PLACA_FIPE_DRIVER) {
                // Placa Fipe documents a JSON POST with the token in the body;
                // the old /v1/placas URL and Bearer authentication are not the
                // current API contract.
                $response = $http->asJson()->post(self::PLACA_FIPE_BASE_URL.'/getplacafipe', [
                    'placa' => strtoupper(trim($value)),
                    'token' => $token,
                ]);
            } elseif ($driver === 'puxaplaca') {
                $response = $http->withHeaders(['token' => $token])->get($url);
            } else {
                $response = $http->withToken($token)->get($url);
            }
            if ($response->status() === 404) {
                // A missing endpoint is a configuration failure, not evidence
                // that the vehicle does not exist. Some providers still return
                // a JSON business error with HTTP 404, so classify that body
                // before reporting the endpoint problem.
                $notFoundBody = $response->json();
                if (is_array($notFoundBody)
                    && (($driver === self::PLACA_FIPE_DRIVER && $this->placaFipeReportedFailure($notFoundBody))
                        || $this->providerReportedFailure($notFoundBody))) {
                    return $this->classifyProviderFailure($notFoundBody);
                }

                return [
                    'status' => 'unavailable',
                    'payload' => [],
                    'message' => 'O endpoint de consultas do provedor não foi encontrado. Revise a URL configurada no administrador.',
                ];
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
                return ['status' => 'unavailable', 'payload' => [], 'message' => 'A API do provedor respondeu com erro. Tente novamente e, se persistir, revise a configuração do provedor.'];
            }
            if ($driver === self::PLACA_FIPE_DRIVER && $this->placaFipeReportedFailure($json)) {
                return $this->classifyProviderFailure($json);
            }
            if ($this->providerReportedFailure($json)) {
                return $this->classifyProviderFailure($json);
            }

            return [
                'status' => 'matched',
                'payload' => $this->sanitize($json),
                'provider_request_id' => $response->header('x-request-id') ?: $response->header('x-correlation-id'),
            ];
        } catch (\Illuminate\Http\Client\ConnectionException) {
            return ['status' => 'unavailable', 'payload' => [], 'message' => 'Não foi possível acessar a API do provedor. Verifique a conexão e tente novamente. Nenhum crédito foi consumido.'];
        } catch (\Throwable) {
            return ['status' => 'unavailable', 'payload' => [], 'message' => 'A API do provedor não respondeu em um formato válido. Tente novamente e, se persistir, revise a configuração. Nenhum crédito foi consumido.'];
        }
    }

    /**
     * Normaliza o payload recebido do provedor antes de persistir ou expor dados.
     * A consulta pode conter campos úteis como motor e Renavam, mas dados pessoais
     * continuam sendo descartados pela mesma política usada na execução normal.
     */
    public function sanitizePayload(mixed $value): mixed
    {
        return $this->sanitize($value);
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
            if ((string) $provider->driver === self::PLACA_FIPE_DRIVER) {
                $response = $http->asJson()->post(self::PLACA_FIPE_BASE_URL.'/getquotas', [
                    'token' => $token,
                ]);
                $json = $response->json();
                if (! $response->successful() || ! is_array($json) || $this->placaFipeReportedFailure($json)) {
                    return null;
                }

                $limit = data_get($json, 'limite_diario');
                $used = data_get($json, 'uso_diario');
                if (is_numeric($limit) && is_numeric($used)) {
                    return $this->formatUnits(max(0, (float) $limit - (float) $used));
                }

                return null;
            }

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

    private function placaFipeReportedFailure(array $json): bool
    {
        if (! array_key_exists('codigo', $json) || ! is_numeric($json['codigo'])) {
            return false;
        }

        // Code 22 is a successful response with a fuel warning according to
        // the provider documentation. All other non-success codes are errors.
        return ! in_array((int) $json['codigo'], [1, 22], true);
    }

    private function classifyProviderFailure(array $json): array
    {
        $message = mb_strtolower((string) (
            data_get($json, 'message')
            ?? data_get($json, 'mensagem')
            ?? data_get($json, 'error_message')
            ?? data_get($json, 'msg')
            ?? ''
        ), 'UTF-8');

        $code = is_numeric($json['codigo'] ?? null) ? (int) $json['codigo'] : null;
        if ($code === 4862) {
            return ['status' => 'unavailable', 'payload' => [], 'message' => 'O saldo ou limite de consultas do provedor foi atingido.'];
        }
        if ($code === 3974) {
            return ['status' => 'unavailable', 'payload' => [], 'message' => 'A credencial do provedor foi rejeitada.'];
        }
        if (in_array($code, [759, 763], true)) {
            return ['status' => 'not_found', 'payload' => []];
        }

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

    private function formatUnits(float $value): string
    {
        $formatted = number_format(max(0, $value), 4, '.', '');

        return rtrim(rtrim($formatted, '0'), '.') ?: '0';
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
