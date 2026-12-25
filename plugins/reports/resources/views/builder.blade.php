<div class="space-y-5 p-3 sm:p-6" dir="rtl">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <flux:heading size="xl">گزارش‌ساز</flux:heading>
            <flux:subheading>{{ $team->name }} · داده‌های فعال هر پروژه</flux:subheading>
        </div>
        <div class="flex gap-2">
            <flux:button size="sm" wire:click="newReport">گزارش جدید</flux:button>
            <flux:button size="sm" variant="ghost" :href="route('khoneh', ['current_team' => $team])" wire:navigate>بازگشت به میزکار</flux:button>
        </div>
    </div>
    @if ($saved)
        <div class="flex flex-wrap items-center gap-2">
            <flux:text>گزارش‌های ذخیره‌شده</flux:text>
            @foreach ($saved as $report)
                <flux:button size="sm" wire:key="report-{{ $report['id'] }}" wire:click="open('{{ $report['id'] }}')" :variant="$editing === $report['id'] ? 'primary' : 'outline'">
                    {{ $report['name'] }} · {{ $projects->get($report['project'])->name }}
                </flux:button>
            @endforeach
        </div>
    @endif
    <flux:card>
        <form wire:submit="build" class="space-y-4">
            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                <flux:input label="نام گزارش" wire:model="form.name" />
                <flux:select label="پروژه" wire:model.live="form.project">
                    <option value="">انتخاب پروژه</option>
                    @foreach ($projects as $option)
                        <option wire:key="project-{{ $option->uuid }}" value="{{ $option->uuid }}">{{ $option->name }}</option>
                    @endforeach
                </flux:select>
                <flux:input label="کلید گروه‌بندی" wire:model="form.group" />
                @foreach (['aggregate', 'chart', 'operator'] as $field)
                    <flux:select wire:key="mode-{{ $field }}" :label="$fields[$field]['label']" wire:model.live="form.{{ $field }}">
                        @foreach ($fields[$field]['options'] as $value => $text)
                            <option value="{{ $value }}">{{ $text }}</option>
                        @endforeach
                    </flux:select>
                @endforeach
                @if (($form['aggregate'] ?? '') !== 'count')
                    <flux:input label="کلید مقدار عددی" wire:model="form.metric" />
                @endif
                @if (($form['operator'] ?? '') !== 'always')
                    <flux:input label="کلید فیلتر" wire:model="form.filter" />
                    @if (($form['operator'] ?? '') !== 'empty')
                        <flux:input label="مقدار فیلتر" wire:model="form.expected" />
                    @endif
                @endif
                <flux:input type="number" min="0" max="3650" label="روزهای اخیر (صفر = همه)" wire:model="form.days" />
            </div>
            <flux:text class="text-xs">کلید اولین مقدار ریشه، title برای عنوان یا created_at برای تاریخ ایجاد را وارد کنید. در محاسبات عددی فقط مقدارهای عددی لحاظ می‌شوند.</flux:text>
            @if ($errors->any())
                <p role="alert" class="text-sm text-red-600">{{ $errors->first() }}</p>
            @endif
            <div class="flex flex-wrap gap-2">
                <flux:button type="submit" variant="primary">نمایش گزارش</flux:button>
                @if ($mayManage)
                    <flux:button type="button" wire:click="save">{{ $editing ? 'ذخیره تغییرات' : 'ذخیره در میزکار' }}</flux:button>
                    @if ($editing)
                        <flux:button type="button" variant="danger" wire:click="delete('{{ $editing }}')" wire:confirm="این گزارش حذف شود؟">حذف گزارش</flux:button>
                    @endif
                @endif
            </div>
        </form>
    </flux:card>
    @if ($preview && $project)
        @include('kada-reports::chart', ['chart' => $preview])
    @endif
</div>
