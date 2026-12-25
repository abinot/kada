<x-layouts::app.header :title="$title ?? null">
    <main class="mx-auto w-full max-w-none px-3 py-4 sm:px-4 sm:py-5 lg:px-5">
        {{ $slot }}
    </main>
</x-layouts::app.header>
