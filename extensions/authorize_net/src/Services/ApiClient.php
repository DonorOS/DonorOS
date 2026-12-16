<?php

declare(strict_types=1);

namespace DonorOS\AuthorizeNet\Services;

use App\Exceptions\GatewayUnavailableException;
use DonorOS\AuthorizeNet\Data\Credentials;
use DonorOS\AuthorizeNet\Data\Reply;
use DonorOS\AuthorizeNet\Enums\Environment;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use XMLWriter;

/**
 * Speaks to Authorize.net's API, in XML over Laravel's HTTP client.
 *
 * XML is used and not JSON because every amount in it is text. A request is
 * a list of elements in the order Authorize.net's schema gives them, which
 * the API insists on. A failure is a `GatewayUnavailableException` whose
 * message is safe to show: it never holds a credential.
 */
final class ApiClient
{
    private const string XMLNS = 'AnetApi/xml/v1/schema/AnetApiSchema.xsd';

    /**
     * Codes that mean the credentials are wrong.
     */
    private const array NOT_ACCEPTED = ['E00005', 'E00006', 'E00007'];

    /**
     * Codes that mean the credentials are right and the account may not do
     * what was asked, each with what Authorize.net's reference says of it.
     */
    private const array NOT_ALLOWED = [
        'E00008' => 'Authorize.net says this account, or its API user, is not active (E00008). Check the account at Authorize.net.',
        'E00009' => 'Authorize.net says this account is in Test Mode, so it cannot do what was asked (E00009). Turn Test Mode off at Authorize.net.',
        'E00010' => 'Authorize.net says this account does not have permission to use its API (E00010). Check what the account is allowed at Authorize.net.',
        'E00011' => 'Authorize.net says this account does not have permission for what was asked (E00011). Check what the account is allowed at Authorize.net.',
    ];

    public function __construct(
        private readonly Credentials $credentials,
        private readonly Factory $http,
        private readonly int $timeout = 20,
        private readonly int $connectTimeout = 5,
    ) {}

    /**
     * Make a request, and give back the answer whether Authorize.net did
     * what was asked or refused. Use it where a refusal has a meaning of its
     * own, such as a record that already exists.
     *
     * @param  string  $request  The request's name, such as `getTransactionDetailsRequest`.
     * @param  array<string, mixed>  $elements  What follows the credentials, in the schema's order. A list repeats its element.
     *
     * @throws GatewayUnavailableException When Authorize.net is not connected, or gives no answer that can be read.
     */
    public function send(string $request, array $elements = []): Reply
    {
        $environment = $this->environment();

        $document = $this->document($request, [
            'merchantAuthentication' => [
                'name' => $this->credentials->loginId,
                'transactionKey' => $this->credentials->transactionKey,
            ],
            ...$elements,
        ]);

        try {
            $response = $this->http
                ->timeout($this->timeout)
                ->connectTimeout($this->connectTimeout)
                ->accept('text/xml')
                ->withBody($document, 'text/xml')
                ->post($environment->apiUrl());
        } catch (ConnectionException $exception) {
            throw new GatewayUnavailableException('Authorize.net could not be reached. Try again shortly.', previous: $exception);
        }

        if (! $response->successful()) {
            throw new GatewayUnavailableException("Authorize.net answered with an error (HTTP {$response->status()}). Try again shortly.");
        }

        return Reply::read($response->body())
            ?? throw new GatewayUnavailableException('Authorize.net sent an answer that could not be read. Try again shortly.');
    }

    /**
     * Make a request that Authorize.net is expected to carry out.
     *
     * @param  array<string, mixed>  $elements
     *
     * @throws GatewayUnavailableException When it does not, for any reason.
     */
    public function ask(string $request, array $elements = []): Reply
    {
        $reply = $this->send($request, $elements);

        if (! $reply->isOk()) {
            throw $this->refusal($reply);
        }

        return $reply;
    }

