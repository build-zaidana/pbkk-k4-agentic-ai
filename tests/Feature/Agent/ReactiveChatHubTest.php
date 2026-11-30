<?php

use App\Models\ChatSession;
use App\Models\Scan;
use App\Models\ScanProfile;
use App\Models\Target;
use App\Models\Tool;
use App\Models\User;
use App\Services\Agent\CodeBlockExtractor;
use App\Services\Agent\SyntaxHighlighter;
use Illuminate\Support\Facades\Http;
use Livewire\Volt\Volt;

function chatHubAnalyst(): User
{
    return User::factory()->create()->assignRole('analyst');
}

function chatHubVerifiedTarget(?User $owner = null): Target
{
    $factory = Target::factory();

    if ($owner !== null) {
        $factory = $factory->for($owner);
    }

    return $factory->create([
        'base_url' => 'http://localhost:8000',
        'status_verifikasi' => Target::VERIFIED,
    ]);
}

it('mounts the twin Livewire components and wire:loading controls on /agent', function () {
    $analyst = chatHubAnalyst();
    chatHubVerifiedTarget();
    $analyst->chatSessions()->create(['judul' => 'Audit Header', 'model_llm' => 'qwen3:14b']);

    $this->actingAs($analyst)
        ->get('/agent')
        ->assertOk()
        ->assertSeeLivewire('agent.chat')
        ->assertSeeLivewire('agent.session-sidebar')
        ->assertSeeLivewire('agent.scan-monitor')
        ->assertSee('wire:loading.attr="disabled"', false)
        ->assertSee('wire:poll.2s="refreshStatus"', false);
});

it('synchronizes session-sidebar and main chat box via Livewire events', function () {
    $analyst = chatHubAnalyst();
    chatHubVerifiedTarget();

    $first = $analyst->chatSessions()->create(['judul' => 'Audit Cookie', 'model_llm' => 'qwen3:14b']);
    $first->chatMessages()->create(['role' => 'user', 'isi' => 'Periksa cookie target']);
    $first->chatMessages()->create(['role' => 'assistant', 'isi' => 'Cookie Secure hilang.']);

    $second = $analyst->chatSessions()->create(['judul' => 'Audit CORS', 'model_llm' => 'qwen3:14b']);
    $second->chatMessages()->create(['role' => 'assistant', 'isi' => 'Header CORS terlalu permisif.']);

    $this->actingAs($analyst);

    // Sidebar searches and dispatches selection event.
    Volt::test('agent.session-sidebar', ['activeSessionId' => $second->id])
        ->set('search', 'Cookie')
        ->assertSee('Audit Cookie')
        ->assertDontSee('Audit CORS')
        ->call('selectSession', $first->id)
        ->assertSet('activeSessionId', $first->id)
        ->assertDispatched('agent-session-selected', sessionId: $first->id);

    // Main chat listens to #[On('agent-session-selected')] and switches messages.
    Volt::test('agent.chat')
        ->assertSet('sessionId', $second->id)
        ->assertSee('Header CORS terlalu permisif.')
        ->dispatch('agent-session-selected', sessionId: $first->id)
        ->assertSet('sessionId', $first->id)
        ->assertSee('Cookie Secure hilang.');

    // Sidebar creates a new session and dispatches agent-session-created.
    $sidebar = Volt::test('agent.session-sidebar')
        ->call('createSession')
        ->assertDispatched('agent-session-created');

    $newId = $sidebar->get('activeSessionId');
    expect($newId)->toBeInt()->not->toBe($first->id)->not->toBe($second->id);

    Volt::test('agent.chat')
        ->dispatch('agent-session-created', sessionId: $newId)
        ->assertSet('sessionId', $newId);
});

it('enforces user_id isolation and blocks cross-user session access (IDOR)', function () {
    $owner = chatHubAnalyst();
    $intruder = chatHubAnalyst();
    chatHubVerifiedTarget();

    $privateSession = $owner->chatSessions()->create(['judul' => 'Rahasia Owner', 'model_llm' => 'qwen3:14b']);
    $privateSession->chatMessages()->create(['role' => 'assistant', 'isi' => 'Temuan internal rahasia.']);

    $this->actingAs($intruder);

    Volt::test('agent.session-sidebar')
        ->assertDontSee('Rahasia Owner')
        ->call('selectSession', $privateSession->id)
        ->assertForbidden();

    Volt::test('agent.chat')
        ->dispatch('agent-session-selected', sessionId: $privateSession->id)
        ->assertForbidden();
});

