<?php

use App\Models\ChatSession;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\On;
use Livewire\Volt\Component;

new class extends Component
{
    public ?int $activeSessionId = null;

    public string $search = '';

    public function mount(?int $activeSessionId = null): void
    {
        $this->activeSessionId = $activeSessionId;
    }

    public function createSession(): void
    {
        $this->authorize('create', ChatSession::class);

        $session = auth()->user()->chatSessions()->create([
            'model_llm' => config('llm.model'),
        ]);

        $this->activeSessionId = $session->id;
        $this->search = '';

        $this->dispatch('agent-session-created', sessionId: $session->id);
    }

    public function selectSession(int $sessionId): void
    {
        $session = ChatSession::query()->findOrFail($sessionId);
        $this->authorize('view', $session);

        $this->activeSessionId = $session->id;
        $this->dispatch('agent-session-selected', sessionId: $session->id);
    }

    #[On('agent-session-selected')]
    public function syncActiveSession(int $sessionId): void
    {
        $this->activeSessionId = $sessionId;
    }

    #[On('agent-session-created')]
    public function handleSessionCreated(int $sessionId): void
    {
        $this->activeSessionId = $sessionId;
    }

    #[On('agent-session-updated')]
    public function refreshSessions(?int $sessionId = null): void
    {
        if ($sessionId !== null) {
            $this->activeSessionId = $sessionId;
        }
    }

    public function with(): array
    {
        $term = trim($this->search);

        $sessions = auth()->user()
            ->chatSessions()
            ->withCount('chatMessages')
            ->when($term !== '', function (Builder $query) use ($term): void {
                $query->where(function (Builder $nested) use ($term): void {
                    $nested->where('judul', 'like', "%{$term}%")
                        ->orWhere('model_llm', 'like', "%{$term}%");

                    if (ctype_digit(ltrim($term, '#'))) {
                        $nested->orWhereKey((int) ltrim($term, '#'));
                    }
                });
            })
            ->latest('id')
            ->get();

        return [
            'sessions' => $sessions,
        ];
    }
}; ?>

<aside class="panel flex flex-col p-3" aria-label="Daftar sesi obrolan">
    <div class="flex items-center justify-between gap-2 px-2 pb-3 pt-1">
        <div>
            <h2 class="text-xs font-semibold uppercase tracking-wider muted">Sesi saya</h2>
            <p class="text-[11px] muted">{{ $sessions->count() }} riwayat</p>
        </div>
        @can('create', App\Models\ChatSession::class)
            <button
                type="button"
                wire:click="createSession"
                wire:loading.attr="disabled"
                wire:target="createSession"
                class="btn-primary !min-h-[34px] !px-3 !py-1.5 text-xs"
            >
                <span wire:loading.remove wire:target="createSession" class="inline-flex items-center gap-1.5">
                    <x-jejaksa.icon name="plus" size="14" />Baru
                </span>
                <span wire:loading.inline-flex wire:target="createSession" class="items-center gap-1.5">
                    Membuat…
                </span>
            </button>
        @endcan
    </div>

    <div class="mb-3 px-1">
        <label for="agent-session-search" class="sr-only">Cari sesi obrolan</label>
        <input
            id="agent-session-search"
            type="search"
            wire:model.live.debounce.200ms="search"
            placeholder="Cari sesi atau model…"
            class="!py-2 text-xs"
        >
    </div>

    <div class="flex max-h-[540px] flex-col gap-2 overflow-y-auto px-1">
        @forelse($sessions as $item)
            <button
                type="button"
                wire:key="sidebar-session-{{ $item->id }}"
                wire:click="selectSession({{ $item->id }})"
                wire:loading.attr="disabled"
                wire:target="selectSession({{ $item->id }})"
                class="block w-full rounded-lg border p-3 text-left transition-colors {{ $activeSessionId === $item->id ? 'border-teal-600 bg-teal-950/50 text-slate-100' : 'border-slate-800/80 bg-slate-900/40 text-slate-300 hover:border-slate-600 hover:bg-slate-900/80' }}"
                @if($activeSessionId === $item->id) aria-current="true" @endif
            >
                <p class="truncate text-sm font-medium">{{ $item->judul ?? 'Sesi #'.$item->id }}</p>
                <div class="mt-1.5 flex items-center justify-between gap-2 text-[10px] muted">
                    <span class="truncate mono">{{ $item->model_llm ?? config('llm.model') }}</span>
                    <span class="shrink-0">{{ $item->chat_messages_count }} pesan</span>
                </div>
                <p class="mt-1 text-[10px] muted">{{ $item->created_at?->diffForHumans() }}</p>
            </button>
        @empty
            <div class="rounded-lg border border-dashed border-slate-700/80 px-3 py-6 text-center text-xs muted">
                @if(trim($search) !== '')
                    Tidak ada sesi yang cocok dengan "{{ $search }}".
                @else
                    Belum ada sesi. Klik <strong>Baru</strong> untuk memulai.
                @endif
            </div>
        @endforelse
    </div>
</aside>
