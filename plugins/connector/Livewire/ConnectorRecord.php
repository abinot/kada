<?php

namespace Plugins\Connector\Livewire;

use App\Core\Plugins\PluginRecordData;
use App\Models\Project;
use App\Models\Record;
use App\Support\TeamContext;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Plugins\Connector\Main;

#[Layout('layouts.app')]
#[Title('اتصال به سرویس بیرونی')]
class ConnectorRecord extends Component
{
    #[Locked]
    public Project $project;

    #[Locked]
    public Record $record;

    public string $message = '';

    public function mount(Project $project, Record $record): void
    {
        TeamContext::resolve($project);
        $this->project = $project;
        $this->record = $record;
    }

    public function fetch(Main $connector): void
    {
        $actor = auth()->user();
        abort_unless($actor && $connector->activation($this->project, $this->record, $actor, 'api'), 403);
        $queued = RateLimiter::attempt('connector:'.$this->project->id.':'.$actor->id, 10,
            fn (): bool => $connector->enqueue(['actor' => $actor, 'project' => $this->project, 'record' => $this->record], 'api'));
        $this->message = $queued ? 'درخواست در صف قرار گرفت. نتیجه را تازه کنید.' : 'کمی بعد دوباره تلاش کنید.';
    }

    public function render(): View
    {
        $actor = auth()->user();
        abort_unless($actor && app(Main::class)->activation($this->project, $this->record, $actor, 'api'), 403);

        return view()->file(dirname(__DIR__).'/resources/views/record.blade.php', [
            'result' => app(PluginRecordData::class)->get($this->record, 'connector', 'api_result:'.$this->project->id),
        ]);
    }
}
