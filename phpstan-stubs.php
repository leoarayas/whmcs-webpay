<?php

declare(strict_types=1);

namespace WHMCS\Database {
    class SchemaStub
    {
        public function hasTable(string $name): bool { return true; }
        public function hasColumn(string $table, string $column): bool { return true; }
        public function create(string $table, callable $callback): void {}
        public function table(string $table, callable $callback): void {}
    }

    class QueryStub
    {
        public function where(...$args): self { return $this; }
        public function whereIn(string $column, array $values): self { return $this; }
        public function orderBy(string $column, string $direction = 'asc'): self { return $this; }
        public function limit(int $value): self { return $this; }
        public function first() { return null; }
        public function get(array $columns = ['*']): array { return []; }
        public function exists(): bool { return false; }
        public function update(array $data): int { return 0; }
        public function insert(array $data): bool { return true; }
        public function count(): int { return 0; }
        public function delete(): int { return 0; }
    }

    class Capsule
    {
        public static function table(string $name): QueryStub
        {
            return new QueryStub();
        }

        public static function schema(): SchemaStub
        {
            return new SchemaStub();
        }
    }
}

namespace {
    if (!function_exists('logModuleCall')) {
        function logModuleCall(string $module, string $action, array $request, array $response, $ignore = null, $replace = null): void {}
    }
    if (!function_exists('logTransaction')) {
        function logTransaction(string $gateway, array $payload, string $message): void {}
    }
    if (!function_exists('logActivity')) {
        function logActivity(string $message): void {}
    }
    if (!function_exists('checkCbInvoiceID')) {
        function checkCbInvoiceID(int $invoiceId, string $gateway): void {}
    }
    if (!function_exists('addInvoicePayment')) {
        function addInvoicePayment(int $invoiceId, string $transactionId, float $amount, float $fees, string $gateway): void {}
    }
    if (!function_exists('getGatewayVariables')) {
        /** @return array<string,string> */
        function getGatewayVariables(string $gateway): array { return []; }
    }
}


