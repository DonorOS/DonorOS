<?php

declare(strict_types=1);

namespace App\Mcp\Resources;

use App\Services\Mcp\ConventionsService;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\MimeType;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Attributes\Uri;

#[Name('conventions')]
#[Title('How DonorOS records giving')]
#[Uri('donoros://schema/conventions')]
#[MimeType('text/markdown')]
#[Description('How DonorOS records money, gifts, batches, credit, and donors, and how to read what its tools return. Read it before working with figures.')]
final class ConventionsResource extends DonorOsResource
{
    protected function answer(Request $request): Response
    {
        return Response::text(app(ConventionsService::class)->text());
    }
}
