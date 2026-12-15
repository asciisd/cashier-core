<?php

declare(strict_types=1);

namespace Asciisd\CashierCore\Drivers\Digiblox;

use Asciisd\CashierCore\Exceptions\PaymentProcessingException;
use Asciisd\CashierCore\Exceptions\PayoutOutcomeUnknownException;
use Asciisd\CashierCore\Exceptions\PayoutRejectedException;
use Asciisd\CashierCore\Support\PspHttp;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;

/**
 * Centralized Transfer — crypto withdrawals.
 *
 * Three facts shape this class. The endpoint has no idempotency key, so a
 * second POST after the first advances past QUEUED creates an independent
 * second withdrawal. There is no sandbox, so the first live run moves real
 * money. And the API validates neither the amount format nor the destination
 * address — malformed input is accepted, not rejected. Everything below is a
 * consequence of one of those three.
 */
class DigibloxTransferService
{
    /**
     * Fixed reporting values. The spec is explicit that these are used for
     * internal fiat-value reporting, are not re-derived by the platform, and
     * must be sent exactly as given — never computed.
     */
    private const INITIAL_RATE = '1.00';

    private const INITIAL_RATE_CURRENCY_ID = 'bkE0RmNjbEhCUmc9';

    private const MAX_NOTE_LENGTH = 255;

    /**
     * A strict decimal-string pattern, stricter than is_numeric(). PHP 8.3+
     * bcmath requires a "well-formed numeric string" for bccomp(); is_numeric()
     * accepts whitespace-padding and scientific notation ("2.5e1"), both of
     * which crash bccomp() with an uncaught ValueError. Applied only after
     * trimming, so surrounding whitespace is not itself a rejection reason.
     */
    private const NUMERIC_PATTERN = '/^-?\d+(\.\d+)?$/';

    private DigibloxClient $client;

    /** @param array<string, mixed> $config */
    public function __construct(private readonly array $config)
    {
        $this->client = DigibloxClient::fromConfig($config);
    }

    /**
     * Every refusal that can be decided before calling Digiblox: the switch,
     * the cap, the amount format and the address. Nothing is sent by this
     * method; the payout preflight calls it so an admin sees the refusal
     * before a send claim is taken.
     *
     * @return string the trimmed amount
     *
     * @throws PaymentProcessingException
     */
    public function assertSendable(string $amount, string $toAddress): string
    {
        if (! (bool) ($this->config['withdrawals_enabled'] ?? false)) {
            throw new PaymentProcessingException(
                'Digiblox withdrawals are disabled. Set withdrawals_enabled once the flow is proven.',
            );
        }

        // The API accepts non-numeric and malformed amount strings without
        // complaint, so the guard has to live here. Trim first — whitespace
        // carries no meaning, and rejecting a stray space (an ordinary
        // config/.env typo) would turn a typo into an outage. Then require a
        // strict decimal pattern rather than is_numeric(): PHP 8.3+ bcmath
        // demands a "well-formed numeric string", which is stricter than
        // is_numeric() — " 100" and "2.5e1" both pass is_numeric() but crash
        // bccomp() below with an uncaught ValueError instead of the graceful
        // PaymentProcessingException this whole class exists to guarantee.
        $amount = trim($amount);

        if (! preg_match(self::NUMERIC_PATTERN, $amount) || (float) $amount <= 0) {
            throw new PaymentProcessingException('Digiblox withdrawal amount must be a positive number.');
        }

        // Fail CLOSED, not open. A missing key, null, '' or a non-numeric
        // string must never be treated as "no cap" — that is indistinguishable
        // from "unlimited" and this is the one guard bounding a first live run
        // against production credentials with no sandbox. Any of those is a
        // configuration error: refuse to send rather than guess.
        $capRaw = $this->config['withdrawal_max_amount'] ?? null;
        $cap = $capRaw === null ? '' : trim((string) $capRaw);

        if ($cap === '' || ! preg_match(self::NUMERIC_PATTERN, $cap)) {
            throw new PaymentProcessingException(
                'Digiblox withdrawals are enabled but no valid withdrawal_max_amount is configured. Refusing to send.',
            );
        }

        // A cap of zero blocks everything — it is not "no cap".
        if (bccomp($cap, '0', 18) <= 0) {
            throw new PaymentProcessingException(
                sprintf('Digiblox withdrawal cap is configured as %s, which blocks all withdrawals.', $cap),
            );
        }

        // Compare as strings via bcmath, not by casting to float — this is
        // money, and crypto assets carry up to 18 decimals.
        if (bccomp($amount, $cap, 18) > 0) {
            throw new PaymentProcessingException(
                sprintf('Withdrawal of %s exceeds the configured cap of %s.', $amount, $cap),
            );
        }

        // Likewise: the API performs no address format or checksum check.
        if (trim($toAddress) === '') {
            throw new PaymentProcessingException('Digiblox withdrawal requires a destination address.');
        }

        return $amount;
    }

