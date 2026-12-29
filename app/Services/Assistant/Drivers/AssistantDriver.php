<?php

declare(strict_types=1);

namespace App\Services\Assistant\Drivers;

use App\Exceptions\AssistantUnavailableException;
use App\Services\Assistant\Data\ModelReply;
use App\Services\Assistant\Data\ModelRequest;
use App\Services\Assistant\Data\TokenPrice;

/**
 * The one way the assistant reaches a model (RFC 004, section 4).
 *
 * A driver holds everything particular to its provider: the address, the
 * key, the shape of a request, and what an error means. Nothing else in
 * DonorOS names a provider or its settings. It keeps nothing between
 * requests, and puts nothing the provider sent into a message or a log.
 */
interface AssistantDriver
{
    /**
     * The name the driver is registered and chosen by, and its use is kept
     * under.
     */
    public function provider(): string;

    /**
     * Who a question is sent to, as a person is told.
     */
    public function label(): string;

    /**
     * The model that answers, by the provider's own name for it.
     */
    public function model(): string;

    /**
     * Whether it has the settings it needs to ask.
     */
    public function isConnected(): bool;

    /**
     * The environment variables that connect it, each with what it is.
     *
     * @return array<string, string>
     */
    public function connectionSettings(): array;

    /**
     * What the provider charges for the model, or null when DonorOS does
     * not know.
     */
    public function price(): ?TokenPrice;

    /**
     * Ask the model once.
     *
     * @throws AssistantUnavailableException With a message that is safe to show.
     */
    public function respond(ModelRequest $request): ModelReply;
}
