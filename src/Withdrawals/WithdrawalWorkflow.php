<?php

declare(strict_types=1);

namespace Asciisd\CashierCore\Withdrawals;

use Asciisd\CashierCore\Cashier;
use Asciisd\CashierCore\Connections\ConnectionRegistry;
use Asciisd\CashierCore\Contracts\CustomerContract;
use Asciisd\CashierCore\Contracts\FundsLedger;
use Asciisd\CashierCore\Contracts\SendsPayouts;
use Asciisd\CashierCore\DataObjects\Actor;
use Asciisd\CashierCore\DataObjects\PayoutBeneficiary;
use Asciisd\CashierCore\DataObjects\PayoutPreflight;
use Asciisd\CashierCore\DataObjects\PayoutReceipt;
use Asciisd\CashierCore\DataObjects\PayoutRequest;
use Asciisd\CashierCore\DataObjects\Result;
use Asciisd\CashierCore\DataObjects\WithdrawalRequestData;
use Asciisd\CashierCore\Enums\PaymentStatus;
use Asciisd\CashierCore\Enums\PayoutState;
use Asciisd\CashierCore\Enums\TransactionType;
use Asciisd\CashierCore\Events\AdminActionRecorded;
use Asciisd\CashierCore\Events\PayoutFundsInsufficient;
use Asciisd\CashierCore\Events\WithdrawalApproved;
use Asciisd\CashierCore\Events\WithdrawalCancelled;
use Asciisd\CashierCore\Events\WithdrawalDebitFailed;
use Asciisd\CashierCore\Events\WithdrawalMarkedPaid;
use Asciisd\CashierCore\Events\WithdrawalPayoutFailed;
use Asciisd\CashierCore\Events\WithdrawalPayoutOutcomeUnknown;
use Asciisd\CashierCore\Events\WithdrawalPayoutSent;
use Asciisd\CashierCore\Events\WithdrawalRejected;
use Asciisd\CashierCore\Events\WithdrawalRequested;
use Asciisd\CashierCore\Exceptions\PaymentProcessingException;
use Asciisd\CashierCore\Exceptions\PayoutOutcomeUnknownException;
use Asciisd\CashierCore\Exceptions\PayoutRejectedException;
use Asciisd\CashierCore\Logging\TransactionLogger;
use Asciisd\CashierCore\Models\AdminAction;
use Asciisd\CashierCore\Models\Transaction;
use Asciisd\CashierCore\Support\TransferClaim;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * The withdrawal state machine: submission, approve-first admin review,
 * external payout confirmation, and cancellation — every ledger movement
 * claim-gated ({@see TransferClaim}), every admin action audited.
 *
 * The host owns method validation (bank account on file, wallet approved,
 * balance) and all customer communication (via the events). Thin admin-UI
 * actions call approve()/reject()/markPaid() and map the Result.
 */
class WithdrawalWorkflow
{
    /**
     * How long an identical Pending withdrawal blocks a re-submission — long
     * enough to absorb a double-click or an impatient retry, short enough not
     * to block a genuine second withdrawal.
     */
    private const DUPLICATE_WINDOW_SECONDS = 30;

    /**
     * Metadata key set, with payout_state unknown, right before a payout is
     * posted and dropped with its outcome. A leftover key means the sender
     * died in between and the payout may exist at the provider.
     */
    public const SENDING_KEY = 'payout_sending_at';

    /**
     * How long a send may still be running: longer than any driver's HTTP
     * timeout. After it, a callback no longer waits for the sender.
     */
    private const SENDING_MINUTES = 2;

    public function __construct(
        private readonly FundsLedger $ledger,
        private readonly TransferClaim $transferClaim = new TransferClaim,
        private readonly ?ConnectionRegistry $connections = null,
    ) {}

    /**
     * Create a withdrawal request.
     *
     * approve_first (default): the transaction is created Pending without
     * touching the ledger; an admin approval performs the debit. Legacy mode
     * debits at submit time and rolls the row back if the debit is refused.
     *
     * @throws RuntimeException on double-submission or duplicate window
     */
    public function request(CustomerContract $customer, WithdrawalRequestData $data): Transaction
    {
        $model = Cashier::transactionModel();
        $approveFirst = (bool) config('cashier-core.withdrawals.approve_first', true);

        // One submission at a time per customer, plus a short identical-request
        // window: a double-click or two racing requests must not create two
        // withdrawal rows that each passed the host's balance check.
        $submitLock = Cache::lock("cashier:withdrawal:submit:{$customer->cashierId()}", 10);

        if (! $submitLock->get()) {
            throw new RuntimeException('A withdrawal submission is already in progress.');
        }

        try {
            $recentDuplicate = $model::query()
                ->withoutGlobalScopes($model::cashierBypassedScopes())
                ->where('user_id', $customer->cashierId())
                ->where('type', TransactionType::Withdrawal)
                ->where('status', PaymentStatus::Pending)
                ->where('amount', $data->amount)
                ->where('withdrawal_method', $data->method)
                ->where('created_at', '>=', now()->subSeconds(self::DUPLICATE_WINDOW_SECONDS))
                ->exists();

            if ($recentDuplicate) {
                throw new RuntimeException('An identical withdrawal request was just submitted.');
            }

            /** @var Transaction $transaction */
            $transaction = $model::query()->create([
                'user_id' => $customer->cashierId(),
                'trading_account_id' => $data->tradingAccountId,
                'provider' => $data->driver,
                // ULID: (provider, provider_transaction_id) is unique-indexed,
                // and uniqid() can collide across concurrent requests.
                'provider_transaction_id' => 'WD-'.Str::ulid(),
                'type' => TransactionType::Withdrawal,
                'status' => PaymentStatus::Pending,
                'amount' => $data->amount,
                'currency' => $data->currency,
                'description' => $data->description ?? "Withdrawal via {$data->method}",
                'withdrawal_method' => $data->method,
                'withdrawal_details' => $data->details,
                'withdrawal_reason' => $data->reason,
                'metadata' => array_merge($data->metadata, [
                    'approve_first' => $approveFirst,
                    'ledger_account' => $data->ledgerAccount,
                ]),
            ]);

            if (! $approveFirst) {
                $this->debitAtSubmission($transaction, $data);
            }
        } finally {
            $submitLock->release();
        }

        TransactionLogger::withdrawalRequestCreated(
            (int) $customer->cashierId(),
            $transaction->id,
            $transaction->amount,
            $data->method,
            $data->tradingAccountId,
            $data->reason,
        );

        WithdrawalRequested::dispatch($transaction);

        return $transaction;
    }

