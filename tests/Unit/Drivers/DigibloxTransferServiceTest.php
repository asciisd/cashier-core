<?php

declare(strict_types=1);

use Asciisd\CashierCore\Drivers\Digiblox\DigibloxTransferService;
use Asciisd\CashierCore\Exceptions\PaymentProcessingException;
use Asciisd\CashierCore\Exceptions\PayoutOutcomeUnknownException;
use Asciisd\CashierCore\Exceptions\PayoutRejectedException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

function transferService(array $overrides = []): DigibloxTransferService
{
    return new DigibloxTransferService(array_merge([
        'base_url' => 'https://digiblox.test',
        'username' => 'merchant_alpha',
        'api_key' => 'key',
        'api_secret' => 'secret',
        'merchant_id' => 'M1',
        'withdrawals_enabled' => true,
        'withdrawal_max_amount' => '100',
    ], $overrides));
}

/**
 * Fakes both endpoints. Http::fake() stubs match in registration order — first
 * match wins — so a test that wants a non-default transfer response must be
 * the only place that registers the transfer stub. Guard tests (which must
 * never reach the HTTP layer) don't call this helper, but they still need a
 * bare Http::fake() of their own: Laravel only records outbound requests once
 * fake() has switched recording on for that test, so without it
 * Http::assertNothingSent() cannot fail no matter what the code does. A fake
 * with no stubs is enough — no request should ever match, or be sent, at all.
 */
function fakeDigiblox(int $transferStatus = 202, array $transferBody = ['id' => 'Qk1ZbFZkN2R3Z1E9', 'status' => 'QUEUED']): void
{
    Http::fake([
        'https://digiblox.test/gateway/api/v1/auth/login/jwt' => Http::response(['token' => 'jwt']),
        'https://digiblox.test/gateway/api/v1/v3/transfers/centralized' => Http::response($transferBody, $transferStatus),
    ]);
}

beforeEach(function () {
    Cache::flush();
});

it('refuses to send while withdrawals are disabled', function () {
    Http::fake();

    expect(fn () => transferService(['withdrawals_enabled' => false])
        ->create('25', '0x91bF3A2cE67D5F12B4C98aE45F8dA12C3eF98765', 'ETHEREUM', 'USDC'))
        ->toThrow(PaymentProcessingException::class, 'disabled');

    Http::assertNothingSent();
});

it('refuses an amount above the configured cap', function () {
    Http::fake();

    expect(fn () => transferService()
        ->create('500', '0x91bF3A2cE67D5F12B4C98aE45F8dA12C3eF98765', 'ETHEREUM', 'USDC'))
        ->toThrow(PaymentProcessingException::class, 'exceeds');

    Http::assertNothingSent();
});

it('refuses a malformed amount, because the API does not', function () {
    Http::fake();

    foreach (['abc', '', '0', '-5'] as $amount) {
        expect(fn () => transferService()
            ->create($amount, '0x91bF3A2cE67D5F12B4C98aE45F8dA12C3eF98765', 'ETHEREUM', 'USDC'))
            ->toThrow(PaymentProcessingException::class);
    }

    Http::assertNothingSent();
});

it('refuses an empty destination address, because the API does not validate it', function () {
    Http::fake();

    expect(fn () => transferService()->create('25', '  ', 'ETHEREUM', 'USDC'))
        ->toThrow(PaymentProcessingException::class, 'address');

    Http::assertNothingSent();
});

it('fails closed when withdrawal_max_amount is missing', function () {
    Http::fake();

    expect(fn () => transferService(['withdrawal_max_amount' => null])
        ->create('25', '0x91bF3A2cE67D5F12B4C98aE45F8dA12C3eF98765', 'ETHEREUM', 'USDC'))
        ->toThrow(PaymentProcessingException::class);

    Http::assertNothingSent();
});

it('fails closed when withdrawal_max_amount is an empty string', function () {
    Http::fake();

    expect(fn () => transferService(['withdrawal_max_amount' => ''])
        ->create('25', '0x91bF3A2cE67D5F12B4C98aE45F8dA12C3eF98765', 'ETHEREUM', 'USDC'))
        ->toThrow(PaymentProcessingException::class);

    Http::assertNothingSent();
});

