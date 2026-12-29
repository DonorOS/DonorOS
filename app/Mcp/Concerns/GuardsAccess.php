<?php

declare(strict_types=1);

namespace App\Mcp\Concerns;

use App\Actions\Mcp\Data\McpInvocationData;
use App\Actions\Mcp\RecordMcpInvocationAction;
use App\Enums\Ability;
use App\Enums\McpOutcome;
use App\Enums\McpPrimitiveKind;
use App\Enums\McpTier;
use App\Exceptions\InvariantViolationException;
use App\Services\Mcp\McpAccess;
use App\Services\Mcp\McpArgumentRedactor;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Throwable;

/**
 * What every tool, prompt, and resource of the DonorOS server shares
 * (RFC 003, section 2): who may use it, the same check again before it
 * runs, and a record of every request in the audit log.
 *
 * A primitive the request may not use is not offered. If it is reached
 * anyway, it answers with the reason and does nothing.
 *
 * Its work and its audit entry are saved in one transaction, so that
 * nothing is drafted without a record of who drafted it. A request that
 * fails is recorded after its work is rolled back.
 */
trait GuardsAccess
{
    /**
     * The record the request wrote or read, for the audit log.
     */
    private ?Model $auditSubject = null;

    /**
     * What it does with the records: reads them, or drafts something.
     */
    abstract public function tier(): McpTier;

    abstract public function kind(): McpPrimitiveKind;

    /**
     * The abilities a person's role must have, besides the tier's scope:
     * abilities of the core, and for a tool of an extension the names of
     * abilities it declares.
     *
     * @return list<Ability|string>
     */
    public function abilities(): array
    {
        return [];
    }

    /**
     * The arguments kept in the audit log as they were given. Every other
     * argument is kept only as a marker of its type and size.
     *
     * @return list<string>
     */
    public function keptArguments(): array
    {
        return [];
    }

    public function shouldRegister(Request $request, McpAccess $access): bool
    {
        return $access->permits($this->tier(), $this->abilities());
    }

    /**
     * Note the record this request wrote or read, for the audit log.
     *
     * @template TModel of Model
     *
     * @param  TModel  $subject
     * @return TModel
     */
    protected function about(Model $subject): Model
    {
        $this->auditSubject = $subject;

        return $subject;
    }

    /**
     * Run the request's work if it may be done, and record it.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $work
     * @return TResult|Response
     *
     * @throws ValidationException When the arguments are refused, so that the client is told which.
     */
    protected function guarded(Request $request, Closure $work): mixed
    {
        $access = app(McpAccess::class);
        $started = hrtime(true);
        $this->auditSubject = null;

        $refusal = $access->refusal($this->tier(), $this->abilities());

        if ($refusal !== null) {
            $this->audit($access, $request, McpOutcome::Denied, $started, $refusal);

            return Response::error($refusal);
        }

        try {
            return DB::transaction(function () use ($access, $request, $started, $work): mixed {
                $result = $work();

                $error = $this->errorIn($result);

                $this->audit($access, $request, $error === null ? McpOutcome::Succeeded : McpOutcome::Refused, $started, $error);

                return $result;
            });
        } catch (InvariantViolationException $exception) {
            $this->audit($access, $request, McpOutcome::Refused, $started, $exception->getMessage());

            return Response::error($exception->getMessage());
        } catch (ValidationException $exception) {
            $this->audit($access, $request, McpOutcome::Refused, $started, $exception->validator->errors()->first());

            throw $exception;
        } catch (Throwable $exception) {
            $this->audit($access, $request, McpOutcome::Failed, $started);

            throw $exception;
        }
    }

    /**
     * The message of an error the work answered with, if it did.
     */
    private function errorIn(mixed $result): ?string
    {
        $responses = match (true) {
            $result instanceof Response => [$result],
            $result instanceof ResponseFactory => $result->responses()->all(),
            is_array($result) => $result,
            default => [],
        };

        foreach ($responses as $response) {
            if ($response instanceof Response && $response->isError()) {
                return (string) $response->content();
            }
        }

        return null;
    }

    private function audit(McpAccess $access, Request $request, McpOutcome $outcome, int|float $started, ?string $message = null): void
    {
        $user = $access->user();

        if ($user === null) {
            return;
        }

        app(RecordMcpInvocationAction::class)->handle(new McpInvocationData(
            user: $user,
            connection: $access->connection(),
            kind: $this->kind(),
            name: $this->name(),
            tier: $this->tier(),
            outcome: $outcome,
            arguments: app(McpArgumentRedactor::class)->redact($request->all(), $this->keptArguments()),
            durationMs: (int) round((hrtime(true) - $started) / 1_000_000),
            message: $message,
            subject: $outcome === McpOutcome::Succeeded ? $this->auditSubject : null,
        ));
    }
}