    /**
     * Approve a pending withdrawal: debit the ledger (unless a legacy
     * submission already did) and move it to Processing for payout.
     */
    public function approve(Transaction $transaction, Actor $actor, int|string|null $ledgerAccount = null): Result
    {
        if ($transaction->type !== TransactionType::Withdrawal) {
            return Result::failed('This action is only for withdrawal transactions.');
        }

        if ($transaction->status !== PaymentStatus::Pending) {
            return Result::failed('Only pending withdrawals can be approved.');
        }

        $alreadyDebited = ! empty($transaction->mt5_ticket_number);

        if ($alreadyDebited) {
            // Legacy submit-time debit — no ledger call, just the status flip,
            // still guarded against a concurrent action on the same row.
            $flipped = $this->transferClaim->transition($transaction, PaymentStatus::Pending, [
                'status' => PaymentStatus::Processing,
                'processed_at' => now(),
                'failed_at' => null,
                'error_message' => null,
            ]);

            if (! $flipped) {
                return Result::failed('This withdrawal changed state or is being processed by someone else.');
            }

            $this->audit($actor, 'withdrawal.approve', $flipped, PaymentStatus::Pending, PaymentStatus::Processing);

            TransactionLogger::withdrawalApproved((int) $actor->id, $flipped->id, 0, (float) $flipped->amount, (string) $flipped->mt5_ticket_number);

            WithdrawalApproved::dispatch($flipped, $actor);

            return Result::ok('Withdrawal approved.', $flipped);
        }

        $account = $ledgerAccount ?? $transaction->metadata['ledger_account'] ?? null;

        if (! $account) {
            return Result::failed('No ledger account is associated with this withdrawal.');
        }

        // Claim the debit under a row lock: a second admin approving the same
        // row (or the customer cancelling it) either changed the status or
        // holds the claim, and is refused here rather than debiting twice.
        $claimed = $this->transferClaim->acquire(
            $transaction,
            'withdrawal:approve',
            expectedStatus: PaymentStatus::Pending,
        );

        if (! $claimed) {
            return Result::failed('This withdrawal changed state or is being processed by someone else.');
        }

        $ticket = $this->ledger->debit(
            account: $account,
            amount: (float) $claimed->amount,
            currency: (string) $claimed->currency,
            comment: $claimed->mt5Comment(),
        );

        if (! $ticket) {
            TransactionLogger::withdrawalApproveMt5DebitFailed((int) $actor->id, $claimed->id, (int) $account, (float) $claimed->amount);

            // A null result is a definite refusal — release so a retry can
            // claim immediately.
            $this->transferClaim->release($claimed);

            WithdrawalDebitFailed::dispatch($claimed, $actor);

            return Result::failed('Ledger debit failed. The withdrawal remains pending.');
        }

        $this->transferClaim->settle($claimed, [
            'status' => PaymentStatus::Processing,
            'mt5_ticket_number' => $ticket->ticket,
            'executed_at' => now(),
            'processed_at' => now(),
            'failed_at' => null,
            'error_message' => null,
        ]);

        $this->ledger->refresh($account);

        $this->audit($actor, 'withdrawal.approve', $claimed, PaymentStatus::Pending, PaymentStatus::Processing);

        TransactionLogger::withdrawalApproved((int) $actor->id, $claimed->id, (int) $account, (float) $claimed->amount, $ticket->ticket);

        WithdrawalApproved::dispatch($claimed, $actor);

        return Result::ok('Withdrawal approved and debited.', $claimed);
    }

    /**
     * Reject a pending withdrawal, refunding any prior debit first.
     */
    public function reject(Transaction $transaction, Actor $actor, string $reason, int|string|null $ledgerAccount = null): Result
    {
        if ($transaction->type !== TransactionType::Withdrawal) {
            return Result::failed('This action is only for withdrawal transactions.');
        }

        if ($transaction->status !== PaymentStatus::Pending) {
            return Result::failed('Only pending withdrawals can be rejected.');
        }

        $failedAttributes = [
            'status' => PaymentStatus::Failed,
            'failed_at' => now(),
            'processed_at' => null,
            'error_message' => $reason,
        ];

        if (empty($transaction->mt5_ticket_number)) {
            $flipped = $this->transferClaim->transition($transaction, PaymentStatus::Pending, $failedAttributes);

            if (! $flipped) {
                return Result::failed('This withdrawal changed state or is being processed by someone else.');
            }

            $this->audit($actor, 'withdrawal.reject', $flipped, PaymentStatus::Pending, PaymentStatus::Failed, ['reason' => $reason]);

            TransactionLogger::withdrawalRejected((int) $actor->id, $flipped->id, $reason, false);

            WithdrawalRejected::dispatch($flipped, $actor);

            return Result::ok('Withdrawal rejected.', $flipped);
        }

        // Debited (legacy submission) — claim the refund under a row lock (the
        // debit ticket exists, so the ticket check is waived): a concurrent
        // approve, a second reject, or the customer's own cancel would
        // otherwise race this refund and return the funds twice.
        $claimed = $this->transferClaim->acquire(
            $transaction,
            'withdrawal:reject',
            expectedStatus: PaymentStatus::Pending,
            requireNoTicket: false,
        );

        if (! $claimed) {
            return Result::failed('This withdrawal changed state or is being processed by someone else.');
        }

        $account = $ledgerAccount ?? $claimed->metadata['ledger_account'] ?? null;
        $refunded = false;

        if ($account) {
            $refund = $this->ledger->correct(
                account: $account,
                amount: (float) $claimed->amount,
                currency: (string) $claimed->currency,
                comment: 'Rollback withdrawal',
            );

            if (! $refund) {
                TransactionLogger::withdrawalRejectRefundFailed((int) $actor->id, $claimed->id, (int) $account, (float) $claimed->amount);

                $this->transferClaim->release($claimed);

                return Result::failed('Ledger refund failed. Withdrawal was not rejected.');
            }

            $this->ledger->refresh($account);
            $refunded = true;
        }

        $this->transferClaim->settle($claimed, $failedAttributes);

        $this->audit($actor, 'withdrawal.reject', $claimed, PaymentStatus::Pending, PaymentStatus::Failed, ['reason' => $reason, 'refunded' => $refunded]);

        TransactionLogger::withdrawalRejected((int) $actor->id, $claimed->id, $reason, $refunded);

        WithdrawalRejected::dispatch($claimed, $actor);

        return Result::ok('Withdrawal rejected.', $claimed);
    }