it('fails closed when withdrawal_max_amount is zero', function () {
    Http::fake();

    expect(fn () => transferService(['withdrawal_max_amount' => '0'])
        ->create('25', '0x91bF3A2cE67D5F12B4C98aE45F8dA12C3eF98765', 'ETHEREUM', 'USDC'))
        ->toThrow(PaymentProcessingException::class);

    Http::assertNothingSent();
});

it('fails closed when withdrawal_max_amount is non-numeric', function () {
    Http::fake();

    expect(fn () => transferService(['withdrawal_max_amount' => 'not-a-number'])
        ->create('25', '0x91bF3A2cE67D5F12B4C98aE45F8dA12C3eF98765', 'ETHEREUM', 'USDC'))
        ->toThrow(PaymentProcessingException::class);

    Http::assertNothingSent();
});

it('refuses a scientific-notation amount, which is_numeric() accepts but bcmath cannot compare', function () {
    Http::fake();

    expect(fn () => transferService()
        ->create('2.5e1', '0x91bF3A2cE67D5F12B4C98aE45F8dA12C3eF98765', 'ETHEREUM', 'USDC'))
        ->toThrow(PaymentProcessingException::class);

    Http::assertNothingSent();
});

it('refuses a scientific-notation cap, which is_numeric() accepts but bcmath cannot compare', function () {
    Http::fake();

    expect(fn () => transferService(['withdrawal_max_amount' => '2.5e1'])
        ->create('25', '0x91bF3A2cE67D5F12B4C98aE45F8dA12C3eF98765', 'ETHEREUM', 'USDC'))
        ->toThrow(PaymentProcessingException::class);

    Http::assertNothingSent();
});

it('accepts a whitespace-padded amount, trimming it before validation and before sending', function () {
    fakeDigiblox();

    $result = transferService()->create(' 25 ', '0x91bF3A2cE67D5F12B4C98aE45F8dA12C3eF98765', 'ETHEREUM', 'USDC');

    expect($result['id'])->toBe('Qk1ZbFZkN2R3Z1E9');

    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/transfers/centralized')
        && $request['amount'] === '25');
});

it('accepts a whitespace-padded cap', function () {
    fakeDigiblox();

    $result = transferService(['withdrawal_max_amount' => ' 100 '])
        ->create('25', '0x91bF3A2cE67D5F12B4C98aE45F8dA12C3eF98765', 'ETHEREUM', 'USDC');

    expect($result['id'])->toBe('Qk1ZbFZkN2R3Z1E9');
});

it('accepts a 202 and returns the opaque transfer id', function () {
    fakeDigiblox();

    $result = transferService()->create('25', '0x91bF3A2cE67D5F12B4C98aE45F8dA12C3eF98765', 'ETHEREUM', 'USDC');

    expect($result['id'])->toBe('Qk1ZbFZkN2R3Z1E9')
        ->and($result['status'])->toBe('QUEUED');
});

it('sends the fixed reporting fields verbatim', function () {
    fakeDigiblox();

    transferService()->create('25', '0x91bF3A2cE67D5F12B4C98aE45F8dA12C3eF98765', 'ETHEREUM', 'USDC');

    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/transfers/centralized')
        && $request['initial_rate'] === '1.00'
        && $request['initial_rate_currency_id'] === 'bkE0RmNjbEhCUmc9'
        && $request['amount'] === '25'
        && $request['network'] === 'ETHEREUM'
        && $request['asset'] === 'USDC');
});

it('carries our reference in user_note so treasury exports can be joined', function () {
    fakeDigiblox();

    transferService()->create('25', '0x91bF3A2cE67D5F12B4C98aE45F8dA12C3eF98765', 'ETHEREUM', 'USDC', 'WD-777');

    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/transfers/centralized')
        && $request['user_note'] === 'WD-777');
});

it('truncates a note to the documented 255 characters, not bytes', function () {
    fakeDigiblox();

    // A multi-byte fixture: each "é" is 2 bytes in UTF-8. A byte-offset
    // substr() would cut mid-character at byte 255 and hand Guzzle a
    // malformed UTF-8 string; mb_substr() must cut on the 255th character
    // instead, leaving the note well-formed.
    transferService()->create('25', '0xabc', 'ETHEREUM', 'USDC', str_repeat('é', 300));

    Http::assertSent(function ($request) {
        if (! str_ends_with($request->url(), '/transfers/centralized')) {
            return false;
        }

        $note = $request['user_note'];

        return mb_strlen($note) === 255 && mb_check_encoding($note, 'UTF-8');
    });
});