it('validates prompt length in real-time via updatedPrompt() and persists messages across reloads', function () {
    $analyst = chatHubAnalyst();
    $target = chatHubVerifiedTarget();

    Http::fake([
        '*/chat/completions' => Http::response([
            'choices' => [['message' => [
                'role' => 'assistant',
                'content' => 'Header Content-Security-Policy disarankan segera dipasang.',
            ]]],
        ]),
    ]);

    $this->actingAs($analyst);

    $chat = Volt::test('agent.chat')
        ->call('startSession')
        ->set('targetId', $target->id)
        ->set('prompt', 'ab')
        ->assertSet('charCount', 2)
        ->assertSet('remainingChars', 3998)
        ->call('send')
        ->assertHasErrors(['prompt' => 'min']);

    // Over-limit real-time check via updatedPrompt lifecycle hook.
    $chat->set('prompt', str_repeat('a', 4005))
        ->assertSet('charCount', 4005)
        ->assertSet('remainingChars', -5)
        ->assertHasErrors(['prompt' => 'max']);

    // Valid prompt clears validation, persists to DB, auto-titles session, and dispatches turn events.
    $chat->set('prompt', 'Analisis header keamanan target ini')
        ->assertHasNoErrors('prompt')
        ->call('send')
        ->assertHasNoErrors()
        ->assertSet('prompt', '')
        ->assertSet('charCount', 0)
        ->assertDispatched('agent-turn-started')
        ->assertDispatched('agent-session-updated')
        ->assertSeeHtml('data-animate-typing="true"');

    $session = ChatSession::query()->firstWhere('user_id', $analyst->id);
    expect($session->judul)->toBe('Analisis header keamanan target ini')
        ->and($session->chatMessages()->count())->toBe(2);

    // Remounting (like a browser refresh) loads messages from DB without re-triggering typing animation.
    Volt::test('agent.chat')
        ->assertSet('sessionId', $session->id)
        ->assertSee('Analisis header keamanan target ini')
        ->assertSee('Header Content-Security-Policy disarankan segera dipasang.')
        ->assertDontSeeHtml('data-animate-typing="true"');
});

it('extracts fenced code blocks and renders XSS-safe syntax highlighting in the split-panel visualizer', function () {
    $analyst = chatHubAnalyst();
    chatHubVerifiedTarget();

    $session = $analyst->chatSessions()->create(['judul' => 'Mitigasi CSP', 'model_llm' => 'qwen3:14b']);
    $message = $session->chatMessages()->create([
        'role' => 'assistant',
        'isi' => implode("\n", [
            'Tambahkan meta CSP dan middleware berikut:',
            '',
            '```html',
            '<meta http-equiv="Content-Security-Policy" content="default-src \'self\'">',
            '<script>alert("xss")</script>',
            '```',
            '',
            '```php',
            '<?php',
            '$response->headers->set("X-Frame-Options", "DENY");',
            '```',
        ]),
    ]);

    $this->actingAs($analyst);

    $component = Volt::test('agent.chat')
        ->assertSee('remediation-1.html')
        ->assertSee('remediation-2.php')
        ->assertSeeHtml('class="tok-var"')
        ->assertDontSeeHtml('<script>alert("xss")</script>');

    // Switching to the HTML snippet highlights tag/attribute tokens safely.
    $component->call('selectCodeBlock', "msg-{$message->id}-block-0")
        ->assertSet('rightTab', 'code')
        ->assertSeeHtml('class="tok-tag"')
        ->assertSeeHtml('class="tok-attr"')
        ->assertSeeHtml('&lt;script&gt;alert(&quot;xss&quot;)&lt;/script&gt;')
        ->assertDontSeeHtml('<script>alert("xss")</script>');
});

