<?php

declare(strict_types=1);

namespace App\Mcp\Resources;

use App\Enums\Ability;
use App\Mcp\Presenters\RecordPresenter;
use App\Models\Constituent;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Contracts\HasUriTemplate;
use Laravel\Mcp\Support\UriTemplate;

#[Name('donor')]
#[Title('Donor')]
#[Description('One constituent\'s full record by id, as get_donor_profile gives it: contact details, communication wishes, household, giving, pledges, recurring plans, and latest notes.')]
final class DonorResource extends DonorOsResource implements HasUriTemplate
{
    public function uriTemplate(): UriTemplate
    {
        return new UriTemplate('donoros://donors/{id}');
    }

    public function abilities(): array
    {
        return [Ability::ViewConstituents];
    }

    public function keptArguments(): array
    {
        return ['id'];
    }

    protected function answer(Request $request): Response
    {
        $id = $request->string('id')->toString();
        $donor = ctype_digit($id) ? Constituent::query()->find((int) $id) : null;

        if ($donor === null) {
            // What was asked for is not repeated: it may be a name, and the log keeps these words.
            return Response::error('No constituent has that id.');
        }

        return Response::json(app(RecordPresenter::class)->donorProfile($this->about($donor)));
    }
}
