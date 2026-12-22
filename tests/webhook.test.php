<?php

declare(strict_types=1);

use Leaf\Billing\Paystack;

const SECRET_KEY = 'paystack-secret-key-for-tests';
const SIGNING_SECRET = 'whsec_signing-secret-for-tests';
const PAYLOAD = '{"event":"charge.success","data":{"id":1,"amount":1050,"reference":"ref_1"}}';
const NOW = 1760270400;

function legacySignature(string $payload, string $key): string
{
    return hash_hmac('sha512', $payload, $key);
}

function signedHeader(string $payload, string $secret, int $time, string $keyId = 'whk_test'): string
{
    $signature = hash_hmac('sha512', $time . '.' . $payload, $secret);

    return "t=$time,v1=$keyId:$signature";
}

describe('the older x-paystack-signature header', function () {
    test('a signature made with the secret key is accepted', function () {
        $headers = ['x-paystack-signature' => legacySignature(PAYLOAD, SECRET_KEY)];

        expect(Paystack::verifyWebhook(PAYLOAD, $headers, ['secrets.secretKey' => SECRET_KEY]))->toBeTrue();
    });

    test('the secret key is also read from secrets.apiKey', function () {
        $headers = ['x-paystack-signature' => legacySignature(PAYLOAD, SECRET_KEY)];

        expect(Paystack::verifyWebhook(PAYLOAD, $headers, ['secrets.apiKey' => SECRET_KEY]))->toBeTrue();
    });

    test('a secret key kept in secrets.webhook still works', function () {
        $headers = ['x-paystack-signature' => legacySignature(PAYLOAD, SECRET_KEY)];

        expect(Paystack::verifyWebhook(PAYLOAD, $headers, ['secrets.webhook' => SECRET_KEY]))->toBeTrue();
    });

    test('a signature made with another key is rejected', function () {
        $headers = ['x-paystack-signature' => legacySignature(PAYLOAD, 'some-other-key')];

        expect(Paystack::verifyWebhook(PAYLOAD, $headers, ['secrets.secretKey' => SECRET_KEY]))->toBeFalse();
    });

    test('a changed body is rejected', function () {
        $headers = ['x-paystack-signature' => legacySignature(PAYLOAD, SECRET_KEY)];
        $changed = str_replace('1050', '9050', PAYLOAD);

        expect(Paystack::verifyWebhook($changed, $headers, ['secrets.secretKey' => SECRET_KEY]))->toBeFalse();
    });

    test('a missing header is rejected', function () {
        expect(Paystack::verifyWebhook(PAYLOAD, [], ['secrets.secretKey' => SECRET_KEY]))->toBeFalse();
        expect(Paystack::verifyWebhook(PAYLOAD, ['x-paystack-signature' => null], ['secrets.secretKey' => SECRET_KEY]))->toBeFalse();
        expect(Paystack::verifyWebhook(PAYLOAD, ['x-paystack-signature' => ''], ['secrets.secretKey' => SECRET_KEY]))->toBeFalse();
    });

    test('a signature made with an empty key is rejected when no secret is set', function () {
        $headers = ['x-paystack-signature' => legacySignature(PAYLOAD, '')];

        expect(Paystack::verifyWebhook(PAYLOAD, $headers, []))->toBeFalse();
        expect(Paystack::verifyWebhook(PAYLOAD, $headers, ['secrets.secretKey' => '']))->toBeFalse();
        expect(Paystack::verifyWebhook(PAYLOAD, $headers, ['secrets.secretKey' => null, 'secrets.webhook' => null]))->toBeFalse();
    });

    test('a header that is not a sha512 hex string is rejected', function () {
        expect(Paystack::verifyWebhook(PAYLOAD, ['x-paystack-signature' => 'abc'], ['secrets.secretKey' => SECRET_KEY]))->toBeFalse();
        expect(Paystack::verifyWebhook(PAYLOAD, ['x-paystack-signature' => ['an', 'array']], ['secrets.secretKey' => SECRET_KEY]))->toBeFalse();
    });
});

