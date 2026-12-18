<?php

declare(strict_types=1);

/*
 * isTestMode(): whether the gateway runs on Mollie's test environment, read
 * from the configured key alone — never asked of Mollie, as a shop may ask
 * on every placement. What a test order is, is the shop's.
 */

use Mollie\Api\Fake\MockMollieClient;
use Tnt\Ecommerce\Contracts\TestModeInterface;

it('can say whether it runs in test mode', function (): void {
    expect(makeGateway(new MockMollieClient([])))->toBeInstanceOf(
        TestModeInterface::class
    );
});

it('runs in test mode on a test key', function (): void {
    $gateway = makeGateway(new MockMollieClient([]), [
        'api_key' => 'test_' . str_repeat('x', 30),
    ]);

    expect($gateway->isTestMode())->toBeTrue();
});

it('runs live on a live key', function (): void {
    $gateway = makeGateway(new MockMollieClient([]), [
        'api_key' => 'live_' . str_repeat('x', 30),
    ]);

    expect($gateway->isTestMode())->toBeFalse();
});

it('is not in test mode without a key', function (mixed $key): void {
    // A cash order still settles without one: real money, so not a test.
    $gateway = makeGateway(new MockMollieClient([]), ['api_key' => $key]);

    expect($gateway->isTestMode())->toBeFalse();
})->with([
    'unset' => [null],
    'empty' => [''],
    'not a string' => [['test_' . str_repeat('x', 30)]],
]);

it('asks Mollie nothing to know its mode', function (): void {
    $client = new MockMollieClient([]);

    makeGateway($client)->isTestMode();

    $client->assertSentCount(0);
});
