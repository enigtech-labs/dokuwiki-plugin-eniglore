<?php

/**
 * A stand-in for an Ollama server, for php -S. Its "embedding" counts words, so texts that
 * share words are similar. It fails for a text with the word "unembeddable".
 */

$request = json_decode((string)file_get_contents('php://input'), true);
header('Content-Type: application/json');

if (str_ends_with($_SERVER['REQUEST_URI'], '/show')) {
    echo json_encode(['model_info' => ['test.context_length' => 2048, 'test.embedding_length' => 64]]);
    return;
}

if (str_contains((string)$request['input'], 'unembeddable')) {
    http_response_code(500);
    echo '{"error": "stand-in failure at 127.0.0.1"}';
    return;
}

$vector = array_fill(0, 64, 0.001);
preg_match_all('/[a-z]{4,}/', strtolower((string)$request['input']), $words);
foreach ($words[0] as $word) {
    $vector[crc32($word) % 64] += 1.0;
}
$length = sqrt(array_sum(array_map(static fn($v) => $v * $v, $vector)));
echo json_encode(['embeddings' => [array_map(static fn($v) => $v / $length, $vector)]]);
