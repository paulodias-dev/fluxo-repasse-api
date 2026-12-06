<?php

namespace App\Services;

use DateTimeImmutable;
use UnexpectedValueException;

/**
 * Interpret only known, explicit provider states. Malformed responses must
 * fail reconciliation, never silently expire an existing paid contract.
 */
final class NativeStoreState
{
    private const GOOGLE_PAID = [
        'SUBSCRIPTION_STATE_ACTIVE',
        'SUBSCRIPTION_STATE_CANCELED',
        'SUBSCRIPTION_STATE_IN_GRACE_PERIOD',
    ];

    private const GOOGLE_OTHER = [
        'SUBSCRIPTION_STATE_PENDING' => 'pending',
        'SUBSCRIPTION_STATE_PENDING_PURCHASE_CANCELED' => 'expired',
        'SUBSCRIPTION_STATE_EXPIRED' => 'expired',
        'SUBSCRIPTION_STATE_ON_HOLD' => 'paused',
        'SUBSCRIPTION_STATE_PAUSED' => 'paused',
    ];

    public static function google(mixed $state, mixed $expiry, bool $replaced, DateTimeImmutable $now): array
    {
        if (! is_string($state) || (! in_array($state, self::GOOGLE_PAID, true) && ! array_key_exists($state, self::GOOGLE_OTHER))) {
            throw new UnexpectedValueException('Estado Google desconhecido.');
        }

        if (array_key_exists($state, self::GOOGLE_OTHER)) {
            return ['status' => self::GOOGLE_OTHER[$state], 'paid_until' => null];
        }

        if (! is_string($expiry) || ! preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,9})?(?:Z|[+-]\d{2}:\d{2})$/D', $expiry)) {
            throw new UnexpectedValueException('Vigência Google inválida.');
        }
        // PHP uses microseconds, whereas the provider can return nanoseconds.
        $expiry = preg_replace('/(\.\d{6})\d{1,3}(?=Z|[+-])/', '$1', $expiry);
        $until = new DateTimeImmutable($expiry);
        $errors = DateTimeImmutable::getLastErrors();
        if ($errors !== false && ($errors['warning_count'] || $errors['error_count'])) {
            throw new UnexpectedValueException('Data Google inválida.');
        }
        if ($replaced || $until <= $now) {
            return ['status' => 'expired', 'paid_until' => null];
        }

        return [
            'status' => $state === 'SUBSCRIPTION_STATE_CANCELED' ? 'cancelled' : 'active',
            'paid_until' => $until,
        ];
    }

    public static function apple(mixed $status, mixed $autoRenew, mixed $expiryMs, mixed $graceMs, bool $revoked, DateTimeImmutable $now): array
    {
        if (! is_int($status) || ! in_array($status, [1, 2, 3, 4, 5], true)
            || ! is_int($autoRenew) || ! in_array($autoRenew, [0, 1], true)
            || ! is_int($expiryMs) || $expiryMs <= 0) {
            throw new UnexpectedValueException('Estado ou vigência Apple inválidos.');
        }
        if ($status === 4 && (! is_int($graceMs) || $graceMs <= 0)) {
            throw new UnexpectedValueException('Período de graça Apple não confirmado.');
        }
        if ($revoked || ! in_array($status, [1, 4], true)) {
            return ['status' => ! $revoked && $status === 3 ? 'paused' : 'expired', 'paid_until' => null];
        }
        $millis = $status === 4 ? $graceMs : $expiryMs;
        $seconds = intdiv($millis, 1000);
        $until = DateTimeImmutable::createFromFormat('U.u', sprintf('%d.%06d', $seconds, ($millis % 1000) * 1000));
        if ($until === false) {
            throw new UnexpectedValueException('Data Apple inválida.');
        }
        if ($until <= $now) {
            return ['status' => 'expired', 'paid_until' => null];
        }

        return ['status' => $autoRenew === 0 ? 'cancelled' : 'active', 'paid_until' => $until];
    }
}
