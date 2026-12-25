<x-layouts::app title="پشتیبان‌گیری و بازیابی">
    <div dir="rtl" class="mx-auto flex max-w-5xl flex-col gap-6 py-3" lang="fa">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="space-y-1">
                <flux:heading size="xl">پشتیبان‌گیری و بازیابی</flux:heading>
                <flux:text>میزکار «{{ $team->name }}»</flux:text>
            </div>
            <flux:button :href="route('khoneh', ['current_team' => $team])" variant="ghost">بازگشت به میزکار</flux:button>
        </div>

        @unless ($owner)
            <flux:card>برای حفاظت از داده‌های همهٔ پروژه‌ها، تنها مالک میزکار می‌تواند پشتیبان بگیرد یا آن را بازیابی کند.</flux:card>
        @else
            @if (session('status'))
                <p role="status" class="text-sm text-emerald-700 dark:text-emerald-300">{{ session('status') }}</p>
            @endif
            @if ($errors->any())
                <div role="alert" class="text-sm text-red-700 dark:text-red-300">
                    @foreach ($errors->all() as $message)
                        <p>{{ $message }}</p>
                    @endforeach
                </div>
            @endif
            <div class="grid gap-4 md:grid-cols-2">
                <flux:card class="flex flex-col gap-4">
                    <flux:heading size="lg">ساخت نسخهٔ رمزگذاری‌شده</flux:heading>
                    <flux:text>پروژه‌های فعال، رکوردها، فیلدهای تودرتو و تکراری، تاریخچه، فایل‌های خصوصی، نماهای مشترک و داده‌های افزونه‌ها در یک فایل ذخیره می‌شوند.</flux:text>
                    <flux:text>فایل را پیش از انقضا دانلود کنید. برای بازیابی به همین حساب، میزکار و کلید رمزگذاری سرور نیاز دارید.</flux:text>
                    <form class="mt-auto" method="post" action="{{ route('backups.store', ['current_team' => $team]) }}">
                        @csrf
                        <flux:button type="submit" variant="primary" data-test="backup-create">ساخت فایل پشتیبان</flux:button>
                    </form>
                </flux:card>
                <flux:card class="flex flex-col gap-4">
                    <flux:heading size="lg">بازیابی در میزکار جدید</flux:heading>
                    <flux:text>میزکار اصلی حفظ می‌شود. فقط شما عضو نسخهٔ بازیابی‌شده خواهید بود. پس از بررسی، اعضا را دعوت و افزونه‌ها را دوباره فعال کنید. فایل‌های بزرگ را از بخش درخواست‌های اخیر بازیابی کنید.</flux:text>
                    <form class="flex flex-col items-start gap-4" enctype="multipart/form-data" method="post" action="{{ route('backups.restore', ['current_team' => $team]) }}">
                        @csrf
                        <label class="block w-full text-sm">
                            فایل کادا (حداکثر {{ $maxMb }} مگابایت)
                            <input class="mt-2 block w-full rounded-lg border border-zinc-300 p-2 dark:border-zinc-600" name="archive" type="file" accept=".kada" required>
                        </label>
                        <label class="flex items-center gap-2 text-sm"><input name="confirm" type="checkbox" value="1" required> ساخت یک میزکار جدید را تأیید می‌کنم.</label>
                        <flux:button type="submit" data-test="backup-restore">شروع بازیابی</flux:button>
                    </form>
                </flux:card>
            </div>

            <section class="space-y-3" aria-live="polite" data-backup-operations @if ($pending) data-backup-pending @endif>
                <div class="flex items-center justify-between gap-3">
                    <flux:heading size="lg">درخواست‌های اخیر</flux:heading>
                    <flux:button size="sm" :href="route('backups.index', ['current_team' => $team])">تازه‌سازی</flux:button>
                </div>
                @forelse ($operations as $operation)
                    @php($parameters = ['current_team' => $team, 'backup' => $operation->uuid])
                    <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                        <div class="space-y-1 text-sm">
                            <p class="font-medium">{{ $operation->operation === 'export' ? 'پشتیبان‌گیری' : 'بازیابی' }} · <bdi>{{ $operation->created_at }}</bdi></p>
                            @if ($operation->status === 'failed')
                                <p data-test="backup-failed" role="alert" class="text-red-700 dark:text-red-300">ناموفق؛ اعتبار فایل، دسترسی و فضای ذخیره‌سازی را بررسی کنید.</p>
                            @elseif ($operation->status !== 'completed')
                                <flux:text>{{ $operation->status === 'queued' ? 'در صف پردازش' : 'در حال پردازش' }}</flux:text>
                            @elseif ($operation->operation === 'export')
                                <flux:text>{{ number_format($operation->bytes) }} بایت · معتبر تا <bdi>{{ $operation->expires_at }}</bdi></flux:text>
                            @else
                                <flux:text>بازیابی انجام شد.</flux:text>
                            @endif
                        </div>
                        <div class="flex flex-wrap gap-2">
                            @if ($operation->status === 'completed' && $operation->operation === 'export')
                                <flux:button size="sm" :href="route('backups.download', $parameters)" data-test="backup-download">دانلود</flux:button>
                                <details class="rounded-lg border border-zinc-200 px-3 py-1.5 text-sm dark:border-zinc-600">
                                    <summary class="cursor-pointer">بازیابی از سرور</summary>
                                    <form class="mt-3 space-y-3" method="post" action="{{ route('backups.recover', $parameters) }}">
                                        @csrf
                                        <label class="flex items-center gap-2"><input name="confirm" type="checkbox" value="1" required> ساخت میزکار جدید را تأیید می‌کنم.</label>
                                        <flux:button type="submit" size="sm">بازیابی همین نسخه</flux:button>
                                    </form>
                                </details>
                            @elseif ($operation->restored_uuid)
                                <flux:button size="sm" :href="route('khoneh', ['current_team' => $operation->restored_uuid])" data-test="backup-open">مشاهدهٔ میزکار جدید</flux:button>
                            @endif
                            @if (in_array($operation->status, ['completed', 'failed'], true))
                                <form method="post" action="{{ route('backups.destroy', $parameters) }}">
                                    @csrf
                                    @method('DELETE')
                                    <flux:button size="sm" type="submit" variant="ghost">حذف درخواست</flux:button>
                                </form>
                            @endif
                        </div>
                    </div>
                @empty
                    <flux:text>هنوز درخواستی ثبت نکرده‌اید.</flux:text>
                @endforelse
            </section>
        @endunless
    </div>
</x-layouts::app>
