<?php

declare(strict_types=1);

use Asciisd\CashierCore\Connections\ConnectionRegistry;
use Asciisd\CashierCore\Contracts\FundsLedger;
use Asciisd\CashierCore\DataObjects\Actor;
use Asciisd\CashierCore\DataObjects\PayoutReceipt;
use Asciisd\CashierCore\Drivers\Digiblox\DigibloxProvider;
use Asciisd\CashierCore\Enums\PaymentStatus;
use Asciisd\CashierCore\Enums\PayoutState;
use Asciisd\CashierCore\Enums\TransactionType;
use Asciisd\CashierCore\Events\WithdrawalPayoutSent;
use Asciisd\CashierCore\Exceptions\PaymentProcessingException;
use Asciisd\CashierCore\Jobs\ProcessPayoutWebhook;
use Asciisd\CashierCore\Models\Transaction;
use Asciisd\CashierCore\Support\TransferClaim;
use Asciisd\CashierCore\Testing\FakeLedger;
use Asciisd\CashierCore\Tests\Fixtures\HeropaymentPayoutApi;
use Asciisd\CashierCore\Withdrawals\WithdrawalWorkflow;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

/*
 * A payout is saved as unknown before the POST, so a process that dies
 * between the POST and saving its result leaves a row nothing resends,
 * cancels or refunds until the provider is asked.
 */

beforeEach(function () {
    Cache::flush();
    config()->set('cashier-core.security.encrypt_provider_payload', false);
    config()->set('cashier-core.security.encrypt_withdrawal_details', false);

    HeropaymentPayoutApi::configure();

    $this->ledger = new FakeLedger;
    app()->instance(FundsLedger::class, $this->ledger);
});

function markWithdrawal(array $overrides = []): Transaction
{
    return Transaction::query()->create(array_merge([
        'user_id' => 1,
        'provider' => 'heropayment',
        'provider_transaction_id' => 'WD-01TEST',
        'type' => TransactionType::Withdrawal,
        'status' => PaymentStatus::Processing,
        'amount' => 100,
        'currency' => 'USD',
        'withdrawal_method' => 'crypto',
        'withdrawal_details' => ['payout_address' => 'TXyzCustomer', 'payout_currency' => 'usdttrc20'],
        'metadata' => ['ledger_account' => 70001],
        'mt5_ticket_number' => 'T-1',
    ], $overrides));
}

function markSend(Transaction $transaction): mixed
{
    return app(WithdrawalWorkflow::class)->sendPayout($transaction, new Actor(id: 9, guard: 'admin', ip: '10.0.0.1'));
}

function markRow(Transaction $transaction): array
{
    return (array) DB::table($transaction->getTable())->where('id', $transaction->id)->first();
}

/** Put the row back as it stood during the POST: the sender died there. */
function markDieDuringSend(Transaction $transaction, array $rowDuringPost): void
{
    DB::table($transaction->getTable())->where('id', $transaction->id)->update($rowDuringPost);
}

function markPosts(string $path): int
{
    return collect(Http::recorded())->filter(fn ($pair) => str_ends_with($pair[0]->url(), $path))->count();
}

it('saves the payout as unknown before the POST and as sent after it', function () {
    $transaction = markWithdrawal();
    $during = null;

    HeropaymentPayoutApi::fake(['withdrawal' => function () use ($transaction, &$during) {
        $during = Transaction::query()->findOrFail($transaction->id);

        return Http::response(HeropaymentPayoutApi::withdrawal());
    }]);

    expect(markSend($transaction)->ok)->toBeTrue();

    expect($during->payout_state)->toBe(PayoutState::Unknown)
        ->and($during->metadata)->toHaveKeys([WithdrawalWorkflow::SENDING_KEY, TransferClaim::METADATA_KEY]);

    expect($transaction->fresh()->payout_state)->toBe(PayoutState::Sent)
        ->and($transaction->fresh()->metadata)->not->toHaveKey(WithdrawalWorkflow::SENDING_KEY);
});

it('never posts again after the sender died mid-send, on a provider that cannot look up by order id', function () {
    config()->set('cashier-core.connections.digiblox', [
        'driver' => 'digiblox', 'class' => DigibloxProvider::class, 'base_url' => 'https://digiblox.test',
        'username' => 'merchant_alpha', 'api_key' => 'key', 'api_secret' => 'secret', 'merchant_id' => 'bkE0RmNjbEhCUmc9',
        'withdrawals_enabled' => true, 'withdrawal_max_amount' => '1000',
        'payout_assets' => ['usdttrc20' => ['asset' => 'USDT', 'network' => 'TRON', 'peg' => 'USD']],
    ]);
    $transaction = markWithdrawal(['provider' => 'digiblox']);
    $during = [];

    Http::fake([
        '*/auth/login/jwt' => Http::response(['token' => 'jwt']),
        '*/transfers/centralized' => function () use ($transaction, &$during) {
            $during = markRow($transaction);

            return Http::response(['id' => 'Qk1Z', 'status' => 'QUEUED'], 202);
        },
    ]);

    markSend($transaction);
    markDieDuringSend($transaction, $during);
    $this->travel(11)->minutes();

    $result = markSend($transaction->fresh());

    expect($result->ok)->toBeFalse()
        ->and(app(WithdrawalWorkflow::class)->cancel($transaction->fresh(), new Actor(id: 9, guard: 'admin'))->ok)->toBeFalse()
        ->and(markPosts('/transfers/centralized'))->toBe(1);
    $this->ledger->assertNothingMoved();
});

