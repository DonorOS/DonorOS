<?php

declare(strict_types=1);

namespace DonorOS\AuthorizeNet\Testing;

use Closure;
use DonorOS\AuthorizeNet\Data\Reply;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Stands in for Authorize.net in a test. Every request the driver makes is
 * kept, and answered only with what the test prepared: a request nobody
 * prepared for fails the test, so nothing ever reaches the network.
 *
 * It answers as Authorize.net does: in XML, with a refusal when the
 * credentials are not the ones it knows.
 */
final class FakeAuthorizeNet
{
    public const string LOGIN_ID = 'donoros-login-id';

    public const string TRANSACTION_KEY = 'donoros-transaction-key';

    public const string SIGNATURE_KEY = '0F1E2D3C4B5A69788796A5B4C3D2E1F00F1E2D3C4B5A69788796A5B4C3D2E1F00F1E2D3C4B5A69788796A5B4C3D2E1F00F1E2D3C4B5A69788796A5B4C3D2E1F0';

    private const string XMLNS = 'AnetApi/xml/v1/schema/AnetApiSchema.xsd';

    /**
     * Every request made so far, by name.
     *
     * @var list<string>
     */
    private array $sent = [];

    /**
     * The last request made under each name, as it was sent.
     *
     * @var array<string, Reply>
     */
    private array $asked = [];

    /**
     * Requests the test prepared no answer for.
     *
     * @var list<string>
     */
    private array $unprepared = [];

    /** @var array<string, Closure(Reply): string> */
    private array $answers = [];

    /** @var array<string, array<string, mixed>> */
    private array $transactions = [];

    /** @var array<string, array<string, mixed>> */
    private array $notifications = [];

    private bool $isOffline = false;

    private ?int $failsWith = null;

    private function __construct(
        private readonly ?TestCase $test,
    ) {}

    /**
     * Put a stand-in in place of Authorize.net, connected as an operator
     * would connect the real one. A request to anywhere else fails the test.
     *
     * @param  TestCase|null  $test  The test, which `deliver()` posts webhooks through.
     */
    public static function install(?TestCase $test = null): self
    {
        $fake = new self($test);

        Http::preventStrayRequests();
        Http::fake(fn (Request $request): ?PromiseInterface => $fake->answer($request));

        self::connect();

        return $fake;
    }

    /**
     * Set what an operator sets in the environment. An empty value leaves
     * that setting unset.
     */
    public static function connect(
        string $loginId = self::LOGIN_ID,
        string $transactionKey = self::TRANSACTION_KEY,
        string $signatureKey = self::SIGNATURE_KEY,
        string $environment = 'sandbox',
    ): void {
        config([
            'donoros-authorize-net.login_id' => $loginId,
            'donoros-authorize-net.transaction_key' => $transactionKey,
            'donoros-authorize-net.signature_key' => $signatureKey,
            'donoros-authorize-net.environment' => $environment,
        ]);
    }

    /**
     * Prepare the answer to a request, such as `getHostedPaymentPageRequest`.
     *
     * @param  array<string, mixed>|Closure(Reply): array<string, mixed>  $elements  What follows the result in the answer, or a closure that is given the request and returns it.
     */
    public function respond(string $request, array|Closure $elements = []): self
    {
        $this->answers[$request] = fn (Reply $asked): string => $this->xml(
            self::responseName($request),
            [...self::result('Ok', 'I00001', 'Successful.'), ...($elements instanceof Closure ? $elements($asked) : $elements)],
        );

        return $this;
    }

    /**
     * Have Authorize.net refuse a request with one of its codes.
     */
    public function refuse(string $request, string $code, string $text): self
    {
        $this->answers[$request] = fn (): string => $this->xml(self::responseName($request), self::result('Error', $code, $text));

        return $this;
    }

