{{--
    An AI connection that cannot be approved: AI connections are off, or the
    request names another server. Nothing is shared.
--}}
<x-public.layout :title="$heading.' · DonorOS'">
    <div class="dos-card">
        <h1 class="dos-heading">{{ $heading }}</h1>
        <p class="text-ink-muted mt-2">{{ $message }}</p>
    </div>
</x-public.layout>
