@php
    $paginator = $paginator ?? $this->records;
    $current = $paginator->currentPage();
    $last = max(1, $paginator->lastPage());
    $window = 2;
    $pages = [];

    for ($page = 1; $page <= $last; $page++) {
        if ($page === 1 || $page === $last || abs($page - $current) <= $window) {
            $pages[] = $page;
        }
    }
@endphp

<div class="mt-4 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3" data-test="records-pagination">
    <flux:text class="text-xs text-neutral-500">
        نمایش {{ $paginator->firstItem() ?? 0 }} تا {{ $paginator->lastItem() ?? 0 }} از {{ $paginator->total() }} رکورد
    </flux:text>

    @if ($last > 1)
        <nav class="flex flex-wrap items-center justify-center gap-1" aria-label="صفحه‌بندی رکوردها">
            <button
                type="button"
                wire:click="previousPage('page')"
                @disabled($paginator->onFirstPage())
                class="rounded-md border border-zinc-200 dark:border-zinc-700 px-2.5 py-1.5 text-xs disabled:opacity-40 hover:bg-zinc-100 dark:hover:bg-zinc-800"
            >
                قبلی
            </button>

            @php $previous = null; @endphp
            @foreach ($pages as $page)
                @if ($previous !== null && $page - $previous > 1)
                    <span class="px-1 text-xs text-neutral-400">…</span>
                @endif

                <button
                    type="button"
                    wire:click="gotoPage({{ $page }}, 'page')"
                    @if ($page === $current) aria-current="page" @endif
                    class="min-w-8 rounded-md border px-2.5 py-1.5 text-xs {{ $page === $current
                        ? 'border-zinc-900 bg-zinc-900 text-white dark:border-zinc-100 dark:bg-zinc-100 dark:text-zinc-900'
                        : 'border-zinc-200 dark:border-zinc-700 hover:bg-zinc-100 dark:hover:bg-zinc-800' }}"
                >
                    {{ $page }}
                </button>

                @php $previous = $page; @endphp
            @endforeach

            <button
                type="button"
                wire:click="nextPage('page')"
                @disabled(! $paginator->hasMorePages())
                class="rounded-md border border-zinc-200 dark:border-zinc-700 px-2.5 py-1.5 text-xs disabled:opacity-40 hover:bg-zinc-100 dark:hover:bg-zinc-800"
            >
                بعدی
            </button>
        </nav>
    @endif
</div>
