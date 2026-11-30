<?php

use App\Models\ChatSession;
use App\Models\Scan;
use App\Models\Target;
use App\Models\ToolCall;
use App\Services\Agent\StartAgentTurn;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\On;
use Livewire\Volt\Component;

new class extends Component
{
    public ?int $sessionId = null;

    public int $targetId = 0;

    public bool $pollingEnabled = true;

    public string $lastCheckedAt = '';

    public function mount(?int $sessionId = null, int $targetId = 0): void
    {
        $this->sessionId = $sessionId;
        $this->targetId = $targetId;
        $this->lastCheckedAt = now()->format('H:i:s');
    }

    public function refreshStatus(): void
    {
        $this->lastCheckedAt = now()->format('H:i:s');
    }

    public function togglePolling(): void
    {
        $this->pollingEnabled = ! $this->pollingEnabled;
        $this->lastCheckedAt = now()->format('H:i:s');
    }

    #[On('agent-session-selected')]
    public function handleSessionSelected(int $sessionId): void
    {
        $this->sessionId = $sessionId;
        $this->lastCheckedAt = now()->format('H:i:s');
    }

    #[On('agent-session-created')]
    public function handleSessionCreated(int $sessionId): void
    {
        $this->sessionId = $sessionId;
        $this->lastCheckedAt = now()->format('H:i:s');
    }

    #[On('agent-turn-started')]
    public function handleTurnStarted(int $sessionId, int $targetId): void
    {
        $this->sessionId = $sessionId;
        $this->targetId = $targetId;
        $this->lastCheckedAt = now()->format('H:i:s');
    }

    #[On('agent-session-updated')]
    public function handleSessionUpdated(): void
    {
        $this->lastCheckedAt = now()->format('H:i:s');
    }

    public function with(): array
    {
        $user = auth()->user();

        $visibleTargetIds = Target::query()
            ->visibleTo($user)
            ->select('id');

        $scans = Scan::query()
            ->with(['target', 'scanProfile'])
            ->whereIn('target_id', $visibleTargetIds)
            ->latest('id')
            ->take(5)
            ->get();

        $activeSession = $this->authorizedSession();

        $sessionToolCalls = $activeSession
            ? ToolCall::query()
                ->with('tool')
                ->whereHas('chatMessage', fn (Builder $query) => $query->where('chat_session_id', $activeSession->id))
                ->latest('id')
                ->take(10)
                ->get()
            : collect();

        $agentBusy = $activeSession ? StartAgentTurn::isBusy($activeSession) : false;
        $activeScansCount = $scans->whereIn('status', [Scan::QUEUED, Scan::RUNNING])->count();

        $overallStatus = match (true) {
            $agentBusy && $activeScansCount > 0 => 'Agent & Scan aktif',
            $agentBusy => 'Agent memproses tool',
            $activeScansCount > 0 => "Memindai ({$activeScansCount} aktif)",
            default => 'Siaga',
        };

        return [
            'scans' => $scans,
            'sessionToolCalls' => $sessionToolCalls,
            'agentBusy' => $agentBusy,
            'activeScansCount' => $activeScansCount,
            'overallStatus' => $overallStatus,
        ];
    }

    private function authorizedSession(): ?ChatSession
    {
        if ($this->sessionId === null) {
            return null;
        }

        $session = ChatSession::query()->find($this->sessionId);

        if ($session === null || auth()->user()->cannot('view', $session)) {
            return null;
        }

        return $session;
    }
}; ?>