it('treats a 4xx as a clean rejection: no transfer was created', function () {
    fakeDigiblox(400, ['message' => 'Insufficent funds']);

    expect(fn () => transferService()
        ->create('25', '0x91bF3A2cE67D5F12B4C98aE45F8dA12C3eF98765', 'ETHEREUM', 'USDC'))
        ->toThrow(PaymentProcessingException::class, 'no transfer was created');
});

it('treats a 5xx as ambiguous: a transfer may exist and must not be retried blindly', function () {
    fakeDigiblox(500, ['message' => 'Internal Server Error']);

    expect(fn () => transferService()
        ->create('25', '0x91bF3A2cE67D5F12B4C98aE45F8dA12C3eF98765', 'ETHEREUM', 'USDC'))
        ->toThrow(PaymentProcessingException::class, 'do NOT retry');
});

it('treats a 202 with a blank id as ambiguous: it must not be retried either', function () {
    fakeDigiblox(202, ['id' => '', 'status' => 'QUEUED']);

    expect(fn () => transferService()
        ->create('25', '0x91bF3A2cE67D5F12B4C98aE45F8dA12C3eF98765', 'ETHEREUM', 'USDC'))
        ->toThrow(PaymentProcessingException::class, 'do NOT retry');
});

// Top-level, not inside the describe: a function declared in a closure is
// redeclared globally each time the closure runs, which fatals on the second
// pass.
function fakeTransfer(string $status, ?string $txHash = null): array
{
    return [
        'https://digiblox.test/gateway/api/v1/auth/login/jwt' => Http::response(['token' => 'jwt']),
        'https://digiblox.test/gateway/api/v1/transfers/*' => Http::response([
            'api_message' => 'TRANSFER_GET_SHOW_SUCCESS',
            'api_data' => ['transfer' => [
                'id' => 'Qk1ZbFZkN2R3Z1E9',
                'status' => $status,
                'amount' => '15.000000000000000000',
                'system_fee' => 0.2,
                'currency' => 'USDT',
                'tx_hash' => $txHash,
                'currency_decimals' => 18,
            ]],
        ]),
    ];
}

