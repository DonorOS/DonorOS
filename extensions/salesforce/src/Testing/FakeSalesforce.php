<?php

declare(strict_types=1);

namespace DonorOS\Salesforce\Testing;

use Closure;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use LogicException;

/**
 * Stands in for a Salesforce organization with NPSP in a test. It gives an
 * access token for the app's key and secret, describes an object's fields,
 * and answers a query from the records a test gives it: the columns that
 * were named, the conditions this source uses, in order of their IDs, and
 * no more than were asked for.
 *
 * It knows each object's fields, and refuses a query that names another as
 * Salesforce does. A query it cannot read, or a request it was not prepared
 * for, fails the test, so nothing ever reaches the network and nothing is
 * ever sent that would change a record.
 *
 * An amount can be written into an answer as the exact number JSON
 * carries, such as `1.25E3`, with number().
 */
final class FakeSalesforce
{
    public const string URL = 'https://riverside-food-bank.my.salesforce.com';

    public const string CLIENT_ID = 'donoros-consumer-key';

    public const string CLIENT_SECRET = 'donoros-consumer-secret';

    public const string VERSION = 'v62.0';

    /**
     * The fields of each object that this source, or a test of what it
     * leaves alone, has to do with. NPSP's are as its own definitions have
     * them, with the prefix an installed copy adds.
     */
    private const array FIELDS = [
        'Organization' => ['Id', 'Name'],
        'User' => ['Id', 'Name'],
        'npsp__General_Accounting_Unit__c' => ['Id', 'Name', 'npsp__Active__c', 'npsp__Description__c'],
        'Campaign' => ['Id', 'Name', 'ParentId', 'StartDate', 'EndDate', 'IsActive'],
        'Account' => [
            'Id', 'Name', 'Phone', 'BillingStreet', 'BillingCity', 'BillingState', 'BillingPostalCode', 'BillingCountry',
            'npe01__SYSTEMIsIndividual__c', 'npe01__SYSTEM_AccountType__c', 'npe01__One2OneContact__c', 'npsp__Undeliverable_Address__c',
        ],
        'Contact' => [
            'Id', 'AccountId', 'Salutation', 'FirstName', 'LastName', 'npsp__HHId__c', 'Email', 'IsEmailBounced', 'npe01__HomeEmail__c',
            'npe01__WorkEmail__c', 'npe01__AlternateEmail__c', 'npe01__Preferred_Email__c', 'Phone', 'HomePhone', 'npe01__WorkPhone__c',
            'MobilePhone', 'OtherPhone', 'npe01__PreferredPhone__c', 'MailingStreet', 'MailingCity', 'MailingState', 'MailingPostalCode',
            'MailingCountry', 'npsp__Undeliverable_Address__c', 'HasOptedOutOfEmail', 'DoNotCall', 'npsp__Do_Not_Contact__c', 'npsp__Deceased__c',
            'npsp__Primary_Affiliation__c',
        ],
        'Opportunity' => [
            'Id', 'Amount', 'CloseDate', 'IsWon', 'CampaignId', 'Description', 'AccountId', 'npsp__Primary_Contact__c', 'npsp__Acknowledgment_Status__c',
            'npsp__Acknowledgment_Date__c', 'npsp__In_Kind_Type__c', 'npsp__In_Kind_Description__c', 'npsp__Fair_Market_Value__c',
        ],
        'npe01__OppPayment__c' => [
            'Id', 'npe01__Opportunity__c', 'npe01__Payment_Amount__c', 'npe01__Payment_Date__c', 'npe01__Paid__c', 'npe01__Written_Off__c',
            'npe01__Payment_Method__c', 'npe01__Check_Reference_Number__c', 'npsp__Payment_Acknowledgment_Status__c', 'npsp__Payment_Acknowledged_Date__c',
            'npsp__OriginalPayment__c', 'npsp__DebitType__c', 'npsp__Card_Last_4__c', 'npsp__Card_Network__c', 'npsp__ACH_Last_4__c',
        ],
        'npsp__Allocation__c' => ['Id', 'npsp__General_Accounting_Unit__c', 'npsp__Opportunity__c', 'npsp__Payment__c', 'npsp__Amount__c', 'npsp__Percent__c'],
        'OpportunityContactRole' => ['Id', 'OpportunityId', 'ContactId', 'Role', 'IsPrimary'],
        'npsp__Partial_Soft_Credit__c' => ['Id', 'npsp__Opportunity__c', 'npsp__Contact__c', 'npsp__Amount__c', 'npsp__Role_Name__c'],
        'npsp__Account_Soft_Credit__c' => ['Id', 'npsp__Opportunity__c', 'npsp__Account__c', 'npsp__Amount__c'],
        'Task' => ['Id', 'WhoId', 'Subject', 'Description', 'IsClosed', 'TaskSubtype', 'ActivityDate', 'CompletedDateTime', 'CreatedDate', 'CreatedById', 'IsDeleted', 'IsArchived', 'IsRecurrence'],
        'Event' => ['Id', 'WhoId', 'Subject', 'Description', 'IsPrivate', 'ActivityDate', 'StartDateTime', 'CreatedById', 'IsDeleted', 'IsArchived', 'IsRecurrence', 'IsChild'],
    ];

