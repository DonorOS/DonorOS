<?php

declare(strict_types=1);

namespace App\Filament\Extensions;

use App\Contracts\Extensions\ContributesToConstituentProfile;
use App\Contracts\Extensions\ContributesToGift;
use App\Contracts\Extensions\ContributesToHome;
use App\Contracts\Extensions\ContributesToReports;
use App\Contracts\Extensions\Data\GiftSection;
use App\Contracts\Extensions\Data\ProfileSection;
use App\Contracts\Extensions\Data\ReportCard;
use App\Enums\Ability;
use App\Models\Constituent;
use App\Models\Gift;
use App\Services\Extensions\ExtensionProblems;
use App\Services\Extensions\ExtensionRegistry;
use BackedEnum;
use Closure;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\Widget;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use Illuminate\View\Engines\PhpEngine;
use Illuminate\View\Factory as ViewFactory;
use Illuminate\View\View;
use Livewire\Component;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleComponents\ComponentContext;
use Throwable;

use function Livewire\after;
use function Livewire\before;
use function Livewire\on;
use function Livewire\store;

/**
 * Draws what extensions add to a page of the core: a widget on Home, a
 * section on a constituent's profile or on a gift's page. A part that throws while it is
 * mounted or drawn is reported as any failing extension is, and a short
 * notice stands in its place. The rest of the page is drawn, and the
 * extension stays enabled (RFC 002, section 1).
 *
 * A page asks for its parts among its view's data, and they are mounted
 * when the page is about to render, before its own view begins, so that
 * one that fails leaves nothing half-drawn in the page. A part is also
 * drawn later on its own, when it loads lazily or refreshes itself.
 * `listen()` watches for that through Livewire's events, and a part
 * carries its extension's slug in its snapshot so that it is known again
 * on a later request.
 */
#[Singleton]
final class ExtensionParts
{
    /**
     * The name a guarded template is handed the drawing of its own under.
     */
    public const string TEMPLATE = '__extensionPart';

    private const string OWNER = 'donoros.extension';

    private const string ACTING = 'donoros.extension.acting';

    private const string MEMO = 'donorosExtension';

    private const string GUARD = 'filament.app.extensions.guarded-part';

    private const string NOTICE = 'filament.app.extensions.part-failed';

    /**
     * The extension whose part is being mounted now.
     */
    private ?string $drawing = null;

    /**
     * The component classes whose `render()` is answered here.
     *
     * @var array<class-string<Component>, true>
     */
    private array $rendersGuarded = [];

    public function __construct(
        private readonly ExtensionRegistry $registry,
        private readonly ExtensionProblems $problems,
        private readonly Container $container,
        private readonly ViewFactory $views,
    ) {}

    /**
     * The widgets enabled extensions add to Home, for this user, below
     * the core's figures. The view is given a list of what each drew.
     */
    public function homeWidgets(): PendingParts
    {
        return new PendingParts(fn (): array => $this->drawHomeWidgets());
    }

    /**
     * The sections enabled extensions add to a constituent's profile, for
     * this user. The view is given each section's heading and what it
     * drew, keyed by the extension's slug and the section's own key.
     */
    public function profileSections(Constituent $constituent): PendingParts
    {
        return new PendingParts(fn (): array => $this->drawProfileSections($constituent));
    }

    /**
     * The sections enabled extensions add to a gift's page, for this user,
     * as a profile's are given.
     */
    public function giftSections(Gift $gift): PendingParts
    {
        return new PendingParts(fn (): array => $this->drawGiftSections($gift));
    }

    /**
     * The cards enabled extensions add to Views & Reports, for this user,
     * in the order of the extensions' names. A card is not a component:
     * it is a link to a page of the extension.
     *
     * @return list<array{key: string, title: string, description: string, url: string, icon: string|BackedEnum}>
     */
    public function reportCards(): array
    {
        $cards = [];

        $added = $this->registry->gather(
            ContributesToReports::class,
            fn (ContributesToReports $extension): array => array_map(
                fn (ReportCard $card): ReportCard => $card,
                $extension->reportCards(),
            ),
        );

        foreach ($added as $slug => $fromExtension) {
            foreach ($fromExtension as $card) {
                if (! $this->holds($card->ability, $card->extensionAbility)) {
                    continue;
                }

                $cards[] = [
                    'key' => $slug.'-'.$card->key,
                    'title' => $card->title,
                    'description' => $card->description,
                    'url' => $card->url,
                    'icon' => $card->icon ?? Heroicon::OutlinedTableCells,
                ];
            }
        }

        return $cards;
    }

