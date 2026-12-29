<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\AssistantDecision;
use App\Enums\AssistantMessageKind;
use Database\Factories\AssistantMessageFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One entry of a conversation with the assistant. What it holds depends on
 * its kind, and is encrypted, because an answer names donors:
 *
 * - a question: `text`, and the `context` the provider was given with it
 * - a reply: `text`, the `calls` it made, and whether it was `cut_short` or
 *   `declined`; `payload` and `frame`, when it has to go back as it came
 * - a lookup: the `call_id`, `tool`, and `label` of the tool, and its
 *   `answer`, with `is_error` when it was refused
 * - a draft: as a lookup, with the `arguments` and the `proposal` a person
 *   is shown, and `review_url` once it is saved
 *
 * @property int $id
 * @property int $conversation_id
 * @property int $turn
 * @property AssistantMessageKind $kind
 * @property AssistantDecision|null $decision
 * @property array<string, mixed> $content
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read AssistantConversation $conversation
 */
#[Fillable(['conversation_id', 'turn', 'kind', 'decision', 'content'])]
#[Hidden(['content'])]
class AssistantMessage extends Model
{
    /** @use HasFactory<AssistantMessageFactory> */
    use HasFactory;

    /**
     * @return BelongsTo<AssistantConversation, $this>
     */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(AssistantConversation::class, 'conversation_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'turn' => 'integer',
            'kind' => AssistantMessageKind::class,
            'decision' => AssistantDecision::class,
            'content' => 'encrypted:array',
        ];
    }
}
