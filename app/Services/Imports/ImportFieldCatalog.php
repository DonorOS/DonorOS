<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Enums\ImportType;
use App\Exceptions\InvariantViolationException;
use App\Services\Imports\Data\ImportField;

/**
 * The fields each kind of import reads, and the column headers each field
 * is commonly found under. A header is compared without its case, spaces,
 * or punctuation, so "First Name", "first_name", and "FirstName" are one.
 *
 * A field's key is what another system names a value by when it hands rows
 * over. Within a major version a key is not renamed or removed.
 */
final class ImportFieldCatalog
{
    /**
     * The field a second column of the same kind goes to. One email
     * address and one phone number are imported for a constituent, and a
     * row that has more says so here, so that they are counted.
     */
    private const array OVERFLOW = [
        'email' => 'other_emails',
        'phone' => 'other_phones',
    ];

    /**
     * @var array<string, list<ImportField>>
     */
    private array $fields = [];

    public function __construct(
        private readonly ImportValueParser $parser,
    ) {}

    /**
     * @return list<ImportField>
     */
    public function fields(ImportType $type): array
    {
        return $this->fields[$type->value] ??= match ($type) {
            ImportType::Funds => $this->fundFields(),
            ImportType::Campaigns => $this->campaignFields(),
            ImportType::Constituents => $this->constituentFields(),
            ImportType::Gifts => $this->giftFields(),
            ImportType::Notes => $this->noteFields(),
        };
    }

    /**
     * The keys of the fields a kind of import reads.
     *
     * @return list<string>
     */
    public function keys(ImportType $type): array
    {
        return array_column($this->fields($type), 'key');
    }

    /**
     * The field that holds a record's own identifier in the system it
     * comes from.
     */
    public function legacyIdField(ImportType $type): string
    {
        return $type === ImportType::Gifts ? 'legacy_gift_id' : 'legacy_id';
    }

    /**
     * The fields to choose from, by key.
     *
     * @return array<string, string>
     */
    public function options(ImportType $type): array
    {
        return array_column($this->fields($type), 'label', 'key');
    }

    /**
     * The field each column most likely holds, by the column's position. A
     * column no field claims is left out, and no field is given twice. A
     * header is read as the name a field commonly goes by, and failing that
     * as a field's own key or label, so a file written with the keys needs
     * no matching. The headers a source says its system's own files use
     * are read before any of these. Of two columns that could hold a field,
     * the one whose header names it more plainly is suggested, wherever it
     * stands: Payment Type before Gift Type, and Email before Work Email. A
     * second column of email addresses or of phone numbers is suggested as
     * the field of the others, which is imported only when the main one is
     * blank.
     *
     * @param  list<string>  $headers
     * @param  array<string, list<string>>  $presets  Headers by the key of the field each holds, as `ProvidesHeaderPresets` gives them.
     * @return array<int, string>
     */
    public function suggest(ImportType $type, array $headers, array $presets = []): array
    {
        // The field each header may name, by the header as it is compared. A field's names come in the order they were added, the plainest first.
        $byAlias = [];
        $known = $this->keys($type);

        foreach ($presets as $field => $names) {
            foreach (in_array($field, $known, true) ? $names : [] as $name) {
                $byAlias[$this->parser->key($name)] ??= $field;
            }
        }

        foreach ($this->fields($type) as $field) {
            foreach ($field->aliases as $alias) {
                $byAlias[$this->parser->key($alias)] ??= $field->key;
            }
        }

        foreach ($this->fields($type) as $field) {
            $byAlias[$this->parser->key($field->key)] ??= $field->key;
            $byAlias[$this->parser->key($field->label)] ??= $field->key;
        }

        $plainness = array_flip(array_keys($byAlias));
        $claims = [];

        foreach ($headers as $index => $header) {
            $name = $this->parser->key($header);

            if (isset($byAlias[$name])) {
                $claims[$index] = ['field' => $byAlias[$name], 'plainness' => $plainness[$name]];
            }
        }

        // The column each field is imported from: the one whose header names it most plainly, and the first of two that do alike.
        $imported = [];

        foreach ($claims as $index => $claim) {
            $field = $claim['field'];
            $current = $imported[$field] ?? null;

            if ($current === null || $claim['plainness'] < $claims[$current]['plainness']) {
                $imported[$field] = $index;
            }
        }

        $mapping = [];

        foreach ($claims as $index => $claim) {
            $field = $claim['field'];

            if ($imported[$field] !== $index) {
                $field = in_array(self::OVERFLOW[$field] ?? null, $known, true) ? self::OVERFLOW[$field] : null;
            }

            if ($field !== null && ! in_array($field, $mapping, true)) {
                $mapping[$index] = $field;
            }
        }

        ksort($mapping);

        return $mapping;
    }

