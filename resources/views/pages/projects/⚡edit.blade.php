<?php

use App\Models\Project;
use App\Support\TeamContext;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Validate;
use Livewire\Component;

new #[Layout('layouts.app')] #[Title('ویرایش پروژه')] class extends Component
{
    public $team;
    public Project $project;

    public bool $protectManagerRecords = false;

    #[Validate('required|string|max:255')]
    public string $name = '';

    #[Validate('nullable|string|max:5000')]
    public string $description = '';

    public function mount(Project $project): void
    {
        $this->team = TeamContext::resolve($project ?? null);
        abort_if(! $this->team, 403);
        abort_if($project->team_id !== $this->team->id, 404);

        $this->authorize('update', $project);
        $this->project = $project;
        $this->protectManagerRecords = (bool) $project->protect_manager_records;
        $this->name = $project->name;
        $this->description = $project->description ?? '';
    }

    public function save()
    {
        $this->authorize('update', $this->project);
        $this->validate();

        if (auth()->user()->can('protectRecords', $this->project)) {
            $this->project->protect_manager_records = $this->protectManagerRecords;
        }

        $this->project->update([
            'name' => $this->name,
            'description' => $this->description,
        ]);

        session()->flash('success', 'پروژه به‌روزرسانی شد.');

        return $this->redirectRoute('projects.show', [
            'current_team' => $this->team,
            'project' => $this->project,
        ], navigate: true);
    }
};
?>

<div class="p-3 sm:p-4 md:p-6">
    <flux:card>
        <flux:heading size="lg">ویرایش پروژه</flux:heading>

        <form wire:submit="save" class="space-y-6 mt-6">
            <flux:input wire:model="name" label="نام پروژه" required />
            <flux:textarea wire:model="description" label="توضیحات" rows="4" />
            @can('protectRecords', $project)
                <flux:checkbox wire:model="protectManagerRecords" label="فقط مدیران بتوانند رکوردهای ساخته‌شده توسط مدیر یا مالک را ویرایش یا حذف کنند" />
            @endcan

            <div class="flex gap-2">
                <flux:button type="submit" variant="primary">
                    ذخیره تغییرات
                </flux:button>
                <flux:button
                    :href="route('projects.show', ['current_team' => $team, 'project' => $project])"
                    variant="ghost"
                    wire:navigate
                >
                    انصراف
                </flux:button>
            </div>
        </form>
    </flux:card>
    @can('protectRecords', $project)
        <livewire:project-member-access :project="$project" />
    @endcan
</div>
