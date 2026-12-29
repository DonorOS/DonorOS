{{--
    First-run setup. One form in three steps: the script shows a step at a
    time and checks it before moving on. Without the script, the three steps
    are one page and the form works the same.
--}}
<x-public.layout title="Set up DonorOS">
    <div class="dos-card">
        <h1 class="dos-heading">Welcome to DonorOS</h1>
        <p class="text-ink-muted mt-2">Three short steps, and your workspace is ready. Everything here can be changed later in Settings.</p>

        <ol class="mt-6 flex gap-3 text-sm" aria-label="Setup steps" data-setup-steps hidden>
            @foreach (['Your account', 'Your organization', 'Starting defaults'] as $number => $name)
                <li
                    class="border-hairline text-ink-muted data-[state=current]:text-ink flex-1 border-t-2 pt-2 data-[state=current]:border-(--action) data-[state=current]:font-semibold data-[state=done]:border-(--action)"
                    data-step-marker
                >
                    <span class="tabular-nums">{{ $number + 1 }}.</span> {{ $name }}
                </li>
            @endforeach
        </ol>

        @error('setup')
            <p class="dos-notice-danger mt-6" role="alert">{{ $message }}</p>
        @enderror

        <form method="POST" action="{{ route('setup.complete') }}" class="mt-6" data-setup-form data-has-old="{{ session()->hasOldInput() ? '1' : '0' }}">
            @csrf

            <fieldset class="space-y-5" data-step>
                <legend class="font-display text-ink mb-4 text-lg font-bold">Create your admin account</legend>

                <div>
                    <label class="dos-label" for="setup_code">Setup code</label>
                    <input class="dos-input font-mono" id="setup_code" name="setup_code" type="text" value="{{ old('setup_code') }}" autocomplete="off" autocapitalize="characters" spellcheck="false" maxlength="40" required autofocus data-keep
                        aria-describedby="setup_code-hint" @error('setup_code') aria-invalid="true" @enderror>
                    @error('setup_code') <p class="dos-error" id="setup_code-error">{{ $message }}</p> @enderror
                    <p class="dos-hint" id="setup_code-hint">
                        This shows that the server is yours. To see the code, run this where DonorOS is installed:
                        <code class="font-mono">docker compose exec app php artisan donoros:setup-code</code>
                    </p>
                </div>

                <div>
                    <label class="dos-label" for="name">Your name</label>
                    <input class="dos-input" id="name" name="name" type="text" value="{{ old('name') }}" autocomplete="name" maxlength="255" required data-keep
                        @error('name') aria-invalid="true" aria-describedby="name-error" @enderror>
                    @error('name') <p class="dos-error" id="name-error">{{ $message }}</p> @enderror
                </div>

                <div>
                    <label class="dos-label" for="email">Email</label>
                    <input class="dos-input" id="email" name="email" type="email" value="{{ old('email') }}" autocomplete="username" maxlength="255" required data-keep
                        @error('email') aria-invalid="true" aria-describedby="email-error" @enderror>
                    @error('email')
                        <p class="dos-error" id="email-error">{{ $message }}</p>
                    @else
                        <p class="dos-hint">You sign in with this address. As the admin, you can invite the rest of your team afterwards.</p>
                    @enderror
                </div>

                <div>
                    <label class="dos-label" for="password">Password</label>
                    <input class="dos-input" id="password" name="password" type="password" autocomplete="new-password" minlength="12" required
                        @error('password') aria-invalid="true" aria-describedby="password-error" @enderror>
                    @error('password')
                        <p class="dos-error" id="password-error">{{ $message }}</p>
                    @else
                        <p class="dos-hint">At least 12 characters. A few words you will remember work well.</p>
                    @enderror
                </div>

                <div>
                    <label class="dos-label" for="password_confirmation">Password, again</label>
                    <input class="dos-input" id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" required>
                </div>

                <button class="dos-button" type="button" data-next hidden>Continue</button>
            </fieldset>

            <fieldset class="mt-10 space-y-5" data-step>
                <legend class="font-display text-ink mb-4 text-lg font-bold">Your organization</legend>

                <div>
                    <label class="dos-label" for="organization_name">Organization name</label>
                    <input class="dos-input" id="organization_name" name="organization_name" type="text" value="{{ old('organization_name') }}" autocomplete="organization" maxlength="255" required data-keep
                        @error('organization_name') aria-invalid="true" aria-describedby="organization_name-error" @enderror>
                    @error('organization_name')
                        <p class="dos-error" id="organization_name-error">{{ $message }}</p>
                    @else
                        <p class="dos-hint">The name your team and your donors know you by.</p>
                    @enderror
                </div>

                <div class="grid gap-5 sm:grid-cols-3">
                    <div class="sm:col-span-2">
                        <label class="dos-label" for="legal_name">Legal name</label>
                        <input class="dos-input" id="legal_name" name="legal_name" type="text" value="{{ old('legal_name') }}" maxlength="255" data-keep
                            @error('legal_name') aria-invalid="true" aria-describedby="legal_name-error" @enderror>
                        @error('legal_name') <p class="dos-error" id="legal_name-error">{{ $message }}</p> @enderror
                    </div>

                    <div>
                        <label class="dos-label" for="ein">EIN</label>
                        <input class="dos-input font-mono" id="ein" name="ein" type="text" value="{{ old('ein') }}" inputmode="numeric" placeholder="12-3456789"
                            pattern="\s*[0-9]{2}[\s\-]?[0-9]{7}\s*" title="An EIN has nine digits, such as 12-3456789." data-keep
                            @error('ein') aria-invalid="true" aria-describedby="ein-error" @enderror>
                        @error('ein') <p class="dos-error" id="ein-error">{{ $message }}</p> @enderror
                    </div>

                    <p class="dos-hint -mt-3 sm:col-span-3">
                        The name and number the IRS has for you. Receipts state both, and none can be issued without them. You can add them later.
                    </p>
                </div>

                <div>
                    <label class="dos-label" for="address_line1">Mailing address</label>
                    <input class="dos-input" id="address_line1" name="address_line1" type="text" value="{{ old('address_line1') }}" autocomplete="address-line1" maxlength="255" placeholder="Street address" data-keep
                        @error('address_line1') aria-invalid="true" aria-describedby="address_line1-error" @enderror>
                    @error('address_line1') <p class="dos-error" id="address_line1-error">{{ $message }}</p> @enderror
                    <input class="dos-input mt-2" id="address_line2" name="address_line2" type="text" value="{{ old('address_line2') }}" autocomplete="address-line2" maxlength="255"
                        placeholder="Suite or unit" aria-label="Address line 2" data-keep>
                </div>

                <div class="grid gap-5 sm:grid-cols-6">
                    <div class="sm:col-span-3">
                        <label class="dos-label" for="city">City</label>
                        <input class="dos-input" id="city" name="city" type="text" value="{{ old('city') }}" autocomplete="address-level2" maxlength="120" data-keep>
                    </div>
                    <div class="sm:col-span-1">
                        <label class="dos-label" for="region">State</label>
                        <input class="dos-input" id="region" name="region" type="text" value="{{ old('region') }}" autocomplete="address-level1" maxlength="64" data-keep>
                    </div>
                    <div class="sm:col-span-2">
                        <label class="dos-label" for="postal_code">ZIP code</label>
                        <input class="dos-input" id="postal_code" name="postal_code" type="text" value="{{ old('postal_code') }}" autocomplete="postal-code" maxlength="20" data-keep>
                    </div>
                </div>

                <div>
                    <label class="dos-label" for="fiscal_year_start_month">Fiscal year starts in</label>
                    <select class="dos-input" id="fiscal_year_start_month" name="fiscal_year_start_month" required data-keep>
                        @foreach ($months as $number => $month)
                            <option value="{{ $number }}" @selected((int) old('fiscal_year_start_month', 1) === $number)>{{ $month }}</option>
                        @endforeach
                    </select>
                    @error('fiscal_year_start_month')
                        <p class="dos-error">{{ $message }}</p>
                    @else
                        <p class="dos-hint">"This year" on the Home page and in reports means this fiscal year.</p>
                    @enderror
                </div>

                <div>
                    <label class="dos-label" for="tax_status">Tax status, as receipts state it</label>
                    <textarea class="dos-input" id="tax_status" name="tax_status" rows="3" maxlength="1000" data-keep
                        @error('tax_status') aria-invalid="true" aria-describedby="tax_status-error" @enderror>{{ old('tax_status', $taxStatus) }}</textarea>
                    @error('tax_status')
                        <p class="dos-error" id="tax_status-error">{{ $message }}</p>
                    @else
                        <p class="dos-hint">
                            This wording suits a 501(c)(3) public charity in the United States. Your legal name and EIN are filled in where it says
                            <span class="font-mono text-[0.8125em]">{legal_name}</span> and <span class="font-mono text-[0.8125em]">{ein}</span>.
                        </p>
                    @enderror
                </div>

                <div class="flex gap-3">
                    <button class="dos-button-quiet" type="button" data-back hidden>Back</button>
                    <button class="dos-button" type="button" data-next hidden>Continue</button>
                </div>
            </fieldset>

            <fieldset class="mt-10 space-y-5" data-step>
                <legend class="font-display text-ink mb-4 text-lg font-bold">Starting defaults</legend>

                <div>
                    <label class="dos-label" for="fund_name">Default fund</label>
                    <input class="dos-input" id="fund_name" name="fund_name" type="text" value="{{ old('fund_name', 'General Operating Fund') }}" maxlength="255" required data-keep
                        @error('fund_name') aria-invalid="true" aria-describedby="fund_name-error" @enderror>
                    @error('fund_name')
                        <p class="dos-error" id="fund_name-error">{{ $message }}</p>
                    @else
                        <p class="dos-hint">A gift goes here unless it names another fund, and so does a gift made online. You can add more funds at any time.</p>
                    @enderror
                </div>

                <div>
                    <label class="dos-label" for="annual_goal">Annual fundraising goal <span class="text-ink-muted font-normal">(optional)</span></label>
                    <div class="relative">
                        <span class="text-ink-muted pointer-events-none absolute inset-y-0 left-3.5 flex items-center" aria-hidden="true">$</span>
                        <input class="dos-input pl-8 tabular-nums" id="annual_goal" name="annual_goal" type="text" value="{{ old('annual_goal') }}" inputmode="decimal" placeholder="250,000" data-keep
                            @error('annual_goal') aria-invalid="true" aria-describedby="annual_goal-error" @enderror>
                    </div>
                    @error('annual_goal')
                        <p class="dos-error" id="annual_goal-error">{{ $message }}</p>
                    @else
                        <p class="dos-hint">The Home page measures the year's revenue against it.</p>
                    @enderror
                </div>

                <div class="flex gap-3">
                    <button class="dos-button-quiet" type="button" data-back hidden>Back</button>
                    <button class="dos-button" type="submit">Finish setup</button>
                </div>
            </fieldset>
        </form>
    </div>

    <x-slot:scripts>
        <script>
            (() => {
                const form = document.querySelector('[data-setup-form]');

                if (! form) {
                    return;
                }

                const steps = [...form.querySelectorAll('[data-step]')];
                const markers = [...document.querySelectorAll('[data-step-marker]')];
                const kept = [...form.querySelectorAll('[data-keep]')];
                const storageKey = 'donoros.setup';
                let current = 0;

                // What was typed survives a reload. Passwords are never kept.
                const read = () => {
                    try {
                        return JSON.parse(window.sessionStorage.getItem(storageKey) ?? '{}');
                    } catch {
                        return {};
                    }
                };
                const write = () => {
                    try {
                        window.sessionStorage.setItem(storageKey, JSON.stringify(Object.fromEntries(kept.map((field) => [field.name, field.value]))));
                    } catch {
                        // Storage is unavailable. The form works without it.
                    }
                };

                if (form.dataset.hasOld !== '1') {
                    const stored = read();

                    kept.forEach((field) => {
                        if (typeof stored[field.name] === 'string') {
                            field.value = stored[field.name];
                        }
                    });
                }

                kept.forEach((field) => field.addEventListener('input', write));

                const show = (index, focus = true) => {
                    current = index;
                    steps.forEach((step, i) => {
                        step.hidden = i !== index;
                        step.classList.toggle('mt-10', false);
                    });
                    markers.forEach((marker, i) => {
                        marker.dataset.state = i < index ? 'done' : i === index ? 'current' : 'todo';
                        i === index ? marker.setAttribute('aria-current', 'step') : marker.removeAttribute('aria-current');
                    });

                    if (focus) {
                        (steps[index].querySelector('[aria-invalid="true"]') ?? steps[index].querySelector('input, select, textarea'))?.focus();
                    }
                };

                const isValid = (step) => {
                    const password = form.elements.password;
                    const again = form.elements.password_confirmation;

                    again.setCustomValidity(password.value === again.value ? '' : 'The two passwords do not match.');

                    return [...step.querySelectorAll('input, select, textarea')].every((field) => field.reportValidity());
                };

                // The form is checked here, a step at a time, so a field on a
                // step that is not showing never blocks the form unseen.
                form.noValidate = true;
                document.querySelector('[data-setup-steps]').hidden = false;
                form.querySelectorAll('[data-next], [data-back]').forEach((button) => { button.hidden = false; });

                form.querySelectorAll('[data-next]').forEach((button) => button.addEventListener('click', () => {
                    if (isValid(steps[current])) {
                        show(current + 1);
                    }
                }));
                form.querySelectorAll('[data-back]').forEach((button) => button.addEventListener('click', () => show(current - 1)));

                form.addEventListener('submit', (event) => {
                    if (current < steps.length - 1) {
                        event.preventDefault();

                        if (isValid(steps[current])) {
                            show(current + 1);
                        }

                        return;
                    }

                    const invalid = steps.findIndex((step) => [...step.querySelectorAll('input, select, textarea')].some((field) => ! field.checkValidity()));

                    if (invalid !== -1) {
                        event.preventDefault();
                        show(invalid);
                        isValid(steps[invalid]);

                        return;
                    }

                    try {
                        window.sessionStorage.removeItem(storageKey);
                    } catch {
                        // Nothing was kept.
                    }
                });

                show(Math.max(0, steps.findIndex((step) => step.querySelector('[aria-invalid="true"]'))), false);
            })();
        </script>
    </x-slot:scripts>
</x-public.layout>