    /**
     * Close a Processing withdrawal as Succeeded once the external payout is
     * confirmed.
     *
     * @param  array<string, mixed>  $payoutDetails  stored on metadata (e.g.
     *                                               payout_reference, note)
     */
    public function markPaid(Transaction $transaction, Actor $actor, array $payoutDetails = []): Result
    {
        if ($transaction->type !== TransactionType::Withdrawal) {
            return Result::failed('This action is only for withdrawal transactions.');
        }

        if ($transaction->status !== PaymentStatus::Processing) {
            return Result::failed('Only withdrawals in Processing can be marked as paid.');
        }

        // Locked transition: a double-click or a concurrent customer cancel
        // (Processing is customer-cancelable) either changed the status or
        // holds the row, and is refused instead of double-closing.
        $closed = $this->transferClaim->transition(
            $transaction,
            PaymentStatus::Processing,
            fn (Transaction $locked): array => array_merge([
                'status' => PaymentStatus::Succeeded,
                'processed_at' => $locked->processed_at ?? now(),
                'metadata' => array_merge($locked->metadata ?? [], $payoutDetails, [
                    'paid_by_actor_id' => $actor->id,
                    'paid_at' => now()->toIso8601String(),
                ]),
            ], $locked->payout_state !== null ? ['payout_state' => PayoutState::Paid] : []),
        );

        if (! $closed) {
            return Result::failed('This withdrawal changed state or is being processed by someone else.');
        }

        $this->audit($actor, 'withdrawal.mark-paid', $closed, PaymentStatus::Processing, PaymentStatus::Succeeded, $payoutDetails);

        TransactionLogger::withdrawalMarkedPaid((int) $actor->id, $closed->id, $payoutDetails['payout_reference'] ?? null);

        WithdrawalMarkedPaid::dispatch($closed, $actor);

        return Result::ok('Withdrawal marked as paid.', $closed);
    }

    /**
     * Send a Processing withdrawal's payout through its PSP connection.
     *
     * The balance is checked first; a shortfall sends nothing and leaves the
     * row as it was. A rejection marks the payout failed for an admin to fix
     * and resend. An ambiguous outcome marks it unknown and keeps the claim,
     * so nothing — not a resend, not a cancel — acts until it is resolved.
     * The row is already unknown when the payout is posted, so a process that
     * dies before saving the outcome leaves the same locked row behind. That
     * needs the write committed: never call this inside a DB transaction.
     * `status` stays Processing throughout; the customer never sees PSP state.
     */
    public function sendPayout(Transaction $transaction, Actor $actor): Result
    {
        if ($transaction->type !== TransactionType::Withdrawal) {
            return Result::failed('This action is only for withdrawal transactions.');
        }

        if ($transaction->status !== PaymentStatus::Processing) {
            return Result::failed('Only withdrawals in Processing can be sent for payout.');
        }

        if (! $this->canSendPayout($transaction)) {
            return Result::failed('This withdrawal has already been sent for payout.');
        }

        $provider = $this->payoutProvider($transaction);

        if (! $provider) {
            return Result::failed("The {$transaction->providerName()} connection cannot send payouts.");
        }

        // An unknown send may have landed: resolve it before sending anything.
        // Only a definitive not-found lets the same order id go out again.
        if ($transaction->payout_state === PayoutState::Unknown) {
            try {
                $existing = $this->lookupPayout($provider, (string) $transaction->provider_transaction_id, $transaction->payout_reference);
            } catch (PayoutOutcomeUnknownException $e) {
                return Result::failed("Could not confirm the earlier payout at the provider; nothing was sent. {$e->getMessage()}");
            }

            if ($existing !== null) {
                $this->applyPayoutUpdate($transaction, $existing, 'sync');

                return Result::ok('The earlier payout was found at the provider; its status has been applied.', $transaction->refresh());
            }
        }

        $claimed = $this->transferClaim->acquire(
            $transaction,
            'withdrawal:send-payout',
            expectedStatus: PaymentStatus::Processing,
            requireNoTicket: false,
        );

        if (! $claimed) {
            return Result::failed('This withdrawal is being processed, or an earlier send is still settling. Try again shortly.');
        }

        // Re-check under the lock: the caller's instance may be stale.
        if (! $this->canSendPayout($claimed)) {
            $this->transferClaim->release($claimed);

            return Result::failed('This withdrawal has already been sent for payout.');
        }

        // A failed payment still holds its order id at the PSP, so a resend
        // needs a new one. It is persisted only once the preflight passes,
        // immediately before the POST.
        $orderId = $claimed->payout_state === PayoutState::Failed
            ? $this->nextAttemptId($claimed)
            : (string) $claimed->provider_transaction_id;

        try {
            $request = $this->payoutRequest($claimed, $orderId);
            $preflight = $provider->preflight($request);
        } catch (PaymentProcessingException $e) {
            $this->transferClaim->release($claimed);

            return Result::failed($e->getMessage());
        } catch (Throwable $e) {
            // Nothing has been sent yet at this point — releasing is always
            // safe, unlike an exception from provider->send() below.
            $this->transferClaim->release($claimed);

            return Result::failed('The payout check failed before anything was sent: '.$e->getMessage());
        }

        if (! $preflight->ok) {
            $this->transferClaim->release($claimed);

            TransactionLogger::withdrawalPayoutPreflightRefused($actor->id, $claimed->id, $preflight->reason, (string) $preflight->message);

            if ($preflight->reason === PayoutPreflight::INSUFFICIENT_FUNDS) {
                PayoutFundsInsufficient::dispatch(
                    $claimed,
                    (string) $preflight->balance,
                    (string) $preflight->required,
                    (string) $preflight->walletCurrency,
                );
            }

            return Result::failed((string) $preflight->message);
        }

        $stateBefore = $claimed->payout_state;
        $errorBefore = $claimed->metadata['payout_error'] ?? null;

        // Saved before the POST: a callback for a new id finds the row, and a
        // sender that dies mid-send leaves it unknown instead of unsent.
        if (! $this->markSending($claimed, $orderId)) {
            return Result::failed('This withdrawal changed state while the payout was being checked. Nothing was sent.');
        }

        try {
            $receipt = $provider->send($request);
        } catch (PayoutRejectedException $e) {
            $written = $this->writeSendOutcome($claimed, 'rejected', [
                'payout_state' => PayoutState::Failed,
            ], ['payout_error' => $e->getMessage()], keepClaim: false);

            $this->audit($actor, 'withdrawal.send-payout', $claimed, PaymentStatus::Processing, PaymentStatus::Processing, [
                'outcome' => 'rejected', 'order_id' => $orderId, 'error' => $e->getMessage(),
            ]);

            TransactionLogger::withdrawalPayoutRejected($actor->id, $claimed->id, $orderId, $e->getMessage());

            if ($written) {
                WithdrawalPayoutFailed::dispatch($claimed, $e->getMessage());
            }

            return Result::failed('The provider refused the payout: '.$e->getMessage());
        } catch (PayoutOutcomeUnknownException $e) {
            return $this->markPayoutOutcomeUnknown($claimed, $actor, $orderId, $e->getMessage());
        } catch (PaymentProcessingException $e) {
            // The driver refused before posting: the row is unsent again.
            $this->writeSendOutcome($claimed, 'not-sent', [
                'payout_state' => $stateBefore,
            ], ['payout_error' => $errorBefore], keepClaim: false);

            return Result::failed($e->getMessage());
        } catch (Throwable $e) {
            // An unexpected exception after the POST may still have reached the
            // PSP — treated exactly like an unknown outcome: keep the claim,
            // block both resend and cancel until it is resolved.
            return $this->markPayoutOutcomeUnknown($claimed, $actor, $orderId, $e->getMessage());
        }

        $written = $this->writeSendOutcome($claimed, 'sent', [
            'payout_state' => PayoutState::Sent,
            'payout_reference' => $receipt->reference,
            'provider_payload' => $receipt->payload,
        ], ['payout_sent_at' => now()->toIso8601String(), 'payout_error' => null], keepClaim: false);

        $this->audit($actor, 'withdrawal.send-payout', $claimed, PaymentStatus::Processing, PaymentStatus::Processing, [
            'outcome' => 'sent', 'order_id' => $orderId, 'reference' => $receipt->reference,
        ]);

        TransactionLogger::withdrawalPayoutSent($actor->id, $claimed->id, $orderId, $receipt->reference);

        // Not announced when a callback already closed the row mid-send: the
        // customer has had WithdrawalMarkedPaid, and "sent" would follow it.
        if ($written) {
            WithdrawalPayoutSent::dispatch($claimed, $actor);
        }

        if (! $written && $claimed->payout_state === PayoutState::Failed) {
            return Result::failed('The provider accepted the payout and then reported it failed. Check the error before sending it again.');
        }

        // A "not unique" send resolves to the existing payout, which may
        // already be further along than sent.
        if ($receipt->state !== PayoutState::Sent) {
            $this->applyPayoutUpdate($claimed, $receipt, 'sync');
        }

        return Result::ok('Payout sent.', $claimed->refresh());
    }

