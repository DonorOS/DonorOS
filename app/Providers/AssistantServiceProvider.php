<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\Assistant\AssistantDrivers;
use App\Services\Assistant\Data\TokenPrice;
use App\Services\Assistant\Drivers\AnthropicDriver;
use App\Services\Assistant\Drivers\OpenAiDriver;
use App\Services\Money\MoneyService;
use Illuminate\Support\ServiceProvider;

/**
 * Registers the AI providers the assistant can ask (RFC 004, section 4).
 * Each driver is built from the environment when it is asked for. A key is
 * read there and nowhere else, and is never stored.
 */
final class AssistantServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->callAfterResolving(AssistantDrivers::class, function (AssistantDrivers $drivers): void {
            $drivers->extend(AnthropicDriver::PROVIDER, fn (): AnthropicDriver => new AnthropicDriver(
                key: config('services.anthropic.key'),
                model: config('donoros.assistant.model'),
                ownPrice: $this->ownPrice(),
            ));

            $drivers->extend(OpenAiDriver::PROVIDER, fn (): OpenAiDriver => new OpenAiDriver(
                key: config('services.openai.key'),
                baseUrl: config('services.openai.base_url'),
                model: config('donoros.assistant.model'),
                ownPrice: $this->ownPrice(),
            ));
        });
    }

    /**
     * The price the operator gave, in dollars for a million tokens, which
     * takes the place of the one DonorOS lists. Both parts are needed.
     * What is read from the provider's cache is counted at the full price.
     */
    private function ownPrice(): ?TokenPrice
    {
        $money = $this->app->make(MoneyService::class);
        $input = config('donoros.assistant.input_price');
        $output = config('donoros.assistant.output_price');

        if (blank($input) || blank($output) || ! $money->isValid((string) $input) || ! $money->isValid((string) $output)) {
            return null;
        }

        return new TokenPrice($money->toCents((string) $input), $money->toCents((string) $output), $money->toCents((string) $input));
    }
}
