<?php
/*
 * The "Ask us" chat window (assets/chat.js) talks to the website here (chat-store.php):
 *   GET    whether the chat is on, its name, greeting, quick questions and contact links
 *   POST   message (the visitor's words), chat (the chat's key, empty for a new one), page (where they are)
 *          → {"ok": true, "reply": "…", "chat": "<key>", "lead": true when the team has their number or email}
 * A visitor (IP address) may send CHAT_PER_HOUR messages an hour; the AI answers at most the daily limit set
 * in Admin → AI Assistant → Website chat; after that the chat takes questions and numbers for the team.
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex');

require __DIR__ . '/contact-storage.php';
require __DIR__ . '/chat-store.php';

$settings = contact_settings();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'GET' || $method === 'HEAD') {
    echo json_encode(chat_hello($settings), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
if ($method !== 'POST') {
    header('Allow: GET, POST');
    form_reply(405, false, 'Please use the chat on the website.');
}
if (!chat_same_origin()) {
    form_reply(403, false, 'Please use the chat on the website.');
}
if (!chat_options($settings)['on']) {
    form_reply(403, false, 'The chat is closed just now. Please write to us on the contact page.');
}
$text = chat_clean_text($_POST['message'] ?? '');
if (trim($text) === '') {
    form_reply(400, false, 'Please write your question.');
}
$dir = contact_storage_dir();
if ($dir === null) {
    form_reply(500, false, 'The chat could not answer just now. Please write to us on the contact page.');
}
if (form_rate_limited($dir, 'chat', CHAT_PER_HOUR)) {
    form_reply(429, false, 'You have sent many messages in the last hour. Please wait a little, or write to us on the contact page.');
}
try {
    list($reply, $id, $lead) = chat_answer($settings, (string) ($_POST['chat'] ?? ''), trim($text), chat_page($_POST['page'] ?? ''));
} catch (Throwable $e) {
    error_log('chat.php: ' . $e->getMessage());
    form_reply(500, false, 'The chat could not answer just now. Please try again in a minute, or write to us on the contact page.');
}
form_reply(200, true, '', ['reply' => $reply, 'chat' => $id, 'lead' => $lead]);