    /**
     * Apply what the PSP reports about a payout — from a callback, a lookup,
     * or a send that resolved to an existing payout.
     *
     * `finished` closes the withdrawal as Succeeded and announces it exactly
     * like a manual markPaid(). `failed`/`refunded` leave it Processing for an
     * admin. Paid is final; a closed withdrawal is never reopened.
     *
     * @param  string  $source  `webhook` or `sync`
     * @param  PayoutState|null  $expectedState  when set, apply only if the locked row is still in this state
     *                                           with no fresh send claim (a decision made on a stale read)
     * @return bool whether the row changed
     */
    public function applyPayoutUpdate(Transaction $transaction, PayoutReceipt $receipt, string $source = 'webhook', ?PayoutState $expectedState = null): bool
    {
        /** @var array{0: Transaction, 1: ?PayoutState}|null $applied */
        $applied = DB::transaction(function () use ($transaction, $receipt, $source, $expectedState): ?array {
            $locked = $this->lockedWithdrawal($transaction);

            if (! $locked) {
                return null;
            }

            // The answer is about the order id the caller asked for. The row may
            // have gone out again since, and it says nothing about that payout.
            if ($locked->provider_transaction_id !== $transaction->provider_transaction_id) {
                TransactionLogger::withdrawalPayoutUpdateIgnored($locked->id, $locked->status->value, $locked->payout_state?->value, $receipt->rawStatus, $source);

                return null;
            }

            if ($expectedState !== null && ($locked->payout_state !== $expectedState || $this->transferClaim->hasFreshClaim($locked))) {
                TransactionLogger::withdrawalPayoutUpdateIgnored($locked->id, $locked->status->value, $locked->payout_state?->value, $receipt->rawStatus, $source);

                return null;
            }

            if ($locked->payout_state === PayoutState::Paid || $locked->status !== PaymentStatus::Processing) {
                if ($receipt->state === PayoutState::Paid && $locked->status !== PaymentStatus::Succeeded) {
                    TransactionLogger::withdrawalPaidAfterCancellation($locked->id, $locked->status->value, (string) $locked->provider_transaction_id);
                } else {
                    TransactionLogger::withdrawalPayoutUpdateIgnored($locked->id, $locked->status->value, $locked->payout_state?->value, $receipt->rawStatus, $source);
                }

                return null;
            }

            // A failed payout never goes back to in-flight: a late or
            // re-queued waiting/sending callback would otherwise block the
            // admin's resend and cancel. Failed → Paid still applies.
            if ($locked->payout_state === PayoutState::Failed && $receipt->state === PayoutState::Sent) {
                TransactionLogger::withdrawalPayoutUpdateIgnored($locked->id, $locked->status->value, $locked->payout_state->value, $receipt->rawStatus, $source);

                return null;
            }

            $from = $locked->payout_state;

            // Any write here also drops a leftover send claim: once the PSP has
            // answered, an unknown send is resolved and must not stay locked.
            $metadata = Arr::except($locked->metadata ?? [], [TransferClaim::METADATA_KEY, self::SENDING_KEY]);

            $attributes = [
                'payout_state' => $receipt->state,
                'provider_payload' => $receipt->payload,
            ];

            if ($receipt->reference !== null) {
                $attributes['payout_reference'] = $receipt->reference;
            }

            if ($receipt->state === PayoutState::Paid) {
                $attributes['status'] = PaymentStatus::Succeeded;
                $attributes['processed_at'] = $locked->processed_at ?? now();
                $metadata['payout_outcome'] = Arr::only($receipt->payload, [
                    'outcomeHash', 'outcomeHashLink', 'outcomeAmount', 'outcomeCurrency',
                    'merchantAmountUsdt', 'feePercent', 'networkFee',
                ]);
                $metadata['paid_at'] = now()->toIso8601String();
            }

            if ($receipt->state === PayoutState::Failed) {
                $metadata['payout_error'] = $receipt->error;
            }

            $attributes['metadata'] = $metadata;

            $locked->update($attributes);

            return [$locked, $from];
        });

        if ($applied === null) {
            return false;
        }

        [$row, $from] = $applied;

        if ($transaction !== $row) {
            $transaction->setRawAttributes($row->getAttributes(), true);
        }

        TransactionLogger::withdrawalPayoutUpdated($row->id, $from?->value, $row->payout_state->value, $receipt->rawStatus, $source);

        // Still Sent, but stuck until someone acts (typically KYC at Heropayments).
        if ($receipt->rawStatus === 'hold') {
            TransactionLogger::withdrawalPayoutOnHold($row->id, (string) $row->provider_transaction_id);
        }

        if ($from === $row->payout_state) {
            return true;
        }

        $system = new Actor(id: "system:{$row->providerName()}", guard: 'system');

        if ($row->payout_state === PayoutState::Paid) {
            $this->audit($system, 'withdrawal.payout-paid', $row, PaymentStatus::Processing, PaymentStatus::Succeeded, [
                'source' => $source, 'reference' => $row->payout_reference,
            ]);

            WithdrawalMarkedPaid::dispatch($row, $system);
        }

        if ($row->payout_state === PayoutState::Failed) {
            $this->audit($system, 'withdrawal.payout-failed', $row, PaymentStatus::Processing, PaymentStatus::Processing, [
                'source' => $source, 'error' => $receipt->error,
            ]);

            WithdrawalPayoutFailed::dispatch($row, (string) $receipt->error);
        }

        return true;
    }

