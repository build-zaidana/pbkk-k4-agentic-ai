<?php

use App\Models\ChatSession;
use App\Models\Target;
use App\Services\Agent\CodeBlockExtractor;
use App\Services\Agent\StartAgentTurn;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use Livewire\Volt\Component;

new #[Layout('layouts.app')] class extends Component
{
    public const MAX_PROMPT_LENGTH = 4000;

    public ?int $sessionId = null;

    public int $targetId = 0;

    public string $prompt = '';

    public int $charCount = 0;

    public int $remainingChars = self::MAX_PROMPT_LENGTH;

    public ?string $selectedCodeId = null;

    public string $rightTab = 'code';

    public bool $typingAnimation = true;

    public int $lastRenderedAssistantId = 0;

    public ?string $errorNotice = null;

    /**
     * @return array<string, list<string>>
     */
    protected function rules(): array
    {
        return [
            'prompt' => ['required', 'string', 'min:3', 'max:'.self::MAX_PROMPT_LENGTH],
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function messages(): array
    {
        return [
            'prompt.required' => 'Kotak prompt tidak boleh dikosongkan!',
            'prompt.min' => 'Instruksi minimal terdiri atas 3 karakter.',
            'prompt.max' => 'Instruksi maksimal '.self::MAX_PROMPT_LENGTH.' karakter.',
        ];
    }

    public function mount(): void
    {
        $this->targetId = (int) $this->scannableTargets()->value('id');
        $this->sessionId = (int) ($this->sessions()->value('id') ?: 0) ?: null;
        $this->syncLastAssistantId();
    }

    public function updatedPrompt(): void
    {
        $this->charCount = mb_strlen($this->prompt);
        $this->remainingChars = self::MAX_PROMPT_LENGTH - $this->charCount;
        $this->errorNotice = null;

        if ($this->charCount > self::MAX_PROMPT_LENGTH) {
            $this->validateOnly('prompt', [
                'prompt' => ['max:'.self::MAX_PROMPT_LENGTH],
            ]);
        } else {
            $this->resetValidation('prompt');
        }
    }

    public function startSession(): void
    {
        $this->authorize('create', ChatSession::class);

        $session = auth()->user()->chatSessions()->create([
            'model_llm' => config('llm.model'),
        ]);

        $this->sessionId = $session->id;
        $this->resetPromptState();
        $this->selectedCodeId = null;
        $this->lastRenderedAssistantId = 0;

        $this->dispatch('agent-session-created', sessionId: $session->id);
    }

    #[On('agent-session-selected')]
    public function selectSession(int $sessionId): void
    {
        $session = ChatSession::query()->findOrFail($sessionId);
        $this->authorize('view', $session);

        $this->sessionId = $session->id;
        $this->selectedCodeId = null;
        $this->errorNotice = null;
        $this->syncLastAssistantId();
    }

    #[On('agent-session-created')]
    public function handleSessionCreated(int $sessionId): void
    {
        $session = ChatSession::query()->findOrFail($sessionId);
        $this->authorize('view', $session);

        $this->sessionId = $session->id;
        $this->resetPromptState();
        $this->selectedCodeId = null;
        $this->lastRenderedAssistantId = 0;
    }

    #[On('agent-code-selected')]
    public function selectCodeBlock(string $codeId): void
    {
        $this->selectedCodeId = $codeId;
        $this->rightTab = 'code';
    }

    public function switchRightTab(string $tab): void
    {
        if (in_array($tab, ['code', 'monitor'], true)) {
            $this->rightTab = $tab;
        }
    }

    public function toggleTypingAnimation(): void
    {
        $this->typingAnimation = ! $this->typingAnimation;
    }

    public function send(StartAgentTurn $agent): void
    {
        $this->errorNotice = null;
        $this->validate();

        $session = $this->currentSession();
        abort_if($session === null, 404);

        $target = Target::query()->findOrFail($this->targetId);
        $promptText = $this->prompt;

        $this->syncLastAssistantId();

        try {
            $agent->handle(auth()->user(), $session, $target, $promptText);
        } catch (ValidationException|AuthorizationException $e) {
            throw $e;
        } catch (Throwable) {
            $this->errorNotice = 'Gagal mengirim instruksi ke layanan AI. Periksa koneksi provider LLM lalu coba lagi.';

            return;
        }

        if ($session->judul === null || trim($session->judul) === '') {
            $session->update([
                'judul' => Str::limit(trim($promptText), 60),
            ]);
        }

        $this->resetPromptState();
        $this->selectedCodeId = null;

        $this->dispatch('agent-turn-started', sessionId: $session->id, targetId: $target->id);
        $this->dispatch('agent-session-updated', sessionId: $session->id);
    }

    public function with(CodeBlockExtractor $extractor): array
    {
        $session = $this->currentSession();

        $messages = $session
            ? $session->chatMessages()->with(['toolCalls.tool'])->oldest('id')->get()
            : collect();

        $codeBlocks = $extractor->extractFromMessages($messages);
        $activeCodeBlock = null;

        if ($this->selectedCodeId !== null) {
            foreach ($codeBlocks as $block) {
                if ($block['id'] === $this->selectedCodeId) {
                    $activeCodeBlock = $block;

                    break;
                }
            }
        }

        if ($activeCodeBlock === null && $codeBlocks !== []) {
            $activeCodeBlock = $codeBlocks[array_key_last($codeBlocks)];
        }

        $codeBlocksByMessage = [];
        foreach ($codeBlocks as $block) {
            $codeBlocksByMessage[$block['message_id']][] = $block;
        }

        $latestAssistantId = (int) ($messages->where('role', 'assistant')->where('isi', '!=', '')->last()?->id ?? 0);

        return [
            'targets' => $this->scannableTargets()->get(),
            'session' => $session,
            'messages' => $messages,
            'busy' => $session ? StartAgentTurn::isBusy($session) : false,
            'codeBlocks' => $codeBlocks,
            'activeCodeBlock' => $activeCodeBlock,
            'codeBlocksByMessage' => $codeBlocksByMessage,
            'latestAssistantId' => $latestAssistantId,
        ];
    }

    private function resetPromptState(): void
    {
        $this->prompt = '';
        $this->charCount = 0;
        $this->remainingChars = self::MAX_PROMPT_LENGTH;
        $this->errorNotice = null;
        $this->resetValidation('prompt');
    }

    private function syncLastAssistantId(): void
    {
        $session = $this->currentSession();

        if ($session === null) {
            $this->lastRenderedAssistantId = 0;

            return;
        }

        $this->lastRenderedAssistantId = (int) ($session->chatMessages()
            ->where('role', 'assistant')
            ->where('isi', '!=', '')
            ->max('id') ?? 0);
    }

    private function sessions()
    {
        return auth()->user()->chatSessions()->latest('id');
    }

    private function scannableTargets()
    {
        return Target::query()->where('status_verifikasi', Target::VERIFIED)->orderByDesc('id');
    }

    private function currentSession(): ?ChatSession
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

<div>
    <div class="page-head !mb-5">
        <div>
            <h1 class="page-title">Asisten AI Workspace</h1>
            <p class="page-description">Hub obrolan reaktif terhubung ke {{ config('llm.model') }} dan tool DAST pada target berizin.</p>
        </div>
        <div class="flex flex-wrap items-center gap-2.5">
            <button
                type="button"
                wire:click="toggleTypingAnimation"
                class="btn-secondary !min-h-[38px] !px-3 !py-1.5 text-xs"
                aria-pressed="{{ $typingAnimation ? 'true' : 'false' }}"
            >
                <span class="h-2 w-2 rounded-full {{ $typingAnimation ? 'bg-teal-400' : 'bg-slate-500' }}"></span>
                Animasi ketikan: {{ $typingAnimation ? 'Aktif' : 'Mati' }}
            </button>
            @can('create', App\Models\ChatSession::class)
                <button
                    wire:click="startSession"
                    wire:loading.attr="disabled"
                    wire:target="startSession"
                    type="button"
                    class="btn-primary !min-h-[38px] text-xs"
                >
                    <x-jejaksa.icon name="plus" size="16" />Sesi baru
                </button>
            @endcan
        </div>
    </div>

    <div class="mb-5 flex flex-wrap items-center justify-between gap-3 rounded-lg border border-teal-700/70 bg-teal-950/30 px-4 py-2.5 text-xs text-teal-100">
        <span>Terhubung ke LLM dan tool DAST sungguhan. Hanya target berstatus <strong>verified</strong> yang bisa diuji.</span>
        <span class="mono text-[11px] text-teal-300/90">{{ count($codeBlocks) }} blok kode · {{ $messages->count() }} pesan</span>
    </div>

    @if($errorNotice)
        <div role="alert" class="mb-4 rounded-lg border border-rose-500/50 bg-rose-950/40 p-3 text-sm text-rose-200">
            {{ $errorNotice }}
        </div>
    @endif

    <div class="grid items-start gap-5 xl:grid-cols-[248px_minmax(0,1fr)_minmax(340px,430px)] lg:grid-cols-[236px_minmax(0,1fr)]">
        <livewire:agent.session-sidebar :active-session-id="$sessionId" />

        <section class="panel flex min-w-0 flex-col overflow-hidden" aria-label="Panel obrolan utama">
            @if($session === null)
                <div class="empty py-24">
                    <h2 class="text-2xl font-semibold tracking-tight">Mulai sesi pengujian</h2>
                    <p>Buat sesi baru dari sidebar atau tombol di atas, pilih target berizin, lalu tulis tujuan pengujian.</p>
                </div>
            @else
                <div class="panel-heading">
                    <div class="min-w-0">
                        <h2 class="truncate text-sm font-semibold text-slate-100">{{ $session->judul ?? 'Sesi #'.$session->id }}</h2>
                        <p class="mt-0.5 text-[11px] muted mono">Model: {{ $session->model_llm ?? config('llm.model') }}</p>
                    </div>
                    <div class="flex items-center gap-2">
                        @if($busy)
                            <x-jejaksa.badge value="warning" label="Agent memproses…" />
                        @else
                            <x-jejaksa.badge value="success" label="Siap" />
                        @endif
                    </div>
                </div>

                <div
                    @if($busy) wire:poll.2s @endif
                    class="max-h-[540px] space-y-5 overflow-y-auto p-5 md:p-6"
                    aria-label="Riwayat percakapan"
                >
                    @forelse($messages as $message)
                        @php
                            $shouldAnimateTyping = $typingAnimation
                                && $message->role === 'assistant'
                                && $message->isi !== ''
                                && $message->id === $latestAssistantId
                                && $message->id > $lastRenderedAssistantId;
                            $messageBlocks = $codeBlocksByMessage[$message->id] ?? [];
                        @endphp
                        <div wire:key="chat-msg-{{ $message->id }}" class="flex flex-col">
                            <div class="mb-1.5 flex items-center gap-2 text-[10px] uppercase tracking-widest muted {{ $message->role === 'user' ? 'justify-end' : 'justify-between' }}">
                                <span>{{ $message->role === 'user' ? 'Anda' : 'Jejaksa AI' }} · {{ $message->created_at?->format('H:i') }}</span>
                            </div>

                            @if($message->isi !== '' && $message->role === 'user')
                                <div class="chat-bubble user whitespace-pre-wrap text-slate-100">{{ $message->isi }}</div>
                            @elseif($message->isi !== '')
                                {{-- LLM output is untrusted: raw HTML is stripped and unsafe links dropped before rendering. --}}
                                <div
                                    x-data="typingReveal({ active: {{ $shouldAnimateTyping ? 'true' : 'false' }}, messageId: {{ $message->id }} })"
                                    @if($shouldAnimateTyping) data-animate-typing="true" @endif
                                    class="chat-bubble"
                                >
                                    <div x-ref="content" class="chat-md" :class="{ 'is-typing': typing }">{!! Str::markdown($message->isi, ['html_input' => 'strip', 'allow_unsafe_links' => false]) !!}</div>

                                    <div class="mt-3 flex flex-wrap items-center justify-between gap-2 border-t border-slate-700/60 pt-2.5">
                                        <div class="flex flex-wrap items-center gap-1.5">
                                            @foreach($messageBlocks as $block)
                                                <button
                                                    type="button"
                                                    wire:key="msg-code-pill-{{ $block['id'] }}"
                                                    wire:click="selectCodeBlock('{{ $block['id'] }}')"
                                                    class="inline-flex items-center gap-1.5 rounded-md border border-teal-700/70 bg-teal-950/50 px-2 py-1 text-[11px] font-medium text-teal-200 hover:border-teal-400 hover:text-teal-100"
                                                >
                                                    <x-jejaksa.icon name="code" size="13" />
                                                    <span>{{ $block['filename'] }}</span>
                                                </button>
                                            @endforeach
                                        </div>

                                        <div class="flex items-center gap-2">
                                            <button
                                                type="button"
                                                x-show="typing"
                                                x-cloak
                                                @click="finish()"
                                                class="text-[11px] font-medium text-teal-300 hover:underline"
                                            >
                                                Tampilkan penuh
                                            </button>
                                            <button
                                                type="button"
                                                x-show="!typing"
                                                @click="replay()"
                                                class="text-[11px] muted hover:text-teal-300"
                                            >
                                                Putar ketikan
                                            </button>
                                        </div>
                                    </div>
                                </div>
                            @endif

                            @foreach($message->toolCalls as $toolCall)
                                <div wire:key="chat-tool-{{ $toolCall->id }}" class="mt-2 max-w-[88%] rounded-lg border border-slate-700 bg-slate-900/70 p-3 text-xs">
                                    <div class="flex items-center justify-between gap-2">
                                        <p class="font-semibold text-teal-200 mono">tool · {{ $toolCall->tool?->nama ?? '—' }}</p>
                                        <span class="text-[11px] muted">({{ $toolCall->status }})</span>
                                    </div>
                                    @if($toolCall->hasil)
                                        <pre class="mt-2 max-h-40 overflow-auto whitespace-pre-wrap rounded bg-slate-950/80 p-2.5 text-[11px] text-slate-300">{{ Str::limit(($toolCall->hasil['output'] ?? json_encode($toolCall->hasil)), 1200) }}</pre>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    @empty
                        <div class="py-12 text-center">
                            <p class="text-sm font-medium text-slate-200">Belum ada percakapan di sesi ini.</p>
                            <p class="mt-1 text-xs muted">Pilih target berizin di bawah, lalu minta agent memeriksa header keamanan, cookie, CSRF, atau rekomendasi kode perbaikan.</p>
                        </div>
                    @endforelse

                    <div wire:loading.flex wire:target="send" class="items-center gap-2.5 rounded-lg border border-teal-700/60 bg-teal-950/30 px-3.5 py-2.5 text-xs text-teal-200">
                        <span class="h-2.5 w-2.5 animate-ping rounded-full bg-teal-400"></span>
                        <span>Mengirim instruksi ke server AI…</span>
                    </div>

                    @if($busy)
                        <div class="flex items-center gap-2.5 rounded-lg border border-amber-500/40 bg-amber-950/25 px-3.5 py-2.5 text-xs text-amber-200">
                            <span class="h-2.5 w-2.5 animate-pulse rounded-full bg-amber-400"></span>
                            <span>Agent sedang memanggil tool DAST dan menyusun jawaban…</span>
                        </div>
                    @endif
                </div>

                <form wire:submit="send" class="border-t border-slate-700/80 bg-slate-950/40 p-5">
                    <div class="mb-3">
                        <label for="agent-target" class="mb-1 block text-[10px] uppercase tracking-widest muted">Target berizin</label>
                        <select
                            id="agent-target"
                            wire:model="targetId"
                            wire:loading.attr="disabled"
                            wire:target="send"
                            class="w-full rounded-lg bg-slate-900 text-sm"
                        >
                            @foreach($targets as $target)
                                <option value="{{ $target->id }}">{{ $target->nama }} — {{ $target->base_url }}</option>
                            @endforeach
                        </select>
                    </div>

                    <div class="relative">
                        <label for="agent-prompt" class="sr-only">Pesan untuk agent</label>
                        <textarea
                            id="agent-prompt"
                            wire:model.live.debounce.150ms="prompt"
                            wire:loading.attr="disabled"
                            wire:target="send"
                            rows="3"
                            required
                            maxlength="{{ self::MAX_PROMPT_LENGTH }}"
                            placeholder="mis. Periksa header keamanan HTTP pada target ini dan berikan contoh konfigurasi perbaikan dalam blok kode."
                            @disabled($busy)
                        ></textarea>
                    </div>

                    @error('prompt')
                        <div role="alert" class="mt-2 rounded-md border border-rose-500/50 bg-rose-950/40 px-3 py-2 text-xs text-rose-200">
                            {{ $message }}
                        </div>
                    @enderror

                    <div class="mt-3 flex flex-wrap items-center justify-between gap-3">
                        <div class="flex flex-wrap items-center gap-3 text-[11px]">
                            <span class="mono {{ $remainingChars < 0 ? 'font-semibold text-rose-400' : ($remainingChars < 200 ? 'text-amber-300' : 'muted') }}">
                                {{ $charCount }} / {{ self::MAX_PROMPT_LENGTH }} karakter (sisa {{ $remainingChars }})
                            </span>
                            <span class="hidden text-slate-600 sm:inline">•</span>
                            <span class="muted">Jangan masukkan kredensial sensitif.</span>
                        </div>

                        <button
                            type="submit"
                            class="btn-primary shrink-0 text-xs"
                            wire:loading.attr="disabled"
                            wire:target="send"
                            @disabled($busy || $remainingChars < 0)
                        >
                            <span wire:loading.remove wire:target="send" class="inline-flex items-center gap-1.5">
                                Kirim<x-jejaksa.icon name="arrow" size="16" />
                            </span>
                            <span wire:loading.inline-flex wire:target="send" class="items-center gap-1.5">
                                <svg class="h-4 w-4 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="3"></circle>
                                    <path class="opacity-90" fill="currentColor" d="M4 12a8 8 0 0 1 8-8v3a5 5 0 0 0-5 5H4z"></path>
                                </svg>
                                Memproses…
                            </span>
                        </button>
                    </div>
                </form>
            @endif
        </section>

        <aside class="panel flex min-w-0 flex-col overflow-hidden lg:col-span-2 xl:col-span-1" aria-label="Inspector kode dan log polling">
            <div class="flex items-center border-b border-slate-700/80 bg-slate-950/60 px-3 pt-2" role="tablist" aria-label="Panel kanan workspace">
                <button
                    type="button"
                    role="tab"
                    wire:click="switchRightTab('code')"
                    aria-selected="{{ $rightTab === 'code' ? 'true' : 'false' }}"
                    class="tab mr-5 inline-flex items-center gap-2 {{ $rightTab === 'code' ? 'active' : '' }}"
                >
                    <x-jejaksa.icon name="code" size="15" />
                    <span>Code Visualizer</span>
                    <span class="rounded-full bg-slate-800 px-1.5 py-0.5 text-[10px] mono text-teal-300">{{ count($codeBlocks) }}</span>
                </button>
                <button
                    type="button"
                    role="tab"
                    wire:click="switchRightTab('monitor')"
                    aria-selected="{{ $rightTab === 'monitor' ? 'true' : 'false' }}"
                    class="tab inline-flex items-center gap-2 {{ $rightTab === 'monitor' ? 'active' : '' }}"
                >
                    <span class="live-dot"></span>
                    <span>Polling Logs</span>
                </button>
            </div>

            <div class="p-4 {{ $rightTab === 'code' ? '' : 'hidden' }}" role="tabpanel" aria-label="Code Visualizer">
                @if($activeCodeBlock !== null)
                    @if(count($codeBlocks) > 1)
                        <div class="mb-3 flex flex-wrap gap-1.5">
                            @foreach($codeBlocks as $block)
                                <button
                                    type="button"
                                    wire:key="visualizer-tab-{{ $block['id'] }}"
                                    wire:click="selectCodeBlock('{{ $block['id'] }}')"
                                    class="rounded-md border px-2.5 py-1 text-[11px] mono transition-colors {{ $activeCodeBlock['id'] === $block['id'] ? 'border-teal-500 bg-teal-950/60 text-teal-200' : 'border-slate-700 bg-slate-900/60 text-slate-400 hover:border-slate-500 hover:text-slate-200' }}"
                                >
                                    {{ $block['filename'] }}
                                </button>
                            @endforeach
                        </div>
                    @endif

                    <div
                        class="overflow-hidden rounded-lg border border-slate-700/80 bg-[#080f1d]"
                        x-data="{
                            copied: false,
                            copyCode() {
                                const text = this.$refs.rawCode?.value ?? '';
                                if (!navigator.clipboard || text === '') return;
                                navigator.clipboard.writeText(text).then(() => {
                                    this.copied = true;
                                    setTimeout(() => { this.copied = false; }, 1600);
                                });
                            }
                        }"
                    >
                        <div class="flex items-center justify-between gap-2 border-b border-slate-800 bg-slate-900/90 px-3.5 py-2.5">
                            <div class="flex items-center gap-2.5 min-w-0">
                                <span class="window-dots" aria-hidden="true"><i></i><i></i><i></i></span>
                                <span class="truncate mono text-xs font-semibold text-slate-100">{{ $activeCodeBlock['filename'] }}</span>
                            </div>
                            <div class="flex items-center gap-2 shrink-0">
                                <span class="rounded bg-slate-800 px-2 py-0.5 text-[10px] uppercase tracking-wider text-teal-300 mono">{{ $activeCodeBlock['language'] }}</span>
                                <button
                                    type="button"
                                    @click="copyCode()"
                                    class="rounded border border-slate-700 px-2 py-1 text-[11px] text-slate-200 hover:border-teal-500 hover:text-teal-200"
                                >
                                    <span x-show="!copied">Salin</span>
                                    <span x-show="copied" x-cloak class="text-teal-300">Tersalin!</span>
                                </button>
                            </div>
                        </div>

                        <textarea x-ref="rawCode" class="sr-only" readonly aria-hidden="true">{{ $activeCodeBlock['code'] }}</textarea>

                        <div class="code-viewer max-h-[460px] overflow-auto">
                            <div class="code-viewer-grid">
                                <div class="code-gutter" aria-hidden="true">{{ implode("\n", range(1, $activeCodeBlock['lines'])) }}</div>
                                <pre class="code-surface"><code>{!! $activeCodeBlock['highlighted_html'] !!}</code></pre>
                            </div>
                        </div>

                        <div class="flex items-center justify-between border-t border-slate-800 bg-slate-900/70 px-3.5 py-2 text-[10px] muted mono">
                            <span>{{ $activeCodeBlock['lines'] }} baris</span>
                            <span>Pesan #{{ $activeCodeBlock['message_id'] }}@if($activeCodeBlock['created_at']) · {{ $activeCodeBlock['created_at'] }}@endif</span>
                        </div>
                    </div>
                @else
                    <div class="rounded-lg border border-dashed border-slate-700/80 bg-slate-950/50 px-5 py-12 text-center">
                        <div class="mx-auto mb-3 flex h-10 w-10 items-center justify-center rounded-lg border border-teal-700/70 bg-teal-950/50 text-teal-300">
                            <x-jejaksa.icon name="code" size="18" />
                        </div>
                        <h3 class="text-sm font-semibold text-slate-100">Code Visualizer Siap</h3>
                        <p class="mt-2 text-xs leading-relaxed muted">
                            Blok kode (<code class="text-teal-300">```html</code>, <code class="text-teal-300">```php</code>, <code class="text-teal-300">```http</code>, <code class="text-teal-300">```json</code>) dari balasan AI akan otomatis terdeteksi dan ditampilkan dengan sorotan sintaks di panel ini.
                        </p>
                    </div>
                @endif
            </div>

            <div class="p-4 {{ $rightTab === 'monitor' ? '' : 'hidden' }}" role="tabpanel" aria-label="Polling Logs">
                <livewire:agent.scan-monitor :session-id="$sessionId" :target-id="$targetId" />
            </div>
        </aside>
    </div>
</div>
