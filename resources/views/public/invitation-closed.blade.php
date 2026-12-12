<x-public.layout title="Invitation closed · DonorOS">
    <div class="dos-card text-center">
        <h1 class="dos-heading">This invitation is closed</h1>
        <p class="text-ink-muted mt-2">
            The link has expired or has already been used. Ask an admin to send your invitation again,
            or sign in if you have already chosen a password.
        </p>
        <p class="mt-6">
            <a class="dos-button-quiet" href="{{ url('/login') }}">Go to sign in</a>
        </p>
    </div>
</x-public.layout>
