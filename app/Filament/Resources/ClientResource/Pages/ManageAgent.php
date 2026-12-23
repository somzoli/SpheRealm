<?php

namespace App\Filament\Resources\ClientResource\Pages;

use App\Filament\Resources\ClientResource;
use App\Services\Agents;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Renderless;

/** Processes, logs, files and settings of a computer through its agent. The work is done in resources/js/agent.js. */
class ManageAgent extends Page
{
    use InteractsWithRecord;

    protected static string $resource = ClientResource::class;

    protected string $view = 'filament.pages.agent';

    public function mount(int | string $record): void
    {
        $this->record = $this->resolveRecord($record);
        $this->authorizeAgent();
    }

    public function hydrate(): void
    {
        // Livewire updates do not pass through the check of mount().
        $this->authorizeAgent();
    }

    private function authorizeAgent(): void
    {
        abort_unless(auth()->user()->can('manageAgent', $this->record), 403);
        abort_unless($this->record->agent, 404);
    }

    public function getTitle(): string | Htmlable
    {
        return $this->record->name;
    }

    public function getSubheading(): ?string
    {
        return $this->record->agent->os;
    }

    protected function getHeaderActions(): array
    {
        return [
            ClientResource::connectAction(throughAgent: true)->record($this->record),
            ClientResource::deviceAction()->record($this->record),
        ];
    }

    /** Address for one connection to the agent. */
    #[Renderless]
    public function connection(Agents $agents): string
    {
        Log::info('Agent session', ['by' => auth()->user()->name, 'computer' => $this->record->name]);
        $base = config('remote.url') ?: (request()->isSecure() ? 'wss' : 'ws').'://'.request()->getHttpHost().'/remote-gateway';

        return rtrim($base, '/').'/session?'.$agents->sessionQuery($this->record->agent, auth()->user());
    }

    /** What the agent told last, for the time when it is not connected. */
    #[Renderless]
    public function lastKnown(Agents $agents): array
    {
        return $agents->lastKnown($this->record->agent);
    }

    /** The page received a newer answer than the one the agent sent by itself. As text, so Livewire leaves it as it is. */
    #[Renderless]
    public function keep(string $name, string $data, Agents $agents): void
    {
        $data = json_decode($data, true);
        abort_unless(in_array($name, Agents::KEPT, true) && is_array($data), 422);
        $agents->keep($this->record->agent, $name, $data);
    }

    /** Whether it is worth connecting again. */
    #[Renderless]
    public function isOnline(Agents $agents): bool
    {
        return $agents->isOnline($this->record->agent);
    }
}