    /**
     * Read a webhook notification back by its identifier.
     *
     * @return array<array-key, mixed>
     *
     * @throws GatewayUnavailableException
     */
    public function notification(string $notificationId): array
    {
        $environment = $this->environment();

        try {
            $response = $this->http
                ->timeout($this->timeout)
                ->connectTimeout($this->connectTimeout)
                ->acceptJson()
                ->withBasicAuth($this->credentials->loginId, $this->credentials->transactionKey)
                ->get($environment->notificationUrl($notificationId));
        } catch (ConnectionException $exception) {
            throw new GatewayUnavailableException('Authorize.net could not be reached. Try again shortly.', previous: $exception);
        }

        if (in_array($response->status(), [401, 403], true)) {
            throw new GatewayUnavailableException($this->notAccepted());
        }

        if ($response->status() === 404) {
            throw new GatewayUnavailableException('Authorize.net no longer keeps this notification, so it cannot be worked again.');
        }

        if (! $response->successful()) {
            throw new GatewayUnavailableException("Authorize.net answered with an error (HTTP {$response->status()}). Try again shortly.");
        }

        $notification = json_decode(trim($response->body(), "\xEF\xBB\xBF \t\r\n"), true);

        return is_array($notification)
            ? $notification
            : throw new GatewayUnavailableException('Authorize.net sent an answer that could not be read. Try again shortly.');
    }

    /**
     * A refusal as an exception, in words that are safe to show.
     * Authorize.net's own words are kept unless they repeat a credential.
     */
    public function refusal(Reply $reply): GatewayUnavailableException
    {
        $code = $reply->code();

        if (in_array($code, self::NOT_ACCEPTED, true)) {
            return new GatewayUnavailableException($this->notAccepted());
        }

        if (isset(self::NOT_ALLOWED[$code])) {
            return new GatewayUnavailableException(self::NOT_ALLOWED[$code]);
        }

        $words = rtrim(trim((string) preg_replace('/[\p{C}\s]+/u', ' ', (string) $reply->message())), '.');
        $said = $words === '' || $this->holdsCredential($words) ? '' : ': '.mb_substr($words, 0, 200);

        return new GatewayUnavailableException(
            'Authorize.net refused the request'.$said.($code === null ? '.' : " ({$code})."),
        );
    }

    /**
     * @throws GatewayUnavailableException
     */
    private function environment(): Environment
    {
        if ($this->credentials->loginId === '' || $this->credentials->transactionKey === '') {
            throw new GatewayUnavailableException(
                'Authorize.net is not connected yet. Set AUTHORIZE_NET_LOGIN_ID and AUTHORIZE_NET_TRANSACTION_KEY in the environment.',
            );
        }

        return $this->credentials->environment
            ?? throw new GatewayUnavailableException('AUTHORIZE_NET_ENVIRONMENT must be "production" or "sandbox".');
    }

    private function notAccepted(): string
    {
        return 'Authorize.net did not accept the API Login ID and Transaction Key. Check AUTHORIZE_NET_LOGIN_ID, AUTHORIZE_NET_TRANSACTION_KEY, and AUTHORIZE_NET_ENVIRONMENT.';
    }

    private function holdsCredential(string $words): bool
    {
        return array_any(
            [$this->credentials->loginId, $this->credentials->transactionKey, $this->credentials->signatureKey],
            fn (string $credential): bool => $credential !== '' && str_contains($words, $credential),
        );
    }

    /**
     * @param  array<string, mixed>  $elements
     */
    private function document(string $request, array $elements): string
    {
        $writer = new XMLWriter;
        $writer->openMemory();
        $writer->startDocument('1.0', 'utf-8');
        $writer->startElement($request);
        $writer->writeAttribute('xmlns', self::XMLNS);
        $this->write($writer, $elements);
        $writer->endElement();
        $writer->endDocument();

        return $writer->outputMemory();
    }

    /**
     * @param  array<array-key, mixed>  $elements
     */
    private function write(XMLWriter $writer, array $elements): void
    {
        foreach ($elements as $name => $value) {
            $items = is_array($value) && array_is_list($value) ? $value : [$value];

            foreach ($items as $item) {
                if ($item === null) {
                    continue;
                }

                $writer->startElement((string) $name);

                if (is_array($item)) {
                    $this->write($writer, $item);
                } elseif (is_bool($item)) {
                    $writer->text($item ? 'true' : 'false');
                } elseif (is_scalar($item)) {
                    $writer->text($this->clean((string) $item));
                }

                $writer->endElement();
            }
        }
    }

    /**
     * Text as XML can carry it: whole characters, and none of the control
     * characters XML has no way to write.
     */
    private function clean(string $text): string
    {
        return (string) preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', mb_scrub($text, 'UTF-8'));
    }
}