    /**
     * Ask the PSP for a sent or unknown payout's status and apply it — the
     * admin "check status" action, and the fallback when callbacks stop.
     */
    public function syncPayout(Transaction $transaction, Actor $actor): Result
    {
        if ($transaction->type !== TransactionType::Withdrawal) {
            return Result::failed('This action is only for withdrawal transactions.');
        }

        if (! $transaction->payout_state?->isInFlight()) {
            return Result::failed('Only sent or unknown payouts can be checked.');
        }

        $provider = $this->payoutProvider($transaction);

        if (! $provider) {
            return Result::failed("The {$transaction->providerName()} connection cannot send payouts.");
        }

        $orderId = (string) $transaction->provider_transaction_id;

        try {
            $receipt = $this->lookupPayout($provider, $orderId, $transaction->payout_reference);
        } catch (PayoutOutcomeUnknownException $e) {
            $this->audit($actor, 'withdrawal.sync-payout', $transaction, $transaction->status, $transaction->status, [
                'order_id' => $orderId, 'found' => false, 'lookup_failed' => true, 'error' => $e->getMessage(),
            ]);

            return Result::failed("The provider lookup failed; nothing changed. {$e->getMessage()}");
        }

        if ($receipt === null) {
            $resolved = $this->failUnknownPayoutNotFound($transaction, $orderId);

            $this->audit($actor, 'withdrawal.sync-payout', $resolved ?? $transaction, $transaction->status, $transaction->status, array_merge(
                ['order_id' => $orderId, 'found' => false],
                $resolved !== null ? ['resolved' => 'failed'] : [],
            ));

            if ($resolved !== null) {
                TransactionLogger::withdrawalPayoutUpdated($resolved->id, PayoutState::Unknown->value, PayoutState::Failed->value, 'not_found', 'sync');

                WithdrawalPayoutFailed::dispatch($resolved, (string) $resolved->metadata['payout_error']);

                return Result::ok('No payout exists at the provider; marked failed so it can be resent or cancelled.', $resolved);
            }

            return Result::failed("No payout found for order {$orderId} at the provider.");
        }

        $from = $transaction->status;

        $this->applyPayoutUpdate($transaction, $receipt, 'sync');

        $this->audit($actor, 'withdrawal.sync-payout', $transaction, $from, $transaction->status, [
            'order_id' => $orderId, 'found' => true, 'provider_status' => $receipt->rawStatus,
        ]);

        return Result::ok("Payout status: {$receipt->rawStatus}.", $transaction);
    }

    /**
     * Resolve an unknown payout by naming the PSP's own id for it — for
     * providers that cannot look a payout up by our order id. The id is
     * looked up at the PSP before anything is written. If the PSP's receipt
     * names a different reference than the one typed, nothing is linked; the
     * reference stored is the PSP's own. What the PSP reports is then applied
     * like a sync, so an already-finished payout closes.
     *
     * Whether the transfer really belongs to this order is the driver's
     * lookup() to prove (e.g. Digiblox requires a matching user_note); this
     * method only trusts a receipt lookup() returned without throwing.
     */
    public function linkPayoutReference(Transaction $transaction, string $reference, Actor $actor): Result
    {
        $reference = trim($reference);

        if ($reference === '') {
            return Result::failed('Enter the provider transfer id.');
        }

        $refusal = $this->manualResolutionRefusal($transaction);

        if ($refusal !== null) {
            return Result::failed($refusal);
        }

        $provider = $this->payoutProvider($transaction);

        if (! $provider) {
            return Result::failed("The {$transaction->providerName()} connection cannot send payouts.");
        }

        $orderId = (string) $transaction->provider_transaction_id;

        try {
            $receipt = $this->lookupPayout($provider, $orderId, $reference);
        } catch (PayoutOutcomeUnknownException $e) {
            return Result::failed("Could not confirm transfer {$reference} at the provider; nothing changed. {$e->getMessage()}");
        }

        if ($receipt === null) {
            return Result::failed("The provider has no transfer {$reference}; nothing changed.");
        }

        $from = $transaction->status;

        // The receipt carries the PSP's own reference; never overwrite it with
        // what the admin typed.
        if ($receipt->reference !== null && $receipt->reference !== $reference) {
            return Result::failed("The provider answered with transfer {$receipt->reference}, not {$reference}; nothing was linked.");
        }

        $applied = $this->applyPayoutUpdate($transaction, new PayoutReceipt(
            reference: $receipt->reference ?? $reference,
            rawStatus: $receipt->rawStatus,
            state: $receipt->state,
            payload: $receipt->payload,
            error: $receipt->error,
        ), 'sync', PayoutState::Unknown);

        if (! $applied) {
            return Result::failed("The payout changed while checking transfer {$reference}; nothing was linked.");
        }

        $this->audit($actor, 'withdrawal.link-payout-reference', $transaction, $from, $transaction->status, [
            'order_id' => $orderId, 'reference' => $reference, 'provider_status' => $receipt->rawStatus,
        ]);

        TransactionLogger::withdrawalPayoutReferenceLinked($actor->id, $transaction->id, $orderId, $reference);

        return Result::ok("Linked transfer {$reference}. Payout status: {$receipt->rawStatus}.", $transaction);
    }