describe('the current Paystack-Signature header', function () {
    $connection = ['secrets.secretKey' => SECRET_KEY, 'secrets.webhook' => SIGNING_SECRET];

    test('a fresh signature made with the signing secret is accepted', function () use ($connection) {
        $headers = ['paystack-signature' => signedHeader(PAYLOAD, SIGNING_SECRET, NOW)];

        expect(Paystack::verifyWebhook(PAYLOAD, $headers, $connection, NOW))->toBeTrue();
        expect(Paystack::verifyWebhook(PAYLOAD, $headers, $connection, NOW + 300))->toBeTrue();
        expect(Paystack::verifyWebhook(PAYLOAD, $headers, $connection, NOW - 300))->toBeTrue();
    });

    test('a signature older or newer than the window is rejected', function () use ($connection) {
        $headers = ['paystack-signature' => signedHeader(PAYLOAD, SIGNING_SECRET, NOW)];

        expect(Paystack::verifyWebhook(PAYLOAD, $headers, $connection, NOW + 301))->toBeFalse();
        expect(Paystack::verifyWebhook(PAYLOAD, $headers, $connection, NOW - 301))->toBeFalse();
    });

    test('a signature made with another secret is rejected', function () use ($connection) {
        $headers = ['paystack-signature' => signedHeader(PAYLOAD, 'whsec_someone-else', NOW)];

        expect(Paystack::verifyWebhook(PAYLOAD, $headers, $connection, NOW))->toBeFalse();
    });

    test('a changed timestamp is rejected', function () use ($connection) {
        $header = signedHeader(PAYLOAD, SIGNING_SECRET, NOW - 4000);
        $moved = str_replace('t=' . (NOW - 4000), 't=' . NOW, $header);

        expect(Paystack::verifyWebhook(PAYLOAD, ['paystack-signature' => $moved], $connection, NOW))->toBeFalse();
    });

    test('any one matching signature is enough while a secret is being rotated', function () use ($connection) {
        $old = hash_hmac('sha512', NOW . '.' . PAYLOAD, 'whsec_the-old-one');
        $new = hash_hmac('sha512', NOW . '.' . PAYLOAD, SIGNING_SECRET);
        $headers = ['paystack-signature' => 't=' . NOW . ",v1=whk_old:$old,v1=whk_new:$new"];

        expect(Paystack::verifyWebhook(PAYLOAD, $headers, $connection, NOW))->toBeTrue();
    });

    test('a header with no timestamp, two timestamps or no signature is rejected', function () use ($connection) {
        $signature = hash_hmac('sha512', NOW . '.' . PAYLOAD, SIGNING_SECRET);

        foreach (["v1=whk_test:$signature", 't=' . NOW . ',t=' . NOW . ",v1=whk_test:$signature", 't=' . NOW, 't=abc,v1=whk_test:' . $signature, 'nonsense'] as $header) {
            expect(Paystack::verifyWebhook(PAYLOAD, ['paystack-signature' => $header], $connection, NOW))->toBeFalse();
        }
    });

    test('a forged older header does not get past a valid check on the current one', function () use ($connection) {
        $headers = [
            'paystack-signature' => signedHeader(PAYLOAD, 'whsec_someone-else', NOW),
            'x-paystack-signature' => legacySignature(PAYLOAD, SECRET_KEY),
        ];

        expect(Paystack::verifyWebhook(PAYLOAD, $headers, $connection, NOW))->toBeFalse();
    });

    test('with no signing secret set, the older header is used', function () {
        $headers = [
            'paystack-signature' => signedHeader(PAYLOAD, SIGNING_SECRET, NOW),
            'x-paystack-signature' => legacySignature(PAYLOAD, SECRET_KEY),
        ];

        expect(Paystack::verifyWebhook(PAYLOAD, $headers, ['secrets.secretKey' => SECRET_KEY], NOW))->toBeTrue();
    });

    test('the signing secret is never used as the key for the older header', function () {
        $headers = ['x-paystack-signature' => legacySignature(PAYLOAD, SIGNING_SECRET)];

        expect(Paystack::verifyWebhook(PAYLOAD, $headers, ['secrets.webhook' => SIGNING_SECRET], NOW))->toBeFalse();
    });
});

describe('prices', function () {
    test('a price becomes a whole number of the smallest unit', function () {
        $minorUnits = new ReflectionMethod(Paystack::class, 'minorUnits');

        if (PHP_VERSION_ID < 80100) {
            $minorUnits->setAccessible(true);
        }

        expect($minorUnits->invoke(null, 19.99))->toBe(1999);
        expect($minorUnits->invoke(null, 8.2))->toBe(820);
        expect($minorUnits->invoke(null, '1.15'))->toBe(115);
        expect($minorUnits->invoke(null, 500))->toBe(50000);
    });
});
