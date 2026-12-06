<?php

require __DIR__.'/../app/Services/NativeStoreState.php';

use App\Services\NativeStoreState as State;

$now = new DateTimeImmutable('2026-12-06T12:00:00Z');
$future = '2026-12-07T12:00:00.123456789Z';
$past = '2026-12-05T12:00:00Z';
$ms = ($now->getTimestamp() + 86400) * 1000;
$count = 0;
$check = function (bool $condition, string $label) use (&$count): void {
    if (! $condition) {
        fwrite(STDERR, "FAIL: $label\n");
        exit(1);
    }
    $count++;
};
$reject = function (callable $fn, string $label) use ($check): void {
    try {
        $fn();
    } catch (UnexpectedValueException) {
        $check(true, $label);
        return;
    }
    $check(false, $label);
};
$check(State::google('SUBSCRIPTION_STATE_ACTIVE', $future, false, $now)['status'] === 'active', 'Google active nanoseconds');
$check(State::google('SUBSCRIPTION_STATE_CANCELED', $future, false, $now)['status'] === 'cancelled', 'Google cancellation preserves term');
$check(State::google('SUBSCRIPTION_STATE_IN_GRACE_PERIOD', $future, false, $now)['paid_until'] > $now, 'Google grace');
$check(State::google('SUBSCRIPTION_STATE_ACTIVE', $past, false, $now)['paid_until'] === null, 'Google expired date');
$check(State::google('SUBSCRIPTION_STATE_ACTIVE', $future, true, $now)['status'] === 'expired', 'Google replacement');
$check(State::google('SUBSCRIPTION_STATE_PENDING', null, false, $now) === ['status' => 'pending', 'paid_until' => null], 'Google pending without expiry');
$check(State::google('SUBSCRIPTION_STATE_PENDING_PURCHASE_CANCELED', null, false, $now)['status'] === 'expired', 'Google cancelled pending');
$check(State::google('SUBSCRIPTION_STATE_ON_HOLD', null, false, $now)['paid_until'] === null, 'Google hold');
$reject(fn () => State::google('UNKNOWN', $future, false, $now), 'Google unknown must not revoke');
$reject(fn () => State::google('SUBSCRIPTION_STATE_ACTIVE', null, false, $now), 'Google missing expiry');
$reject(fn () => State::google('SUBSCRIPTION_STATE_ACTIVE', '2026-02-31T12:00:00Z', false, $now), 'Google malformed date');
$check(State::apple(1, 1, $ms, null, false, $now)['status'] === 'active', 'Apple active');
$check(State::apple(1, 0, $ms, null, false, $now)['status'] === 'cancelled', 'Apple cancellation preserves term');
$check(State::apple(4, 1, $ms - 172800000, $ms, false, $now)['paid_until'] > $now, 'Apple grace signed');
$check(State::apple(5, 1, $ms, null, false, $now)['paid_until'] === null, 'Apple revoked');
$check(State::apple(1, 1, $ms, null, true, $now)['status'] === 'expired', 'Apple revocation date');
$reject(fn () => State::apple(0, 1, $ms, null, false, $now), 'Apple unknown');
$reject(fn () => State::apple(4, 1, $ms, null, false, $now), 'Apple missing grace');
$reject(fn () => State::apple(1, null, $ms, null, false, $now), 'Apple missing renewal');
echo "$count casos de estado nativo aprovados.\n";
