<?php

declare(strict_types=1);

use WebpayDirecto\TransbankApi;
use WebpayDirecto\TransbankClientInterface;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../modules/gateways/webpaydirecto/lib/Config.class.php';
require_once __DIR__ . '/../../modules/gateways/webpaydirecto/lib/Credentials.class.php';
require_once __DIR__ . '/../../modules/gateways/webpaydirecto/lib/TransbankClientInterface.php';
require_once __DIR__ . '/../../modules/gateways/webpaydirecto/lib/TransbankApi.class.php';

final class TransbankApiCredentialsTest extends TestCase
{
    private string $tempFile = '';

    protected function setUp(): void
    {
        $GLOBALS['test_transbank_api_factory'] = null;

        $this->tempFile = (string) tempnam(sys_get_temp_dir(), 'tbk_api_creds_');
        file_put_contents(
            $this->tempFile,
            "<?php\nreturn ['apiKey' => '597053294927', 'apiSecret' => 'llave-secreta-123'];\n"
        );
    }

    protected function tearDown(): void
    {
        $GLOBALS['test_transbank_api_factory'] = null;

        if ($this->tempFile !== '' && is_file($this->tempFile)) {
            unlink($this->tempFile);
        }
    }

    public function testCreateReadsCredentialsFromFile(): void
    {
        $api = TransbankApi::create([
            'apiKey' => 'file:' . $this->tempFile,
            'apiSecret' => 'file:' . $this->tempFile,
        ], 'https://webpay3g.transbank.cl');

        self::assertInstanceOf(TransbankClientInterface::class, $api);
    }

    public function testCreateAcceptsPlainValues(): void
    {
        $api = TransbankApi::create([
            'apiKey' => '597053294927',
            'apiSecret' => 'llave-secreta-123',
        ], 'https://webpay3g.transbank.cl');

        self::assertInstanceOf(TransbankClientInterface::class, $api);
    }

    public function testCreateFailsWhenFileIsMissing(): void
    {
        $this->expectException(RuntimeException::class);

        TransbankApi::create([
            'apiKey' => 'file:/no/existe/credenciales.php',
            'apiSecret' => 'file:/no/existe/credenciales.php',
        ], 'https://webpay3g.transbank.cl');
    }

    public function testCreateFailsWhenCredentialsAreEmpty(): void
    {
        $this->expectException(RuntimeException::class);

        TransbankApi::create(['apiKey' => '', 'apiSecret' => ''], 'https://webpay3g.transbank.cl');
    }

    public function testCreateUsesTestFactoryWhenPresent(): void
    {
        $fake = new class implements TransbankClientInterface {
            public function createTransaction(array $payload): array
            {
                return [];
            }

            public function getTransactionStatus(string $token): array
            {
                return [];
            }

            public function commitTransaction(string $token): array
            {
                return [];
            }
        };

        $GLOBALS['test_transbank_api_factory'] = static function () use ($fake) {
            return $fake;
        };

        $api = TransbankApi::create(['apiKey' => '', 'apiSecret' => ''], 'https://webpay3g.transbank.cl');

        self::assertSame($fake, $api);
    }
}