    /**
     * @return array{id: string, status: string}
     */
    public function create(
        string $amount,
        string $toAddress,
        string $network,
        string $asset,
        ?string $note = null,
    ): array {
        $amount = $this->assertSendable($amount, $toAddress);

        $body = array_filter([
            'amount' => $amount,
            'toAddress' => trim($toAddress),
            'network' => strtoupper($network),
            'asset' => strtoupper($asset),
            'initial_rate' => self::INITIAL_RATE,
            'initial_rate_currency_id' => self::INITIAL_RATE_CURRENCY_ID,
            // The one free-text field on the API, and the only way to carry our
            // own reference into Digiblox's treasury exports. mb_substr, not
            // substr: a byte-offset cut can split a multi-byte character,
            // leaving a note Guzzle then rejects with "Malformed UTF-8" — a
            // TypeError, not the graceful PaymentProcessingException this
            // class exists to guarantee.
            'user_note' => $note !== null ? mb_substr($note, 0, self::MAX_NOTE_LENGTH) : null,
        ], fn ($value) => $value !== null);

        // Resolved before the POST so an auth failure — which sends nothing —
        // is never mistaken for an inconclusive transfer.
        $token = $this->client->authToken();

        try {
            $response = PspHttp::client()
                ->withToken($token)
                ->acceptJson()
                ->post($this->baseUrl().'/gateway/api/v1/v3/transfers/centralized', $body);
        } catch (ConnectionException|RequestException $e) {
            throw new PayoutOutcomeUnknownException(
                'Digiblox did not answer the withdrawal request ('.$e->getMessage().'). The transfer may or may not '
                .'have been created — do NOT retry. Find it in the Digiblox dashboard by its note before any action.',
                previous: $e,
            );
        }

        // 202 Accepted, not 200.
        $status = $response->status();

        // A superseded token reads back as 401; forget it so the next call
        // re-mints instead of reusing it until its TTL expires. The 401 is
        // still a rejection: the request was refused before anything was made.
        if ($status === 401) {
            $this->client->forgetToken();
        }

        if ($status === 202) {
            $id = (string) ($response->json('id') ?? '');

            // The id is the only handle for polling status later. A 202 with
            // no id means the transfer may have been created but is now
            // untrackable — that is exactly as dangerous as a 5xx, so it gets
            // the same "do not retry" treatment, not a silent empty string.
            if ($id === '') {
                throw new PayoutOutcomeUnknownException(
                    'Digiblox returned 202 Accepted with no transfer id. A withdrawal may have been created — '
                    .'do NOT retry this request. Poll transfer status (§6.2) before taking any further action.',
                );
            }

            return [
                'id' => $id,
                'status' => (string) ($response->json('status') ?? 'QUEUED'),
            ];
        }

        // The spec is explicit: on a 5xx, "the transfer may or may not have
        // been created — check its status before retrying." A caller that
        // catches broadly and retries risks a duplicate withdrawal, and there
        // is no idempotency key to save it. Make the ambiguity unmissable.
        if ($status >= 500) {
            throw new PayoutOutcomeUnknownException(
                sprintf(
                    'Digiblox returned a server error (%d) for the withdrawal request. The transfer may or may '
                    .'not have been created — do NOT retry. Poll transfer status (§6.2) before taking any further '
                    .'action. Response: %s',
                    $status,
                    trim($response->body()),
                ),
            );
        }

        // Any other 2xx (or a 3xx) is undocumented: a transfer may exist.
        if ($status < 400) {
            throw new PayoutOutcomeUnknownException(sprintf(
                'Digiblox answered the withdrawal request with an unexpected %d. The transfer may or may not have been '
                .'created — do NOT retry. Response: %s',
                $status,
                trim($response->body()),
            ));
        }

        // Only 400, 401, 403 and 422 are documented clean rejections: Digiblox
        // validated the request before creating anything, so nothing exists
        // and it is safe to correct and resend. Any other 4xx (409, 429, 408 …)
        // is undocumented for this endpoint, so a transfer may exist.
        if (in_array($status, [400, 401, 403, 422], true)) {
            throw new PayoutRejectedException(
                'Digiblox rejected the withdrawal; no transfer was created: '.trim($response->body()),
            );
        }

        throw new PayoutOutcomeUnknownException(sprintf(
            'Digiblox answered the withdrawal request with an unexpected %d. The transfer may or may not have been '
            .'created — do NOT retry. Response: %s',
            $status,
            trim($response->body()),
        ));
    }

    /**
     * Poll a transfer.
     *
     * Note the path: creation posts to /gateway/api/v1/v3/transfers/centralized
     * but the status route has no /v3 segment. That asymmetry is in the API,
     * not a typo here.
     *
     * Because there is no idempotency key, this is also the only safe way to
     * resolve an inconclusive create: poll before you retry, never retry blind.
     *
     * The id is percent-encoded for the URL path only — Digiblox ids are
     * double base64 over the standard alphabet, which includes "/" and "+";
     * an unescaped "/" would split the path and misroute the request. This
     * is transport encoding, not a transformation of the id value.
     *
     * @return array{status: string, mapped: \Asciisd\CashierCore\Enums\PaymentStatus, tx_hash: ?string, raw: array<string, mixed>}
     */
    public function status(string $transferId): array
    {
        $response = PspHttp::idempotent()
            ->withToken($this->client->authToken())
            ->acceptJson()
            ->get($this->baseUrl().'/gateway/api/v1/transfers/'.rawurlencode($transferId));

        if ($response->status() === 401) {
            $this->client->forgetToken();
        }

        // Every non-2xx is treated uniformly, including 404. The spec says a
        // 404 means the id does not exist OR is not visible to this caller —
        // there is no spec-backed basis for reading that as "no transfer was
        // created, safe to retry". Do not add a special case here: a false
        // safe-retry signal on this path is exactly the double-send this
        // class exists to prevent.
        if (! $response->successful()) {
            throw new PaymentProcessingException(
                'Digiblox transfer lookup failed: '.trim($response->body()),
            );
        }

        $transfer = (array) ($response->json('api_data.transfer') ?? []);
        $status = (string) ($transfer['status'] ?? '');

        return [
            'status' => $status,
            'mapped' => (new DigibloxAdapter)->mapTransferStatus($status),
            'tx_hash' => isset($transfer['tx_hash']) ? (string) $transfer['tx_hash'] : null,
            'raw' => $transfer,
        ];
    }

    private function baseUrl(): string
    {
        return rtrim((string) ($this->config['base_url'] ?? 'https://app.digiblox.io'), '/');
    }
}