    /**
     * Resolve an unknown payout an admin has confirmed, at the PSP's own
     * dashboard, was never created. Failed is the state a resend or a cancel
     * starts from; a resend goes out under a new order id.
     */
    public function confirmPayoutNotSent(Transaction $transaction, Actor $actor, string $note): Result
    {
        $note = trim($note);

        if ($note === '') {
            return Result::failed('Explain how you confirmed the payout was never sent.');
        }

        $orderId = (string) $transaction->provider_transaction_id;
        $error = "Confirmed not sent by admin: {$note}";

        $row = DB::transaction(function () use ($transaction, $error): ?Transaction {
            $locked = $this->lockedWithdrawal($transaction);

            if (! $locked || $this->manualResolutionRefusal($locked) !== null) {
                return null;
            }

            $metadata = Arr::except($locked->metadata ?? [], [TransferClaim::METADATA_KEY, self::SENDING_KEY]);
            $metadata['payout_error'] = $error;

            $locked->update([
                'payout_state' => PayoutState::Failed,
                'metadata' => $metadata,
            ]);

            return $locked;
        });

        if ($row === null) {
            return Result::failed((string) ($this->manualResolutionRefusal($transaction->refresh()) ?? 'This payout can no longer be confirmed as not sent.'));
        }

        if ($transaction !== $row) {
            $transaction->setRawAttributes($row->getAttributes(), true);
        }

        $this->audit($actor, 'withdrawal.confirm-not-sent', $row, PaymentStatus::Processing, PaymentStatus::Processing, [
            'order_id' => $orderId, 'note' => $note,
        ]);

        TransactionLogger::withdrawalPayoutConfirmedNotSent($actor->id, $row->id, $orderId, $note);

        WithdrawalPayoutFailed::dispatch($row, $error);

        return Result::ok('Marked failed. The withdrawal can now be resent or cancelled.', $row);
    }

    /**
     * Why an unknown payout cannot be resolved by hand right now, or null.
     * A fresh claim means a send may still be in flight and its own result
     * decides the state.
     */
    private function manualResolutionRefusal(Transaction $transaction): ?string
    {
        if ($transaction->type !== TransactionType::Withdrawal) {
            return 'This action is only for withdrawal transactions.';
        }

        if ($transaction->status !== PaymentStatus::Processing || $transaction->payout_state !== PayoutState::Unknown) {
            return 'Only a Processing withdrawal whose payout outcome is unknown can be resolved by hand.';
        }

        if ($this->transferClaim->hasFreshClaim($transaction)) {
            return 'The send is still settling. Try again in a few minutes.';
        }

        return null;
    }

    /**
     * An unknown send the provider definitively never received is failed —
     * the admin's exit to resend or cancel. Only under the row lock, and only
     * while nothing is sending: a fresh claim means a send may be in flight
     * right now and its own result decides the state.
     *
     * @return Transaction|null the updated row; null when nothing changed
     */
    private function failUnknownPayoutNotFound(Transaction $transaction, string $orderId): ?Transaction
    {
        $row = DB::transaction(function () use ($transaction, $orderId): ?Transaction {
            $locked = $this->lockedWithdrawal($transaction);

            if (! $locked
                || $locked->status !== PaymentStatus::Processing
                || $locked->payout_state !== PayoutState::Unknown
                || (string) $locked->provider_transaction_id !== $orderId
                || $this->transferClaim->hasFreshClaim($locked)) {
                return null;
            }

            $metadata = Arr::except($locked->metadata ?? [], [TransferClaim::METADATA_KEY, self::SENDING_KEY]);
            $metadata['payout_error'] = "No payout found at the provider for order {$orderId} after an unknown send.";

            $locked->update([
                'payout_state' => PayoutState::Failed,
                'metadata' => $metadata,
            ]);

            return $locked;
        });

        if ($row !== null && $transaction !== $row) {
            $transaction->setRawAttributes($row->getAttributes(), true);
        }

        return $row;
    }

    /**
     * A fresh, locked read of the row — the caller's instance may be stale.
     * Call inside DB::transaction.
     */
    private function lockedWithdrawal(Transaction $transaction): ?Transaction
    {
        $model = Cashier::transactionModel();

        $locked = $model::query()
            ->withoutGlobalScopes($model::cashierBypassedScopes())
            ->whereKey($transaction->getKey())
            ->lockForUpdate()
            ->first();

        return $locked && $locked->type === TransactionType::Withdrawal ? $locked : null;
    }

    /**
     * Shared handling for a send whose outcome cannot be trusted — a declared
     * PayoutOutcomeUnknownException, or any other exception raised after the
     * POST. Either way the payout may have landed at the PSP: keep the claim,
     * mark the row Unknown, and refuse to resend or cancel until it is
     * resolved by a lookup, a webhook, or manual review.
     */
    private function markPayoutOutcomeUnknown(Transaction $claimed, Actor $actor, string $orderId, string $error): Result
    {
        $this->writeSendOutcome($claimed, 'unknown', [
            'payout_state' => PayoutState::Unknown,
        ], ['payout_error' => $error], keepClaim: true);

        $this->audit($actor, 'withdrawal.send-payout', $claimed, PaymentStatus::Processing, PaymentStatus::Processing, [
            'outcome' => 'unknown', 'order_id' => $orderId, 'error' => $error,
        ]);

        TransactionLogger::withdrawalPayoutOutcomeUnknown($actor->id, $claimed->id, $orderId, $error);

        WithdrawalPayoutOutcomeUnknown::dispatch($claimed, $orderId, $error);

        return Result::failed('Payout outcome unknown. Do not resend; use Check status, or retry after 10 minutes.');
    }

    /**
     * Whether a process may be posting this payout right now. A callback
     * waits for it; a marker past the window belongs to a sender that died.
     */
    public function isSending(Transaction $transaction): bool
    {
        $since = $transaction->metadata[self::SENDING_KEY] ?? null;

        return $since !== null
            && $this->transferClaim->hasFreshClaim($transaction)
            && Carbon::parse((string) $since)->gt(now()->subMinutes(self::SENDING_MINUTES));
    }

    /**
     * Save, under the row lock and keeping the send claim, that this payout is
     * about to be posted: unknown until its outcome is written, under the order
     * id it goes out with (a resend's replaced attempt is kept). Refreshes
     * `$claimed` in place.
     *
     * @return bool false when the row moved on since it was claimed (the
     *              provider reported an earlier attempt paid); nothing may be posted
     */
    private function markSending(Transaction $claimed, string $orderId): bool
    {
        $row = DB::transaction(function () use ($claimed, $orderId): ?Transaction {
            $locked = $this->lockedWithdrawal($claimed);

            if (! $locked
                || $locked->status !== PaymentStatus::Processing
                || $locked->payout_state !== $claimed->payout_state
                || $locked->provider_transaction_id !== $claimed->provider_transaction_id) {
                return null;
            }

            $locked->update($this->withAttempt($locked, $orderId, [
                'payout_state' => PayoutState::Unknown,
            ], [
                // Written again: a callback during the preflight drops the claim.
                TransferClaim::METADATA_KEY => now()->toIso8601String(),
                self::SENDING_KEY => now()->toIso8601String(),
                'payout_error' => 'The send started but its outcome was not saved.',
            ]));

            return $locked;
        });

        if ($row === null) {
            $claim = $claimed->metadata[TransferClaim::METADATA_KEY] ?? null;

            // Only our own claim: whoever moved the row on may hold a newer one.
            if (($claimed->refresh()->metadata[TransferClaim::METADATA_KEY] ?? null) === $claim) {
                $this->transferClaim->release($claimed);
            }

            return false;
        }

        $claimed->setRawAttributes($row->getAttributes(), true);

        return true;
    }

