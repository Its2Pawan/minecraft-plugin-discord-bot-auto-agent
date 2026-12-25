<?php
declare(strict_types=1);

/**
 * Optional AI generation via an OpenAI-compatible chat completions API.
 * Config (env): AI_API_KEY, AI_BASE_URL (default https://api.openai.com/v1),
 * AI_MODEL (default gpt-4o-mini). Any failure returns null so the agent
 * falls back to the local templates — generation never hard-fails on AI.
 */

function ai_mode(): string
{
    if (!empty($GLOBALS['BYOK_AI_CONFIG']['api_key'])) { return 'byok'; }
    $key = function_exists('env') ? (string) env('AI_API_KEY', '') : (string) getenv('AI_API_KEY');
    return trim($key) !== '' ? 'ai' : 'local-template';
}

/**
 * @return array<string,string>|null assoc path => content, or null on failure
 */
function ai_generate(string $type, string $name, string $prompt, string $docsContext = ''): ?array
{
    if (!in_array(ai_mode(), ['ai','byok'], true) || !function_exists('curl_init')) {
        return null;
    }
    $byok = $GLOBALS['BYOK_AI_CONFIG'] ?? null;
    if (is_array($byok) && ($byok['adapter'] ?? 'openai-compatible') !== 'openai-compatible' && empty($byok['base_url'])) { return null; }
    $apiKey = is_array($byok) && !empty($byok['api_key']) ? trim((string)$byok['api_key']) : trim((string) env('AI_API_KEY', ''));
    $baseUrl = rtrim(is_array($byok) && !empty($byok['base_url']) ? (string)$byok['base_url'] : (string) env('AI_BASE_URL', 'https://api.openai.com/v1'), '/');
    $model = trim(is_array($byok) && !empty($byok['model']) ? (string)$byok['model'] : (string) env('AI_MODEL', 'gpt-4o-mini'));
    if ($model === '') {
        $model = 'gpt-4o-mini';
    }

    $system = 'You are a senior developer generating a complete, working starter project. '
        . 'Reply with ONLY a JSON object, no markdown fences, in exactly this shape: '
        . '{"files":{"relative/path.ext":"full file content"}}. '
        . 'Include a README.md with run instructions. Paths must be relative, '
        . 'must not contain ".." and must not be absolute. Maximum 30 files. '
        . 'Never include real secrets; use .env.example placeholders for tokens.';
    $docsContext = trim($docsContext);
    if ($docsContext !== '') {
        // Custom docs are reference material; cap so they cannot crowd out
        // the actual request or blow the context window.
        if (strlen($docsContext) > 12000) {
            $docsContext = substr($docsContext, 0, 12000) . "\n[custom docs truncated]";
        }
        $system .= "\n\nCustom docs (user-provided reference, follow APIs/commands in them):\n"
            . $docsContext;
    }
    $user = "Project type: {$type}\nProject name: {$name}\nRequest: {$prompt}";

    $payload = json_encode([
        'model' => $model,
        'temperature' => 0.4,
        'response_format' => ['type' => 'json_object'],
        'messages' => [
            ['role' => 'system', 'content' => $system],
            ['role' => 'user', 'content' => $user],
        ],
    ]);
    if ($payload === false) {
        return null;
    }

    $ch = curl_init($baseUrl . '/chat/completions');
    if ($ch === false) {
        return null;
    }
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 90,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $apiKey,
        ],
    ]);
    $response = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    if (!is_string($response) || $status < 200 || $status >= 300) {
        return null;
    }
    $data = json_decode($response, true);
    $content = $data['choices'][0]['message']['content'] ?? null;
    if (!is_string($content) || trim($content) === '') {
        return null;
    }

    // Tolerate code fences even though we asked for raw JSON.
    $content = trim($content);
    if (str_starts_with($content, '```')) {
        $content = (string) preg_replace('/^```[a-zA-Z]*\s*|\s*```$/', '', $content);
    }
    $parsed = json_decode(trim($content), true);
    $files = $parsed['files'] ?? null;
    if (!is_array($files) || $files === []) {
        return null;
    }

    $clean = [];
    foreach ($files as $path => $fileContent) {
        if (!is_string($path) || !is_string($fileContent)) {
            continue;
        }
        $path = str_replace('\\', '/', trim($path));
        // Reject absolute paths, traversal and empty segments here; the
        // agent re-checks every path against the sandbox before writing.
        if ($path === '' || str_starts_with($path, '/') || preg_match('#(^|/)\.\.(/|$)#', $path)) {
            continue;
        }
        if (strlen($fileContent) > 512 * 1024) {
            continue;
        }
        $clean[$path] = $fileContent;
        if (count($clean) >= 30) {
            break;
        }
    }
    return $clean !== [] ? $clean : null;
}