it('monitors background scan progress bars and tool logs via wire:poll in scan-monitor', function () {
    $analyst = chatHubAnalyst();
    $target = chatHubVerifiedTarget();
    $profile = ScanProfile::factory()->create(['nama' => 'Web Lengkap']);

    $scan = Scan::factory()
        ->for($target)
        ->for($profile)
        ->create([
            'status' => Scan::RUNNING,
            'progress' => 65,
        ]);

    $session = $analyst->chatSessions()->create(['judul' => 'Scan Live', 'model_llm' => 'qwen3:14b']);
    $msg = $session->chatMessages()->create(['role' => 'assistant', 'isi' => 'Menjalankan tool.']);
    $tool = Tool::query()->firstOrCreate(
        ['nama' => 'check_security_headers'],
        ['deskripsi' => 'Cek header keamanan', 'status' => true]
    );
    $msg->toolCalls()->create([
        'tool_id' => $tool->id,
        'parameter' => ['url' => 'http://localhost:8000'],
        'hasil' => ['output' => 'Missing CSP header'],
        'status' => 'success',
    ]);

    $this->actingAs($analyst);

    $monitor = Volt::test('agent.scan-monitor', [
        'sessionId' => $session->id,
        'targetId' => $target->id,
    ])
        ->assertSeeHtml('wire:poll.2s="refreshStatus"')
        ->assertSee('65%')
        ->assertSeeHtml('aria-valuenow="65"')
        ->assertSee('check_security_headers')
        ->assertSee('Missing CSP header');

    // Progress updates in DB are reflected on the next poll tick.
    $scan->update(['status' => Scan::COMPLETED, 'progress' => 100]);

    $monitor->call('refreshStatus')
        ->assertSee('100%')
        ->assertSeeHtml('aria-valuenow="100"')
        ->call('togglePolling')
        ->assertSet('pollingEnabled', false)
        ->assertDontSeeHtml('wire:poll.2s="refreshStatus"');
});

it('highlights JSON, HTTP, and HTML without ever emitting unescaped tags', function () {
    $highlighter = new SyntaxHighlighter();
    $extractor = new CodeBlockExtractor($highlighter);

    $html = $highlighter->highlight('<div onclick="evil()">hi</div>', 'html');
    expect($html)
        ->toContain('tok-tag')
        ->toContain('tok-attr')
        ->toContain('&lt;div')
        ->not->toContain('<div onclick');

    $json = $highlighter->highlight('{"status": "ok", "count": 4, "valid": true}', 'json');
    expect($json)->toContain('tok-key')->toContain('tok-str')->toContain('tok-num')->toContain('tok-kw');

    $http = $highlighter->highlight("HTTP/1.1 200 OK\nX-Frame-Options: DENY", 'http');
    expect($http)->toContain('tok-kw')->toContain('tok-num')->toContain('tok-key')->toContain('tok-str');

    $blocks = $extractor->extractFromText("Penjelasan\n```json\n{\"ok\":true}\n```");
    expect($blocks)->toHaveCount(1)
        ->and($blocks[0]['language'])->toBe('json');
});

it('handles unexpected LLM runtime failures gracefully without crashing the chat component', function () {
    $analyst = chatHubAnalyst();
    $target = chatHubVerifiedTarget();

    Http::fake([
        '*/chat/completions' => Http::response('Gateway error', 503),
    ]);

    $this->actingAs($analyst);

    Volt::test('agent.chat')
        ->call('startSession')
        ->set('targetId', $target->id)
        ->set('prompt', 'Periksa header keamanan target ini.')
        ->call('send')
        ->assertOk()
        ->assertSet('errorNotice', 'Gagal mengirim instruksi ke layanan AI. Periksa koneksi provider LLM lalu coba lagi.');
});

it('prevents scan-monitor from leaking another user session tool logs or foreign client scans', function () {
    $ownerClient = User::factory()->create()->assignRole('client');
    $otherClient = User::factory()->create()->assignRole('client');
    $ownerTarget = chatHubVerifiedTarget($ownerClient);
    $profile = ScanProfile::factory()->create(['nama' => 'Baseline Rahasia']);

    Scan::factory()->for($ownerTarget)->for($profile)->create([
        'status' => Scan::RUNNING,
        'progress' => 42,
    ]);

    $ownerAnalyst = chatHubAnalyst();
    $intruderAnalyst = chatHubAnalyst();
    $privateSession = $ownerAnalyst->chatSessions()->create(['judul' => 'Internal', 'model_llm' => 'qwen3:14b']);
    $msg = $privateSession->chatMessages()->create(['role' => 'assistant', 'isi' => 'Rahasia']);
    $tool = Tool::query()->firstOrCreate(
        ['nama' => 'check_cors'],
        ['deskripsi' => 'Cek CORS', 'status' => true]
    );
    $msg->toolCalls()->create([
        'tool_id' => $tool->id,
        'parameter' => ['url' => 'http://localhost:8000'],
        'hasil' => ['output' => 'Sensitive internal CORS trace'],
        'status' => 'success',
    ]);

    // Another client cannot see ownerClient's scan progress.
    $this->actingAs($otherClient);
    Volt::test('agent.scan-monitor')
        ->assertDontSee('Baseline Rahasia')
        ->assertDontSee('42%');

    // Another analyst cannot see ownerAnalyst's session tool logs even if passing sessionId.
    $this->actingAs($intruderAnalyst);
    Volt::test('agent.scan-monitor', ['sessionId' => $privateSession->id])
        ->assertDontSee('Sensitive internal CORS trace');
});
