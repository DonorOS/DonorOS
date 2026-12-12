<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\GivingPages\GivingPageService;
use App\Services\Organization\OrganizationSettingsService;
use Illuminate\Http\Response;

/**
 * Where the gateway sends a donor who has paid. The page thanks them and
 * says nothing about the payment, which may still be on its way here.
 */
final class GivingThanksController extends Controller
{
    public function __invoke(GivingPageService $pages, OrganizationSettingsService $settings, string $slug): Response
    {
        $page = $pages->find($slug);
        $organization = $settings->current()->name;

        if ($page === null || ! $page->is_published) {
            return response()->view('public.giving.unavailable', ['organization' => $organization], 404);
        }

        return response()->view('public.giving.thanks', ['page' => $page, 'organization' => $organization]);
    }
}
