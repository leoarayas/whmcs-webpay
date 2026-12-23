<?php

namespace WebpayDirecto;

use WHMCS\Database\Capsule;

class PaymentProcessor
{
    /**
     * @return array<string,mixed>
     */
    public static function processCommitToken(string $tokenWs, string $source = 'return'): array
    {
        $correlationId = TransactionStore::getOrCreateCorrelationId($tokenWs);
        TransactionStore::markCommitAttempt($tokenWs, $source);

        $gatewayParams = getGatewayVariables(Config::GATEWAY_NAME);
        if (empty($gatewayParams['type'])) {
            throw new \Exception('Gateway no configurado en WHMCS.');
        }

        $environment = $gatewayParams['environment'] ?? 'TEST';
        $baseUrl = Config::ENDPOINTS[$environment] ?? Config::ENDPOINTS['TEST'];
        $api = self::createApi($gatewayParams, $baseUrl);

        self::logTrace('commit_start', [
            'correlation_id' => $correlationId,
            'token_ws' => $tokenWs,
            'source' => $source,
            'environment' => $environment,
        ]);

        $commitResponse = $api->commitTransaction($tokenWs);
        logModuleCall(Config::GATEWAY_NAME, 'commitTransaction', [
            'token_ws' => $tokenWs,
            'source' => $source,
            'correlation_id' => $correlationId,
            'environment' => $environment,
        ], $commitResponse, null, null);

        $sessionId = (string) ($commitResponse['session_id'] ?? '');
        $buyOrder = (string) ($commitResponse['buy_order'] ?? '');

        $invoiceId = self::resolveInvoiceId($sessionId, $buyOrder);
        if ($invoiceId <= 0) {
            throw new \Exception('No se pudo resolver invoiceId desde session_id/buy_order.');
        }

        checkCbInvoiceID($invoiceId, Config::GATEWAY_NAME);

        $status = (string) ($commitResponse['status'] ?? '');
        $responseCode = (int) ($commitResponse['response_code'] ?? -1);
        $authorized = ($status === Config::STATUS_AUTHORIZED && $responseCode === 0);

        $paymentRecorded = false;
        if ($authorized) {
            $amount = (float) ($commitResponse['amount'] ?? 0);
            $transactionId = $tokenWs;
            $transactionAlreadyUsed = self::isTransactionIdUsed($transactionId);
            $alreadyRecordedInStore = TransactionStore::isPaymentRecorded($tokenWs);

            if (!$transactionAlreadyUsed && !$alreadyRecordedInStore) {
                if (self::recordPayment($invoiceId, $transactionId, $amount, $source)) {
                    $paymentRecorded = true;
                    logTransaction(Config::GATEWAY_NAME, $commitResponse, 'Pago autorizado y registrado');
                } else {
                    $paymentRecorded = true;
                    logTransaction(Config::GATEWAY_NAME, array_merge($commitResponse, [
                        'duplicate_rejected' => true,
                        'duplicate_reason' => 'payment_already_recorded',
                    ]), 'Transacción duplicada rechazada');
                }
            } else {
                $paymentRecorded = true;
                logTransaction(Config::GATEWAY_NAME, array_merge($commitResponse, [
                    'duplicate_rejected' => true,
                    'duplicate_reason' => $transactionAlreadyUsed ? 'transaction_id_already_used' : 'payment_already_recorded',
                ]), 'Transacción duplicada rechazada');
            }
        } else {
            logTransaction(Config::GATEWAY_NAME, $commitResponse, 'Transacción rechazada o abortada');
        }

        self::logTrace('commit_result', [
            'correlation_id' => $correlationId,
            'invoiceId' => $invoiceId,
            'token_ws' => $tokenWs,
            'commit_status' => $status,
            'response_code' => $responseCode,
            'authorized' => $authorized,
            'payment_recorded' => $paymentRecorded,
            'environment' => $environment,
            'source' => $source,
        ]);

        TransactionStore::saveCommitResult($tokenWs, [
            'invoice_id' => $invoiceId,
            'correlation_id' => $correlationId,
            'buy_order' => $buyOrder,
            'amount' => (float) ($commitResponse['amount'] ?? 0),
            'currency' => (string) ($commitResponse['currency'] ?? ''),
            'status' => $status,
            'response_code' => $responseCode,
            'authorization_code' => (string) ($commitResponse['authorization_code'] ?? ''),
            'payment_recorded' => $paymentRecorded,
            'raw_response' => json_encode($commitResponse, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'source' => $source,
        ]);

        return [
            'invoiceId' => $invoiceId,
            'authorized' => $authorized,
            'paymentRecorded' => $paymentRecorded,
            'response' => $commitResponse,
            'correlationId' => $correlationId,
        ];
    }

    /**
     * Records a payment at most once. Every path that records one goes through here.
     *
     * @return bool False when it is already recorded, by the module or in WHMCS.
     */
    public static function recordPayment(int $invoiceId, string $token, float $amount, string $source): bool
    {
        if (self::isTransactionIdUsed($token)) {
            TransactionStore::claimPaymentRecorded($token, $source);
            return false;
        }

        if (!TransactionStore::claimPaymentRecorded($token, $source)) {
            return false;
        }

        try {
            addInvoicePayment($invoiceId, $token, $amount, 0, Config::GATEWAY_NAME);
        } catch (\Throwable $e) {
            // Give the claim back so a later run can retry, unless WHMCS did write it.
            if (!self::isTransactionIdUsed($token)) {
                TransactionStore::releasePaymentClaim($token);
            }
            throw $e;
        }

        return true;
    }

    public static function verifyCallbackSignature(string $secret, string $tokenWs, ?int $invoiceId, string $provided): bool
    {
        if ($secret === '') {
            return false;
        }

        $base = $tokenWs;
        if (!empty($invoiceId)) {
            $base .= '|' . $invoiceId;
        }

        $expected = hash_hmac('sha256', $base, $secret);
        return hash_equals($expected, trim($provided));
    }

    public static function verifyTimedCallbackSignature(
        string $secret,
        string $tokenWs,
        ?int $invoiceId,
        string $timestamp,
        string $provided,
        int $windowSeconds = 300,
        ?int $now = null
    ): bool {
        if ($secret === '' || trim($provided) === '' || !preg_match('/^\d+$/', $timestamp)) {
            return false;
        }

        $timestampInt = (int) $timestamp;
        if ($timestampInt <= 0) {
            return false;
        }

        $windowSeconds = max(1, $windowSeconds);
        $now = $now ?? time();
        if (abs($now - $timestampInt) > $windowSeconds) {
            return false;
        }

        $base = $tokenWs;
        if (!empty($invoiceId)) {
            $base .= '|' . $invoiceId;
        }
        $base .= '|' . $timestampInt;

        $expected = hash_hmac('sha256', $base, $secret);
        return hash_equals($expected, trim($provided));
    }

    private static function resolveInvoiceId(string $sessionId, string $buyOrder): int
    {
        $invoiceId = (int) preg_replace('/\D+/', '', $sessionId);
        if ($invoiceId > 0) {
            return $invoiceId;
        }

        return (int) preg_replace('/\D+/', '', $buyOrder);
    }

    public static function isTransactionIdUsed(string $transactionId): bool
    {
        return Capsule::table('tblaccounts')
            ->where('transid', $transactionId)
            ->exists();
    }

    /**
     * @param array<string,mixed> $gatewayParams
     */
    private static function createApi(array $gatewayParams, string $baseUrl): TransbankClientInterface
    {
        return TransbankApi::create($gatewayParams, $baseUrl);
    }

    /**
     * @param array<string,mixed> $context
     */
    private static function logTrace(string $event, array $context): void
    {
        self::logStructured('info', $event, $context);
    }

    /**
     * @param array<string,mixed> $context
     */
    public static function logStructured(string $severity, string $event, array $context): void
    {
        $severity = strtolower($severity);
        if (!in_array($severity, ['debug', 'info', 'warn', 'error'], true)) {
            $severity = 'info';
        }

        $payload = [
            'gateway' => Config::GATEWAY_NAME,
            'severity' => $severity,
            'event' => $event,
            'context' => $context,
            'ts' => date('c'),
        ];

        $line = Config::GATEWAY_NAME . ': [' . strtoupper($severity) . '] ' . $event . ' ' . json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if (function_exists('logActivity')) {
            logActivity($line);
        }

        if ($severity === 'error' || $severity === 'warn') {
            if (function_exists('logTransaction')) {
                logTransaction(Config::GATEWAY_NAME, $payload, '[' . strtoupper($severity) . '] ' . $event);
            }
        }
    }
}
