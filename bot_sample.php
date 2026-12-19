<?php
// localhost限定アクセス制限
/*
$allowed_ips = ['127.0.0.1', '::1'];
if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', $allowed_ips, true)) {
    http_response_code(403);
    exit('Access Denied: Localhost only.');
}
*/

// index.php からのJSONデータを受信
$raw = file_get_contents('php://input');
$data = json_decode($raw, true);

if (!$data || empty($data['api_url'])) {
    http_response_code(400);
    exit('Invalid payload');
}

// ファイル名 (bot_sample.php) からBot名 (sample) を取得
$bot_name = $data['bot_name'] ?? preg_replace('/^bot_|\.php$/', '', basename(__FILE__));
$api_url  = $data['api_url'];

// 応答メッセージ作成
$reply_text = "了解しました/" . $bot_name;

// microblog本体のAPIへ返信をPOST
$payload = json_encode([
    'author'  => $bot_name,
    'content' => $reply_text
], JSON_UNESCAPED_UNICODE);

$ctx = stream_context_create([
    'http' => [
        'method'  => 'POST',
        'header'  => "Content-Type: application/json\r\n",
        'content' => $payload,
        'timeout' => 3.0
    ]
]);

$response = @file_get_contents($api_url, false, $ctx);

header('Content-Type: application/json; charset=utf-8');
echo json_encode(['status' => 'replied', 'api_response' => $response]);