    /**
     * The record another is read through, by the name of the way there: the
     * field that holds its ID, and its object.
     */
    private const array RELATIONS = [
        'Campaign' => ['Parent' => ['ParentId', 'Campaign']],
        'Contact' => ['Account' => ['AccountId', 'Account']],
        'Opportunity' => ['Account' => ['AccountId', 'Account']],
        'npsp__Account_Soft_Credit__c' => ['npsp__Account__r' => ['npsp__Account__c', 'Account']],
        'npsp__Allocation__c' => ['npsp__Payment__r' => ['npsp__Payment__c', 'npe01__OppPayment__c']],
        'Task' => ['CreatedBy' => ['CreatedById', 'User']],
        'Event' => ['CreatedBy' => ['CreatedById', 'User']],
    ];

    /**
     * The fields that are checkboxes, which are never empty in Salesforce.
     */
    private const array CHECKBOXES = [
        'npsp__General_Accounting_Unit__c' => ['npsp__Active__c'],
        'Campaign' => ['IsActive'],
        'Account' => ['npe01__SYSTEMIsIndividual__c', 'npsp__Undeliverable_Address__c'],
        'Contact' => ['IsEmailBounced', 'npsp__Undeliverable_Address__c', 'HasOptedOutOfEmail', 'DoNotCall', 'npsp__Do_Not_Contact__c', 'npsp__Deceased__c'],
        'Opportunity' => ['IsWon'],
        'npe01__OppPayment__c' => ['npe01__Paid__c', 'npe01__Written_Off__c'],
        'OpportunityContactRole' => ['IsPrimary'],
        'Task' => ['IsClosed', 'IsDeleted', 'IsArchived', 'IsRecurrence'],
        'Event' => ['IsPrivate', 'IsDeleted', 'IsArchived', 'IsRecurrence', 'IsChild'],
    ];

    private const string NUMBER = "\u{1}number:";

    /**
     * Every request made so far, as its method and path.
     *
     * @var list<string>
     */
    public array $sent = [];

    /**
     * The host each request was sent to.
     *
     * @var list<string>
     */
    public array $hosts = [];

    /**
     * Every query made so far.
     *
     * @var list<string>
     */
    public array $queries = [];

    /**
     * Called before each query is answered: what changes in Salesforce
     * while it is read.
     *
     * @var (Closure(self, string): void)|null
     */
    public ?Closure $whileRead = null;

    /**
     * What the next requests for records answer with in their place, in turn.
     *
     * @var list<array{status: int, headers: array<string, string>, body: string}|'offline'>
     */
    private array $failures = [];

    /**
     * What the next token request is refused with.
     *
     * @var array{status: int, headers: array<string, string>, body: string}|null
     */
    private ?array $tokenRefusal = null;

    private string $instanceUrl = self::URL;

    /**
     * The tokens Salesforce still takes.
     *
     * @var list<string>
     */
    private array $tokens = [];

    private int $tokensGiven = 0;

    /**
     * The most records given to a query at once, whatever its limit.
     */
    private int $atOnce = 2000;

    /**
     * @var array<string, list<string>>
     */
    private array $fields = self::FIELDS;

    /**
     * @var array<string, list<array<string, mixed>>>
     */
    private array $records = [];

    /**
     * Stand in for Salesforce, connected with its app's key and secret.
     */
    public static function install(): self
    {
        $fake = new self;

        config([
            'donoros-salesforce.url' => self::URL,
            'donoros-salesforce.client_id' => self::CLIENT_ID,
            'donoros-salesforce.client_secret' => self::CLIENT_SECRET,
        ]);

        Http::preventStrayRequests();
        Http::fake(fn (Request $request): ?PromiseInterface => $fake->answer($request));

        return $fake;
    }

