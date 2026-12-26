<?php
// Replaces the API of Shiplico: saves each call, then gives the answer that the test prepared.
$directory = __DIR__ . '/../.cache/';
$headers = array_change_key_case(getallheaders());

file_put_contents($directory . 'calls.jsonl', json_encode([
	'call'     => $_SERVER['REQUEST_METHOD'] . ' ' . $_SERVER['REQUEST_URI'],
	'key'      => $headers['authorization'] ?? '',
	'language' => $headers['accept-language'] ?? '',
	'body'     => json_decode(file_get_contents('php://input'), true)
]) . "\n", FILE_APPEND);

$answers = json_decode((string)@file_get_contents($directory . 'answers.json'), true) ?: [];
$answer = array_shift($answers) ?? ['status' => 200, 'body' => ['id' => 'webhook-1', 'secret' => 'whsec_' . base64_encode('test-secret')]];

file_put_contents($directory . 'answers.json', json_encode($answers));

http_response_code($answer['status']);
header('Content-Type: application/ld+json');

foreach ($answer['headers'] ?? [] as $header) {
	header($header);
}

echo json_encode($answer['body'] ?? []);
