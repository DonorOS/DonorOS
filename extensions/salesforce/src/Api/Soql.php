<?php

declare(strict_types=1);

namespace DonorOS\Salesforce\Api;

use LogicException;

/**
 * A query for the next records of one object, in order of their IDs.
 *
 * Its object, columns, and conditions are written in this extension. The
 * only values put into one are Salesforce IDs, through id(), which takes
 * nothing else: no text from a record or a cursor ever reaches a query as
 * anything but an ID in quotation marks.
 */
final readonly class Soql
{
    /**
     * The most records Salesforce gives in one answer.
     */
    public const int MOST = 2000;

    /**
     * @param  string  $object  The object read, by its API name.
     * @param  list<string>  $columns  Its columns, each by its API name.
     * @param  list<string>  $where  Conditions that must all hold.
     * @param  bool  $withArchived  Whether archived activities are read too.
     */
    public function __construct(
        public string $object,
        public array $columns,
        public array $where = [],
        public int $limit = self::MOST,
        public bool $withArchived = false,
    ) {}

    /**
     * The same query, for the records after this ID.
     */
    public function after(?string $id): self
    {
        return $id === null ? $this : $this->where('Id > '.self::id($id));
    }

    public function where(string $condition): self
    {
        return new self($this->object, $this->columns, [...$this->where, $condition], $this->limit, $this->withArchived);
    }

    /**
     * The condition that a column holds one of these IDs.
     *
     * @param  non-empty-list<string>  $ids
     */
    public static function in(string $column, array $ids): string
    {
        return "{$column} IN (".implode(',', array_map(self::id(...), $ids)).')';
    }

    /**
     * An ID as a query takes it.
     *
     * @throws LogicException When it is not a Salesforce ID.
     */
    public static function id(string $id): string
    {
        if (! self::isId($id)) {
            throw new LogicException('Only a Salesforce ID is put into a query.');
        }

        return "'{$id}'";
    }

    /**
     * Whether a value is an ID as Salesforce's API gives one: 18 letters
     * and digits. The first 15 tell capitals from small letters, and the
     * last three keep two IDs apart where nothing else would.
     */
    public static function isId(string $value): bool
    {
        return preg_match('/\A[A-Za-z0-9]{18}\z/', $value) === 1;
    }

    /**
     * Every field the query names, in its columns or its conditions.
     *
     * @return list<string>
     */
    public function fields(): array
    {
        $conditions = (string) preg_replace("/'[^']*'/", '', implode(' ', $this->where));
        preg_match_all('/\b[A-Za-z]\w*(?:\.\w+)*(?=\s*(?:=|!=|>|IN\b))/', $conditions, $named);

        return array_values(array_unique([...$this->columns, ...$named[0]]));
    }

    public function text(): string
    {
        return 'SELECT '.implode(', ', $this->columns)
            ." FROM {$this->object}"
            .($this->where === [] ? '' : ' WHERE '.implode(' AND ', $this->where))
            ." ORDER BY Id LIMIT {$this->limit}";
    }
}
