<?php

namespace WebpayDirecto;

require_once __DIR__ . '/TransbankClientInterface.php';
require_once __DIR__ . '/Credentials.class.php';

class TransbankApi implements TransbankClientInterface
{
    private string $apiKey;
    private string $apiSecret;
    private string $baseUrl;

    public function __construct(string $apiKey, string $apiSecret, string $baseUrl)
    {
        // Resuelve file:/ruta/credenciales.php y valores cifrados (tbk1:).
        $this->apiKey = Credentials::reveal($apiKey, 'apiKey');
        $this->apiSecret = Credentials::reveal($apiSecret, 'apiSecret');
        $this->baseUrl = rtrim($baseUrl, '/');
    }

    /**
     * @param array<string,mixed> $payload
     *
     * @return array<string,mixed>
     */
    public function createTransaction(array $payload): array
    {
        return $this->request('POST', Config::API_PATH, $payload);
    }

    /**
     * @return array<string,mixed>
     */
    public function commitTransaction(string $token): array
    {
        return $this->request('PUT', Config::API_PATH . '/' . rawurlencode($token));
    }

    /**
     * @return array<string,mixed>
     */
    public function getTransactionStatus(string $token): array
    {
        return $this->request('GET', Config::API_PATH . '/' . rawurlencode($token));
    }

    /**
     * @param array<string,mixed> $gatewayParams
     */
    public static function create(array $gatewayParams, string $baseUrl): TransbankClientInterface
    {
        $factory = $GLOBALS['test_transbank_api_factory'] ?? null;
        if (is_callable($factory)) {
            $instance = $factory($gatewayParams, $baseUrl);
            if (!$instance instanceof TransbankClientInterface) {
                throw new \RuntimeException('Factory must return a TransbankClientInterface instance.');
            }
            return $instance;
        }

        $apiKey = Credentials::reveal((string) ($gatewayParams['apiKey'] ?? ''), 'apiKey');
        $apiSecret = Credentials::reveal((string) ($gatewayParams['apiSecret'] ?? ''), 'apiSecret');

        if ($apiKey === '' || $apiSecret === '') {
            throw new \RuntimeException('Faltan las credenciales de Transbank (API Key y API Secret).');
        }

        return new self($apiKey, $apiSecret, $baseUrl);
    }

    /**
     * @param array<string,mixed>|null $payload
     *
     * @return array<string,mixed>
     */
    private function request(string $method, string $path, ?array $payload = null): array
    {
        $url = $this->baseUrl . $path;
        $ch = curl_init($url);

        $headers = [
            'Tbk-Api-Key-Id: ' . $this->apiKey,
            'Tbk-Api-Key-Secret: ' . $this->apiSecret,
            'Content-Type: application/json',
        ];

        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => 30,
        ];

        if ($payload !== null) {
            $options[CURLOPT_POSTFIELDS] = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        curl_setopt_array($ch, $options);
        $responseBody = curl_exec($ch);

        if ($responseBody === false) {
            $error = curl_error($ch);
            $errno = curl_errno($ch);
            curl_close($ch);
            $this->logApiError('cURL error', [
                'method' => strtoupper($method),
                'url' => $url,
                'payload' => $payload,
                'curl_errno' => $errno,
                'curl_error' => $error,
            ]);
            throw new \Exception('Error cURL Transbank: ' . $error);
        }

        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $decoded = json_decode($responseBody, true);
        if (!is_array($decoded)) {
            $this->logApiError('Invalid API response payload', [
                'method' => strtoupper($method),
                'url' => $url,
                'http_code' => $httpCode,
                'raw_response' => $responseBody,
            ]);
            throw new \Exception('Respuesta inválida de Transbank: ' . $responseBody, $httpCode);
        }

        if ($httpCode < 200 || $httpCode >= 300) {
            $message = $decoded['error_message'] ?? $decoded['message'] ?? 'Error desconocido';
            $this->logApiError('Transbank API HTTP error', [
                'method' => strtoupper($method),
                'url' => $url,
                'http_code' => $httpCode,
                'payload' => $payload,
                'response' => $decoded,
            ]);
            throw new \Exception('Transbank devolvió HTTP ' . $httpCode . ': ' . $message, $httpCode);
        }

        return $decoded;
    }

    /**
     * @param array<string,mixed> $context
     */
    private function logApiError(string $message, array $context): void
    {
        if (function_exists('logTransaction')) {
            logTransaction(Config::GATEWAY_NAME, $context, $message);
        }
    }
}
