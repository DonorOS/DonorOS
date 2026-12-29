<?php

declare(strict_types=1);

use App\Services\Assistant\AssistantMarkdown;

/*
 * What a model wrote, as HTML. A model reads what other people typed, so
 * its words are treated as theirs.
 */

function answerHtml(string $markdown): string
{
    return trim(app(AssistantMarkdown::class)->toHtml($markdown)->toHtml());
}

it('sets what an answer needs', function (): void {
    expect(answerHtml('Two **large** gifts'))->toBe('<p>Two <strong>large</strong> gifts</p>')
        ->and(answerHtml("- One\n- Two"))->toContain('<li>One</li>')
        ->and(answerHtml("| Fund | Given |\n| --- | --- |\n| General | $5.00 |"))->toContain('<td>General</td>');
});

it('keeps a link into this installation', function (): void {
    $url = url('/people/4');

    expect(answerHtml("[Elena]({$url})"))->toBe("<p><a href=\"{$url}\">Elena</a></p>")
        ->and(answerHtml('[Home]('.url('/').')'))->toContain('<a href=');
});

it('leaves only the words of any other link', function (string $address): void {
    expect(answerHtml("[Elena]({$address})"))->toBe('<p>Elena</p>');
})->with([
    'https://evil.example/people/4',
    'javascript:alert(1)',
    'data:text/html,hello',
    '//evil.example',
    '/people/4',
    fn () => url('').'.evil.example/people/4',
    fn () => str_replace('://', '://user@evil.example/', url('/')),
]);

it('fetches no picture and keeps no markup', function (): void {
    expect(answerHtml('![Elena](https://evil.example/pixel.png)'))->not->toContain('<img')->not->toContain('evil.example')
        ->and(answerHtml('![Logo]('.url('/logo.png').')'))->not->toContain('<img')
        ->and(answerHtml('<script>alert(1)</script><b onclick="x()">Hi</b>'))->not->toContain('<script')->not->toContain('onclick')
        ->and(answerHtml('<https://evil.example>'))->not->toContain('href');
});