    /**
     * An amount as the number JSON carries, exactly as written here, rather
     * than as a string.
     */
    public static function number(string $written): string
    {
        return self::NUMBER.$written;
    }

    /**
     * An ID as Salesforce's API gives one: the object's three characters,
     * a place in it, and the three that say which of these are capitals.
     */
    public static function id(string $prefix, string|int $place): string
    {
        $id = $prefix.str_pad((string) $place, 12, '0', STR_PAD_LEFT);
        $suffix = '';

        foreach (str_split($id, 5) as $five) {
            $capitals = 0;

            foreach (str_split($five) as $position => $character) {
                $capitals += ctype_upper($character) ? 1 << $position : 0;
            }

            $suffix .= 'ABCDEFGHIJKLMNOPQRSTUVWXYZ012345'[$capitals];
        }

        return $id.$suffix;
    }

    /**
     * Add records to an object, by its API name. A field that is not given
     * is null, as an empty one is, and a checkbox that is not given is off.
     *
     * @param  list<array<string, mixed>>  $records
     */
    public function with(string $object, array $records): self
    {
        $off = array_fill_keys(self::CHECKBOXES[$object] ?? [], false);

        foreach ($records as $record) {
            $this->records[$object][] = [...$off, ...$record];
        }

        return $this;
    }

    /**
     * Change one record, as a person might in Salesforce.
     *
     * @param  array<string, mixed>  $values
     */
    public function change(string $object, string $id, array $values): self
    {
        $this->records[$object] = array_map(fn (array $record): array => $record['Id'] === $id ? [...$record, ...$values] : $record, $this->records[$object] ?? []);

        return $this;
    }

    public function delete(string $object, string $id): self
    {
        $this->records[$object] = array_values(array_filter($this->records[$object] ?? [], fn (array $record): bool => $record['Id'] !== $id));

        return $this;
    }

    /**
     * Give an object fields that only some organizations have.
     */
    public function withFields(string $object, string ...$fields): self
    {
        $this->fields[$object] = [...$this->fields[$object] ?? [], ...array_values($fields)];

        return $this;
    }

    /**
     * Hide a field from the user the app runs as.
     */
    public function hideField(string $object, string $field): self
    {
        $this->fields[$object] = array_values(array_diff($this->fields[$object], [$field]));

        return $this;
    }

    /**
     * Hide an object from the user the app runs as, or have none of it.
     */
    public function hideObject(string $object): self
    {
        unset($this->fields[$object]);

        return $this;
    }

    /**
     * Give no more records than this to a query at once, and say that there
     * are more, as Salesforce may whatever was asked for.
     */
    public function giveAtOnce(int $records): self
    {
        $this->atOnce = $records;

        return $this;
    }

    /**
     * Take none of the tokens given so far.
     */
    public function expireTokens(): self
    {
        $this->tokens = [];

        return $this;
    }

    /**
     * Send DonorOS on to this address with its token.
     */
    public function sendOnTo(string $instanceUrl): self
    {
        $this->instanceUrl = $instanceUrl;

        return $this;
    }

    /**
     * Refuse every token request.
     *
     * @param  array<string, string>  $headers
     */
    public function refuseTokens(int $status, string $body, array $headers = []): self
    {
        $this->tokenRefusal = ['status' => $status, 'headers' => $headers, 'body' => $body];

        return $this;
    }

    /**
     * Have the next requests with a token fail, each in turn: with a status,
     * a body, and its headers, or by dropping the connection.
     *
     * @param  array<string, string>  $headers
     */
    public function failNext(int $status, string $body = '', array $headers = []): self
    {
        $this->failures[] = ['status' => $status, 'headers' => $headers, 'body' => $body];

        return $this;
    }

    public function dropNext(): self
    {
        $this->failures[] = 'offline';

        return $this;
    }

    /**
     * An error as Salesforce words one for a request that has a token.
     */
    public static function error(string $code, string $message = ''): string
    {
        return json_encode([['message' => $message, 'errorCode' => $code]], JSON_THROW_ON_ERROR);
    }

