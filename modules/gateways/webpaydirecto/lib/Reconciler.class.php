<?php

namespace WebpayDirecto;

use WHMCS\Database\Capsule;

require_once __DIR__ . '/Config.class.php';
require_once __DIR__ . '/TransactionStore.class.php';
require_once __DIR__ . '/TransbankApi.class.php';
require_once __DIR__ . '/PaymentProcessor.class.php';

/**
 * Recovers payments whose return from Webpay was lost, using the status query.
 * It never commits a transaction: only an already AUTHORIZED one is recorded.
 */
class Reconciler
{
    /** Transbank answers status queries for 7 days after creation. */
    private const MAX_AGE_SECONDS = 604800;
    /** Leaves the customer time to finish paying and come back. */
    private const MIN_AGE_SECONDS = 900;
    private const RECHECK_SECONDS = 3600;
    /** Each query can block for 30 seconds, so a cron run only makes a few. */
    private const MAX_PER_RUN = 5;
    /** No final answer yet, or authorized and still not recorded. */
    private const OPEN_STATUSES = ['CREATED', 'RECEIVED', 'INITIALIZED', 'AUTHORIZED'];

    /**
     * @param int|null $invoiceId Checks only this invoice, right away.
     *
     * @return array<int,array{invoiceId:int,outcome:string,status:string}>
     */
    public static function run(?int $now = null, ?int $invoiceId = null): array
    {
        TransactionStore::ensureTable();
        $now = $now ?? time();

        $query = Capsule::table(TransactionStore::TABLE)
            ->where('payment_recorded', false)
            ->where('created_at', '>=', date('Y-m-d H:i:s', $now - self::MAX_AGE_SECONDS))
            ->whereIn('status', self::OPEN_STATUSES);

        if ($invoiceId !== null) {
            $query->where('invoice_id', $invoiceId);
        } else {
            $query->where('created_at', '<=', date('Y-m-d H:i:s', $now - self::MIN_AGE_SECONDS));
        }

        $results = [];
        // Least recently checked first, so the per-run limit starves nobody.
        foreach ($query->orderBy('updated_at')->get() as $row) {
            $checkedBefore = $row->updated_at !== $row->created_at;
            if ($invoiceId === null && $checkedBefore && strtotime((string) $row->updated_at) > $now - self::RECHECK_SECONDS) {
                continue;
            }
            if ($invoiceId === null && count($results) >= self::MAX_PER_RUN) {
                break;
            }

            try {
                $results[] = self::check($row, $now);
            } catch (\Throwable $e) {
                self::touch((string) $row->token_ws, $now);
                PaymentProcessor::logStructured('error', 'reconcile_error', [
                    'invoiceId' => (int) $row->invoice_id,
                    'error' => $e->getMessage(),
                ]);
                $results[] = ['invoiceId' => (int) $row->invoice_id, 'outcome' => 'error', 'status' => ''];
            }
        }

        return $results;
    }

    /**
     * @param object $row
     *
     * @return array{invoiceId:int,outcome:string,status:string}
     */
    private static function check($row, int $now): array
    {
        $gatewayParams = getGatewayVariables(Config::GATEWAY_NAME);
        if (empty($gatewayParams['type'])) {
            throw new \Exception('Gateway no configurado en WHMCS.');
        }

        $environment = $gatewayParams['environment'] ?? 'TEST';
        $api = TransbankApi::create($gatewayParams, Config::ENDPOINTS[$environment] ?? Config::ENDPOINTS['TEST']);

        $token = (string) $row->token_ws;
        $invoiceId = (int) $row->invoice_id;
        $response = $api->getTransactionStatus($token);
        $status = (string) ($response['status'] ?? '');
        $result = ['invoiceId' => $invoiceId, 'status' => $status];

        if ($status === 'INITIALIZED' || $status === '') {
            self::touch($token, $now);
            return $result + ['outcome' => 'pending'];
        }

        if ($status !== Config::STATUS_AUTHORIZED || (int) ($response['response_code'] ?? -1) !== 0) {
            self::touch($token, $now, $status);
            return $result + ['outcome' => 'rejected'];
        }

        // Already in WHMCS (for instance entered by hand): just stop asking.
        if (!PaymentProcessor::isTransactionIdUsed($token)) {
            $matches = (string) ($response['buy_order'] ?? '') === (string) $row->buy_order
                && abs((float) ($response['amount'] ?? 0) - (float) $row->amount) < 0.01;
            // Never call checkCbInvoiceID() on an unknown invoice: it ends the whole cron run.
            $unpaid = Capsule::table('tblinvoices')->where('id', $invoiceId)->where('status', 'Unpaid')->exists();

            if (!$matches || !$unpaid) {
                self::touch($token, $now);
                logTransaction(Config::GATEWAY_NAME, $response, 'Pago autorizado sin registrar: revisar a mano');
                return $result + ['outcome' => 'needs_review'];
            }

            checkCbInvoiceID($invoiceId, Config::GATEWAY_NAME);
        }

        if (!PaymentProcessor::recordPayment($invoiceId, $token, (float) ($response['amount'] ?? 0), 'reconcile')) {
            self::touch($token, $now);
            return $result + ['outcome' => 'already_recorded'];
        }

        self::touch($token, $now, $status);
        logTransaction(Config::GATEWAY_NAME, $response, 'Pago recuperado por consulta de estado');

        return $result + ['outcome' => 'recorded'];
    }

    private static function touch(string $token, int $now, ?string $status = null): void
    {
        $data = ['updated_at' => date('Y-m-d H:i:s', $now)];
        if ($status !== null) {
            $data['status'] = $status;
        }
        Capsule::table(TransactionStore::TABLE)->where('token_ws', $token)->update($data);
    }
}
