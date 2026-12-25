@php $value = $field?->typedValue(); @endphp
@if ($field?->value_type === 'attachment' && $field->attachment_token && ! $record->trashed())
    <a class="break-all text-blue-700 underline dark:text-blue-300" href="{{ route('projects.records.attachment', ['current_team' => $team, 'project' => $project, 'record' => $record, 'value' => $field->id]) }}" download>{{ $value }}</a>
@elseif ($field?->value_type === 'relation')
    @if ($related = $this->relatedRecords->get($value))
        <a class="break-words text-blue-700 underline dark:text-blue-300" href="{{ route('projects.records.show', ['current_team' => $team, 'project' => $project, 'record' => $related]) }}" wire:navigate>{{ $related->title ?: '#'.$related->id }}</a>
    @else
        <span class="text-neutral-500">رکورد در دسترس نیست</span>
    @endif
@elseif ($field?->value_type === 'formula')
    <bdi dir="ltr" class="font-medium">{{ $value }}</bdi>
    <code class="block break-all text-xs text-neutral-500" dir="ltr">{{ $field->value_text }}</code>
@elseif (is_bool($value))
    <flux:badge :color="$value ? 'green' : 'zinc'" size="sm">{{ $value ? 'بله' : 'خیر' }}</flux:badge>
@elseif ($value instanceof \DateTimeInterface)
    <bdi dir="ltr" class="whitespace-nowrap text-xs">{{ $value->format($field->value_type === 'date' ? 'Y-m-d' : 'Y-m-d H:i:s') }}</bdi>
@elseif (is_null($value) || $value === '')
    <span class="text-neutral-400">—</span>
@else
    <span class="whitespace-pre-line break-words">{{ $value }}</span>
@endif
