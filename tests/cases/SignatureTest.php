<?php

declare(strict_types=1);

use Seller360Site\SignatureError;
use Seller360Site\Webhook;

const VECTOR_SECRET = 'whsec_test_seller360';
const VECTOR_T = 1762930000;
const VECTOR_BODY = '{"id":"evt_test","type":"ping"}';
const VECTOR_SIG = '25ece598dedd14967fd7b77a3a873814605f38d98eac7bad39feecc1f8559349';

test('signature: public test vector', function (): void {
    Assert::same(VECTOR_SIG, Webhook::sign(VECTOR_SECRET, VECTOR_T, VECTOR_BODY));
    Webhook::verify(VECTOR_BODY, 't=' . VECTOR_T . ',v1=' . VECTOR_SIG, VECTOR_SECRET, 300, VECTOR_T);
});

test('signature: rotation accepts any of two v1 values', function (): void {
    $old = Webhook::sign('whsec_old', VECTOR_T, VECTOR_BODY);
    $header = 't=' . VECTOR_T . ',v1=' . $old . ',v1=' . VECTOR_SIG;
    Webhook::verify(VECTOR_BODY, $header, VECTOR_SECRET, 300, VECTOR_T);
    Webhook::verify(VECTOR_BODY, $header, 'whsec_old', 300, VECTOR_T);
    $parsed = Webhook::parseHeader($header);
    Assert::same(2, count($parsed['v1']), 'both v1 kept');
    Assert::throws(SignatureError::class, function () use ($header): void {
        Webhook::verify(VECTOR_BODY, $header, 'whsec_other', 300, VECTOR_T);
    });
});

test('signature: stale or future timestamp is refused', function (): void {
    $header = 't=' . VECTOR_T . ',v1=' . VECTOR_SIG;
    Webhook::verify(VECTOR_BODY, $header, VECTOR_SECRET, 300, VECTOR_T + 300);
    Assert::throws(SignatureError::class, function () use ($header): void {
        Webhook::verify(VECTOR_BODY, $header, VECTOR_SECRET, 300, VECTOR_T + 301);
    });
    Assert::throws(SignatureError::class, function () use ($header): void {
        Webhook::verify(VECTOR_BODY, $header, VECTOR_SECRET, 300, VECTOR_T - 301);
    });
});

test('signature: tampered body is refused', function (): void {
    $header = 't=' . VECTOR_T . ',v1=' . VECTOR_SIG;
    Assert::throws(SignatureError::class, function () use ($header): void {
        Webhook::verify('{"id":"evt_test","type":"pong"}', $header, VECTOR_SECRET, 300, VECTOR_T);
    });
    Assert::same(false, Webhook::isValid(VECTOR_BODY . ' ', $header, VECTOR_SECRET, 300, VECTOR_T));
});

test('signature: missing or malformed header is refused', function (): void {
    foreach (['', 'v1=' . VECTOR_SIG, 't=' . VECTOR_T, 'garbage'] as $header) {
        Assert::throws(SignatureError::class, function () use ($header): void {
            Webhook::verify(VECTOR_BODY, $header, VECTOR_SECRET, 300, VECTOR_T);
        });
    }
});
