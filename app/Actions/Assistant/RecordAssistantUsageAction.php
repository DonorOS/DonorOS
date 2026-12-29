<?php

declare(strict_types=1);

namespace App\Actions\Assistant;

use App\Enums\AssistantArea;
use App\Models\AssistantUsage;
use App\Models\User;
use App\Services\Assistant\Data\TokenUsage;
use App\Services\Assistant\Drivers\AssistantDriver;
use Illuminate\Support\Str;

/**
 * Keeps what one request to an AI provider used, and an estimate of what it
 * cost where a price is known, with nothing of what was said.
 */
final class RecordAssistantUsageAction
{
    public function handle(User $user, AssistantDriver $driver, AssistantArea $area, TokenUsage $usage): void
    {
        if ($usage->total() === 0) {
            return;
        }

        AssistantUsage::query()->create([
            'user_id' => $user->id,
            'provider' => $driver->provider(),
            'model' => Str::limit($driver->model(), 97),
            'area' => $area,
            'input_tokens' => $usage->input,
            'output_tokens' => $usage->output,
            'cache_read_tokens' => $usage->cacheRead,
            'cache_write_tokens' => $usage->cacheWrite,
            'cost_micros' => $driver->price()?->estimate($usage),
        ]);
    }
}