    /**
     * Answer a request with a body that is not XML, as a proxy in the way
     * sometimes does.
     */
    public function respondWithText(string $request, string $body): self
    {
        $this->answers[$request] = fn (): string => $body;

        return $this;
    }

    /**
     * Go back to the usual answer to a request, after a refusal or another
     * answer was prepared for it.
     */
    public function forget(string $request): self
    {
        unset($this->answers[$request]);

        return $this;
    }

    /**
     * Prepare the form token of a hosted payment page.
     */
    public function hostedPage(string $token = 'form-token-from-authorize-net'): self
    {
        return $this->respond('getHostedPaymentPageRequest', ['token' => $token]);
    }

    /**
     * Prepare a transaction, as `getTransactionDetailsRequest` reports it:
     * by default a card payment of $50.00 that was approved and captured.
     *
     * @param  array{
     *     type?: string,
     *     status?: string,
     *     responseCode?: string,
     *     reasonCode?: string,
     *     invoiceNumber?: string|null,
     *     refTransId?: string|null,
     *     subscriptionId?: string|null,
     *     payNum?: int|null,
     *     authAmount?: string,
     *     settleAmount?: string,
     *     submitTimeUTC?: string,
     *     paidBy?: 'card'|'bank',
     *     email?: string|null,
     *     firstName?: string|null,
     *     lastName?: string|null,
     * }  $fields
     */
    public function transaction(string $id, array $fields = []): self
    {
        $this->transactions[$id] = [...($this->transactions[$id] ?? []), ...$fields];

        return $this;
    }

    /**
     * Prepare a notification to be read back by its identifier.
     *
     * @param  array<string, mixed>  $notification
     */
    public function notification(array $notification): self
    {
        $id = $notification['notificationId'] ?? null;

        if (! is_string($id)) {
            throw new LogicException('A notification has an identifier.');
        }

        $this->notifications[$id] = $notification;

        return $this;
    }

    /**
     * Fail every request as if Authorize.net could not be reached.
     */
    public function goOffline(bool $isOffline = true): self
    {
        $this->isOffline = $isOffline;

        return $this;
    }

    /**
     * Answer every request with an HTTP error, or stop doing so.
     */
    public function failWith(?int $status): self
    {
        $this->failsWith = $status;

        return $this;
    }

