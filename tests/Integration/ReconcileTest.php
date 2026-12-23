<?php

declare(strict_types=1);

namespace {

use TestSupport\FakeCapsule;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../../modules/gateways/webpaydirecto/lib/Reconciler.class.php';

final class ReconcileTest extends \PHPUnit\Framework\TestCase
{
    private const NOW = 1798000000;

    protected function setUp(): void
    {
        FakeCapsule::reset();
        $GLOBALS['test_invoice_payments'] = [];
        $GLOBALS['test_status_calls'] = [];
        $GLOBALS['test_status_response'] = [];
        $GLOBALS['test_payment_failure'] = false;
        FakeCapsule::table('tblinvoices')->insert(['id' => 100, 'status' => 'Unpaid']);

        $GLOBALS['test_transbank_api_factory'] = static function (): WebpayDirecto\TransbankClientInterface {
            return new class implements WebpayDirecto\TransbankClientInterface {
                public function createTransaction(array $payload): array
                {
                    throw new \LogicException('not used');
                }

                public function commitTransaction(string $token): array
                {
                    throw new \LogicException('reconciliation must never commit');
                }

                public function getTransactionStatus(string $token): array
                {
                    $GLOBALS['test_status_calls'][] = $token;

                    return $GLOBALS['test_status_response'] + [
                        'status' => 'AUTHORIZED',
                        'response_code' => 0,
                        'amount' => 16535,
                        'session_id' => 'INV-100',
                        'buy_order' => 'INV100-ORDER',
                    ];
                }
            };
        };
    }

    public function testRecordsAuthorizedPaymentOnlyOnce(): void
    {
        $this->pending('tok', 3600);

        $first = WebpayDirecto\Reconciler::run(self::NOW);
        $second = WebpayDirecto\Reconciler::run(self::NOW + 7200);

        self::assertSame('recorded', $first[0]['outcome']);
        self::assertSame([], $second);
        self::assertCount(1, $GLOBALS['test_invoice_payments']);
        self::assertSame('tok', $GLOBALS['test_invoice_payments'][0]['transactionId']);
    }

    public function testOnlyOneOfTwoConcurrentClaimsWins(): void
    {
        $this->pending('tok', 3600);
        $other = null;
        FakeCapsule::$beforeUpdate = static function () use (&$other): void {
            $other = WebpayDirecto\TransactionStore::claimPaymentRecorded('tok', 'return');
        };

        $mine = WebpayDirecto\TransactionStore::claimPaymentRecorded('tok', 'reconcile');

        self::assertTrue($other);
        self::assertFalse($mine);
    }

    public function testFailedPaymentWriteIsRetriedLater(): void
    {
        $this->pending('tok', 3600);
        $GLOBALS['test_payment_failure'] = true;
        self::assertSame('error', WebpayDirecto\Reconciler::run(self::NOW)[0]['outcome']);

        $GLOBALS['test_payment_failure'] = false;
        self::assertSame('recorded', WebpayDirecto\Reconciler::run(self::NOW + 7200)[0]['outcome']);
        self::assertCount(1, $GLOBALS['test_invoice_payments']);
    }

    public function testReturnDuringAFailingWriteKeepsThePaymentRecoverable(): void
    {
        $this->pending('tok', 3600);
        $GLOBALS['test_transbank_api_factory'] = static function (): WebpayDirecto\TransbankClientInterface {
            return new class implements WebpayDirecto\TransbankClientInterface {
                public function createTransaction(array $payload): array
                {
                    throw new \LogicException('not used');
                }

                public function commitTransaction(string $token): array
                {
                    return $this->getTransactionStatus($token);
                }

                public function getTransactionStatus(string $token): array
                {
                    return [
                        'status' => 'AUTHORIZED',
                        'response_code' => 0,
                        'amount' => 16535,
                        'session_id' => 'INV-100',
                        'buy_order' => 'INV100-ORDER',
                    ];
                }
            };
        };

        // The cron holds the claim while the customer returns, then its write fails.
        WebpayDirecto\TransactionStore::claimPaymentRecorded('tok', 'reconcile');
        WebpayDirecto\PaymentProcessor::processCommitToken('tok');
        WebpayDirecto\TransactionStore::releasePaymentClaim('tok');

        self::assertSame('recorded', WebpayDirecto\Reconciler::run(time(), 100)[0]['outcome']);
        self::assertCount(1, $GLOBALS['test_invoice_payments']);
    }

