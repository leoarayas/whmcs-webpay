<?php

declare(strict_types=1);

use WebpayDirecto\Credentials;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../modules/gateways/webpaydirecto/lib/Credentials.class.php';

final class CredentialsTest extends TestCase
{
    private string $tempFile = '';

    protected function setUp(): void
    {
        $this->tempFile = (string) tempnam(sys_get_temp_dir(), 'tbk_creds_');
        file_put_contents(
            $this->tempFile,
            "<?php\nreturn ['apiKey' => '597053294927', 'apiSecret' => 'llave-secreta-123'];\n"
        );
    }

    protected function tearDown(): void
    {
        if ($this->tempFile !== '' && is_file($this->tempFile)) {
            unlink($this->tempFile);
        }
    }

    public function testKeepsPlainValue(): void
    {
        self::assertSame('597053294927', Credentials::reveal('597053294927', 'apiKey'));
    }

    public function testTrimsPlainValue(): void
    {
        self::assertSame('abc', Credentials::reveal('  abc  ', 'apiKey'));
    }

    public function testReadsFromFile(): void
    {
        self::assertSame('597053294927', Credentials::reveal('file:' . $this->tempFile, 'apiKey'));
        self::assertSame('llave-secreta-123', Credentials::reveal('file:' . $this->tempFile, 'apiSecret'));
    }

    public function testReturnsEmptyWhenFileMissing(): void
    {
        self::assertSame('', Credentials::reveal('file:/no/existe/credenciales.php', 'apiKey'));
    }

    public function testReturnsEmptyWhenFieldMissing(): void
    {
        self::assertSame('', Credentials::reveal('file:' . $this->tempFile, 'campoInexistente'));
    }

    public function testReturnsEmptyForEmptyValue(): void
    {
        self::assertSame('', Credentials::reveal('', 'apiKey'));
    }

    public function testDecryptsWhmcsEncryptedValue(): void
    {
        // El stub de `decrypt()` de las pruebas espera el prefijo `enc:`.
        $encrypted = 'tbk1:enc:' . base64_encode('valor-plano');

        self::assertSame('valor-plano', Credentials::reveal($encrypted, 'apiKey'));
    }

    public function testKeepsUndecryptableEncryptedValue(): void
    {
        self::assertSame('tbk1:no-cifrado', Credentials::reveal('tbk1:no-cifrado', 'apiKey'));
    }
}
