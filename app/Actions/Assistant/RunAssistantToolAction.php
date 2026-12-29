<?php

declare(strict_types=1);

namespace App\Actions\Assistant;

use App\Actions\Assistant\Data\ToolResult;
use App\Exceptions\InvariantViolationException;
use App\Mcp\Contracts\ProposesDraft;
use App\Mcp\Tools\DonorOsTool;
use App\Models\User;
use App\Services\Mcp\Data\DraftProposal;
use App\Services\Mcp\McpAccess;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Support\ValidationMessages;
use Throwable;

/**
 * Runs a tool of the AI server for the assistant, as the person signed in
 * (RFC 004, section 3). The tool is the one an AI app outside would use:
 * it checks who may use it again, and records the use in the activity log.
 */
final class RunAssistantToolAction
{
    /**
     * The longest answer a model is sent. A page of 50 rows is well under it.
     */
    private const int LONGEST = 100_000;

    public function __construct(
        private readonly McpAccess $access,
    ) {}

    /**
     * @param  array<string, mixed>  $arguments
     */
    public function handle(User $user, DonorOsTool $tool, array $arguments): ToolResult
    {
        return $this->answered($user, fn (): ToolResult => $this->run($tool, $arguments));
    }

    /**
     * What a tool that drafts would save, for a person to read. The tool is
     * run and all it wrote is undone, so that whatever it would refuse is
     * refused now, before a person is asked to agree to it.
     *
     * @param  array<string, mixed>  $arguments
     */
    public function propose(User $user, DonorOsTool&ProposesDraft $tool, array $arguments): DraftProposal|ToolResult
    {
        return $this->answered($user, function () use ($tool, $arguments): DraftProposal|ToolResult {
            DB::beginTransaction();

            try {
                $trial = $this->run($tool, $arguments);
            } finally {
                DB::rollBack();
            }

            return $trial->isError ? $trial : $tool->proposal(new Request($arguments));
        });
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function run(DonorOsTool $tool, array $arguments): ToolResult
    {
        $result = $tool->handle(new Request($arguments));
        $responses = $result instanceof ResponseFactory ? $result->responses()->all() : [$result];
        $structured = $result instanceof ResponseFactory ? $result->getStructuredContent() : null;

        $answer = implode("\n\n", array_map(fn (Response $response): string => (string) $response->content(), $responses));
        $isError = array_any($responses, fn (Response $response): bool => $response->isError());

        if (strlen($answer) > self::LONGEST) {
            return ToolResult::error('That is too much to read at once. Ask for less, or for one page at a time.');
        }

        return new ToolResult(
            $answer,
            $isError,
            ! $isError && is_string($structured['review_url'] ?? null) ? $structured['review_url'] : null,
        );
    }

    /**
     * @template TAnswer
     *
     * @param  Closure(): TAnswer  $work
     * @return TAnswer|ToolResult
     */
    private function answered(User $user, Closure $work): mixed
    {
        try {
            return $this->access->assisting($user, $work);
        } catch (InvariantViolationException $exception) {
            return ToolResult::error($exception->getMessage());
        } catch (ValidationException $exception) {
            return ToolResult::error(ValidationMessages::from($exception));
        } catch (Throwable $exception) {
            report($exception);

            return ToolResult::error('DonorOS could not do that just now.');
        }
    }
}