it('finds a resend whose sender died at the provider instead of posting a third order', function () {
    $transaction = markWithdrawal(['payout_state' => PayoutState::Failed]);
    $during = [];

    HeropaymentPayoutApi::fake([
        'withdrawal' => function () use ($transaction, &$during) {
            $during = markRow($transaction);

            return Http::response(HeropaymentPayoutApi::withdrawal(['externalOrderId' => 'WD-01TEST-2']));
        },
        'lookup' => Http::response(HeropaymentPayoutApi::payments(HeropaymentPayoutApi::withdrawal(['externalOrderId' => 'WD-01TEST-2', 'status' => 'sending']))),
    ]);

    markSend($transaction);
    markDieDuringSend($transaction, $during);
    $this->travel(11)->minutes();

    markSend($transaction->fresh());

    expect(markPosts('/v2/withdrawal'))->toBe(1)
        ->and($transaction->fresh()->provider_transaction_id)->toBe('WD-01TEST-2')
        ->and($transaction->fresh()->payout_state)->toBe(PayoutState::Sent);
});

it('posts nothing when the earlier attempt is paid while the resend is being checked', function () {
    $transaction = markWithdrawal(['payout_state' => PayoutState::Failed]);

    HeropaymentPayoutApi::fake(['balance' => function () use ($transaction) {
        app(WithdrawalWorkflow::class)->applyPayoutUpdate(
            Transaction::query()->findOrFail($transaction->id),
            new PayoutReceipt(reference: 'hero-wd-1', rawStatus: 'finished', state: PayoutState::Paid, payload: []),
        );

        return Http::response(['walletAddress' => 'TMerchant', 'walletCurrency' => 'usdttrc20', 'balance' => '500.00']);
    }]);

    expect(markSend($transaction)->ok)->toBeFalse()
        ->and(markPosts('/v2/withdrawal'))->toBe(0)
        ->and($transaction->fresh()->status)->toBe(PaymentStatus::Succeeded);
});

it('keeps a failure reported while the send was in flight', function () {
    Event::fake([WithdrawalPayoutSent::class]);
    $transaction = markWithdrawal();

    HeropaymentPayoutApi::fake(['withdrawal' => function () use ($transaction) {
        app(WithdrawalWorkflow::class)->applyPayoutUpdate(
            Transaction::query()->findOrFail($transaction->id),
            new PayoutReceipt(reference: 'hero-wd-1', rawStatus: 'failed', state: PayoutState::Failed, payload: [], error: 'refused'),
        );

        return Http::response(HeropaymentPayoutApi::withdrawal());
    }]);

    markSend($transaction);

    expect($transaction->fresh()->payout_state)->toBe(PayoutState::Failed);
    Event::assertNotDispatched(WithdrawalPayoutSent::class);
});

it('puts the row back when the driver refuses before posting', function (?PayoutState $before, ?string $error) {
    HeropaymentPayoutApi::fake(['withdrawal' => fn () => throw new PaymentProcessingException('not configured')]);
    $transaction = markWithdrawal([
        'payout_state' => $before,
        'metadata' => array_filter(['ledger_account' => 70001, 'payout_error' => $error]),
    ]);

    expect(markSend($transaction)->ok)->toBeFalse();

    $fresh = $transaction->fresh();

    expect($fresh->payout_state)->toBe($before)
        ->and($fresh->metadata['payout_error'] ?? null)->toBe($error)
        ->and($fresh->metadata)->not->toHaveKeys([WithdrawalWorkflow::SENDING_KEY])
        ->and($fresh->metadata)->not->toHaveKey(TransferClaim::METADATA_KEY);
})->with([
    'a first send' => [null, null],
    'a resend' => [PayoutState::Failed, 'Payout address not valid'],
]);

it('makes a callback wait for a live send, but not for one whose sender died', function () {
    $transaction = markWithdrawal([
        'payout_state' => PayoutState::Unknown,
        'metadata' => [
            TransferClaim::METADATA_KEY => now()->toIso8601String(),
            WithdrawalWorkflow::SENDING_KEY => now()->toIso8601String(),
        ],
    ]);
    $run = function (): ProcessPayoutWebhook {
        $job = (new ProcessPayoutWebhook('heropayment', HeropaymentPayoutApi::withdrawal(['status' => 'finished']), 'heropayment'))
            ->withFakeQueueInteractions();
        $job->handle(app(ConnectionRegistry::class), app(WithdrawalWorkflow::class), new TransferClaim);

        return $job;
    };

    $run()->assertReleased(30);
    expect($transaction->fresh()->payout_state)->toBe(PayoutState::Unknown);

    $this->travel(3)->minutes();

    $run()->assertNotReleased();
    expect($transaction->fresh()->payout_state)->toBe(PayoutState::Paid)
        ->and($transaction->fresh()->metadata)->not->toHaveKey(WithdrawalWorkflow::SENDING_KEY);
});

it('never applies an answer about an earlier attempt to the one sent since', function (PayoutState $answer) {
    $asked = markWithdrawal(['payout_state' => PayoutState::Sent]);
    Transaction::query()->findOrFail($asked->id)->update(['provider_transaction_id' => 'WD-01TEST-2']);

    $applied = app(WithdrawalWorkflow::class)->applyPayoutUpdate(
        $asked,
        new PayoutReceipt(reference: 'hero-wd-1', rawStatus: $answer->value, state: $answer, payload: []),
        'sync',
    );

    expect($applied)->toBeFalse()
        ->and($asked->fresh()->payout_state)->toBe(PayoutState::Sent)
        ->and($asked->fresh()->status)->toBe(PaymentStatus::Processing);
})->with([PayoutState::Failed, PayoutState::Paid]);