    /**
     * Check that a mapping can be imported: every field is one this kind of
     * import reads, none is given two columns, and the fields a row cannot
     * do without are there.
     *
     * @param  array<int, string>  $mapping
     *
     * @throws InvariantViolationException
     */
    public function validate(ImportType $type, array $mapping, int $columnCount): void
    {
        $labels = $this->options($type);

        foreach ($mapping as $column => $field) {
            if (! isset($labels[$field]) || $column < 0 || $column >= $columnCount) {
                throw new InvariantViolationException('Choose a field from the list for each column.');
            }
        }

        foreach (array_count_values($mapping) as $field => $count) {
            if ($count > 1) {
                throw new InvariantViolationException("{$labels[$field]} is matched to {$count} columns. Match it to one, and ignore the others.");
            }
        }

        $has = fn (string ...$fields): bool => array_intersect($fields, $mapping) !== [];

        if ($type === ImportType::Funds && ! $has('name')) {
            throw new InvariantViolationException('Match a column to the fund\'s name.');
        }

        if ($type === ImportType::Campaigns && ! $has('name')) {
            throw new InvariantViolationException('Match a column to the campaign\'s name.');
        }

        if ($type === ImportType::Constituents && ! $has('first_name', 'last_name', 'full_name', 'organization_name')) {
            throw new InvariantViolationException('Match a column to a name: first name, last name, full name, or organization name.');
        }

        if ($type === ImportType::Gifts && ! $has('amount')) {
            throw new InvariantViolationException('Match a column to the gift amount.');
        }

        if ($type === ImportType::Gifts && ! $has('gift_date')) {
            throw new InvariantViolationException('Match a column to the gift date.');
        }

        if ($type === ImportType::Gifts && ! $has('constituent_legacy_id', 'email')) {
            throw new InvariantViolationException('Match a column that says who gave: the constituent\'s legacy ID, or their email address.');
        }

        if ($type === ImportType::Notes && ! $has('subject', 'body')) {
            throw new InvariantViolationException('Match a column to the note itself, or to its subject.');
        }

        if ($type === ImportType::Notes && ! $has('occurred_on')) {
            throw new InvariantViolationException('Match a column to the date of the note.');
        }

        if ($type === ImportType::Notes && ! $has('constituent_legacy_id', 'email')) {
            throw new InvariantViolationException('Match a column that says whom a note is about: the constituent\'s legacy ID, or their email address.');
        }
    }

    /**
     * @return list<ImportField>
     */
    private function fundFields(): array
    {
        return [
            new ImportField('legacy_id', 'Legacy ID', ['id', 'legacy id', 'fund id', 'fund number', 'fund no', 'record id', 'external id', 'old id']),
            new ImportField('name', 'Name', ['name', 'fund', 'fund name', 'title']),
            new ImportField('code', 'Code', ['code', 'fund code', 'short code', 'abbreviation']),
            new ImportField('gl_code', 'GL code', [
                'gl code', 'gl', 'gl account', 'gl number', 'general ledger', 'account', 'account code', 'account number',
            ]),
            new ImportField('restriction', 'Restricted or unrestricted', ['restriction', 'restricted', 'restriction type', 'fund type', 'type']),
            new ImportField('description', 'Description', ['description', 'purpose', 'notes', 'note']),
            ...$this->inUseFields(),
        ];
    }