    /**
     * Write a send's outcome onto a freshly locked row, merging into its
     * current metadata rather than the copy read before the POST — a
     * callback may have landed in between. A row that is already Paid, no
     * longer Processing, reported failed meanwhile, or gone out again under
     * another order id is left alone. Refreshes `$claimed` in place.
     *
     * @param  string  $outcome  `sent`, `rejected`, `unknown` or `not-sent` — for the log
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $metadata
     * @param  bool  $keepClaim  true for an unknown outcome: the claim blocks resend and cancel
     * @return bool whether the row was written
     */
    private function writeSendOutcome(Transaction $claimed, string $outcome, array $attributes, array $metadata, bool $keepClaim): bool
    {
        $row = DB::transaction(function () use ($claimed, $outcome, $attributes, $metadata, $keepClaim): ?Transaction {
            $locked = $this->lockedWithdrawal($claimed);

            if (! $locked) {
                return null;
            }

            // markSending() left it unknown, so Failed was reported by the provider since.
            if (in_array($locked->payout_state, [PayoutState::Paid, PayoutState::Failed], true)
                || $locked->status !== PaymentStatus::Processing
                || $locked->provider_transaction_id !== $claimed->provider_transaction_id) {
                TransactionLogger::withdrawalPayoutUpdateIgnored($locked->id, $locked->status->value, $locked->payout_state?->value, $outcome, 'send');

                $claimed->setRawAttributes($locked->getAttributes(), true);

                return null;
            }

            $merged = Arr::except(array_merge($locked->metadata ?? [], $metadata), [self::SENDING_KEY]);

            if (! $keepClaim) {
                unset($merged[TransferClaim::METADATA_KEY]);
            }

            $locked->update(array_merge($attributes, ['metadata' => $merged]));

            return $locked;
        });

        if ($row === null) {
            return false;
        }

        $claimed->setRawAttributes($row->getAttributes(), true);

        return true;
    }

    private function canSendPayout(Transaction $transaction): bool
    {
        return in_array($transaction->payout_state, [null, PayoutState::Failed, PayoutState::Unknown], true);
    }

    private function payoutProvider(Transaction $transaction): ?SendsPayouts
    {
        try {
            $provider = ($this->connections ?? app(ConnectionRegistry::class))
                ->get($transaction->connection ?? $transaction->provider);
        } catch (Throwable) {
            return null;
        }

        return $provider instanceof SendsPayouts ? $provider : null;
    }

    /**
     * The payout for this order id (`$reference` is the stored payout_reference,
     * for providers that can only look up by their own id), or null only when the provider
     * definitively has none. A lookup that failed — including a provider that
     * lets a ConnectionException escape — throws: reading it as "not found"
     * would resend a payout that may have landed.
     *
     * @throws PayoutOutcomeUnknownException
     */
    private function lookupPayout(SendsPayouts $provider, string $orderId, ?string $reference = null): ?PayoutReceipt
    {
        try {
            return $provider->lookup($orderId, $reference);
        } catch (ConnectionException|RequestException $e) {
            throw new PayoutOutcomeUnknownException("Payout lookup failed for order {$orderId}: {$e->getMessage()}", previous: $e);
        }
    }

    /**
     * @throws PaymentProcessingException when the host stored no payout destination
     */
    private function payoutRequest(Transaction $transaction, string $orderId): PayoutRequest
    {
        $details = (array) ($transaction->withdrawal_details ?? []);
        $address = trim((string) ($details['payout_address'] ?? ''));
        $currency = trim((string) ($details['payout_currency'] ?? ''));

        if ($address === '' || $currency === '') {
            throw new PaymentProcessingException('This withdrawal has no payout_address / payout_currency in its details.');
        }

        $extraId = trim((string) ($details['payout_extra_id'] ?? ''));
        $email = trim((string) ($details['customer_email'] ?? ''));
        // The host's own customer id (e.g. the MT5 login) wins over the ledger
        // account, which a host that moves funds itself never sets.
        $customerId = trim((string) ($details['customer_id'] ?? ''));

        return new PayoutRequest(
            externalOrderId: $orderId,
            customerId: $customerId !== '' ? $customerId : (string) ($transaction->metadata['ledger_account'] ?? $transaction->user_id),
            amount: $this->payoutAmount($transaction, $details),
            currency: (string) $transaction->currency,
            payoutCurrency: strtolower($currency),
            payoutAddress: $address,
            payoutExtraId: $extraId === '' ? null : $extraId,
            customerEmail: $email === '' ? null : $email,
            beneficiary: $this->payoutBeneficiary($details),
        );
    }

    /**
     * The host's `beneficiary` details, for drivers that need the payee's
     * identity. Absent is null — most drivers never read it. Malformed
     * refuses the send for every driver: the host meant to send one.
     *
     * @param  array<string, mixed>  $details
     *
     * @throws PaymentProcessingException
     */
    private function payoutBeneficiary(array $details): ?PayoutBeneficiary
    {
        $data = $details['beneficiary'] ?? null;

        if ($data === null) {
            return null;
        }

        if (! is_array($data)) {
            throw new PaymentProcessingException("This withdrawal's beneficiary is invalid: it must be an object.");
        }

        try {
            return PayoutBeneficiary::fromArray($data);
        } catch (InvalidArgumentException $e) {
            throw new PaymentProcessingException("This withdrawal's beneficiary is invalid: {$e->getMessage()}");
        }
    }

    /**
     * What to send: the host's net `payout_amount` when it recorded one (a
     * payout fee taken from the customer), otherwise the whole withdrawal.
     *
     * A present but unusable value refuses the send. It never falls back to
     * the gross: the host recorded the key because it meant to send less.
     *
     * @param  array<string, mixed>  $details
     *
     * @throws PaymentProcessingException
     */
    private function payoutAmount(Transaction $transaction, array $details): string
    {
        $gross = (string) $transaction->amount;

        if (! array_key_exists('payout_amount', $details)) {
            return $gross;
        }

        $payout = trim((string) $details['payout_amount']);

        if (! preg_match('/^\d+(\.\d+)?$/', $payout)
            || bccomp($payout, '0', 8) <= 0
            || bccomp($payout, $gross, 8) > 0) {
            throw new PaymentProcessingException(
                "This withdrawal's payout_amount ({$payout}) must be a positive amount no greater than {$gross}.",
            );
        }

        return $payout;
    }