describe('status', function () {
    it('reads the transfer from the api_data envelope', function () {
        Http::fake(fakeTransfer('CONFIRMED', '0xabc'));

        $result = transferService()->status('Qk1ZbFZkN2R3Z1E9');

        expect($result['status'])->toBe('CONFIRMED')
            ->and($result['mapped'])->toBe(Asciisd\CashierCore\Enums\PaymentStatus::Succeeded)
            ->and($result['tx_hash'])->toBe('0xabc');
    });

    it('uses the status path without the v3 segment that creation uses', function () {
        Http::fake(fakeTransfer('QUEUED'));

        transferService()->status('Qk1ZbFZkN2R3Z1E9');

        Http::assertSent(fn ($request) => str_contains($request->url(), '/gateway/api/v1/transfers/Qk1ZbFZkN2R3Z1E9')
            && ! str_contains($request->url(), '/v3/transfers'));
    });

    it('keeps FINALIZE pending — confirmed on-chain is not yet terminal', function () {
        Http::fake(fakeTransfer('FINALIZE'));

        expect(transferService()->status('X')['mapped'])
            ->toBe(Asciisd\CashierCore\Enums\PaymentStatus::Pending);
    });

    it('keeps an unlisted status pending rather than erroring out', function () {
        Http::fake(fakeTransfer('SOME_NEW_STATE'));

        expect(transferService()->status('X')['mapped'])
            ->toBe(Asciisd\CashierCore\Enums\PaymentStatus::Pending);
    });

    it('reports a terminal failure for each failure state', function (string $status) {
        Http::fake(fakeTransfer($status));

        expect(transferService()->status('X')['mapped'])
            ->toBe(Asciisd\CashierCore\Enums\PaymentStatus::Failed);
    })->with(['FAILED', 'REJECTED', 'DROPPED', 'EXPIRED', 'CANCELLED_BY_CUSTOMER']);

    it('percent-encodes the transfer id so a / or + in an opaque id cannot split the path', function () {
        // Digiblox ids are double base64, using the standard alphabet
        // (+ and / included). An unescaped / would split this into extra
        // path segments and misroute the request — on the one method that
        // exists to resolve an inconclusive create() safely.
        $id = 'Qk1Z/bFZ+kN2R3Z1E9';

        Http::fake([
            'https://digiblox.test/gateway/api/v1/auth/login/jwt' => Http::response(['token' => 'jwt']),
            'https://digiblox.test/gateway/api/v1/transfers/*' => Http::response([
                'api_data' => ['transfer' => ['id' => $id, 'status' => 'QUEUED']],
            ]),
        ]);

        transferService()->status($id);

        Http::assertSent(fn ($request) => $request->url()
            === 'https://digiblox.test/gateway/api/v1/transfers/'.rawurlencode($id));
    });

    it('throws for a 404, without treating "not found" as a safe-to-retry signal', function () {
        // The spec says 404 means the id does not exist OR is not visible to
        // this caller — there is no spec-backed basis for inferring "no
        // transfer was created, safe to retry". Inventing that signal here
        // is exactly the failure this class exists to prevent: a double
        // send with no idempotency key to catch it. Keep 404 uniform with
        // every other non-2xx.
        Http::fake([
            'https://digiblox.test/gateway/api/v1/auth/login/jwt' => Http::response(['token' => 'jwt']),
            'https://digiblox.test/gateway/api/v1/transfers/*' => Http::response(['message' => 'Transfer not found'], 404),
        ]);

        expect(fn () => transferService()->status('X'))
            ->toThrow(PaymentProcessingException::class, 'Transfer not found');
    });

    it('throws for a 500 lookup failure', function () {
        Http::fake([
            'https://digiblox.test/gateway/api/v1/auth/login/jwt' => Http::response(['token' => 'jwt']),
            'https://digiblox.test/gateway/api/v1/transfers/*' => Http::response(['message' => 'Internal Server Error'], 500),
        ]);

        expect(fn () => transferService()->status('X'))
            ->toThrow(PaymentProcessingException::class, 'Internal Server Error');
    });

    it('keeps status pending when api_data.transfer is missing from the envelope', function () {
        Http::fake([
            'https://digiblox.test/gateway/api/v1/auth/login/jwt' => Http::response(['token' => 'jwt']),
            'https://digiblox.test/gateway/api/v1/transfers/*' => Http::response(['api_data' => []]),
        ]);

        $result = transferService()->status('X');

        expect($result['mapped'])->toBe(Asciisd\CashierCore\Enums\PaymentStatus::Pending)
            ->and($result['status'])->toBe('');
    });

    it('keeps status pending when api_data.transfer is a scalar, not an array', function () {
        Http::fake([
            'https://digiblox.test/gateway/api/v1/auth/login/jwt' => Http::response(['token' => 'jwt']),
            'https://digiblox.test/gateway/api/v1/transfers/*' => Http::response(['api_data' => ['transfer' => 'oops']]),
        ]);

        $result = transferService()->status('X');

        expect($result['mapped'])->toBe(Asciisd\CashierCore\Enums\PaymentStatus::Pending)
            ->and($result['status'])->toBe('');
    });
});

it('types a 4xx as a rejection: nothing was created, safe to correct and resend', function () {
    fakeDigiblox(400, ['message' => 'Insufficent funds']);

    expect(fn () => transferService()
        ->create('25', '0x91bF3A2cE67D5F12B4C98aE45F8dA12C3eF98765', 'ETHEREUM', 'USDT'))
        ->toThrow(PayoutRejectedException::class, 'no transfer was created');
});

it('types a 5xx as an unknown outcome', function () {
    fakeDigiblox(502, ['message' => 'Bad Gateway']);

    expect(fn () => transferService()
        ->create('25', '0x91bF3A2cE67D5F12B4C98aE45F8dA12C3eF98765', 'ETHEREUM', 'USDT'))
        ->toThrow(PayoutOutcomeUnknownException::class, 'do NOT retry');
});

it('types a 202 without an id as an unknown outcome', function () {
    fakeDigiblox(202, ['status' => 'QUEUED']);

    expect(fn () => transferService()
        ->create('25', '0x91bF3A2cE67D5F12B4C98aE45F8dA12C3eF98765', 'ETHEREUM', 'USDT'))
        ->toThrow(PayoutOutcomeUnknownException::class);
});

it('types an unexpected 2xx as an unknown outcome, because a transfer may exist', function () {
    fakeDigiblox(200, ['id' => 'Qk1Z', 'status' => 'QUEUED']);

    expect(fn () => transferService()
        ->create('25', '0x91bF3A2cE67D5F12B4C98aE45F8dA12C3eF98765', 'ETHEREUM', 'USDT'))
        ->toThrow(PayoutOutcomeUnknownException::class);
});

