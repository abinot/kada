<figure class="min-w-0 space-y-4 rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900" data-chart="{{ $chart['chart'] }}">
    <figcaption>
        <flux:heading>{{ $chart['title'] }}</flux:heading>
        <flux:text>{{ $chart['project'] }} · {{ $chart['total'] }} رکورد · {{ ['count' => 'تعداد', 'sum' => 'مجموع', 'avg' => 'میانگین', 'min' => 'کمینه', 'max' => 'بیشینه'][$chart['aggregate']] }}</flux:text>
    </figcaption>
    @if (! $chart['groups'])
        <flux:text>داده‌ای با این شرایط پیدا نشد.</flux:text>
    @elseif ($chart['chart'] === 'column')
        <div class="flex items-end gap-4 overflow-x-auto pb-2">
            @foreach ($chart['groups'] as $row)
                <div class="flex min-w-20 flex-1 flex-col items-center gap-2" wire:key="column-{{ $loop->index }}">
                    <bdi class="text-xs font-medium">{{ $row['value'] }}</bdi>
                    <div class="flex h-36 w-8 items-end rounded-t bg-zinc-100 dark:bg-zinc-800">
                        <div @class(['w-full rounded-t', 'bg-teal-600' => $row['value'] >= 0, 'bg-rose-500' => $row['value'] < 0]) style="height: {{ $row['percent'] }}%"></div>
                    </div>
                    <span class="max-w-32 truncate text-xs" title="{{ $row['label'] }}">{{ $row['label'] }}</span>
                </div>
            @endforeach
        </div>
    @else
        <table class="w-full text-start text-sm">
            <thead><tr class="text-zinc-500"><th class="text-start">گروه</th><th class="text-end">مقدار</th></tr></thead>
            <tbody>
                @foreach ($chart['groups'] as $row)
                    <tr wire:key="bar-{{ $loop->index }}">
                        <th class="py-2 text-start font-normal">
                            <span class="break-all">{{ $row['label'] }}</span>
                            @if ($chart['chart'] === 'bar')
                                <div class="mt-1 h-2 overflow-hidden rounded-full bg-zinc-100 dark:bg-zinc-800">
                                    <div @class(['h-full rounded-full', 'bg-teal-600' => $row['value'] >= 0, 'bg-rose-500' => $row['value'] < 0]) style="width: {{ $row['percent'] }}%"></div>
                                </div>
                            @endif
                        </th>
                        <td class="ps-4 text-end tabular-nums"><bdi>{{ $row['value'] }}</bdi></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</figure>
