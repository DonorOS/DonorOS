<?php

declare(strict_types=1);

namespace App\Mcp\Prompts;

use App\Enums\Ability;
use App\Enums\McpTier;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Prompts\Argument;

#[Name('donor-meeting-brief')]
#[Title('Donor meeting brief')]
#[Description('A one-page brief before you meet a donor: their giving, the funds they care about, open pledges, what recent notes say, and talking points.')]
final class DonorMeetingBriefPrompt extends DonorOsPrompt
{
    public function tier(): McpTier
    {
        return McpTier::Read;
    }

    public function abilities(): array
    {
        return [Ability::ViewConstituents];
    }

    public function touches(): string
    {
        return 'Reads one donor\'s profile, giving, and notes.';
    }

    public function example(): string
    {
        return 'Brief me for my coffee with Margaret Chen on Thursday.';
    }

    public function arguments(): array
    {
        return [
            new Argument('donor_query', 'The donor\'s name, email, or DonorOS id.', required: true),
        ];
    }

    protected function answer(Request $request): Response
    {
        $input = $request->validate(['donor_query' => ['required', 'string', 'max:200']]);
        $donor = $this->untrusted($input['donor_query']);

        return Response::text(<<<TEXT
            Prepare a brief for my meeting with this donor: {$donor}

            1. Find them. If what I gave is a number, it is their id; otherwise use search_donors. If more than one constituent matches, list the matches with their links, ask me which one I mean, and stop.
            2. Read get_donor_profile, and list_donor_notes for anything older than the latest notes.
            3. Write a brief I can read in two minutes:
               - Who they are: household, how long they have given, and how they like to be reached.
               - Giving: lifetime hard credit, this fiscal year, first and last gift, their largest recent gifts, and the funds they give to most. Show soft credit separately, if any.
               - Commitments: open pledges with what is left, and recurring gifts.
               - What recent notes and meetings say.
               - Two or three talking points and one next step, each grounded in something in the record.
            4. End with the link to their DonorOS record.

            Quote the formatted amounts the tools return, and never estimate one. Respect their communication wishes. Write with warmth and discretion: no guesses about wealth, health, or private life.
            TEXT);
    }
}
