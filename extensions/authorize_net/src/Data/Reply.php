<?php

declare(strict_types=1);

namespace DonorOS\AuthorizeNet\Data;

use DOMDocument;
use DOMElement;

/**
 * One answer from Authorize.net's API, as the XML it was sent in. Every
 * value is read as text, so that an amount never passes through a float.
 *
 * A value is named by the path to its element, such as
 * `transaction.order.invoiceNumber`.
 */
final readonly class Reply
{
    private function __construct(
        private DOMElement $root,
    ) {}

    /**
     * Read an answer. Null when it is not XML, or declares a document type,
     * which Authorize.net never does and which could name an entity to load.
     */
    public static function read(string $xml): ?self
    {
        $xml = trim($xml, "\xEF\xBB\xBF \t\r\n");

        if ($xml === '') {
            return null;
        }

        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);

        try {
            $loaded = $document->loadXML($xml, LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        if (! $loaded || $document->doctype !== null || $document->documentElement === null) {
            return null;
        }

        return new self($document->documentElement);
    }

    /**
     * The name of the message, such as `getTransactionDetailsResponse`.
     */
    public function name(): string
    {
        return (string) $this->root->localName;
    }

    /**
     * Whether Authorize.net did what was asked.
     */
    public function isOk(): bool
    {
        return $this->text('messages.resultCode') === 'Ok';
    }

    /**
     * Authorize.net's code for what happened, such as `E00007`.
     */
    public function code(): ?string
    {
        $code = $this->text('messages.message.code');

        return $code !== null && preg_match('/^[A-Z][0-9]{5}$/', $code) === 1 ? $code : null;
    }

    /**
     * Authorize.net's own words for what happened.
     */
    public function message(): ?string
    {
        return $this->text('messages.message.text');
    }

    /**
     * Whether Authorize.net refused with one of these codes.
     */
    public function refusedAs(string ...$codes): bool
    {
        return ! $this->isOk() && in_array($this->code(), $codes, true);
    }

    public function has(string $path): bool
    {
        return $this->element($path) !== null;
    }

    /**
     * The text of the first element at the path. Null when there is none,
     * or it is empty.
     */
    public function text(string $path): ?string
    {
        $text = trim((string) $this->element($path)?->textContent);

        return $text === '' ? null : $text;
    }

    /**
     * The text of every element at the path, where the last name repeats.
     *
     * @return list<string>
     */
    public function texts(string $path): array
    {
        $texts = [];

        foreach ($this->all($path) as $child) {
            $text = trim($child->root->textContent);

            if ($text !== '') {
                $texts[] = $text;
            }
        }

        return $texts;
    }

    /**
     * Every element at the path, where the last name repeats, each to be
     * read as an answer of its own.
     *
     * @return list<self>
     */
    public function all(string $path): array
    {
        $names = explode('.', $path);
        $last = array_pop($names);
        $parent = $names === [] ? $this->root : $this->element(implode('.', $names));

        return array_map(
            fn (DOMElement $child): self => new self($child),
            $parent === null ? [] : $this->children($parent, $last),
        );
    }

    private function element(string $path): ?DOMElement
    {
        $element = $this->root;

        foreach (explode('.', $path) as $name) {
            $element = $this->children($element, $name)[0] ?? null;

            if ($element === null) {
                return null;
            }
        }

        return $element;
    }

    /**
     * The elements directly inside another that have this name, whatever
     * namespace the answer declares.
     *
     * @return list<DOMElement>
     */
    private function children(DOMElement $parent, string $name): array
    {
        $children = [];

        foreach ($parent->childNodes as $child) {
            if ($child instanceof DOMElement && $child->localName === $name) {
                $children[] = $child;
            }
        }

        return $children;
    }
}
