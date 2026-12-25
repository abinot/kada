<?php

namespace App\Concerns;

use App\Models\Team;
use App\Services\ProjectAccess;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;

trait EditsProjectAccess
{
    public string $accessLabel = '';

    public bool $canCreateProjects = true;

    public array $defaultAccess = ['view', 'create', 'edit', 'delete', 'manage'];

    public array $projectAccess = [];

    abstract protected function accessTeam(): Team;

    #[Computed]
    public function accessProjects(): Collection
    {
        $team = $this->accessTeam();

        return auth()->user()->can('inviteMember', $team)
            ? $team->projects()->orderBy('name')->get(['id', 'name']) : collect();
    }

    #[Computed]
    public function accessPresets(): Collection
    {
        $team = $this->accessTeam();
        if (! auth()->user()->can('inviteMember', $team)) {
            return collect();
        }

        return $team->memberships()->with('user:id,name')->where('role', 'member')
            ->whereNotNull('project_access')->get()
            ->filter(fn ($member): bool => filled($member->project_access['label'] ?? null))
            ->mapWithKeys(fn ($member): array => [$member->id => $member->project_access['label'].' · '.$member->user->name]);
    }

    public function copyAccess(int $membershipId): void
    {
        $team = $this->accessTeam();
        Gate::authorize('inviteMember', $team);
        $member = $team->memberships()->where('role', 'member')->whereNotNull('project_access')->findOrFail($membershipId);
        $this->loadProjectAccess($member->project_access);
        $this->projectAccess = array_intersect_key($this->projectAccess, $this->accessProjects->keyBy('id')->all());
    }

    public function updatedDefaultAccess(): void
    {
        if (! in_array('view', $this->defaultAccess, true)) {
            $this->defaultAccess = [];
            $this->canCreateProjects = false;
        }
    }

    public function customizeAccess(int $projectId): void
    {
        if (array_key_exists($projectId, $this->projectAccess)) {
            unset($this->projectAccess[$projectId]);
        } else {
            $this->projectAccess[$projectId] = $this->defaultAccess;
        }
    }

    public function updatedProjectAccess(mixed $value, ?string $key): void
    {
        if ($key !== null) {
            $id = (int) $key;
            if (isset($this->projectAccess[$id]) && ! in_array('view', (array) $this->projectAccess[$id], true)) {
                $this->projectAccess[$id] = [];
            }
        }
    }

    private function loadProjectAccess(?array $settings): void
    {
        $this->accessLabel = $settings['label'] ?? '';
        $this->canCreateProjects = $settings['create_projects'] ?? true;
        $this->defaultAccess = $settings['default'] ?? array_keys(ProjectAccess::ABILITIES);
        $this->projectAccess = $settings['projects'] ?? [];
    }

    /** @return array{label: string, create_projects: bool, default: list<string>, projects: array<int, list<string>>}|null */
    private function validatedAccess(Team $team): ?array
    {
        $abilities = array_keys(ProjectAccess::ABILITIES);
        $this->validate([
            'accessLabel' => ['string', 'max:60'],
            'canCreateProjects' => ['boolean'],
            'defaultAccess' => ['array', 'list'],
            'defaultAccess.*' => ['string', Rule::in($abilities)],
            'projectAccess' => ['array'],
            'projectAccess.*' => ['array', 'list'],
            'projectAccess.*.*' => ['string', Rule::in($abilities)],
        ]);

        if ($this->projectAccess && array_diff(array_keys($this->projectAccess), $team->projects()->pluck('id')->all())) {
            throw ValidationException::withMessages(['projectAccess' => 'پروژه باید متعلق به همین میزکار باشد.']);
        }

        $normalize = static fn (array $rights): array => in_array('view', $rights, true)
            ? array_values(array_intersect($abilities, $rights)) : [];
        $default = $normalize($this->defaultAccess);
        if (blank($this->accessLabel) && $this->canCreateProjects && $default === $abilities && $this->projectAccess === []) {
            return null;
        }

        return [
            'label' => trim($this->accessLabel),
            'create_projects' => $this->canCreateProjects && in_array('view', $default, true),
            'default' => $default,
            'projects' => array_map($normalize, $this->projectAccess),
        ];
    }
}
