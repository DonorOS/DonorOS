<x-public.layout title="The demo is being reset · DonorOS">
    <x-slot:head>
        <meta http-equiv="refresh" content="30">
    </x-slot:head>

    <div class="dos-card text-center" data-demo-resetting>
        <h1 class="dos-heading">The demo is being reset</h1>
        <p class="text-ink-soft mt-3">
            Its sample data is put back every {{ \App\Services\Demo\DemoMode::RESET_EVERY_HOURS }} hours, which takes a minute or two.
            This page tries again on its own.
        </p>
    </div>
</x-public.layout>
