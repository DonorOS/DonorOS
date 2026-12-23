<?php

declare(strict_types=1);

namespace DonorOS\DonorPerfect\Api;

use App\Exceptions\ImportSourceUnavailableException;
use DonorOS\DonorPerfect\Mapping\Record;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use LogicException;
use RuntimeException;
use SimpleXMLElement;

/**
 * DonorPerfect's XML API, as far as a migration reads it, and no further.
 *
 * The API takes one request: a GET with the key and an action, which is a
 * SELECT statement or the name of a procedure that changes records. Only a
 * SELECT from the tables in TABLES is sent. Anything else is refused here,
 * before it is sent: the key could change any record, and this source
 * changes none.
 *
 * The key travels in the address, exactly as DonorPerfect gave it, as its
 * manual asks. No address, answer, or part of either is put in a message,
 * in a log, or in an exception, and no redirect is followed with it.
 */
final readonly class DonorPerfectApi
{
    /**
     * Every table this source reads.
     *
     * @var list<string>
     */
    public const array TABLES = ['dp', 'dpudf', 'dpgift', 'dpgiftudf', 'dpcontact', 'dpcodes'];

    /**
     * The most records DonorPerfect gives to a request.
     */
    public const int MOST = 500;

    private const int WAIT_AFTER_AN_OUTAGE = 300;

    private const string USE_FILES = ' If its API stays closed, you can migrate from its exported files: the DonorPerfect guide says how.';

    public function __construct(
        private ?string $apiKey,
        private string $apiUrl,
        private int $timeout = 45,
        private int $connectTimeout = 10,
    ) {}

    public function isConnected(): bool
    {
        return $this->apiKey !== null;
    }

    /**
     * The records a SELECT statement finds.
     *
     * @return list<Record>
     *
     * @throws ImportSourceUnavailableException
     */
    public function select(string $statement): array
    {
        self::mustRead($statement);

        if ($this->apiKey === null) {
            throw new ImportSourceUnavailableException('DonorPerfect is not connected. Set EXT_DONORPERFECT_API_KEY, or EXT_DONORPERFECT_EXPORT_PATH to read its exported files, and carry on.');
        }

        try {
            $response = Http::timeout($this->timeout)
                ->connectTimeout($this->connectTimeout)
                ->withoutRedirecting()
                ->get("{$this->apiUrl}?apikey={$this->apiKey}&action=".rawurlencode($statement));
        } catch (ConnectionException) {
            // The exception names the address, and the address holds the key.
            throw new ImportSourceUnavailableException('DonorPerfect could not be reached. DonorOS asks again in five minutes.'.self::USE_FILES, self::WAIT_AFTER_AN_OUTAGE);
        }

        $this->refuseFailure($response);

        return $this->records($response->body());
    }

    /**
     * Whether a statement is one this source may send: one SELECT, from the
     * tables it reads. Any other is a mistake in the source.
     *
     * @throws LogicException
     */
    public static function mustRead(string $statement): void
    {
        // What stands between quotes is a value, and says nothing of what the statement does.
        $bare = (string) preg_replace("/'(?:[^']|'')*'/", "''", $statement);

        preg_match_all('/\b(?:from|join)\s+([a-z0-9_]+)/i', $bare, $tables);

        $reads = preg_match('/^SELECT\s/', $bare) === 1
            && preg_match('/;|--|\/\*|\'|\b(?:insert|update|delete|merge|into|exec|execute|drop|alter|create|truncate|grant|xp_\w+|sp_\w+|dp_\w+)\b/i', str_replace("''", '', $bare)) === 0
            && $tables[1] !== []
            && array_diff(array_map(strtolower(...), $tables[1]), self::TABLES) === [];

        if (! $reads) {
            throw new LogicException('This is not a statement DonorPerfect is read with. This source only reads, and only the tables it lists.');
        }
    }

    /**
     * A value as DonorPerfect takes it between quotes.
     */
    public static function quote(string $value): string
    {
        return "'".str_replace("'", "''", $value)."'";
    }

    /**
     * @throws ImportSourceUnavailableException
     */
    private function refuseFailure(Response $response): void
    {
        $status = $response->status();

        if ($status === 429) {
            throw new ImportSourceUnavailableException('DonorPerfect has taken as many requests as it allows for now. DonorOS asks again in five minutes.', self::WAIT_AFTER_AN_OUTAGE);
        }

        if ($status === 401 || $status === 403) {
            throw new ImportSourceUnavailableException('DonorPerfect turned the request away. Its API may be closed, or the key may need to be renewed: ask DonorPerfect, check EXT_DONORPERFECT_API_KEY, and carry on.'.self::USE_FILES);
        }

        // DonorPerfect sends every request to its status page while its service is down.
        if ($status >= 500 || ($status >= 300 && $status < 400)) {
            throw new ImportSourceUnavailableException('DonorPerfect\'s API is not answering. DonorOS asks again in five minutes.'.self::USE_FILES, self::WAIT_AFTER_AN_OUTAGE);
        }

        if ($status !== 200) {
            throw new RuntimeException("DonorPerfect refused a request to read its records with status {$status}.");
        }
    }

    /**
     * @return list<Record>
     *
     * @throws ImportSourceUnavailableException
     */
    private function records(string $body): array
    {
        $result = $this->xml($body);

        if ($result === null || $result->getName() !== 'result') {
            throw new ImportSourceUnavailableException('DonorPerfect answered with something other than records. Its service may be down. DonorOS asks again in five minutes.'.self::USE_FILES, self::WAIT_AFTER_AN_OUTAGE);
        }

        // DonorPerfect says no with a status of success. Its reason may repeat the statement, so it is not repeated here.
        foreach ($result->field as $field) {
            if ((string) $field['name'] === 'success' && (string) $field['value'] === 'false') {
                throw new ImportSourceUnavailableException('DonorPerfect refused to read its records. Check that EXT_DONORPERFECT_API_KEY is current and may read donors, gifts, contacts, and codes, and carry on.');
            }
        }

        $records = [];

        foreach ($result->record as $record) {
            $values = [];

            foreach ($record->field as $field) {
                $values[(string) $field['name']] = (string) $field['value'];
            }

            $records[] = new Record($values);
        }

        return $records;
    }

    /**
     * An answer as XML, or null when it is not.
     */
    private function xml(string $body): ?SimpleXMLElement
    {
        if (! mb_check_encoding($body, 'UTF-8')) {
            $body = mb_convert_encoding($body, 'UTF-8', 'Windows-1252');
        }

        // A character that XML cannot hold, typed into a record years ago, would make the whole answer unreadable.
        $body = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]|&#(?:x0*(?:[0-8bcef]|1[0-9a-f])|0*(?:[0-8]|1[124-9]|2\d|3[01]));/i', '', $body);

        // A line break written as it is within a value is read as a space. Written as a reference, it stays one.
        $body = (string) preg_replace_callback("/\\bvalue=(?:'[^']*'|\"[^\"]*\")/", fn (array $value): string => str_replace(["\r\n", "\n", "\r"], '&#10;', $value[0]), $body);

        $before = libxml_use_internal_errors(true);

        try {
            $xml = simplexml_load_string($body, SimpleXMLElement::class, LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($before);
        }

        return $xml === false ? null : $xml;
    }
}
