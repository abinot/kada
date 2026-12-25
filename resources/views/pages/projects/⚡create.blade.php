<?php

use App\Models\Project;
use App\Models\Team;
use App\Support\TeamContext;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Validate;
use Livewire\Component;

new #[Layout('layouts.app')] #[Title('پروژه جدید')] class extends Component
{
    public Team $team;

    public function mount(): void
    {
        $team = TeamContext::resolve();
        abort_unless($team, 403);
        $this->authorize('create', [Project::class, $team]);
        $this->team = $team;
    }

    #[Validate('required|string|max:255')]
    public string $name = '';

    #[Validate('nullable|string|max:5000')]
    public string $description = '';

    public function save()
    {
        $this->validate();

        $team = $this->team;
        $this->authorize('create', [Project::class, $team]);

        $project = Project::create([
            'team_id' => $team->id,
            'name' => $this->name,
            'description' => $this->description,
        ]);

        session()->flash('success', 'پروژه ساخته شد.');

        return $this->redirectRoute('projects.show', [
            'current_team' => $team->uuid,
            'project' => $project,
        ], navigate: true);
    }

};
?>

<div class="p-3 sm:p-4 md:p-6">
    <flux:card>
        <flux:heading size="lg">ساخت پروژه جدید</flux:heading>

        <form wire:submit="save" class="space-y-6 mt-6">
            <flux:input
                wire:model="name"
                label="نام پروژه"
                placeholder="مثلاً: فهرست نیازمندان"
                required
                autofocus
            />

            <flux:textarea
                wire:model="description"
                label="توضیحات"
                rows="4"
                placeholder="توضیحات اختیاری"
            />

            <div class="flex gap-2">
                <flux:button type="submit" variant="primary">
                    ذخیره
                </flux:button>
                <flux:button
                    :href="route('khoneh', ['current_team' => $team->uuid])"
                    variant="ghost"
                    wire:navigate
                >
                    انصراف
                </flux:button>
            </div>
        </form>
    </flux:card>
</div>