    /**
     * @return list<Htmlable>
     */
    private function drawHomeWidgets(): array
    {
        $widgets = [];

        $added = $this->registry->gather(
            ContributesToHome::class,
            fn (ContributesToHome $extension): array => $extension->homeWidgets(),
        );

        foreach ($added as $slug => $fromExtension) {
            foreach ($fromExtension as $position => $widget) {
                if ($this->mayBeSeen($slug, $widget)) {
                    $widgets[] = $this->draw($slug, $widget, fn (): array => $widget::getDefaultProperties(), "{$widget}-{$slug}-{$position}");
                }
            }
        }

        return $widgets;
    }

    /**
     * Whether this user sees the widget. One that cannot say is shown to
     * no one.
     *
     * @param  class-string<Widget>  $widget
     */
    private function mayBeSeen(string $slug, string $widget): bool
    {
        try {
            return $widget::canView();
        } catch (Throwable $exception) {
            $this->problems->couldNotDraw($slug, $exception);

            return false;
        }
    }

    /**
     * @return array<string, array{heading: string, body: Htmlable}>
     */
    private function drawProfileSections(Constituent $constituent): array
    {
        $added = $this->registry->gather(
            ContributesToConstituentProfile::class,
            fn (ContributesToConstituentProfile $extension): array => $extension->profileSections(),
        );

        return $this->drawSections($added, ['constituentId' => $constituent->id], (string) $constituent->id);
    }

    /**
     * @return array<string, array{heading: string, body: Htmlable}>
     */
    private function drawGiftSections(Gift $gift): array
    {
        $added = $this->registry->gather(
            ContributesToGift::class,
            fn (ContributesToGift $extension): array => $extension->giftSections(),
        );

        return $this->drawSections($added, ['giftId' => $gift->id], 'gift-'.$gift->id);
    }

    /**
     * Each section this user may see, drawn for the record it is about.
     *
     * @param  array<string, list<ProfileSection|GiftSection>>  $added  The sections of each extension, by its slug.
     * @param  array<string, mixed>  $parameters  What each component is mounted with.
     * @return array<string, array{heading: string, body: Htmlable}>
     */
    private function drawSections(array $added, array $parameters, string $record): array
    {
        $sections = [];

        foreach ($added as $slug => $fromExtension) {
            foreach ($fromExtension as $section) {
                if (! $this->holds($section->ability, $section->extensionAbility)) {
                    continue;
                }

                $key = $slug.'-'.$section->key;

                $sections[$key] = [
                    'heading' => $section->heading,
                    'body' => $this->draw($slug, $section->component, $parameters, "extension-{$key}-{$record}"),
                ];
            }
        }

        return $sections;
    }

    /**
     * Whether this user holds what a part asks for: an ability of the
     * core, one the extension declares, both, or neither.
     */
    private function holds(?Ability $ability, ?string $extensionAbility): bool
    {
        return ($ability === null || Gate::allows($ability))
            && ($extensionAbility === null || Gate::allows($extensionAbility));
    }

    /**
     * Mount an extension's component and answer with what it drew, or
     * with the notice if it could not be mounted. Never call this from
     * inside a view: what a failing part leaves behind would be the
     * view's to trip over.
     *
     * @param  class-string<Component>  $component
     * @param  array<string, mixed>|Closure(): array<string, mixed>  $parameters
     */
    public function draw(string $slug, string $component, array|Closure $parameters, string $key): Htmlable
    {
        $outer = $this->drawing;
        $this->drawing = $slug;

        try {
            return new HtmlString(Livewire::mount($component, value($parameters), $key));
        } catch (Throwable $exception) {
            $this->problems->couldNotDraw($slug, $exception);

            return new HtmlString($this->notice($slug, is_subclass_of($component, Widget::class), $exception));
        } finally {
            $this->drawing = $outer;
        }
    }