    /**
     * @return list<ImportField>
     */
    private function campaignFields(): array
    {
        return [
            new ImportField('legacy_id', 'Legacy ID', [
                'id', 'legacy id', 'campaign id', 'campaign number', 'campaign no', 'appeal id', 'appeal number', 'record id', 'external id', 'old id',
            ]),
            new ImportField('name', 'Name', ['name', 'campaign', 'campaign name', 'campaign title', 'appeal', 'appeal name', 'title']),
            new ImportField('code', 'Code', ['code', 'campaign code', 'appeal code', 'short code']),
            new ImportField('parent_legacy_id', 'Part of: the campaign\'s legacy ID', ['parent id', 'parent campaign id', 'parent legacy id']),
            new ImportField('parent', 'Part of: the campaign\'s name or code', ['parent', 'parent campaign', 'parent name', 'part of']),
            new ImportField('starts_on', 'Starts', ['start', 'start date', 'starts', 'starts on', 'begin date', 'begins']),
            new ImportField('ends_on', 'Ends', ['end', 'end date', 'ends', 'ends on', 'finish date']),
            new ImportField('goal', 'Goal', ['goal', 'goal amount', 'target', 'target amount']),
            new ImportField('description', 'Description', ['description', 'notes', 'note']),
            ...$this->inUseFields(),
        ];
    }

    /**
     * Whether a fund or campaign is still in use, said either way round.
     *
     * @return list<ImportField>
     */
    private function inUseFields(): array
    {
        return [
            new ImportField('archived', 'Archived', ['archived', 'is archived', 'inactive', 'is inactive', 'closed', 'retired']),
            new ImportField('active', 'In use', ['active', 'is active', 'in use', 'status']),
        ];
    }

    /**
     * @return list<ImportField>
     */
    private function constituentFields(): array
    {
        return [
            new ImportField('legacy_id', 'Legacy ID', [
                'id', 'legacy id', 'constituent id', 'constituent number', 'constituent no', 'donor id', 'donor number', 'donor no',
                'contact id', 'account id', 'account number', 'account no', 'record id', 'customer id', 'member id', 'external id', 'old id',
            ]),
            new ImportField('type', 'Individual or organization', ['type', 'constituent type', 'record type', 'donor type', 'account type', 'contact type']),
            new ImportField('prefix', 'Prefix', ['prefix', 'title', 'name prefix', 'honorific']),
            new ImportField('first_name', 'First name', ['first name', 'first', 'fname', 'given name', 'forename', 'forenames', 'first names', 'given names']),
            new ImportField('middle_name', 'Middle name', ['middle name', 'middle', 'mname', 'middle initial', 'mi']),
            new ImportField('last_name', 'Last name', ['last name', 'last', 'lname', 'surname', 'family name']),
            new ImportField('suffix', 'Suffix', ['suffix', 'name suffix']),
            new ImportField('full_name', 'Full name', ['name', 'full name', 'donor name', 'constituent name', 'contact name', 'display name']),
            new ImportField('organization_name', 'Organization name', [
                'organization', 'organization name', 'organisation', 'organisation name', 'org', 'org name', 'company', 'company name',
                'business', 'business name',
            ]),
            new ImportField('household_key', 'Household ID', ['household id', 'household number', 'household no', 'household', 'family id', 'hh id']),
            new ImportField('household_role', 'Role in the household', [
                'household role', 'role in household', 'household member role', 'household position', 'hh role', 'relationship to head of household',
                'relationship to household', 'household relationship',
            ]),
            new ImportField('affiliation_legacy_id', 'Their organization\'s legacy ID', [
                'affiliation id', 'affiliated organization id', 'employer id', 'employer account id', 'parent organization id', 'parent account id',
            ]),
            new ImportField('affiliation', 'Their organization', [
                'affiliation', 'affiliated organization', 'employer', 'employer name', 'workplace', 'place of work', 'works for', 'works at',
            ]),
            new ImportField('affiliation_role', 'Role at their organization', [
                'affiliation role', 'affiliation type', 'organization role', 'role at organization',
            ]),
            new ImportField('affiliation_title', 'Title at their organization', [
                'affiliation title', 'job title', 'position', 'occupation title', 'professional title', 'business title',
            ]),
            new ImportField('email', 'Email', ['email', 'email address', 'primary email', 'home email', 'work email', 'email 1', 'email1']),
            new ImportField('phone', 'Phone', [
                'phone', 'phone number', 'telephone', 'primary phone', 'main phone', 'home phone', 'mobile', 'mobile phone', 'cell', 'cell phone', 'work phone',
                'phone 1', 'phone1', 'tel', 'tel no', 'tel number', 'telephone number', 'telephone no',
            ]),
            new ImportField('other_emails', 'More email addresses (imported only when Email is blank)', [
                'email 2', 'email2', 'second email', 'secondary email', 'other email', 'other emails', 'alternate email', 'alt email',
            ]),
            new ImportField('other_phones', 'More phone numbers (imported only when Phone is blank)', [
                'phone 2', 'phone2', 'second phone', 'secondary phone', 'other phone', 'other phones', 'alternate phone', 'alt phone',
            ]),
            new ImportField('address_line1', 'Street address', [
                'address', 'address 1', 'address line 1', 'street', 'street address', 'street 1', 'mailing address', 'mailing street', 'home address',
                'addr', 'addr 1',
            ]),
            new ImportField('address_line2', 'Address line 2', ['address 2', 'address line 2', 'street 2', 'apt', 'apartment', 'suite', 'unit', 'addr 2']),
            new ImportField('city', 'City', ['city', 'town', 'city town', 'mailing city']),
            new ImportField('region', 'State or province', [
                'state', 'province', 'state province', 'state or province', 'state region', 'region', 'st', 'mailing state', 'mailing state province',
            ]),
            new ImportField('postal_code', 'Postal code', [
                'zip', 'zip code', 'postal code', 'postcode', 'postal', 'zip postal code', 'zip postal', 'postal zip code', 'postal zip',
                'mailing zip', 'mailing zip postal code', 'mailing postal code',
            ]),
            new ImportField('country', 'Country', ['country', 'country code', 'mailing country']),
            new ImportField('do_not_email', 'Do not email', ['do not email', 'no email', 'email opt out', 'opt out email', 'unsubscribed']),
            new ImportField('do_not_mail', 'Do not mail', ['do not mail', 'no mail', 'mail opt out', 'opt out mail']),
            new ImportField('do_not_call', 'Do not call', ['do not call', 'no call', 'do not phone', 'no phone', 'phone opt out']),
            new ImportField('deceased', 'Deceased', ['deceased', 'is deceased']),
        ];
    }