<div @if($pollingEnabled) wire:poll.2s="refreshStatus" @endif class="flex flex-col gap-4">
    <div class="rounded-lg border border-slate-700/80 bg-slate-950/70 p-3.5">
        <div class="flex items-center justify-between gap-3">
            <div class="flex items-center gap-2.5 min-w-0">
                <span class="relative flex h-2.5 w-2.5 shrink-0">
                    @if($pollingEnabled && ($agentBusy || $activeScansCount > 0))
                        <span class="absolute inline-flex h-full w-full animate-ping rounded-full bg-teal-400 opacity-75"></span>
                    @endif
                    <span class="relative inline-flex h-2.5 w-2.5 rounded-full {{ $pollingEnabled ? 'bg-teal-400' : 'bg-slate-500' }}"></span>
                </span>
                <div class="min-w-0">
                    <p class="text-[11px] uppercase tracking-wider muted">Status Eksekusi Server</p>
                    <p class="truncate text-xs font-semibold text-slate-100">{{ $overallStatus }}</p>
                </div>
            </div>
            <button
                type="button"
                wire:click="togglePolling"
                class="rounded-md border border-slate-700 px-2.5 py-1 text-[11px] font-medium text-slate-200 hover:border-teal-500 hover:text-teal-200"
            >
                {{ $pollingEnabled ? 'Jeda poll' : 'Aktifkan poll' }}
            </button>
        </div>
        <div class="mt-2.5 flex items-center justify-between border-t border-slate-800 pt-2 text-[11px] muted">
            <span>Interval: {{ $pollingEnabled ? '2 dtk (wire:poll)' : 'Dijeda' }}</span>
            <span class="mono">Cek: {{ $lastCheckedAt }}</span>
        </div>
    </div>

    <div>
        <div class="mb-2 flex items-center justify-between">
            <h3 class="text-xs font-semibold uppercase tracking-wider muted">Progres Pemindaian DAST</h3>
            <a href="{{ route('scans.index') }}" wire:navigate class="text-[11px] text-link">Lihat semua</a>
        </div>

        <div class="flex flex-col gap-2.5">
            @forelse($scans as $scan)
                @php
                    $progress = max(0, min(100, (int) $scan->progress));
                    $barColor = match ($scan->status) {
                        \App\Models\Scan::COMPLETED => 'bg-emerald-400',
                        \App\Models\Scan::FAILED => 'bg-rose-400',
                        \App\Models\Scan::CANCELLED => 'bg-slate-500',
                        default => 'bg-teal-400',
                    };
                    $badgeTone = match ($scan->status) {
                        \App\Models\Scan::COMPLETED => 'success',
                        \App\Models\Scan::RUNNING => 'info',
                        \App\Models\Scan::QUEUED => 'warning',
                        \App\Models\Scan::FAILED => 'danger',
                        default => 'neutral',
                    };
                @endphp
                <div wire:key="monitor-scan-{{ $scan->id }}" class="rounded-lg border border-slate-800 bg-slate-900/60 p-3">
                    <div class="flex items-start justify-between gap-2">
                        <div class="min-w-0">
                            <a href="{{ route('scans.show', ['record' => $scan->id]) }}" wire:navigate class="block truncate text-xs font-semibold text-slate-100 hover:text-teal-300">
                                #{{ $scan->id }} · {{ $scan->target?->nama ?? 'Target' }}
                            </a>
                            <p class="truncate text-[11px] muted">{{ $scan->scanProfile?->nama ?? 'Profil scan' }}</p>
                        </div>
                        <x-jejaksa.badge :value="$badgeTone" :label="$scan->status" />
                    </div>

                    <div class="mt-2.5">
                        <div class="mb-1 flex items-center justify-between text-[11px]">
                            <span class="muted">Progres</span>
                            <span class="mono font-semibold text-slate-200">{{ $progress }}%</span>
                        </div>
                        <div
                            class="h-2 w-full overflow-hidden rounded-full bg-slate-800"
                            role="progressbar"
                            aria-label="Progres pemindaian #{{ $scan->id }}"
                            aria-valuenow="{{ $progress }}"
                            aria-valuemin="0"
                            aria-valuemax="100"
                        >
                            <div class="h-full rounded-full transition-all duration-300 {{ $barColor }}" style="width: {{ $progress }}%"></div>
                        </div>
                    </div>
                </div>
            @empty
                <div class="rounded-lg border border-dashed border-slate-800 p-4 text-center text-xs muted">
                    Belum ada pemindaian DAST di latar belakang.
                </div>
            @endforelse
        </div>
    </div>

    <div>
        <h3 class="mb-2 text-xs font-semibold uppercase tracking-wider muted">Log Tool Sesi Aktif</h3>
        <div class="flex max-h-[260px] flex-col gap-2 overflow-y-auto">
            @forelse($sessionToolCalls as $call)
                @php
                    $callTone = match ($call->status) {
                        'success' => 'success',
                        'failed' => 'danger',
                        default => 'warning',
                    };
                @endphp
                <div wire:key="monitor-tool-{{ $call->id }}" class="rounded-lg border border-slate-800 bg-slate-950/70 p-2.5 text-xs">
                    <div class="flex items-center justify-between gap-2">
                        <span class="truncate mono font-semibold text-teal-200">{{ $call->tool?->nama ?? 'tool' }}</span>
                        <x-jejaksa.badge :value="$callTone" :label="$call->status" />
                    </div>
                    <p class="mt-1 text-[10px] muted">{{ $call->created_at?->format('H:i:s') }}</p>
                    @if($call->hasil)
                        <pre class="mt-1.5 max-h-24 overflow-auto rounded bg-slate-900/90 p-2 text-[11px] leading-snug text-slate-300">{{ \Illuminate\Support\Str::limit(($call->hasil['output'] ?? json_encode($call->hasil)), 360) }}</pre>
                    @elseif($call->error_msg)
                        <p class="mt-1 text-[11px] text-rose-300">{{ \Illuminate\Support\Str::limit($call->error_msg, 180) }}</p>
                    @endif
                </div>
            @empty
                <div class="rounded-lg border border-dashed border-slate-800 p-4 text-center text-xs muted">
                    Belum ada eksekusi tool pada sesi ini.
                </div>
            @endforelse
        </div>
    </div>
</div>
