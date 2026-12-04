<?php

namespace WebpayDirecto;

/**
 * Resuelve las credenciales del gateway.
 *
 * Acepta tres formatos:
 *  - valor plano: "597053294927"
 *  - `file:/ruta/credenciales.php`: archivo PHP fuera del webroot que devuelve un array
 *    con las claves `apiKey` (codigo de comercio / Tbk-Api-Key-Id), `apiSecret`
 *    (API key / Tbk-Api-Key-Secret) y `callbackSecret` (firma HMAC del callback).
 *  - `tbk1:...`: valor cifrado con la funcion `decrypt()` de WHMCS.
 */
class Credentials
{
    public const ENCRYPTED_PREFIX = 'tbk1:';
    public const FILE_PREFIX = 'file:';

    public static function reveal(string $value, string $field): string
    {
        $value = trim($value);

        if ($value === '') {
            return '';
        }

        if (strpos($value, self::FILE_PREFIX) === 0) {
            $data = self::readFile(substr($value, strlen(self::FILE_PREFIX)));

            return isset($data[$field]) ? trim((string) $data[$field]) : '';
        }

        if (strpos($value, self::ENCRYPTED_PREFIX) === 0) {
            $cipher = substr($value, strlen(self::ENCRYPTED_PREFIX));

            if ($cipher !== '' && function_exists('decrypt')) {
                try {
                    $plain = decrypt($cipher);

                    if (is_string($plain) && $plain !== '') {
                        return $plain;
                    }
                } catch (\Throwable $exception) {
                    return $value;
                }
            }

            return $value;
        }

        return $value;
    }

    /**
     * @return array<string,mixed>
     */
    private static function readFile(string $path): array
    {
        $path = trim($path);

        if ($path === '' || !is_file($path) || !is_readable($path)) {
            return [];
        }

        $data = require $path;

        return is_array($data) ? $data : [];
    }
}