    /**
     * @return list<ImportField>
     */
    private function giftFields(): array
    {
        return [
            new ImportField('constituent_legacy_id', 'Constituent\'s legacy ID', [
                'constituent id', 'constituent number', 'constituent no', 'donor id', 'donor number', 'donor no', 'contact id', 'account id',
                'account number', 'account no', 'customer id', 'member id', 'legacy id',
            ]),
            new ImportField('email', 'Constituent\'s email', ['email', 'email address', 'donor email', 'primary email']),
            new ImportField('first_name', 'First name', ['first name', 'first', 'fname', 'given name']),
            new ImportField('last_name', 'Last name', ['last name', 'last', 'lname', 'surname']),
            new ImportField('legacy_gift_id', 'Gift\'s legacy ID', [
                'gift id', 'gift number', 'gift no', 'donation id', 'donation number', 'transaction id', 'transaction number', 'record id', 'id',
                'transaction no', 'transaction ref', 'transaction reference', 'txn id', 'txn number', 'txn no', 'txn ref',
            ]),
            new ImportField('amount', 'Amount', [
                'amount', 'gift amount', 'gift amt', 'amt', 'donation', 'donation amount', 'total', 'total amount', 'gift', 'amount received',
                'received amount', 'paid amount',
            ]),
            new ImportField('currency', 'Currency', ['currency', 'currency code', 'gift currency', 'transaction currency']),
            new ImportField('gift_date', 'Gift date', [
                'date', 'gift date', 'donation date', 'contribution date', 'date received', 'received date', 'received', 'transaction date',
                'date of gift', 'payment date', 'donated at', 'close date', 'txn date', 'trans date',
            ]),
            new ImportField('payment_method', 'Payment method', [
                'payment method', 'method', 'payment type', 'pay method', 'tender', 'tender type', 'gift type', 'type', 'payment',
            ]),
            new ImportField('check_number', 'Check or reference number', [
                'check number', 'check no', 'check num', 'check', 'cheque number', 'reference', 'reference number', 'ref', 'ref number',
                'check reference number', 'cheque no', 'cheque num', 'cheque',
            ]),
            new ImportField('fund', 'Fund', ['fund', 'fund name', 'fund code', 'gl code', 'gl', 'gl account', 'general ledger', 'designation']),
            new ImportField('fund_legacy_id', 'Fund\'s legacy ID', ['fund id', 'fund number', 'fund no', 'fund legacy id']),
            new ImportField('campaign', 'Campaign', [
                'campaign', 'campaign name', 'campaign title', 'campaign code', 'appeal', 'appeal name', 'appeal code',
            ]),
            new ImportField('campaign_legacy_id', 'Campaign\'s legacy ID', [
                'campaign id', 'campaign number', 'campaign no', 'appeal id', 'appeal number', 'campaign legacy id',
            ]),
            new ImportField('memo', 'Memo', ['memo', 'note', 'notes', 'comment', 'comments', 'gift note', 'gift notes', 'internal note']),
            new ImportField('asset_description', 'Description of a non-cash gift', [
                'description', 'gift description', 'asset description', 'item', 'item description', 'in kind description',
            ]),
            new ImportField('fair_market_value', 'Value of benefits received', [
                'fmv', 'fair market value', 'benefit', 'benefit value', 'benefit amount', 'value of benefits', 'goods and services',
                'non deductible amount', 'nondeductible amount',
            ]),
            new ImportField('tax_deductible', 'Tax-deductible amount', [
                'deductible', 'deductible amount', 'tax deductible', 'tax deductible amount', 'receipt amount', 'receiptable amount',
            ]),
            new ImportField('acknowledged', 'Already acknowledged', [
                'acknowledged', 'acknowledgement sent', 'acknowledgment sent', 'acknowledgement', 'acknowledgment', 'ack', 'receipted',
                'receipt sent', 'thanked', 'thank you sent', 'letter sent',
            ]),
            new ImportField('anonymous', 'Anonymous', ['anonymous', 'is anonymous', 'anonymous gift', 'anon', 'give anonymously']),
            new ImportField('soft_credit_legacy_id', 'Soft credit: the constituent\'s legacy ID', [
                'soft credit id', 'soft credit constituent id', 'soft credit donor id', 'soft credit to', 'soft credit legacy id', 'credited to id',
            ]),
            new ImportField('soft_credit_amount', 'Soft credit amount', ['soft credit', 'soft credit amount', 'soft credit amt', 'credited amount']),
            new ImportField('soft_credit_type', 'Kind of soft credit', ['soft credit type', 'soft credit kind', 'soft credit reason', 'credit type']),
            new ImportField('refund_of_legacy_gift_id', 'Refund of: the gift\'s legacy ID', [
                'refund of', 'refund of gift', 'refund of gift id', 'refunded gift id', 'reverses gift id',
            ]),
        ];
    }