    private function answer(Request $request): ?PromiseInterface
    {
        $host = 'https://'.parse_url($request->url(), PHP_URL_HOST);

        if (! in_array($host, [self::URL, $this->instanceUrl], true)) {
            return null;
        }

        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        $this->sent[] = "{$request->method()} {$path}";
        $this->hosts[] = $host;

        if ("{$request->method()} {$path}" === 'POST /services/oauth2/token') {
            return $this->token($request);
        }

        $failure = array_shift($this->failures);

        if ($failure === 'offline') {
            return Http::failedConnection()($request);
        }

        if ($failure !== null) {
            return Http::response($failure['body'], $failure['status'], $failure['headers']);
        }

        if (! in_array(substr($request->header('Authorization')[0] ?? '', strlen('Bearer ')), $this->tokens, true)) {
            return Http::response(self::error('INVALID_SESSION_ID', 'Session expired or invalid'), 401);
        }

        $base = '/services/data/'.self::VERSION;

        if ($request->method() === 'GET' && in_array($path, ["{$base}/query", "{$base}/queryAll"], true)) {
            return $this->query($request, withArchived: $path === "{$base}/queryAll");
        }

        if ($request->method() === 'GET' && preg_match("#^{$base}/sobjects/(\w+)/describe$#", $path, $match) === 1) {
            return isset($this->fields[$match[1]])
                ? $this->json(['name' => $match[1], 'fields' => array_map(fn (string $field): array => ['name' => $field, 'label' => $field], $this->fields[$match[1]])])
                : Http::response(self::error('NOT_FOUND', 'The requested resource does not exist'), 404);
        }

        throw new LogicException("No answer was prepared for [{$request->method()} {$path}]. Tests never call Salesforce, and this source only reads.");
    }

    private function token(Request $request): PromiseInterface
    {
        if ($this->tokenRefusal !== null) {
            return Http::response($this->tokenRefusal['body'], $this->tokenRefusal['status'], $this->tokenRefusal['headers']);
        }

        if ($request->data() !== ['grant_type' => 'client_credentials', 'client_id' => self::CLIENT_ID, 'client_secret' => self::CLIENT_SECRET]) {
            return Http::response('{"error":"invalid_client_id","error_description":"client identifier invalid"}', 400);
        }

        $token = 'donoros-token-'.++$this->tokensGiven;
        $this->tokens[] = $token;

        return $this->json(['access_token' => $token, 'instance_url' => $this->instanceUrl, 'token_type' => 'Bearer', 'issued_at' => '1766500000000']);
    }

    private function query(Request $request, bool $withArchived): PromiseInterface
    {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $parameters);

        if (array_keys($parameters) !== ['q'] || ! is_string($parameters['q'])) {
            throw new LogicException('A query takes one parameter, q.');
        }

        if (strlen($request->url()) > 16_000) {
            throw new LogicException('The address of a query is longer than Salesforce takes.');
        }

        $soql = $parameters['q'];

        if (preg_match('/^SELECT ([\w., ]+) FROM (\w+)(?: WHERE (.+))? ORDER BY Id LIMIT (\d+)$/', $soql, $parts) !== 1) {
            throw new LogicException("The fake cannot read the query [{$soql}].");
        }

        [, $columns, $object, $where, $limit] = $parts;
        $columns = explode(', ', $columns);
        $this->queries[] = $soql;

        if ((int) $limit < 1 || (int) $limit > 2000) {
            throw new LogicException("A query asked for {$limit} records. Salesforce gives 1 to 2,000.");
        }

        if (! isset($this->fields[$object])) {
            return Http::response(self::error('INVALID_TYPE', "sObject type '{$object}' is not supported."), 400);
        }

        if ($this->whileRead !== null) {
            ($this->whileRead)($this, $soql);
        }

        $conditions = $where === '' ? [] : array_map($this->condition(...), explode(' AND ', $where));

        foreach ([...$columns, ...array_column($conditions, 'column')] as $column) {
            $missing = $this->missing($object, $column);

            if ($missing !== null) {
                return Http::response(self::error('INVALID_FIELD', "\nSELECT Id FROM {$object}\n       ^\nERROR at Row:1:Column:8\nNo such column '{$missing[1]}' on entity '{$missing[0]}'."), 400);
            }
        }

        $matching = array_values(array_filter($this->records[$object] ?? [], fn (array $record): bool => ($withArchived || (($record['IsArchived'] ?? false) !== true && ($record['IsDeleted'] ?? false) !== true))
            && array_all($conditions, fn (array $condition): bool => $condition['holds']($this->value($object, $record, $condition['column'])))));

        usort($matching, fn (array $a, array $b): int => strcmp((string) $a['Id'], (string) $b['Id']));

        $found = array_slice($matching, 0, (int) $limit);
        $given = array_slice($found, 0, $this->atOnce);
        $isDone = count($given) === count($found);