    public function testDoesNotDuplicateAPaymentAlreadyInWhmcs(): void
    {
        $this->pending('tok', 3600);
        FakeCapsule::table('tblaccounts')->insert(['transid' => 'tok']);

        self::assertSame('already_recorded', WebpayDirecto\Reconciler::run(self::NOW)[0]['outcome']);
        self::assertSame([], WebpayDirecto\Reconciler::run(self::NOW + 7200));
        self::assertCount(0, $GLOBALS['test_invoice_payments']);
    }

    public function testCronRunChecksOnlyAFewAndReachesTheRestNextTime(): void
    {
        $GLOBALS['test_status_response'] = ['status' => 'INITIALIZED'];
        for ($i = 1; $i <= 7; $i++) {
            $this->pending('tok' . $i, 3600);
        }

        self::assertCount(5, WebpayDirecto\Reconciler::run(self::NOW));
        self::assertCount(2, WebpayDirecto\Reconciler::run(self::NOW + 60));
        self::assertCount(7, array_unique($GLOBALS['test_status_calls']));
    }

    public function testUnconfirmedTransactionIsLeftPendingAndThrottled(): void
    {
        $this->pending('tok', 3600);
        $GLOBALS['test_status_response'] = ['status' => 'INITIALIZED'];

        self::assertSame('pending', WebpayDirecto\Reconciler::run(self::NOW)[0]['outcome']);
        self::assertSame([], WebpayDirecto\Reconciler::run(self::NOW + 60));
        self::assertCount(1, WebpayDirecto\Reconciler::run(self::NOW + 7200));
        self::assertCount(0, $GLOBALS['test_invoice_payments']);
    }

    public function testRejectedTransactionIsNotAskedAgain(): void
    {
        $this->pending('tok', 3600);
        $GLOBALS['test_status_response'] = ['status' => 'FAILED', 'response_code' => -1];

        self::assertSame('rejected', WebpayDirecto\Reconciler::run(self::NOW)[0]['outcome']);
        self::assertSame([], WebpayDirecto\Reconciler::run(self::NOW + 7200));
        self::assertCount(0, $GLOBALS['test_invoice_payments']);
    }

    public function testSkipsTransactionsTooRecentOrTooOld(): void
    {
        $this->pending('recent', 60);
        $this->pending('old', 8 * 86400);

        self::assertSame([], WebpayDirecto\Reconciler::run(self::NOW));
        self::assertSame([], $GLOBALS['test_status_calls']);
    }

    public function testDoesNotRecordWhenInvoiceIsNoLongerUnpaid(): void
    {
        FakeCapsule::table('tblinvoices')->where('id', 100)->update(['status' => 'Paid']);
        $this->pending('tok', 3600);

        self::assertSame('needs_review', WebpayDirecto\Reconciler::run(self::NOW)[0]['outcome']);
        self::assertCount(0, $GLOBALS['test_invoice_payments']);
    }

    public function testDoesNotRecordWhenResponseDoesNotMatchStoredTransaction(): void
    {
        $this->pending('tok', 3600);
        $GLOBALS['test_status_response'] = ['amount' => 1];

        self::assertSame('needs_review', WebpayDirecto\Reconciler::run(self::NOW)[0]['outcome']);
        self::assertCount(0, $GLOBALS['test_invoice_payments']);
    }

    public function testManualCheckOfOneInvoiceIgnoresAgeAndThrottle(): void
    {
        $this->pending('tok', 60);

        self::assertSame('recorded', WebpayDirecto\Reconciler::run(self::NOW, 100)[0]['outcome']);
    }

    public function testApiErrorDoesNotStopTheRun(): void
    {
        $this->pending('tok', 3600);
        $GLOBALS['test_transbank_api_factory'] = static function (): WebpayDirecto\TransbankClientInterface {
            throw new \RuntimeException('boom');
        };

        self::assertSame('error', WebpayDirecto\Reconciler::run(self::NOW)[0]['outcome']);
    }

    private function pending(string $token, int $ageSeconds): void
    {
        $date = date('Y-m-d H:i:s', self::NOW - $ageSeconds);
        FakeCapsule::table(WebpayDirecto\TransactionStore::TABLE)->insert([
            'token_ws' => $token,
            'invoice_id' => 100,
            'buy_order' => 'INV100-ORDER',
            'amount' => 16535.0,
            'status' => 'CREATED',
            'commit_attempts' => 0,
            'payment_recorded' => false,
            'created_at' => $date,
            'updated_at' => $date,
        ]);
    }
}
}
