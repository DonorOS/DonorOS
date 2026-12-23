<?php

declare(strict_types=1);

namespace DonorOS\Salesforce\Api;

use App\Exceptions\ImportSourceUnavailableException;
use App\Services\Json\ExactJsonReader;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use JsonException;
use LogicException;
use RuntimeException;
use SensitiveParameter;

/**
 * Salesforce's REST API, as far as a migration reads it, and no further.
 *
 * Only the requests in READS are made: one that asks for an access token,
 * queries, and the description of an object's fields. Anything else is
 * refused before it is sent. An answer is read with every number as exact
 * text, and none of it is put in a message, in a log, or in an exception.
 *
 * No request follows a redirect, which could carry the client secret or
 * the token to another server.
 */
final readonly class SalesforceApi
{
    /**
     * Every request this source makes. The first asks for the token that
     * the others are read with, and changes no record.
     *
     * @var list<string>
     */
    public const array READS = [
        'POST /services/oauth2/token',
        'GET /services/data/{version}/query',
        'GET /services/data/{version}/queryAll',
        'GET /services/data/{version}/sobjects/{object}/describe',
    ];

    /**
     * The settings that connect it.
     *
     * @var list<string>
     */
    public const array SETTINGS = ['EXT_SALESFORCE_URL', 'EXT_SALESFORCE_CLIENT_ID', 'EXT_SALESFORCE_CLIENT_SECRET'];

    /**
     * What each object is called in Salesforce, by its API name.
     */
    private const array OBJECTS = [
        'Account' => 'Accounts',
        'Campaign' => 'Campaigns',
        'Contact' => 'Contacts',
        'Event' => 'Events',
        'Opportunity' => 'Opportunities',
        'OpportunityContactRole' => 'Opportunity Contact Roles',
        'Organization' => 'Organization Information',
        'Task' => 'Tasks',
        'User' => 'Users',
        'npe01__OppPayment__c' => 'Payments',
        'npsp__Account_Soft_Credit__c' => 'Account Soft Credits',
        'npsp__Allocation__c' => 'GAU Allocations',
        'npsp__General_Accounting_Unit__c' => 'General Accounting Units',
        'npsp__Partial_Soft_Credit__c' => 'Partial Soft Credits',
    ];

    /**
     * The object a column is read from when it is read through another.
     */
    private const array THROUGH = [
        'Account' => 'Account',
        'CreatedBy' => 'User',
        'Parent' => 'Campaign',
        'npsp__Account__r' => 'Account',
        'npsp__Payment__r' => 'npe01__OppPayment__c',
    ];

    /**
     * The longest DonorOS waits on its own before asking again, in seconds.
     */
    private const int LONGEST_WAIT = 900;

    private const int WAIT_AFTER_AN_OUTAGE = 60;

    public function __construct(
        private ExactJsonReader $json,
        private SalesforceSession $session,
        private ?string $url,
        private ?string $clientId,
        #[SensitiveParameter] private ?string $clientSecret,
        private string $version = 'v62.0',
        private int $timeout = 30,
        private int $connectTimeout = 10,
    ) {}

    public function isConnected(): bool
    {
        return $this->url !== null && $this->clientId !== null && $this->clientSecret !== null;
    }

    /**
     * The records a query finds, and whether there are none after them.
     *
     * Salesforce may give fewer than were asked for and say that there are
     * more. The next are then asked for by the last ID, as every page is.
     *
     * @return array{list: list<array<mixed>>, isLast: bool}
     *
     * @throws ImportSourceUnavailableException
     */
    public function query(Soql $query): array
    {
        $path = "/services/data/{$this->version()}/".($query->withArchived ? 'queryAll' : 'query');
        $response = $this->get($path, ['q' => $query->text()]);

        if (! $response->successful()) {
            throw $this->refusal($path, $response, $query);
        }

        $answer = $this->read($path, $response);
        $records = $answer['records'] ?? null;
        $isDone = $answer['done'] ?? null;

        if (! is_array($records) || ! array_is_list($records) || ! is_bool($isDone) || ($records === [] && ! $isDone)) {
            throw $this->unreadable($path);
        }

        $list = [];

        foreach ($records as $record) {
            if (! is_array($record)) {
                throw $this->unreadable($path);
            }

            $list[] = $record;
        }

        return ['list' => $list, 'isLast' => $isDone && count($list) < $query->limit];
    }

    /**
     * The fields of an object that DonorOS may read, by name, or null when
     * Salesforce shows no such object.
     *
     * @return list<string>|null
     *
     * @throws ImportSourceUnavailableException
     */
    public function fieldsOf(string $object): ?array
    {
        $path = "/services/data/{$this->version()}/sobjects/{$object}/describe";
        $response = $this->get($path);

        if ($response->status() === 404) {
            return null;
        }

        if (! $response->successful()) {
            throw $this->refusal($path, $response, new Soql($object, []));
        }

        $fields = $this->read($path, $response)['fields'] ?? null;

        if (! is_array($fields)) {
            throw $this->unreadable($path);
        }

        $names = array_map(fn (mixed $field): mixed => is_array($field) ? ($field['name'] ?? null) : null, $fields);

        return array_values(array_filter($names, is_string(...)));
    }

    /**
     * Whether a request is one this source makes. Any other is a mistake in
     * the source, and is refused before it is sent.
     *
     * @throws LogicException
     */
    public static function mustRead(string $method, string $path): void
    {
        $asked = (string) preg_replace(
            ['#^/services/data/v\d+\.\d+/#', '#^(/services/data/\{version\}/sobjects)/\w+/describe$#'],
            ['/services/data/{version}/', '$1/{object}/describe'],
            $path,
        );

        if (! in_array("{$method} {$asked}", self::READS, true)) {
            throw new LogicException("[{$method} {$path}] is not a request Salesforce is read with. This source only reads.");
        }
    }

    /**
     * Ask with the token, and once more with a new one when Salesforce says
     * that it no longer takes this one.
     *
     * @param  array<string, string>  $query
     *
     * @throws ImportSourceUnavailableException
     */
    private function get(string $path, array $query = []): Response
    {
        self::mustRead('GET', $path);

        $response = $this->askWithToken($path, $query);

        if ($response->status() === 401) {
            $this->session->forget();
            $response = $this->askWithToken($path, $query);
        }

        return $response;
    }

    /**
     * @param  array<string, string>  $query
     *
     * @throws ImportSourceUnavailableException
     */
    private function askWithToken(string $path, array $query): Response
    {
        ['token' => $token, 'url' => $url] = $this->session->current($this->settings()) ?? $this->askForToken();

        return $this->send(fn (PendingRequest $request): Response => $request
            ->withToken($token)
            ->get($url.$path.($query === [] ? '' : '?'.http_build_query($query))));
    }

    /**
     * A token for the app, from the OAuth client credentials flow.
     *
     * @return array{token: string, url: string}
     *
     * @throws ImportSourceUnavailableException
     */
    private function askForToken(): array
    {
        $path = '/services/oauth2/token';
        self::mustRead('POST', $path);

        $url = $this->address();
        $response = $this->send(fn (PendingRequest $request): Response => $request->asForm()->post($url.$path, [
            'grant_type' => 'client_credentials',
            'client_id' => (string) $this->clientId,
            'client_secret' => (string) $this->clientSecret,
        ]));

        if (! $response->successful()) {
            throw $this->tokenRefusal($path, $response);
        }

        $answer = $this->read($path, $response);
        $token = $answer['access_token'] ?? null;
        $given = $answer['instance_url'] ?? null;

        if (! is_string($token) || $token === '') {
            throw $this->unreadable($path);
        }

        // Salesforce may name another address of its own to go on with. No other server is ever sent the token.
        $url = is_string($given) && self::isSalesforce($given) ? rtrim($given, '/') : $url;
        $this->session->keep($this->settings(), $token, $url);

        return ['token' => $token, 'url' => $url];
    }

    /**
     * @param  callable(PendingRequest): Response  $ask
     *
     * @throws ImportSourceUnavailableException
     */
    private function send(callable $ask): Response
    {
        try {
            return $ask(Http::acceptJson()->withoutRedirecting()->timeout($this->timeout)->connectTimeout($this->connectTimeout));
        } catch (ConnectionException) {
            throw new ImportSourceUnavailableException('Salesforce could not be reached. DonorOS asks again in a minute.', self::WAIT_AFTER_AN_OUTAGE);
        }
    }

    /**
     * @return array<mixed>
     */
    private function read(string $path, Response $response): array
    {
        try {
            $answer = $this->json->read($response->body());
        } catch (JsonException) {
            // The reader's message may quote the answer, which is never repeated.
            throw $this->unreadable($path);
        }

        return is_array($answer) ? $answer : throw $this->unreadable($path);
    }

    /**
     * The address the settings give, which must be one reached over HTTPS.
     *
     * @throws ImportSourceUnavailableException
     */
    private function address(): string
    {
        if (! $this->isConnected()) {
            throw new ImportSourceUnavailableException('Salesforce is not connected. Set EXT_SALESFORCE_URL, EXT_SALESFORCE_CLIENT_ID, and EXT_SALESFORCE_CLIENT_SECRET, and carry on.');
        }

        $parts = parse_url((string) $this->url);

        if (! is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') === '' || trim($parts['path'] ?? '', '/') !== '' || array_diff_key($parts, ['scheme' => 1, 'host' => 1, 'port' => 1, 'path' => 1]) !== []) {
            throw new ImportSourceUnavailableException('EXT_SALESFORCE_URL must be your organization\'s own Salesforce address and nothing after it, such as https://your-organization.my.salesforce.com. Correct it, and carry on.');
        }

        return rtrim((string) $this->url, '/');
    }

    /**
     * @throws ImportSourceUnavailableException
     */
    private function version(): string
    {
        if (preg_match('/\Av\d{2,3}\.\d\z/', $this->version) !== 1) {
            throw new ImportSourceUnavailableException('EXT_SALESFORCE_API_VERSION must be a version such as v62.0. Correct it, and carry on.');
        }

        return $this->version;
    }

    private static function isSalesforce(string $url): bool
    {
        return preg_match('#\Ahttps://(?:[a-z0-9-]+\.)+salesforce\.com/?\z#i', $url) === 1;
    }

    /**
     * What tells these settings from others, without holding any of them.
     */
    private function settings(): string
    {
        return hash('sha256', "{$this->url}\n{$this->clientId}\n{$this->clientSecret}");
    }

    private function tokenRefusal(string $path, Response $response): RuntimeException
    {
        $error = $this->error($response);

        return $this->failure($response, $error['code']) ?? match ($error['code']) {
            'invalid_client_id', 'invalid_client' => new ImportSourceUnavailableException('Salesforce refused the app\'s consumer key or secret. Check EXT_SALESFORCE_CLIENT_ID and EXT_SALESFORCE_CLIENT_SECRET, and carry on.'),
            'invalid_grant', 'unsupported_grant_type', 'unauthorized_client' => new ImportSourceUnavailableException('Salesforce knows the app and gave it no access. In the app\'s settings in Salesforce, turn on the client credentials flow and choose the user it runs as. Check too that EXT_SALESFORCE_URL is your organization\'s own address, and carry on.'),
            default => match ($response->status()) {
                401, 403 => new ImportSourceUnavailableException('Salesforce refused the app. Check EXT_SALESFORCE_CLIENT_ID, EXT_SALESFORCE_CLIENT_SECRET, and the user the app runs as, and carry on.'),
                404 => new ImportSourceUnavailableException('Nothing at EXT_SALESFORCE_URL answers as Salesforce does. Check it, and carry on.'),
                default => $this->refused('POST', $path, $response),
            },
        };
    }

    /**
     * What to tell a person about a query or a description that Salesforce
     * refused. It names the object, what to grant, and nothing Salesforce
     * wrote.
     */
    private function refusal(string $path, Response $response, Soql $query): RuntimeException
    {
        $error = $this->error($response);
        $failure = $this->failure($response, $error['code']);

        if ($failure !== null) {
            return $failure;
        }

        $what = self::called($query->object);

        return match (true) {
            $error['code'] === 'INVALID_FIELD' => $this->hiddenField($query, $error['message']),
            $error['code'] === 'INVALID_TYPE', str_starts_with($error['code'], 'INSUFFICIENT_ACCESS') => new ImportSourceUnavailableException("Salesforce does not show {$what} to the user the app runs as. Give that user Read access to them, and to all of their fields, and carry on."),
            $response->status() === 401 => new ImportSourceUnavailableException('Salesforce no longer takes the access it gives DonorOS. Check that the user the app runs as is active and has the API Enabled permission, and carry on.'),
            $response->status() === 403 => new ImportSourceUnavailableException("Salesforce refused to let DonorOS read {$what}. Check that the user the app runs as has the API Enabled permission and may read them, and carry on."),
            $response->status() === 404 => new ImportSourceUnavailableException('Salesforce does not answer at this address for this version of its API. Check EXT_SALESFORCE_URL and EXT_SALESFORCE_API_VERSION, and carry on.'),
            default => $this->refused('GET', $path, $response),
        };
    }

    /**
     * A failure that has nothing to do with what was asked: Salesforce was
     * asked too often, had an error, or has moved.
     */
    private function failure(Response $response, string $code): ?ImportSourceUnavailableException
    {
        $status = $response->status();
        $asked = trim($response->header('Retry-After'));

        if ($status === 429 || $code === 'REQUEST_LIMIT_EXCEEDED') {
            $wait = min(ctype_digit($asked) ? max(1, (int) $asked) : self::LONGEST_WAIT, self::LONGEST_WAIT);
            $minutes = max(1, (int) ceil($wait / 60));

            return new ImportSourceUnavailableException(
                "Salesforce has taken as many requests as it allows your organization for now. DonorOS asks again in about {$minutes} ".($minutes === 1 ? 'minute' : 'minutes').'.',
                $wait,
            );
        }

        return match (true) {
            $status >= 500 => new ImportSourceUnavailableException('Salesforce answered with an error of its own. DonorOS asks again in a minute.', self::WAIT_AFTER_AN_OUTAGE),
            $status >= 300 && $status < 400 => new ImportSourceUnavailableException('Salesforce sent DonorOS on to another address, which it does not follow. Set EXT_SALESFORCE_URL to your organization\'s address as Setup, My Domain shows it now, and carry on.'),
            default => null,
        };
    }

    /**
     * A field that is hidden from the user, or missing. Salesforce's own
     * words are only looked through for the name of a field that was asked
     * for.
     */
    private function hiddenField(Soql $query, string $message): ImportSourceUnavailableException
    {
        foreach ($query->fields() as $field) {
            $steps = explode('.', $field);
            $name = (string) array_pop($steps);

            if (preg_match("/'".preg_quote($name, '/')."'/", $message) !== 1) {
                continue;
            }

            $object = $steps === [] ? $query->object : (self::THROUGH[(string) end($steps)] ?? $query->object);

            return new ImportSourceUnavailableException("Salesforce does not show the field {$name} of ".self::called($object).' to the user the app runs as. Give that user Read access to the field, and carry on.');
        }

        return new ImportSourceUnavailableException('Salesforce does not show every field DonorOS reads of '.self::called($query->object).' to the user the app runs as. Give that user Read access to all of their fields, and carry on.');
    }

    /**
     * The code and the words of an error, which are compared and never
     * repeated. Queries answer with a list of errors, and a token request
     * with one.
     *
     * @return array{code: string, message: string}
     */
    private function error(Response $response): array
    {
        try {
            $answer = $this->json->read($response->body());
        } catch (JsonException) {
            return ['code' => '', 'message' => ''];
        }

        $error = is_array($answer) && is_array($answer[0] ?? null) ? $answer[0] : (is_array($answer) ? $answer : []);
        $code = $error['errorCode'] ?? $error['error'] ?? null;
        $message = $error['message'] ?? null;

        return ['code' => is_string($code) ? $code : '', 'message' => is_string($message) ? $message : ''];
    }

    private static function called(string $object): string
    {
        $name = self::OBJECTS[$object] ?? $object;

        return $name === $object ? $object : "{$name} ({$object})";
    }

    /**
     * The answer may hold donor details: only the request and the status are told.
     */
    private function refused(string $method, string $path, Response $response): RuntimeException
    {
        return new RuntimeException("Salesforce refused [{$method} {$path}] with status {$response->status()}.");
    }

    private function unreadable(string $path): RuntimeException
    {
        return new RuntimeException("Salesforce answered [{$path}] with something other than what it was asked for.");
    }
}
