<?php

namespace WebpayDirecto;

interface TransbankClientInterface
{
    /**
     * @param array<string,mixed> $payload
     *
     * @return array<string,mixed>
     */
    public function createTransaction(array $payload): array;

    /**
     * @return array<string,mixed>
     */
    public function commitTransaction(string $token): array;

    /**
     * @return array<string,mixed>
     */
    public function getTransactionStatus(string $token): array;
}
