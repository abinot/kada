@php
    $type = $definition['type'] ?? 'string';
    $label = ($definition['label'] ?? $model).(($definition['required'] ?? false) ? ' *' : '');
    $choices = $type === 'project' ? $projects : ($definition['options'] ?? []);
@endphp
<div wire:key="field-{{ $model }}" class="space-y-1">
    @if ($type === 'boolean')
        <flux:checkbox :label="$label" wire:model="{{ $model }}" />
    @elseif (in_array($type, ['select', 'project'], true))
        <flux:select :label="$label" wire:model="{{ $model }}">
            <option value="">انتخاب کنید</option>
            @foreach ($choices as $value => $text)
                <option value="{{ array_is_list($choices) ? $text : $value }}">{{ $text }}</option>
            @endforeach
        </flux:select>
    @elseif ($type === 'secret')
        <flux:input type="password" autocomplete="new-password" :label="$label" wire:model="{{ $model }}" dir="ltr" placeholder="برای حفظ مقدار قبلی خالی بگذارید" />
    @else
        <flux:input :type="in_array($type, ['number', 'integer']) ? 'number' : ($type === 'url' ? 'url' : 'text')" :label="$label" wire:model="{{ $model }}" />
    @endif
    @if (isset($definition['help']))
        <flux:text class="text-xs">{{ $definition['help'] }}</flux:text>
    @endif
</div>
