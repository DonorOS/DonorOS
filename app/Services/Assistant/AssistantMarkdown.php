<?php

declare(strict_types=1);

namespace App\Services\Assistant;

use Illuminate\Support\HtmlString;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Inline\AbstractWebResource;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\Table\TableExtension;
use League\CommonMark\MarkdownConverter;

/**
 * Turns what a model wrote into HTML that is safe to show in the workspace.
 *
 * A model reads text other people typed, which may have told it what to
 * write. So markup it writes is dropped, no image is fetched, and a link
 * stays a link only when it leads to this installation. Any other becomes
 * its own words. A page that opened an address of someone else's choosing
 * could carry what is on it away.
 */
final class AssistantMarkdown
{
    private ?MarkdownConverter $converter = null;

    public function toHtml(string $markdown): HtmlString
    {
        return new HtmlString($this->converter()->convert($markdown)->getContent());
    }

    private function converter(): MarkdownConverter
    {
        if ($this->converter !== null) {
            return $this->converter;
        }

        $environment = new Environment([
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
            'max_nesting_level' => 20,
        ]);
        $environment->addExtension(new CommonMarkCoreExtension);
        $environment->addExtension(new TableExtension);
        $environment->addEventListener(DocumentParsedEvent::class, $this->keepOwnLinks(...));

        return $this->converter = new MarkdownConverter($environment);
    }

    private function keepOwnLinks(DocumentParsedEvent $event): void
    {
        $leaving = [];

        foreach ($event->getDocument()->iterator() as $node) {
            if ($node instanceof AbstractWebResource && ! ($node instanceof Link && $this->isOwn($node->getUrl()))) {
                $leaving[] = $node;
            }
        }

        foreach ($leaving as $node) {
            foreach ([...$node->children()] as $child) {
                $node->insertBefore($child);
            }

            $node->detach();
        }
    }

    /**
     * Whether an address is one of this installation's, written in full as
     * the tools give it.
     */
    private function isOwn(string $url): bool
    {
        $own = rtrim(url('/'), '/');

        return $url === $own || str_starts_with($url, $own.'/');
    }
}
