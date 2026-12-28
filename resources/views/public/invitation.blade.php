<x-public.layout title="Choose your password · DonorOS">
    <div class="dos-card">
        <h1 class="dos-heading">Welcome, {{ $user->name }}</h1>
        <p class="text-ink-muted mt-2">
            You have been invited to {{ $organization }}'s donor workspace as {{ $user->role->getLabel() }}.
            Choose a password to finish setting up your account.
        </p>

        <form method="POST" action="{{ $action }}" class="mt-6 space-y-5" novalidate>
            @csrf

            <div>
                <label class="dos-label" for="email">Email</label>
                <input class="dos-input" id="email" type="email" value="{{ $user->email }}" autocomplete="username" readonly>
            </div>

            <div>
                <label class="dos-label" for="password">Password</label>
                <input class="dos-input" id="password" name="password" type="password" autocomplete="new-password" required autofocus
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

            <button class="dos-button" type="submit">Save and sign in</button>
        </form>
    </div>
</x-public.layout>
