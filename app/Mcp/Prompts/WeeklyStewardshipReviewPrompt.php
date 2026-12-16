<?php

declare(strict_types=1);

namespace App\Mcp\Prompts;

use App\Enums\Ability;
use App\Enums\McpTier;
use App\Services\Mcp\McpAccess;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

/**
 * The week's stewardship, from the cues the workspace shows. It reads, so
 * a connection that only reads is offered it. Where the connection may
 * also draft, a contact the person says happened is recorded with
 * `log_donor_note`, once they have seen the note (RFC 003, section 2).
 */
#[Name('weekly-stewardship-review')]
#[Title('Weekly stewardship review')]
#[Description('Who is worth getting in touch with this week, and what to say: first-time donors not yet receipted, last year\'s donors who have not given yet, and recurring gifts that failed or are past due, with a draft message for each group.')]
final class WeeklyStewardshipReviewPrompt extends DonorOsPrompt
{
    public function tier(): McpTier
    {
        return McpTier::Read;
    }

    public function abilities(): array
    {
        return [Ability::ViewReports];
    }

    public function touches(): string
    {
        return 'Reads the stewardship cues and the donors behind them. Drafts messages for you, and sends nothing. Logs a note only when you say a contact happened and agree to the note.';
    }

    public function example(): string
    {
        return 'Run this week\'s stewardship review.';
    }

    protected function answer(Request $request): Response
    {
        $logging = app(McpAccess::class)->permits(McpTier::Draft, [Ability::ManageConstituents])
            ? <<<'TEXT'
                8. Keep the record. When I tell you I have called, written to, or met someone, offer to record it. Show me the note first: who, what kind of contact, and what was said. Call log_donor_note only once I agree, one donor at a time. Never log a contact that has not happened, and never log one I have not seen.
                TEXT
            : <<<'TEXT'
                8. Keep the record. This connection does not record notes. When I tell you I have reached someone, remind me to log the contact on their profile in DonorOS, and give me their link.
                TEXT;

        return Response::text(<<<TEXT
            Run this week's stewardship review: who is worth getting in touch with now, and what to say to them.

            1. Call get_stewardship_cues with no arguments. Tell me each cue that concerns someone, in its own sentence, with its link. If none does, say so and stop.
            2. For each of those cues, call get_stewardship_cues with that cue. Read up to three pages, and tell me if there are more.
            3. First-time donors (first-time-donors): these are donors whose first gift came in the last twelve months. List them in the order they have waited, with their first gift date. Suggest a personal welcome for each: a call or a handwritten note for the largest gifts, an email for the rest. Tell me plainly that a welcome does not take them off this list. A receipt or a year-end statement that lists the gift does, and a person issues those in DonorOS.
            4. Last year's donors (lapsed-donors): give the count and what they gave last fiscal year in all, then the ten who gave most. For those ten, read get_donor_profile if you can, and give each a one-line reason to reach out that is grounded in their record.
            5. Recurring gifts (recurring-attention): list each donor with how many of their recurring gifts need attention. Suggest a short, kind message asking them to update how they give. Never ask for a card or bank account number, and never suggest they send one by email.
            6. Expiring cards (expiring-cards): these recurring gifts are still being paid, by a card that has expired or expires within 60 days. List each donor with how many of their recurring gifts that is. Suggest a short, friendly message asking them to update their card before the next gift. Never ask for a card number, and never suggest they send one by email or read one out.
            7. Draft one short message for each group. Thank them, and say what their giving makes possible in general terms. Never mention a tier, an amount you have not been given, or that they have lapsed. Leave anyone marked do_not_call, do_not_email, or do_not_mail out of that channel, and say how many that leaves out.
            {$logging}

            Nothing is sent, and no task is created. Use only the figures the tools return.
            TEXT);
    }
}
