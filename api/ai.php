<?php
require_once __DIR__ . '/config.php';

// ── Call AI with Claude-first, ChatGPT fallback ──────────────
function callAI(string $system, string $userMsg, int $maxTokens = 1800): string {
    $provider = getSetting('ai_provider', 'anthropic');
    $antKey   = getSetting('anthropic_api_key') ?: (defined('ANTHROPIC_API_KEY') ? ANTHROPIC_API_KEY : '');
    $oaiKey   = getSetting('openai_api_key')    ?: (defined('OPENAI_API_KEY')    ? OPENAI_API_KEY    : '');

    // Try Claude first if provider is anthropic and key exists
    if ($provider === 'anthropic' && $antKey) {
        try { return callClaude($antKey, $system, $userMsg, $maxTokens); }
        catch (Throwable $e) {
            // Fallback to ChatGPT if available
            if ($oaiKey) return callOpenAI($oaiKey, $system, $userMsg, $maxTokens);
            throw $e;
        }
    }

    // Try OpenAI first if provider is openai
    if ($provider === 'openai' && $oaiKey) {
        try { return callOpenAI($oaiKey, $system, $userMsg, $maxTokens); }
        catch (Throwable $e) {
            if ($antKey) return callClaude($antKey, $system, $userMsg, $maxTokens);
            throw $e;
        }
    }

    // Try whichever key is available
    if ($antKey) return callClaude($antKey, $system, $userMsg, $maxTokens);
    if ($oaiKey) return callOpenAI($oaiKey, $system, $userMsg, $maxTokens);

    throw new Exception('No AI API key configured. Go to Admin → Settings to add your Claude or ChatGPT key.');
}

const CLAUDE_DEFAULT_MODEL = 'claude-opus-5-6';

/** What the last AI call used: provider, model, tokens in and out, and why it stopped. */
function aiUsage(?array $set = null): array {
    static $u = [];
    if ($set !== null) $u = $set;
    return $u;
}

/** The chosen Claude model. The Claude 3 models are retired, so a saved one is replaced. */
function claudeModel(): string {
    $m = getSetting('anthropic_model', CLAUDE_DEFAULT_MODEL);
    return $m === '' || str_starts_with($m, 'claude-3') ? CLAUDE_DEFAULT_MODEL : $m;
}

function callClaude(string $apiKey, string $system, string $userMsg, int $maxTokens): string {
    $model = claudeModel();
    // Claude 5 models think before they answer and that counts towards max_tokens, so leave room for it.
    if (preg_match('/^claude-[a-z]+-5/', $model)) $maxTokens += 8000;
    $payload = json_encode([
        'model'      => $model,
        'max_tokens' => $maxTokens,
        'system'     => $system,
        'messages'   => [['role' => 'user', 'content' => $userMsg]],
    ]);
    $ctx = stream_context_create(['http' => [
        'method'  => 'POST',
        'header'  => implode("\r\n", [
            'Content-Type: application/json',
            'x-api-key: ' . $apiKey,
            'anthropic-version: 2023-06-01',
        ]),
        'content' => $payload,
        'timeout' => 180,   // the monthly deck's full write-up can run past a minute
        'ignore_errors' => true,
    ]]);
    $raw = file_get_contents(rtrim(getenv('ANTHROPIC_BASE_URL') ?: 'https://api.anthropic.com', '/') . '/v1/messages', false, $ctx);
    if ($raw === false) throw new Exception('Failed to connect to Anthropic API');
    $data = json_decode($raw, true);
    if (!empty($data['error'])) throw new Exception('Claude error: ' . ($data['error']['message'] ?? 'unknown'));
    aiUsage(['provider' => 'anthropic', 'model' => $model, 'in' => (int)($data['usage']['input_tokens'] ?? 0), 'out' => (int)($data['usage']['output_tokens'] ?? 0), 'stop' => (string)($data['stop_reason'] ?? '')]);
    if (($data['stop_reason'] ?? '') === 'refusal') throw new Exception('Claude declined this request. Change the wording and try again.');
    // The answer can follow a thinking block, so join the text blocks rather than reading the first one.
    return implode('', array_map(fn($b) => ($b['type'] ?? '') === 'text' ? $b['text'] : '', $data['content'] ?? []));
}

function callOpenAI(string $apiKey, string $system, string $userMsg, int $maxTokens): string {
    $model = getSetting('openai_model', 'gpt-4o');
    $payload = json_encode([
        'model'      => $model,
        'max_tokens' => $maxTokens,
        'messages'   => [
            ['role' => 'system', 'content' => $system],
            ['role' => 'user',   'content' => $userMsg],
        ],
    ]);
    $ctx = stream_context_create(['http' => [
        'method'  => 'POST',
        'header'  => implode("\r\n", [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $apiKey,
        ]),
        'content' => $payload,
        'timeout' => 180,   // the monthly deck's full write-up can run past a minute
        'ignore_errors' => true,
    ]]);
    $raw = file_get_contents('https://api.openai.com/v1/chat/completions', false, $ctx);
    if ($raw === false) throw new Exception('Failed to connect to OpenAI API');
    $data = json_decode($raw, true);
    if (!empty($data['error'])) throw new Exception('OpenAI error: ' . ($data['error']['message'] ?? 'unknown'));
    $stop = (string)($data['choices'][0]['finish_reason'] ?? '');
    aiUsage(['provider' => 'openai', 'model' => $model, 'in' => (int)($data['usage']['prompt_tokens'] ?? 0), 'out' => (int)($data['usage']['completion_tokens'] ?? 0), 'stop' => $stop === 'length' ? 'max_tokens' : $stop]);
    return $data['choices'][0]['message']['content'] ?? '';
}

// Parse JSON from AI response (strips markdown fences)
function callJSON(string $system, string $userMsg, int $maxTokens = 1800): array {
    $text  = callAI($system, $userMsg, $maxTokens);
    $clean = preg_replace('/^```(?:json)?\s*/m', '', $text);
    $clean = preg_replace('/```\s*$/m', '', $clean);
    $clean = trim($clean);
    $data  = json_decode($clean, true);
    if ($data !== null) return $data;
    // Try to extract JSON object/array from text
    if (preg_match('/(\{[\s\S]*\}|\[[\s\S]*\])/s', $clean, $m)) {
        $data = json_decode($m[1], true);
        if ($data !== null) return $data;
    }
    throw new Exception('AI returned invalid JSON. Please try again.');
}

// Test key connectivity
function testAIKey(string $provider): string {
    $antKey = getSetting('anthropic_api_key') ?: (defined('ANTHROPIC_API_KEY') ? ANTHROPIC_API_KEY : '');
    $oaiKey = getSetting('openai_api_key')    ?: (defined('OPENAI_API_KEY')    ? OPENAI_API_KEY    : '');
    if ($provider === 'anthropic') {
        if (!$antKey) throw new Exception('No Anthropic key set');
        callClaude($antKey, 'You are a test.', 'Reply with just: OK', 10);
        return 'Claude connection successful';
    } else {
        if (!$oaiKey) throw new Exception('No OpenAI key set');
        callOpenAI($oaiKey, 'You are a test.', 'Reply with just: OK', 10);
        return 'ChatGPT connection successful';
    }
}
