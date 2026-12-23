<?php

namespace WebpayDirecto;

use WHMCS\Database\Capsule;

class TransactionStore
{
    public const TABLE = 'mod_clevers_webpay_tx';
    public const RATE_LIMIT_TABLE = 'mod_clevers_webpay_rl';

    public static function getOrCreateCorrelationId(string $token): string
    {
        self::ensureTable();

        $existing = Capsule::table(self::TABLE)->where('token_ws', $token)->first();
        if ($existing && !empty($existing->correlation_id)) {
            return (string) $existing->correlation_id;
        }

        $correlationId = self::buildCorrelationId($token);
        $now = date('Y-m-d H:i:s');

        if ($existing) {
            Capsule::table(self::TABLE)->where('id', $existing->id)->update([
                'correlation_id' => $correlationId,
                'updated_at' => $now,
            ]);
            return $correlationId;
        }

        Capsule::table(self::TABLE)->insert([
            'token_ws' => $token,
            'correlation_id' => $correlationId,
            'status' => 'RECEIVED',
            'commit_attempts' => 0,
            'payment_recorded' => false,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $correlationId;
    }

    public static function ensureTable(): void
    {
        self::install();
    }

    public static function install(): void
    {
        if (!Capsule::schema()->hasTable(self::TABLE)) {
            Capsule::schema()->create(self::TABLE, function ($table) {
                $table->increments('id');
                $table->integer('invoice_id')->nullable()->index();
                $table->string('buy_order', 64)->nullable()->index();
                $table->string('token_ws', 128)->unique();
                $table->string('correlation_id', 64)->nullable()->index();
                $table->decimal('amount', 15, 2)->nullable();
                $table->string('currency', 8)->nullable();
                $table->string('status', 40)->nullable();
                $table->integer('response_code')->nullable();
                $table->string('authorization_code', 40)->nullable();
                $table->string('source', 24)->nullable();
                $table->unsignedInteger('commit_attempts')->default(0);
                $table->boolean('payment_recorded')->default(false);
                $table->text('raw_response')->nullable();
                $table->timestamps();
            });
        }

        if (method_exists(Capsule::schema(), 'hasColumn') && !Capsule::schema()->hasColumn(self::TABLE, 'correlation_id')) {
            Capsule::schema()->table(self::TABLE, function ($table) {
                $table->string('correlation_id', 64)->nullable()->index();
            });
        }

        if (!Capsule::schema()->hasTable(self::RATE_LIMIT_TABLE)) {
            Capsule::schema()->create(self::RATE_LIMIT_TABLE, function ($table) {
                $table->increments('id');
                $table->string('token_ws', 128)->index();
                $table->dateTime('attempted_at')->index();
            });
        }
    }

    public static function recordCreate(int $invoiceId, string $buyOrder, string $token, float $amount, string $currency): void
    {
        self::ensureTable();

        $now = date('Y-m-d H:i:s');
        $existing = Capsule::table(self::TABLE)->where('token_ws', $token)->first();

        $data = [
            'invoice_id' => $invoiceId,
            'correlation_id' => self::buildCorrelationId($token),
            'buy_order' => $buyOrder,
            'amount' => $amount,
            'currency' => strtoupper($currency),
            'status' => 'CREATED',
            'commit_attempts' => 0,
            'payment_recorded' => false,
            'updated_at' => $now,
        ];

        if ($existing) {
            Capsule::table(self::TABLE)->where('id', $existing->id)->update($data);
            return;
        }

        $data['token_ws'] = $token;
        $data['source'] = 'create';
        $data['created_at'] = $now;
        Capsule::table(self::TABLE)->insert($data);
    }

    public static function markCommitAttempt(string $token, string $source): void
    {
        self::ensureTable();

        $now = date('Y-m-d H:i:s');
        $existing = Capsule::table(self::TABLE)->where('token_ws', $token)->first();

        if ($existing) {
            Capsule::table(self::TABLE)
                ->where('id', $existing->id)
                ->update([
                    'source' => $source,
                    'commit_attempts' => (int) $existing->commit_attempts + 1,
                    'updated_at' => $now,
                ]);
            return;
        }

        Capsule::table(self::TABLE)->insert([
            'token_ws' => $token,
            'correlation_id' => self::buildCorrelationId($token),
            'source' => $source,
            'commit_attempts' => 1,
            'status' => 'RECEIVED',
            'payment_recorded' => false,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * The payment flow leaves payment_recorded out: the claim and its release own
     * that flag, and writing it here could undo a release.
     *
     * @param array<string,mixed> $payload
     */
    public static function saveCommitResult(string $token, array $payload): void
    {
        self::ensureTable();

        $now = date('Y-m-d H:i:s');
        $existing = Capsule::table(self::TABLE)->where('token_ws', $token)->first();

        $data = [
            'invoice_id' => $payload['invoice_id'] ?? null,
            'correlation_id' => $payload['correlation_id'] ?? null,
            'buy_order' => $payload['buy_order'] ?? null,
            'amount' => $payload['amount'] ?? null,
            'currency' => $payload['currency'] ?? null,
            'status' => $payload['status'] ?? null,
            'response_code' => $payload['response_code'] ?? null,
            'authorization_code' => $payload['authorization_code'] ?? null,
            'raw_response' => $payload['raw_response'] ?? null,
            'source' => $payload['source'] ?? null,
            'updated_at' => $now,
        ];

        if (array_key_exists('payment_recorded', $payload)) {
            $data['payment_recorded'] = !empty($payload['payment_recorded']);
        }

        if ($existing) {
            Capsule::table(self::TABLE)->where('id', $existing->id)->update($data);
            return;
        }

        $data['token_ws'] = $token;
        $data += ['payment_recorded' => false];
        $data['created_at'] = $now;
        Capsule::table(self::TABLE)->insert($data);
    }

    public static function isPaymentRecorded(string $token): bool
    {
        self::ensureTable();
        $row = Capsule::table(self::TABLE)->where('token_ws', $token)->first();
        return $row ? !empty($row->payment_recorded) : false;
    }

    /**
     * Claims the right to record a payment. The check and the write are a single
     * conditional update, so only one of two concurrent callers gets true.
     */
    public static function claimPaymentRecorded(string $token, string $source): bool
    {
        self::ensureTable();

        $now = date('Y-m-d H:i:s');
        $claimed = Capsule::table(self::TABLE)
            ->where('token_ws', $token)
            ->where('payment_recorded', false)
            ->update([
                'payment_recorded' => true,
                'source' => $source,
                'updated_at' => $now,
            ]);
        if ($claimed > 0) {
            return true;
        }

        if (Capsule::table(self::TABLE)->where('token_ws', $token)->exists()) {
            return false;
        }

        Capsule::table(self::TABLE)->insert([
            'token_ws' => $token,
            'correlation_id' => self::buildCorrelationId($token),
            'source' => $source,
            'status' => 'RECEIVED',
            'commit_attempts' => 0,
            'payment_recorded' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        return true;
    }

    public static function releasePaymentClaim(string $token): void
    {
        Capsule::table(self::TABLE)
            ->where('token_ws', $token)
            ->update(['payment_recorded' => false]);
    }

    public static function recordCallbackAttempt(string $tokenWs): void
    {
        self::ensureTable();

        Capsule::table(self::RATE_LIMIT_TABLE)->insert([
            'token_ws' => $tokenWs,
            'attempted_at' => date('Y-m-d H:i:s'),
        ]);
    }

    public static function countCallbackAttempts(string $tokenWs, int $windowSeconds): int
    {
        self::ensureTable();

        $threshold = date('Y-m-d H:i:s', time() - max(1, $windowSeconds));
        return (int) Capsule::table(self::RATE_LIMIT_TABLE)
            ->where('token_ws', $tokenWs)
            ->where('attempted_at', '>=', $threshold)
            ->count();
    }

    public static function isCallbackRateLimited(string $tokenWs, int $maxAttempts, int $windowSeconds): bool
    {
        if ($maxAttempts <= 0) {
            return false;
        }

        return self::countCallbackAttempts($tokenWs, $windowSeconds) >= $maxAttempts;
    }

    private static function buildCorrelationId(string $seed): string
    {
        return 'wpd-' . substr(hash('sha256', $seed), 0, 20);
    }
}