    /**
     * WD-<ULID> → WD-<ULID>-2 → WD-<ULID>-3, always from the first attempt's id.
     */
    private function nextAttemptId(Transaction $transaction): string
    {
        $attempts = $transaction->metadata['payout_attempts'] ?? [];
        $base = (string) ($attempts[0]['order_id'] ?? $transaction->provider_transaction_id);

        return $base.'-'.(count($attempts) + 2);
    }

    /**
     * The attributes for a new send attempt (see markSending()); when the
     * attempt uses a new order id, the previous attempt is appended to
     * `payout_attempts` and the row moves to the new id so callbacks still
     * correlate.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $metadata
     * @return array<string, mixed>
     */
    private function withAttempt(Transaction $transaction, string $orderId, array $attributes, array $metadata): array
    {
        $current = $transaction->metadata ?? [];

        if ($orderId !== $transaction->provider_transaction_id) {
            $current['payout_attempts'] = [...($current['payout_attempts'] ?? []), [
                'order_id' => $transaction->provider_transaction_id,
                'state' => $transaction->payout_state?->value,
                'error' => $current['payout_error'] ?? null,
                'at' => now()->toIso8601String(),
            ]];

            $attributes['provider_transaction_id'] = $orderId;
        }

        return array_merge($attributes, ['metadata' => array_merge($current, $metadata)]);
    }

    /**
     * Cancel a pending or processing withdrawal, returning any prior debit.
     *
     * @param  Actor|null  $actor  null when the customer cancels their own
     */
    public function cancel(Transaction $transaction, ?Actor $actor = null, int|string|null $ledgerAccount = null): Result
    {
        if ($transaction->type !== TransactionType::Withdrawal) {
            return Result::failed('This action is only for withdrawal transactions.');
        }

        if (! in_array($transaction->status, [PaymentStatus::Pending, PaymentStatus::Processing], true)) {
            return Result::failed('This withdrawal can no longer be cancelled.');
        }

        if ($transaction->payout_state?->isInFlight()) {
            return Result::failed('A payout for this withdrawal is in flight at the provider. Check its status before cancelling.');
        }

        $from = $transaction->status;
        $wasDebited = ! empty($transaction->mt5_ticket_number);

        $claimed = $this->transferClaim->acquire(
            $transaction,
            'withdrawal:cancel',
            expectedStatus: $from,
            requireNoTicket: false,
        );

        if (! $claimed) {
            return Result::failed('This withdrawal is currently being processed. Try again shortly.');
        }

        // Re-check under the lock: a send may have settled since this instance was loaded.
        if ($claimed->payout_state?->isInFlight()) {
            $this->transferClaim->release($claimed);

            return Result::failed('A payout for this withdrawal is in flight at the provider. Check its status before cancelling.');
        }

        $cancelTicket = null;

        if ($wasDebited) {
            $account = $ledgerAccount ?? $claimed->metadata['ledger_account'] ?? null;

            if (! $account) {
                $this->transferClaim->release($claimed);

                return Result::failed('No ledger account is associated with this withdrawal.');
            }

            $refund = $this->ledger->correct(
                account: $account,
                amount: (float) $claimed->amount,
                currency: (string) $claimed->currency,
                comment: $claimed->mt5CancelComment(),
            );

            if (! $refund) {
                TransactionLogger::withdrawalCancelMt5ReversalFailed(
                    (int) ($actor->id ?? $claimed->user_id),
                    $claimed->id,
                    (int) $account,
                    (float) $claimed->amount,
                );

                $this->transferClaim->release($claimed);

                return Result::failed('Unable to cancel the withdrawal.');
            }

            $this->ledger->refresh($account);
            $cancelTicket = $refund->ticket;
        }

        $this->transferClaim->settle($claimed, [
            'status' => PaymentStatus::Canceled,
            'failed_at' => now(),
            'processed_at' => null,
            'error_message' => $actor === null ? 'Cancelled by user' : 'Cancelled by admin',
            'metadata' => array_merge($claimed->metadata ?? [], [
                'cancel_ledger_ticket' => $cancelTicket,
                'cancelled_at' => now()->toIso8601String(),
                'cancelled_by' => $actor?->id ?? $claimed->user_id,
            ]),
        ]);

        if ($actor !== null) {
            $this->audit($actor, 'withdrawal.cancel', $claimed, $from, PaymentStatus::Canceled, ['refunded' => $wasDebited]);
        }

        TransactionLogger::withdrawalCancelledByUser(
            (int) ($actor->id ?? $claimed->user_id),
            $claimed->id,
            (float) $claimed->amount,
            $wasDebited,
        );

        WithdrawalCancelled::dispatch($claimed, $actor);

        return Result::ok('Withdrawal cancelled.', $claimed);
    }

    /**
     * Legacy submit-time debit, with rollback when the ledger refuses.
     */
    private function debitAtSubmission(Transaction $transaction, WithdrawalRequestData $data): void
    {
        $account = $data->ledgerAccount;

        if (! $account) {
            $transaction->delete();

            throw new RuntimeException('A ledger account is required to process the withdrawal.');
        }

        $ticket = $this->ledger->debit(
            account: $account,
            amount: (float) $transaction->amount,
            currency: (string) $transaction->currency,
            comment: $transaction->mt5Comment(),
        );

        if (! $ticket) {
            TransactionLogger::mt5WithdrawalFailedForWithdrawalRequest(
                (int) $transaction->user_id,
                (int) $account,
                (float) $transaction->amount,
            );

            $transaction->delete();

            throw new RuntimeException('Unable to deduct funds from the ledger account.');
        }

        $transaction->update([
            'mt5_ticket_number' => $ticket->ticket,
            'executed_at' => now(),
        ]);

        $this->ledger->refresh($account);
    }

    /**
     * Append the audit row (PCI DSS 10.2.1) and announce it.
     *
     * @param  array<string, mixed>  $context
     */
    private function audit(
        Actor $actor,
        string $action,
        Transaction $transaction,
        PaymentStatus $from,
        PaymentStatus $to,
        array $context = [],
    ): void {
        $record = AdminAction::query()->create([
            'actor_id' => (string) $actor->id,
            'actor_guard' => $actor->guard,
            'action' => $action,
            'transaction_id' => $transaction->id,
            'from_status' => $from->value,
            'to_status' => $to->value,
            'context' => $context,
            'ip' => $actor->ip,
            'created_at' => now(),
        ]);

        AdminActionRecorded::dispatch($record);
    }
}