    /**
     * Watch the parts this draws through Livewire's events, on the request
     * that mounts them and on every later one.
     */
    public function listen(): void
    {
        // Ahead of Livewire's own listeners, so that a part is known before its `mount()` or `hydrate()` runs.
        before('mount', function (Component $component, mixed $parameters = null, mixed $key = null, mixed $parent = null): void {
            $slug = $this->drawing ?? ($parent instanceof Component ? $this->owner($parent) : null);

            if ($slug !== null) {
                $this->mark($component, $slug);
            }
        });

        before('hydrate', function (Component $component, mixed $memo = null): void {
            $slug = is_array($memo) ? ($memo[self::MEMO] ?? null) : null;

            if (is_string($slug)) {
                $this->mark($component, $slug);
            }
        });

        on('dehydrate', function (Component $component, ComponentContext $context): void {
            $slug = $this->owner($component);

            if ($slug !== null) {
                $context->addMemo(self::MEMO, $slug);
            }
        });

        on('render', function (Component $component, mixed $view): void {
            $this->guardTemplate($component, $view);
        });

        // Livewire takes a page's layout from the first render it sees, so a page's parts are mounted after its own.
        after('render', function (Component $component, mixed $view): void {
            if (! $view instanceof View) {
                return;
            }

            foreach ($view->getData() as $name => $value) {
                if ($value instanceof PendingParts) {
                    $view->with($name, ($value->draw)());
                }
            }
        });

        // What a person does in a part is not the drawing of it: an action that throws fails as any other.
        on('update', fn (Component $component): ?Closure => $this->acting($component));
        on('call', fn (Component $component, mixed $method = null): ?Closure => is_string($method) && str_starts_with($method, '__')
            ? null
            : $this->acting($component));

        on('exception', function (mixed $target, Throwable $exception, Closure $stopPropagation): void {
            if (! $target instanceof Component || $exception instanceof ValidationException) {
                return;
            }

            $slug = $this->owner($target);

            if ($slug === null || store($target)->get(self::ACTING) === true) {
                return;
            }

            $this->problems->couldNotDraw($slug, $exception);
            $target->skipRender($this->notice($slug, $target instanceof Widget, $exception));

            $stopPropagation();
        });
    }

    /**
     * Remember whose part a component is, for the rest of the request.
     */
    private function mark(Component $component, string $slug): void
    {
        store($component)->set(self::OWNER, $slug);

        if (! method_exists($component, 'render') || isset($this->rendersGuarded[$component::class])) {
            return;
        }

        // Livewire calls `render()` through the container, which lets the call be answered here.
        $this->rendersGuarded[$component::class] = true;
        $this->container->bindMethod([$component::class, 'render'], fn (Component $component): mixed => $this->render($component));
    }

    /**
     * Whose part a component is, if it is one.
     */
    private function owner(Component $component): ?string
    {
        $slug = store($component)->get(self::OWNER);

        return is_string($slug) ? $slug : null;
    }

    /**
     * A part's `render()`, which most often gathers what its template
     * shows. If it throws, the notice is the view.
     */
    private function render(Component $component): mixed
    {
        $render = [$component, 'render'];

        if (! is_callable($render)) {
            return null;
        }

        // As a closure, so that the container calls the method itself and not this answer to it.
        $render = Closure::fromCallable($render);
        $slug = $this->owner($component);

        if ($slug === null) {
            return $this->container->call($render);
        }

        try {
            return $this->container->call($render);
        } catch (Throwable $exception) {
            $this->problems->couldNotDraw($slug, $exception);

            $notice = $this->notice($slug, $component instanceof Widget, $exception);

            return $this->views->make(self::GUARD, [self::TEMPLATE => fn (): string => $notice]);
        }
    }

    /**
     * Have a part's template drawn through the guard, which stands the
     * notice in its place if it throws. Livewire's own work around the
     * render is then finished as for any component.
     */
    private function guardTemplate(Component $component, mixed $view): void
    {
        $slug = $this->owner($component);

        if ($slug === null || ! $view instanceof View || array_key_exists(self::TEMPLATE, $view->getData())) {
            return;
        }

        $engine = $view->getEngine();
        $path = $view->getPath();

        if (! $engine instanceof PhpEngine) {
            return;
        }

        $view->with(self::TEMPLATE, function (array $data) use ($component, $engine, $path, $slug): string {
            try {
                return $engine->get($path, $data);
            } catch (Throwable $exception) {
                $this->problems->couldNotDraw($slug, $exception);

                return $this->notice($slug, $component instanceof Widget, $exception);
            }
        });

        $view->setPath($this->views->getFinder()->find(self::GUARD));
    }

    /**
     * Note that a person is acting in a part, until the action is done.
     */
    private function acting(Component $component): ?Closure
    {
        if ($this->owner($component) === null) {
            return null;
        }

        store($component)->set(self::ACTING, true);

        return function () use ($component): void {
            store($component)->set(self::ACTING, false);
        };
    }

    /**
     * What stands in the place of a part that could not be drawn. It says
     * why only where the application is being debugged: the page may be
     * open to people who should not read an exception.
     */
    private function notice(string $slug, bool $asWidget, Throwable $exception): string
    {
        return $this->views->make(self::NOTICE, [
            'slug' => $slug,
            'name' => rescue(fn (): ?string => $this->registry->find($slug)?->name(), report: false) ?? $slug,
            'widget' => $asWidget,
            'reason' => config('app.debug') === true ? $this->problems->reason($exception) : null,
        ])->render();
    }
}
