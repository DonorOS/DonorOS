<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\AssistantArea;
use App\Enums\AssistantStatus;
use App\Services\Assistant\Data\AssistantScreen;
use Database\Factories\AssistantConversationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One person's conversation with the assistant, for one sign-in (RFC 004,
 * section 5). It ends with the sign-in, or when the person starts a new
 * one, and is let go a day after it was last used. Written only by the
 * actions in `App\Actions\Assistant`.
 *
 * @property int $id
 * @property int $user_id
 * @property string $session_key A hash of the session it is held in.
 * @property AssistantStatus $status
 * @property int $turn How many questions have been asked.
 * @property int $steps How often the provider was asked for the current question.
 * @property list<string> $areas The areas whose tools the current question may use.
 * @property array<string, mixed> $screen Where the current question was asked.
 * @property string|null $problem Why the last step could not be finished.
 * @property string|null $claim Held by the request that is asking the provider now.
 * @property Carbon|null $claimed_until
 * @property Carbon $last_used_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User $user
 */
#[Fillable(['user_id', 'session_key', 'status', 'turn', 'steps', 'areas', 'screen', 'problem', 'claim', 'claimed_until', 'last_used_at'])]
class AssistantConversation extends Model
{
    /** @use HasFactory<AssistantConversationFactory> */
    use HasFactory;

    /**
     * How long a conversation nobody returns to is kept, in hours.
     */
    public const int KEPT_HOURS = 24;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'ready',
        'turn' => 0,
        'steps' => 0,
        'areas' => '[]',
        'screen' => '{}',
    ];

    public function askedFrom(): AssistantScreen
    {
        return AssistantScreen::fromArray($this->screen);
    }

    /**
     * @return list<AssistantArea>
     */
    public function openAreas(): array
    {
        return array_values(array_filter(array_map(AssistantArea::tryFrom(...), $this->areas)));
    }

    /**
     * Whether a request is asking the provider for it now.
     */
    public function isClaimed(): bool
    {
        return $this->claim !== null && $this->claimed_until !== null && $this->claimed_until->isFuture();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return HasMany<AssistantMessage, $this>
     */
    public function messages(): HasMany
    {
        return $this->hasMany(AssistantMessage::class, 'conversation_id')->orderBy('id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => AssistantStatus::class,
            'turn' => 'integer',
            'steps' => 'integer',
            'areas' => 'array',
            'screen' => 'array',
            'claimed_until' => 'datetime',
            'last_used_at' => 'datetime',
        ];
    }
}
