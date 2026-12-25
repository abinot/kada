@foreach ($nodes as $node)
    <div
        wire:key="value-{{ $node->id }}"
        class="border-s-2 border-neutral-200 dark:border-neutral-700 ps-2 sm:ps-4 my-2"
        style="margin-inline-start: {{ min($level * 0.75, 3) }}rem"
    >
        <div class="flex flex-wrap items-start gap-2">
            <div class="font-medium text-sm">{{ $node->key }}</div>
            @if ($node->label)
                <div class="text-xs text-neutral-400">{{ $node->label }}</div>
            @endif
            <div class="text-xs text-neutral-400 bg-neutral-100 dark:bg-neutral-800 px-1.5 py-0.5 rounded">
                {{ \App\Services\RecordFields::TYPES[$node->value_type] ?? $node->value_type }}
            </div>
        </div>

        <div class="mt-1">
            @include('pages.projects.records.partials.field-value', ['field' => $node])
        </div>

        @if ($node->children->isNotEmpty())
            @include('pages.projects.records.partials.value-tree', [
                'nodes' => $node->children,
                'level' => $level + 1,
            ])
        @endif
    </div>
@endforeach