it('types a create call that breaks after an error status as an unknown outcome', function () {
    // Guzzle 8: a transfer that breaks after an error status arrived reaches
    // Laravel's client as a RequestException, not a ConnectionException.
    Http::fake([
        'https://digiblox.test/gateway/api/v1/auth/login/jwt' => Http::response(['token' => 'jwt']),
        'https://digiblox.test/gateway/api/v1/v3/transfers/centralized' => fn () => throw Http::failedRequest(['message' => 'boom'], 500),
    ]);

    expect(fn () => transferService()
        ->create('25', '0x91bF3A2cE67D5F12B4C98aE45F8dA12C3eF98765', 'ETHEREUM', 'USDT'))
        ->toThrow(PayoutOutcomeUnknownException::class, 'do NOT retry');
});

it('types a timeout on the create call as an unknown outcome', function () {
    Http::fake([
        'https://digiblox.test/gateway/api/v1/auth/login/jwt' => Http::response(['token' => 'jwt']),
        'https://digiblox.test/gateway/api/v1/v3/transfers/centralized' => fn () => throw new ConnectionException('cURL error 28: timed out'),
    ]);

    expect(fn () => transferService()
        ->create('25', '0x91bF3A2cE67D5F12B4C98aE45F8dA12C3eF98765', 'ETHEREUM', 'USDT'))
        ->toThrow(PayoutOutcomeUnknownException::class, 'timed out');
});

it('exposes the send guard without sending anything', function () {
    Http::fake();

    expect(transferService()->assertSendable(' 25 ', '0xabc'))->toBe('25');
    expect(fn () => transferService()->assertSendable('500', '0xabc'))
        ->toThrow(PaymentProcessingException::class, 'exceeds');
    expect(fn () => transferService(['withdrawals_enabled' => false])->assertSendable('25', '0xabc'))
        ->toThrow(PaymentProcessingException::class, 'disabled');

    Http::assertNothingSent();
});

it('types an undocumented 4xx as an unknown outcome, because a transfer may exist', function (int $status) {
    fakeDigiblox($status, ['message' => 'x']);

    expect(fn () => transferService()
        ->create('25', '0x91bF3A2cE67D5F12B4C98aE45F8dA12C3eF98765', 'ETHEREUM', 'USDT'))
        ->toThrow(PayoutOutcomeUnknownException::class, 'do NOT retry');
})->with([409, 429, 408]);

it('types a 422 as a rejection', function () {
    fakeDigiblox(422, ['message' => 'Unprocessable']);

    expect(fn () => transferService()
        ->create('25', '0x91bF3A2cE67D5F12B4C98aE45F8dA12C3eF98765', 'ETHEREUM', 'USDT'))
        ->toThrow(PayoutRejectedException::class);
});

it('forgets the cached token on a 401 from create, which stays a rejection', function () {
    fakeDigiblox(401, ['message' => 'Unauthorized']);
    $key = \Asciisd\CashierCore\Drivers\Digiblox\DigibloxClient::fromConfig([
        'base_url' => 'https://digiblox.test', 'username' => 'merchant_alpha', 'api_key' => 'key',
        'api_secret' => 'secret', 'merchant_id' => 'M1',
    ])->tokenCacheKey();

    expect(fn () => transferService()
        ->create('25', '0x91bF3A2cE67D5F12B4C98aE45F8dA12C3eF98765', 'ETHEREUM', 'USDT'))
        ->toThrow(PayoutRejectedException::class);

    expect(Cache::has($key))->toBeFalse();
});

it('forgets the cached token on a 401 from status', function () {
    Http::fake([
        'https://digiblox.test/gateway/api/v1/auth/login/jwt' => Http::response(['token' => 'jwt']),
        'https://digiblox.test/gateway/api/v1/transfers/*' => Http::response(['message' => 'Unauthorized'], 401),
    ]);
    $key = \Asciisd\CashierCore\Drivers\Digiblox\DigibloxClient::fromConfig([
        'base_url' => 'https://digiblox.test', 'username' => 'merchant_alpha', 'api_key' => 'key',
        'api_secret' => 'secret', 'merchant_id' => 'M1',
    ])->tokenCacheKey();

    expect(fn () => transferService()->status('Qk1Z'))->toThrow(PaymentProcessingException::class);

    expect(Cache::has($key))->toBeFalse();
});
