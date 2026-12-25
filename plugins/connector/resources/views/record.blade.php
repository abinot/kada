<div class="mx-auto max-w-2xl space-y-4 p-4 sm:p-6">
    <flux:heading size="xl">اتصال به سرویس بیرونی</flux:heading>
    <flux:subheading>{{ $project->name }} · {{ $record->title }}</flux:subheading>
    <flux:card class="space-y-4">
        <flux:text>فقط شناسهٔ عمومی این رکورد برای سرویس مجاز فرستاده می‌شود.</flux:text>
        <flux:heading>آخرین پاسخ</flux:heading>
        <p class="break-words" dir="auto">{{ $result ?? 'پاسخی ثبت نشده است.' }}</p>
        <div class="flex flex-wrap gap-2">
            <flux:button variant="primary" wire:click="fetch">دریافت داده</flux:button>
            <flux:button wire:click="$refresh">تازه‌سازی نتیجه</flux:button>
            <flux:button variant="ghost" :href="route('projects.records.show', ['current_team' => $project->team, 'project' => $project, 'record' => $record])" wire:navigate>بازگشت به رکورد</flux:button>
        </div>
        <p class="text-sm" role="status">{{ $message }}</p>
    </flux:card>
</div>
