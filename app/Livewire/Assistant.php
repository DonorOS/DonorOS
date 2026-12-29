<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Actions\Assistant\AskAssistantAction;
use App\Actions\Assistant\ClearAssistantConversationAction;
use App\Actions\Assistant\ContinueAssistantAction;
use App\Actions\Assistant\DecideAssistantDraftAction;
use App\Actions\Assistant\StopAssistantAction;
use App\Enums\Ability;
use App\Enums\AssistantStarter;
use App\Enums\AssistantStatus;
use App\Exceptions\InvariantViolationException;
use App\Models\AssistantConversation;
use App\Models\User;
use App\Services\Assistant\AssistantDrivers;
use App\Services\Assistant\AssistantMarkdown;
use App\Services\Assistant\AssistantScreens;
use App\Services\Assistant\AssistantService;
use App\Services\Assistant\AssistantToolbox;
use App\Services\Assistant\AssistantUsageService;
use App\Services\Assistant\Data\AssistantScreen;
use App\Services\Demo\DemoMode;
use App\Services\Money\MoneyService;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Session\NullSessionHandler;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * The assistant's panel, beside every page of the workspace (RFC 004).
 *
 * It knows the page it was drawn on, which the person cannot change from
 * the browser. While a question is being answered the browser calls `step()`
 * until there is nothing left to do, so that each request is a short one.
 *
 * A closed panel reads nothing: the conversation is loaded once it opens.
 */
final class Assistant extends Component
{
    /**
     * How many questions a person may ask in a minute.
     */
    private const int QUESTIONS_A_MINUTE = 20;

    /**
     * @var array<string, mixed>
     */
    #[Locked]
    public array $screen = [];

    #[Locked]
    public bool $isOpen = false;

    #[Locked]
    public string $status = 'ready';

    public string $question = '';

    /**
     * What is wrong with what the person just did, in words.
     */
    public ?string $notice = null;

    /**
     * @param  AssistantScreen|null  $on  The screen it stands beside, unless its address says so.
     */
    public function mount(AssistantScreens $screens, ?AssistantScreen $on = null): void
    {
        $route = Route::current();
        $on ??= $screens->for($route?->getName(), $route?->parameter('record'), $route?->getControllerClass());

        $this->screen = $on->toArray();
    }

    public function open(): void
    {
        $this->isOpen = true;
        $this->sync();
    }

    public function close(): void
    {
        $this->isOpen = false;
    }

    public function ask(AskAssistantAction $ask): void
    {
        $this->askThis($ask, $this->question);
    }

    /**
     * Ask one of the questions offered on this screen.
     */
    public function start(AskAssistantAction $ask, string $starter): void
    {
        $offered = AssistantStarter::tryFrom($starter);

        if ($offered !== null) {
            $this->askThis($ask, $offered->getLabel());
        }
    }

    /**
     * Take the answer one step further.
     *
     * @return bool Whether it moved. When it did not, another request has it, or too many are being answered, and the browser waits a moment.
     */
    public function step(ContinueAssistantAction $continue, bool $again = false): bool
    {
        $user = $this->user();
        $conversation = $this->conversation();

        if ($user === null || $conversation === null) {
            $this->sync();

            return true;
        }

        // The provider may take most of a minute. Meanwhile the person can
        // go on working, and this request must not put back the session as
        // it was when it began.
        session()->setHandler(new NullSessionHandler);

        $before = $conversation->steps;
        $continue->handle($user, $conversation, $again);
        $this->sync();

        return $this->status !== AssistantStatus::Working->value || $this->conversation()?->steps !== $before;
    }

    public function saveDraft(DecideAssistantDraftAction $decide, int $draft): void
    {
        $this->decide($decide, $draft, save: true);
    }

    public function declineDraft(DecideAssistantDraftAction $decide, int $draft): void
    {
        $this->decide($decide, $draft, save: false);
    }

    public function stop(StopAssistantAction $stop): void
    {
        $user = $this->user();
        $conversation = $this->conversation();

        if ($user !== null && $conversation !== null) {
            $stop->handle($user, $conversation);
        }

        $this->sync();
    }

    public function startOver(ClearAssistantConversationAction $clear): void
    {
        $user = $this->user();

        if ($user !== null) {
            $clear->handle($user, session()->getId());
        }

        $this->notice = null;
        $this->sync();
    }

    public function render(): View
    {
        $user = $this->user();
        $isShown = $this->isOpen && $user !== null && app(AssistantService::class)->isAvailableTo($user);
        $conversation = $isShown ? $this->conversation() : null;

        return view('livewire.assistant', [
            'isShown' => $isShown,
            'title' => $this->askedFrom()->title,
            'messages' => $conversation === null ? collect() : $conversation->messages()->get(),
            'problem' => $conversation?->problem,
            'markdown' => app(AssistantMarkdown::class),
            'starters' => $isShown ? $this->starters($user, $conversation) : [],
            'isDemo' => app(DemoMode::class)->isEnabled(),
            'provider' => $isShown ? app(AssistantDrivers::class)->current()->label() : null,
            'month' => $isShown && $user->can(Ability::ManageSettings->value) && ! app(DemoMode::class)->isEnabled()
                ? app(AssistantUsageService::class)->thisMonth()
                : null,
            'money' => app(MoneyService::class),
        ]);
    }

    private function askThis(AskAssistantAction $ask, string $question): void
    {
        $user = $this->user();

        if ($user === null) {
            return;
        }

        $this->attempt(function () use ($ask, $user, $question): void {
            if (! RateLimiter::attempt("assistant:{$user->id}", self::QUESTIONS_A_MINUTE, fn (): bool => true)) {
                throw new InvariantViolationException('That is a lot of questions at once. Wait a minute and ask again.');
            }

            $ask->handle($user, session()->getId(), $question, $this->askedFrom());
            $this->question = '';
        });
    }

    private function decide(DecideAssistantDraftAction $decide, int $draft, bool $save): void
    {
        $user = $this->user();
        $conversation = $this->conversation();

        if ($user !== null && $conversation !== null) {
            $this->attempt(fn () => $decide->handle($user, $conversation, $draft, $save));
        }
    }

    /**
     * Show a refused rule in the panel, where the person is looking.
     */
    private function attempt(Closure $work): void
    {
        $this->notice = null;

        try {
            $work();
        } catch (InvariantViolationException $exception) {
            $this->notice = $exception->getMessage();
        }

        $this->sync();
    }

    private function sync(): void
    {
        $this->status = $this->conversation()?->status->value ?? AssistantStatus::Ready->value;
    }

    /**
     * On a demo they stay in sight, because they are what can be asked.
     *
     * @return list<AssistantStarter>
     */
    private function starters(User $user, ?AssistantConversation $conversation): array
    {
        if ($conversation !== null && ! app(DemoMode::class)->isEnabled()) {
            return [];
        }

        $screen = $this->askedFrom();
        $tools = app(AssistantToolbox::class)->tools($user, $screen, [$screen->area]);

        return array_values(array_filter(AssistantStarter::on($screen), fn (AssistantStarter $starter): bool => isset($tools[$starter->tool()])));
    }

    private function askedFrom(): AssistantScreen
    {
        return AssistantScreen::fromArray($this->screen);
    }

    private function conversation(): ?AssistantConversation
    {
        $user = $this->user();

        return $user === null ? null : app(AssistantService::class)->conversation($user, session()->getId());
    }

    private function user(): ?User
    {
        $user = Auth::user();

        return $user instanceof User ? $user : null;
    }
}