    /**
     * Post a notification to the webhook as Authorize.net does, signed.
     *
     * @param  array<string, mixed>  $notification
     * @param  string|null  $signature  The signature header to send in place of the right one.
     * @return TestResponse<Response>
     */
    public function deliver(array $notification, ?string $signature = null): TestResponse
    {
        if ($this->test === null) {
            throw new LogicException('Pass the test to FakeAuthorizeNet::install() to deliver a webhook through it.');
        }

        $body = AuthorizeNetEvents::body($notification);

        return $this->test->call('POST', '/webhooks/authorize_net', content: $body, server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_ANET_SIGNATURE' => $signature ?? AuthorizeNetEvents::signature($body),
        ]);
    }

    /**
     * The requests made so far, by name, such as
     * `getTransactionDetailsRequest`.
     *
     * @return list<string>
     */
    public function sent(): array
    {
        return $this->sent;
    }

    /**
     * The last request made under a name, as it was sent.
     */
    public function asked(string $request): ?Reply
    {
        return $this->asked[$request] ?? null;
    }

    /**
     * The settings sent with the last request under a name, each decoded
     * from the JSON Authorize.net takes it as.
     *
     * @return array<string, array<string, mixed>>
     */
    public function settings(string $request): array
    {
        $settings = [];

        foreach ($this->asked($request)?->all('hostedPaymentSettings.setting') ?? [] as $setting) {
            $value = json_decode((string) $setting->text('settingValue'), true);
            $settings[(string) $setting->text('settingName')] = is_array($value) ? $value : [];
        }

        return $settings;
    }

    /**
     * The requests no answer was prepared for. A test ends with none.
     *
     * @return list<string>
     */
    public function unprepared(): array
    {
        return $this->unprepared;
    }

    private function answer(Request $request): ?PromiseInterface
    {
        $host = (string) parse_url($request->url(), PHP_URL_HOST);
        $path = (string) parse_url($request->url(), PHP_URL_PATH);

        if (! str_ends_with($host, '.authorize.net')) {
            return null;
        }

        if ($this->isOffline) {
            $this->sent[] = 'offline';

            return Http::failedConnection()($request);
        }

        if ($this->failsWith !== null) {
            $this->sent[] = "HTTP {$this->failsWith}";

            return Http::response('Service Unavailable', $this->failsWith);
        }

        if (str_starts_with($path, '/rest/v1/notifications/')) {
            return $this->answerNotification($request, rawurldecode(substr($path, strlen('/rest/v1/notifications/'))));
        }

        $asked = Reply::read($request->body());
        $name = $asked?->name() ?? 'a request that is not XML';
        $this->sent[] = $name;

        if ($asked === null) {
            return $this->xmlResponse($this->xml('ErrorResponse', self::result('Error', 'E00003', 'The request could not be parsed.')));
        }

        $this->asked[$name] = $asked;

        if ($asked->text('merchantAuthentication.name') !== self::LOGIN_ID || $asked->text('merchantAuthentication.transactionKey') !== self::TRANSACTION_KEY) {
            return $this->xmlResponse($this->xml('ErrorResponse', self::result('Error', 'E00007', 'User authentication failed due to invalid authentication values.')));
        }

        $answer = $this->answers[$name] ?? match ($name) {
            'getMerchantDetailsRequest' => fn (): string => $this->xml('getMerchantDetailsResponse', [
                ...self::result('Ok', 'I00001', 'Successful.'),
                'isTestMode' => 'false',
                'merchantName' => 'Riverbend Community Fund',
                'gatewayId' => '565697',
            ]),
            'getTransactionDetailsRequest' => $this->transactionDetails(...),
            default => null,
        };

        if ($answer === null) {
            $this->unprepared[] = $name;

            throw new LogicException("No answer was prepared for the Authorize.net request [{$name}]. Tests never call Authorize.net.");
        }

        return $this->xmlResponse($answer($asked));
    }

    private function answerNotification(Request $request, string $notificationId): PromiseInterface
    {
        $this->sent[] = "GET notifications/{$notificationId}";

        if ($request->header('Authorization') !== ['Basic '.base64_encode(self::LOGIN_ID.':'.self::TRANSACTION_KEY)]) {
            return Http::response('', 401);
        }

        $notification = $this->notifications[$notificationId] ?? null;

        if ($notification === null) {
            return Http::response((string) json_encode(['status' => 404, 'reason' => 'NOT_FOUND', 'message' => 'The notification could not be found.']), 404);
        }

        // A notification that was delivered comes back without its payload.
        return Http::response((string) json_encode([
            '_links' => ['self' => ['href' => "/rest/v1/notifications/{$notificationId}"]],
            'notificationId' => $notificationId,
            'deliveryStatus' => 'Delivered',
            'eventType' => $notification['eventType'] ?? null,
            'eventDate' => $notification['eventDate'] ?? null,
            'webhookId' => $notification['webhookId'] ?? null,
            'retryLog' => ['logs' => []],
        ]), 200, ['Content-Type' => 'application/json']);
    }

    private function transactionDetails(Reply $asked): string
    {
        $id = (string) $asked->text('transId');
        $fields = $this->transactions[$id] ?? null;

        if ($fields === null) {
            $this->unprepared[] = "getTransactionDetailsRequest for {$id}";

            throw new LogicException("No transaction [{$id}] was prepared. Tests never call Authorize.net.");
        }

        $type = $fields['type'] ?? 'authCaptureTransaction';
        $authAmount = $fields['authAmount'] ?? '50.00';
        $isCard = ($fields['paidBy'] ?? 'card') === 'card';
        $subscriptionId = $fields['subscriptionId'] ?? null;

        return $this->xml('getTransactionDetailsResponse', [
            ...self::result('Ok', 'I00001', 'Successful.'),
            'transaction' => [
                'transId' => $id,
                'refTransId' => $fields['refTransId'] ?? null,
                'submitTimeUTC' => $fields['submitTimeUTC'] ?? '2026-12-16T15:04:03.217Z',
                'submitTimeLocal' => '2026-12-16T08:04:03.217',
                'transactionType' => $type,
                'transactionStatus' => $fields['status'] ?? ($type === 'refundTransaction' ? 'refundPendingSettlement' : 'capturedPendingSettlement'),
                'responseCode' => $fields['responseCode'] ?? '1',
                'responseReasonCode' => $fields['reasonCode'] ?? '1',
                'subscription' => $subscriptionId === null ? null : ['id' => $subscriptionId, 'payNum' => $fields['payNum'] ?? 1],
                'responseReasonDescription' => 'Approval',
                'order' => ['invoiceNumber' => $fields['invoiceNumber'] ?? null, 'description' => 'Gift'],
                'authAmount' => $authAmount,
                'settleAmount' => $fields['settleAmount'] ?? $authAmount,
                // As Authorize.net reports a payment: the last four digits
                // of the card, and its expiry date masked.
                'payment' => $isCard
                    ? ['creditCard' => ['cardNumber' => 'XXXX1111', 'expirationDate' => 'XXXX', 'cardType' => 'Visa']]
                    : ['bankAccount' => ['accountType' => 'checking', 'routingNumber' => 'XXXX0204', 'accountNumber' => 'XXXX6789', 'nameOnAccount' => 'Ada Lovelace']],
                'customer' => ['email' => array_key_exists('email', $fields) ? $fields['email'] : 'ada@example.org'],
                'billTo' => [
                    'firstName' => array_key_exists('firstName', $fields) ? $fields['firstName'] : 'Ada',
                    'lastName' => array_key_exists('lastName', $fields) ? $fields['lastName'] : 'Lovelace',
                ],
                'recurringBilling' => $subscriptionId === null ? 'false' : 'true',
            ],
        ]);
    }

    private function xmlResponse(string $body): PromiseInterface
    {
        // Authorize.net begins an answer with a byte order mark.
        return Http::response("\xEF\xBB\xBF".$body, 200, ['Content-Type' => 'application/xml; charset=utf-8']);
    }

    /**
     * @return array<string, mixed>
     */
    private static function result(string $resultCode, string $code, string $text): array
    {
        return ['messages' => ['resultCode' => $resultCode, 'message' => ['code' => $code, 'text' => $text]]];
    }

    private static function responseName(string $request): string
    {
        return match ($request) {
            'createCustomerProfileFromTransactionRequest' => 'createCustomerProfileResponse',
            default => (string) preg_replace('/Request$/', 'Response', $request),
        };
    }

    /**
     * @param  array<array-key, mixed>  $elements
     */
    private function xml(string $root, array $elements): string
    {
        return '<?xml version="1.0" encoding="utf-8"?><'.$root.' xmlns="'.self::XMLNS.'">'.$this->elements($elements).'</'.$root.'>';
    }

    /**
     * @param  array<array-key, mixed>  $elements
     */
    private function elements(array $elements): string
    {
        $xml = '';

        foreach ($elements as $name => $value) {
            foreach (is_array($value) && array_is_list($value) ? $value : [$value] as $item) {
                if ($item === null) {
                    continue;
                }

                $inside = is_array($item)
                    ? $this->elements($item)
                    : htmlspecialchars(is_scalar($item) ? (string) $item : '', ENT_XML1 | ENT_QUOTES, 'UTF-8');

                $xml .= "<{$name}>{$inside}</{$name}>";
            }
        }

        return $xml;
    }
}
