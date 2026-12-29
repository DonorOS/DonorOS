<?php

declare(strict_types=1);

namespace App\Mcp\Contracts;

use App\Exceptions\InvariantViolationException;
use App\Services\Mcp\Data\DraftProposal;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;

/**
 * A tool that drafts, and can say what it would save without saving it.
 *
 * Every tool of the draft tier does. An AI app outside DonorOS asks its
 * own person before it uses one. The assistant inside the workspace shows
 * this to the person signed in, and runs the tool only if they agree.
 */
interface ProposesDraft
{
    /**
     * What the tool would save if it were given these arguments. It writes
     * nothing. Arguments the tool would refuse are refused here, so that a
     * person is never shown something that could not be saved.
     *
     * @throws ValidationException
     * @throws InvariantViolationException
     */
    public function proposal(Request $request): DraftProposal;
}
