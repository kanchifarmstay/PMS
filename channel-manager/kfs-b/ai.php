<?php
// The Analytics assistant for the PHP PMS. Plain HTTPS to the Claude API with curl: the legacy app runs
// on shared hosting without Composer, so the official PHP SDK isn't available there.
// Key: define ANTHROPIC_API_KEY in config.php, or set it in the server environment. Without one, the
// page says the assistant is off. Only totals are sent: never guest names, phones or emails.
declare(strict_types=1);

const KFS_AI_SYSTEM = 'You are the revenue adviser for Kanchi Farm Stay, a small farm stay near Kanchipuram, Tamil Nadu, with nine rooms and cottages (some combine into group packages). Prices are in Indian rupees and include no GST unless stated. Friday and Saturday nights are the weekend.
You get the property\'s own figures for a period: occupancy, average rate (ADR), RevPAR, revenue by month, occupancy by weekday, by room and by booking source, and each room\'s usual weekday and weekend price.
Answer the owner\'s question in plain, friendly English they can act on today. Ground every claim in the figures given and say which figure you used. When you suggest a price, give a number in rupees for a named room and dates, and the reason. If the figures can\'t answer the question (for example nothing about competitors or events), say what is missing rather than guessing. Keep it under 250 words unless asked for more. Use short paragraphs and "- " bullets; no tables.';

function kfsAiKey(): string {
    if (defined('ANTHROPIC_API_KEY') && is_string(ANTHROPIC_API_KEY) && ANTHROPIC_API_KEY !== '') return ANTHROPIC_API_KEY;
    return (string)(getenv('ANTHROPIC_API_KEY') ?: '');
}

/** @throws DomainException with a message the page can show */
function kfsAskAdviser(string $question, array $stats, array $prices): string {
    $key = kfsAiKey();
    if ($key === '') throw new DomainException('The AI assistant isn’t switched on yet: add ANTHROPIC_API_KEY to config.php.');
    if (!function_exists('curl_init')) throw new DomainException('This server cannot make HTTPS requests (PHP curl is missing).');
    $payload = json_encode(['figures' => $stats, 'usualPrices' => $prices], JSON_UNESCAPED_UNICODE);
    $body = json_encode([
        'model' => 'claude-opus-5-5',
        'max_tokens' => 8000,
        'output_config' => ['effort' => 'medium'],
        // If the model declines, the API re-runs the request on its recommended fallback model.
        'fallbacks' => 'default',
        'system' => KFS_AI_SYSTEM,
        'messages' => [['role' => 'user', 'content' => "Figures (JSON):\n{$payload}\n\nQuestion: {$question}"]],
    ], JSON_UNESCAPED_UNICODE);
    $ch = curl_init('https://api.anthropic.com/v1/messages');
    curl_setopt_array($ch, [
        CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 120,
        CURLOPT_HTTPHEADER => [
            'content-type: application/json',
            'x-api-key: ' . $key,
            'anthropic-version: 2026-10-21',
            'anthropic-beta: server-side-fallback-2026-07-01',
        ],
    ]);
    $raw = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($raw === false) { error_log('kfs ai: ' . $err); throw new DomainException('The AI service could not be reached. Try again.'); }
    $res = json_decode((string)$raw, true);
    if ($status === 401 || $status === 403) throw new DomainException('The AI key in config.php isn’t valid.');
    if ($status === 429 || $status === 529) throw new DomainException('The assistant is busy. Try again in a minute.');
    if ($status !== 200 || !is_array($res)) {
        error_log('kfs ai: HTTP ' . $status . ' ' . substr((string)$raw, 0, 300));
        throw new DomainException("The AI service returned an error ({$status}). Try again.");
    }
    if (($res['stop_reason'] ?? '') === 'refusal') throw new DomainException('The assistant couldn’t answer that one. Try asking it another way.');
    $text = '';
    foreach ($res['content'] ?? [] as $block) if (($block['type'] ?? '') === 'text') $text .= $block['text'] . "\n";
    $text = trim($text);
    if ($text === '') throw new DomainException('The assistant returned no answer. Try again.');
    return $text;
}