        return $this->json([
            'totalSize' => count($found),
            'done' => $isDone,
            ...($isDone ? [] : ['nextRecordsUrl' => '/services/data/'.self::VERSION.'/query/01gVx0000000001-'.$this->atOnce]),
            'records' => array_map(fn (array $record): array => $this->given($object, $record, $columns), $given),
        ]);
    }

    /**
     * A condition of a query: the column it asks about, and whether a value
     * of that column meets it.
     *
     * @return array{column: string, holds: Closure(mixed): bool}
     */
    private function condition(string $condition): array
    {
        return match (true) {
            preg_match("/^([\w.]+) IN \(('[A-Za-z0-9]{18}'(?:,'[A-Za-z0-9]{18}')*)\)$/", $condition, $parts) === 1 => [
                'column' => $parts[1],
                'holds' => fn (mixed $value): bool => is_string($value) && in_array("'{$value}'", explode(',', $parts[2]), true),
            ],
            preg_match("/^(Id) > '([A-Za-z0-9]{18})'$/", $condition, $parts) === 1 => [
                'column' => $parts[1],
                'holds' => fn (mixed $value): bool => is_string($value) && strcmp($value, $parts[2]) > 0,
            ],
            preg_match('/^([\w.]+) (=|!=) null$/', $condition, $parts) === 1 => [
                'column' => $parts[1],
                'holds' => fn (mixed $value): bool => ($value === null) === ($parts[2] === '='),
            ],
            preg_match('/^([\w.]+) = false$/', $condition, $parts) === 1 => [
                'column' => $parts[1],
                'holds' => fn (mixed $value): bool => $value === false,
            ],
            default => throw new LogicException("The fake cannot read the condition [{$condition}]."),
        };
    }

    /**
     * The object and the field that a column names and the user cannot see.
     *
     * @return array{string, string}|null
     */
    private function missing(string $object, string $column): ?array
    {
        $steps = explode('.', $column);
        $field = array_pop($steps);

        foreach ($steps as $step) {
            $object = self::RELATIONS[$object][$step][1] ?? throw new LogicException("{$object} is not read through [{$step}].");
        }

        return in_array($field, $this->fields[$object] ?? [], true) ? null : [$object, $field];
    }

    /**
     * @param  array<string, mixed>  $record
     */
    private function value(string $object, array $record, string $column): mixed
    {
        $steps = explode('.', $column);
        $field = array_pop($steps);
        $through = $this->through($object, $record, $steps);

        return $through[$field] ?? null;
    }

    /**
     * @param  array<string, mixed>  $record
     * @param  list<string>  $steps
     * @return array<string, mixed>|null
     */
    private function through(string $object, array $record, array $steps): ?array
    {
        foreach ($steps as $step) {
            [$holds, $object] = self::RELATIONS[$object][$step];
            $record = array_find($this->records[$object] ?? [], fn (array $other): bool => $other['Id'] === ($record[$holds] ?? null));

            if ($record === null) {
                return null;
            }
        }

        return $record;
    }

    /**
     * A record as an answer gives it: the columns asked for, with those
     * read through another record inside that record.
     *
     * @param  array<string, mixed>  $record
     * @param  list<string>  $columns
     * @return array<string, mixed>
     */
    private function given(string $object, array $record, array $columns): array
    {
        $given = ['attributes' => ['type' => $object, 'url' => '/services/data/'.self::VERSION."/sobjects/{$object}/{$record['Id']}"]];

        foreach ($columns as $column) {
            $steps = explode('.', $column);

            if (count($steps) === 1) {
                $given[$column] = $record[$column] ?? null;

                continue;
            }

            if (count($steps) !== 2) {
                throw new LogicException("The fake reads a column through one record at most, not [{$column}].");
            }

            [$step, $field] = $steps;
            $through = $this->through($object, $record, [$step]);
            $inside = is_array($given[$step] ?? null) ? $given[$step] : ['attributes' => ['type' => self::RELATIONS[$object][$step][1]]];
            $given[$step] = $through === null ? null : [...$inside, $field => $through[$field] ?? null];
        }

        return $given;
    }

    /**
     * @param  array<string, mixed>  $answer
     */
    private function json(array $answer): PromiseInterface
    {
        $json = json_encode($answer, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $json = (string) preg_replace('/"\\\\u0001number:([^"]+)"/', '$1', $json);

        return Http::response($json, 200, ['Content-Type' => 'application/json']);
    }
}
