<?php

declare(strict_types=1);

namespace DonorOS\MatchingGifts\Mcp;

use App\Enums\Ability;
use App\Mcp\Tools\ExtensionTool;
use App\Services\Extensions\RecordLinks;
use DonorOS\MatchingGifts\Enums\MatchStatus;
use DonorOS\MatchingGifts\Filament\Pages\MatchingGifts;
use DonorOS\MatchingGifts\MatchingGiftsExtension;
use DonorOS\MatchingGifts\Models\GiftMatch;
use DonorOS\MatchingGifts\Services\MatchService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('matching_gifts_list')]
#[Title('List employer matches')]
#[Description(<<<'TEXT'
    Employer matches of donors' gifts, as Matching Gifts follows them: expected (nothing sent yet), submitted (with the employer), received (the employer's gift is in the ledger), or not_coming. Without a status it lists what is still awaited, the oldest first. Use it to say which matches to follow up on and how much is outstanding. A match that is awaited is not revenue: only a received match is a gift.
    TEXT)]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
final class ListMatchingGiftsTool extends ExtensionTool
{
    /**
     * The most rows in one answer, as for every list the server returns.
     */
    private const int PAGE = 50;

    public function abilities(): array
    {
        return [Ability::ViewConstituents, MatchingGiftsExtension::TRACK];
    }

    public function keptArguments(): array
    {
        return ['status', 'page'];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'status' => $schema->string()->enum(['awaited', 'expected', 'submitted', 'received', 'not_coming'])->description('awaited (the default) is expected and submitted together.'),
            'page' => $schema->integer()->min(1)->description('The page of 50 matches, from 1.'),
        ];
    }

    protected function read(Request $request): ResponseFactory
    {
        $input = $request->validate([
            'status' => ['nullable', 'in:awaited,expected,submitted,received,not_coming'],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ]);

        $status = $input['status'] ?? 'awaited';
        $page = (int) ($input['page'] ?? 1);
        $matches = app(MatchService::class);

        $query = $status === 'awaited'
            ? $matches->listed()->open()
            : $matches->withStatus(MatchStatus::from($status));

        $total = (clone $query)->count();
        $awaited = $matches->awaited();

        return Response::structured([
            'status' => $status,
            'total' => $total,
            'page' => $page,
            'per_page' => self::PAGE,
            'has_more' => $total > $page * self::PAGE,
            'awaited_count' => $awaited['count'],
            'awaited_totals' => $this->totals($awaited['totals']),
            'review_url' => MatchingGifts::getUrl(),
            'matches' => $query
                ->orderBy('id')
                ->forPage($page, self::PAGE)
                ->get()
                ->map(fn (GiftMatch $match): array => [
                    'id' => $match->id,
                    'status' => $match->status->value,
                    'donor' => [
                        'id' => $match->gift->donor_id,
                        'name' => $match->gift->donor->display_name,
                        'url' => RecordLinks::constituentAddress($match->gift->donor_id),
                    ],
                    'gift' => [
                        'id' => $match->gift_id,
                        'date' => $this->date($match->gift->gift_date),
                        ...$this->money('amount', $match->gift->amount_cents, $match->gift->currency),
                        'url' => RecordLinks::giftAddress($match->gift_id),
                    ],
                    'employer' => $match->employer === null ? null : [
                        'id' => $match->employer->id,
                        'name' => $match->employer->display_name,
                        'url' => RecordLinks::constituentAddress($match->employer->id),
                    ],
                    'currency' => $match->currency,
                    ...$this->money('expected', $match->amount_cents, $match->currency),
                    'submitted_on' => $this->date($match->submitted_on),
                    'received_on' => $this->date($match->received_on),
                    'received_gift' => $match->receivedGift === null ? null : [
                        'id' => $match->receivedGift->id,
                        ...$this->money('amount', $match->receivedGift->amount_cents, $match->receivedGift->currency),
                        'url' => RecordLinks::giftAddress($match->receivedGift->id),
                    ],
                    'not_coming_because' => $this->untrusted($match->closed_reason),
                ])
                ->all(),
        ]);
    }
}
