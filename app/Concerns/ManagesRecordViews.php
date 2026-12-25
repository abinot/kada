<?php

namespace App\Concerns;

use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;

trait ManagesRecordViews
{
    public string $viewName = '';

    public bool $shareView = false;

    #[Computed]
    public function savedViews(): Collection
    {
        return $this->project->recordViewsFor(auth()->user())->orderBy('name')
            ->get(['id', 'user_id', 'shared', 'name']);
    }

    /** @return array{key: string, occurrence: int} */
    protected function columnReference(array $column): array
    {
        return ['key' => $column['key'], 'occurrence' => $column['occurrence']];
    }

    public function saveView(): void
    {
        $user = auth()->user();
        abort_unless($user->can('view', $this->project) && (! $this->shareView || $user->can('update', $this->project)), 403);
        $this->viewName = trim($this->viewName);
        $this->validate([
            'viewName' => ['required', 'string', 'max:100'],
            'filters' => ['array', 'list', 'max:30'],
            'filters.*' => ['array:key,operator,value'],
            'filters.*.key' => ['required', 'string', 'max:100'],
            'filters.*.operator' => ['required', 'in:contains,equals,gt,gte,lt,lte,empty,not_empty'],
            'filters.*.value' => ['nullable', 'string', 'max:500'],
            'search' => ['nullable', 'string', 'max:500'],
            'searchMode' => ['in:simple,advanced'],
            'sortDir' => ['in:asc,desc'],
            'sortBy' => ['string', 'max:100'],
            'sortType' => ['in:auto,numeric,text'],
            'selectedColumns' => ['array', 'list', 'max:500'],
            'selectedColumns.*' => ['string', 'max:100'],
            'viewMode' => ['in:tree,table'],
        ], ['viewName.required' => 'یک نام برای نما بنویس.']);

        $sortColumn = $this->availableColumns[$this->sortBy] ?? null;
        $settings = [
            'filters' => $this->filters, 'search' => $this->search, 'searchMode' => $this->searchMode,
            'sortDir' => $this->sortDir, 'sortType' => $this->sortType, 'viewMode' => $this->viewMode,
            'sortBy' => $sortColumn ? $this->columnReference($sortColumn) : $this->sortBy,
            'columns' => array_map($this->columnReference(...), $this->selectedColumnDefinitions),
        ];
        DB::table('record_views')->upsert([[
            'project_id' => $this->project->id, 'user_id' => $user->id,
            'name' => $this->viewName, 'shared' => $this->shareView,
            'settings' => json_encode($settings, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'created_at' => now(), 'updated_at' => now(),
        ]], ['project_id', 'user_id', 'shared', 'name'], ['settings', 'updated_at']);
        unset($this->savedViews);
        Flux::toast(variant: 'success', text: 'نما ذخیره شد.');
    }

    public function applyView(int $id): void
    {
        $user = auth()->user();
        abort_unless($user->can('view', $this->project), 403);
        $view = $this->project->recordViewsFor($user)->where('id', $id)->first();
        abort_unless($view, 404);
        $settings = json_decode($view->settings, true, 512, JSON_THROW_ON_ERROR);
        $this->refreshColumns();
        $lookup = [];
        foreach ($this->availableColumns as $column) {
            $lookup[$column['key']][$column['occurrence']] = $column['id'];
        }
        $this->selectedColumns = [];
        foreach ($settings['columns'] as $column) {
            if ($columnId = $lookup[$column['key']][$column['occurrence']] ?? null) {
                $this->selectedColumns[] = $columnId;
            }
        }
        $sort = $settings['sortBy'];
        $this->sortBy = is_array($sort) ? ($lookup[$sort['key']][$sort['occurrence']] ?? 'created_at') : $sort;
        foreach (['filters', 'search', 'searchMode', 'sortDir', 'sortType', 'viewMode'] as $property) {
            $this->{$property} = $settings[$property];
        }
        $this->viewName = $view->name;
        $this->shareView = $view->user_id === $user->id && (bool) $view->shared;
        $this->showFilterPanel = $this->filters !== [];
        $this->clearSelection();
        $this->clearExportColumns();
        $this->resetListing();
        unset($this->selectedColumnDefinitions);
    }

    public function deleteView(int $id): void
    {
        $user = auth()->user();
        abort_unless($user->can('view', $this->project), 403);
        $deleted = $this->project->recordViewsFor($user)->where('user_id', $user->id)->where('id', $id)->delete();
        abort_unless($deleted, 404);
        unset($this->savedViews);
    }
}
