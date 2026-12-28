<?php

declare(strict_types=1);

namespace App\Mcp\Resources;

use App\Enums\Ability;
use App\Mcp\Presenters\RecordPresenter;
use App\Models\GiftBatch;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Contracts\HasUriTemplate;
use Laravel\Mcp\Support\UriTemplate;

#[Name('batch')]
#[Title('Gift batch')]
#[Description('One gift batch by id, as get_batch_detail gives it: its balance against the tally, totals by fund, possible duplicates, and its first 50 gifts.')]
final class BatchResource extends DonorOsResource implements HasUriTemplate
{
    public function uriTemplate(): UriTemplate
    {
        return new UriTemplate('donoros://batches/{id}');
    }

    public function abilities(): array
    {
        return [Ability::ManageGifts];
    }

    public function keptArguments(): array
    {
        return ['id'];
    }

    protected function answer(Request $request): Response
    {
        $id = $request->string('id')->toString();
        $batch = ctype_digit($id) ? GiftBatch::query()->find((int) $id) : null;

        if ($batch === null) {
            // What was asked for is not repeated: it may be a name, and the log keeps these words.
            return Response::error('No batch has that id.');
        }

        return Response::json(app(RecordPresenter::class)->batchDetail($this->about($batch)));
    }
}