    /**
     * @return list<ImportField>
     */
    private function noteFields(): array
    {
        return [
            new ImportField('legacy_id', 'Legacy ID', [
                'id', 'legacy id', 'note id', 'interaction id', 'activity id', 'contact report id', 'record id', 'external id', 'old id',
            ]),
            new ImportField('constituent_legacy_id', 'Constituent\'s legacy ID', [
                'constituent id', 'constituent number', 'constituent no', 'donor id', 'donor number', 'donor no', 'contact id', 'account id',
                'account number', 'account no', 'customer id', 'member id',
            ]),
            new ImportField('email', 'Constituent\'s email', ['email', 'email address', 'donor email', 'primary email']),
            new ImportField('first_name', 'First name', ['first name', 'first', 'fname', 'given name']),
            new ImportField('last_name', 'Last name', ['last name', 'last', 'lname', 'surname']),
            new ImportField('occurred_on', 'Date', [
                'date', 'note date', 'contact date', 'interaction date', 'activity date', 'occurred', 'occurred on', 'date entered', 'created', 'created date',
            ]),
            new ImportField('type', 'Kind of contact', [
                'type', 'kind', 'note type', 'interaction type', 'activity type', 'contact type', 'channel', 'method', 'category',
            ]),
            new ImportField('subject', 'Subject', ['subject', 'title', 'summary', 'topic', 'headline']),
            new ImportField('body', 'Note', ['note', 'notes', 'body', 'text', 'description', 'details', 'comment', 'comments', 'content']),
        ];
    }
}
