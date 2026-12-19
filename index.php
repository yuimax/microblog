<?php
// localhost限定アクセス制限
/*
$allowed_ips = ['127.0.0.1', '::1'];
if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', $allowed_ips, true)) {
    http_response_code(403);
    exit('Access Denied: Localhost only.');
}
*/

function get_my_url(): string {
    $filename = basename(__FILE__);
	return ($filename === 'index.php') ? './' : $filename;
}

date_default_timezone_set('Asia/Tokyo');

// SQLiteデータベース接続・初期化
$db_path = __DIR__ . '/microblog.sqlite';
$pdo = new PDO('sqlite:' . $db_path);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec("
    CREATE TABLE IF NOT EXISTS posts (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        created_at TEXT NOT NULL,
        content TEXT NOT NULL,
        author TEXT DEFAULT 'user'
    )
");

// 現在のホストURL取得（Botへの通知用）
$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$host = $_SERVER['HTTP_HOST'] ?? 'localhost';
$base_url = $scheme . '://' . $host . dirname($_SERVER['SCRIPT_NAME']);
$base_url = rtrim($base_url, '/\\');

/**
 * メンション(@name)を検出し、対応する bot_{name}.php へ送信する
 */
function dispatchMentions(string $content, string $base_url): void {
    if (preg_match_all('/@([a-zA-Z0-9_]+)/', $content, $matches)) {
        $bot_names = array_unique($matches[1]);
        foreach ($bot_names as $bot_name) {
            $bot_file = __DIR__ . '/bot_' . $bot_name . '.php';
            if (file_exists($bot_file)) {
                $bot_url = $base_url . '/bot_' . $bot_name . '.php';
                $payload = json_encode([
                    'bot_name' => $bot_name,
                    'content'  => $content,
                    'api_url'  => $base_url . '/' . basename(__FILE__) . '?action=api_post'
                ], JSON_UNESCAPED_UNICODE);

                $ctx = stream_context_create([
                    'http' => [
                        'method'  => 'POST',
                        'header'  => "Content-Type: application/json\r\n",
                        'content' => $payload,
                        'timeout' => 1.0 // 画面のレスポンスを待たせないための短いタイムアウト
                    ]
                ]);
                @file_get_contents($bot_url, false, $ctx);
            }
        }
    }
}

$action = $_REQUEST['action'] ?? '';

// --- API 1: Botからの投稿受付 ---
if ($action === 'api_post' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    $raw = file_get_contents('php://input');
    $data = json_decode($raw, true);
    $content = trim($data['content'] ?? $_POST['content'] ?? '');
    $author = trim($data['author'] ?? $_POST['author'] ?? 'bot');

    if ($content === '') {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'Content is empty']);
        exit;
    }

    $stmt = $pdo->prepare("INSERT INTO posts (created_at, content, author) VALUES (:created_at, :content, :author)");
    $stmt->execute([
        ':created_at' => date('Y-m-d H:i:s'),
        ':content'    => $content,
        ':author'     => $author
    ]);

    echo json_encode(['status' => 'ok', 'id' => $pdo->lastInsertId()]);
    exit;
}

// --- API 2: リアルタイム通知用の最新IDチェック ---
if ($action === 'check_latest') {
    header('Content-Type: application/json; charset=utf-8');
    $stmt = $pdo->query("SELECT id, author FROM posts ORDER BY id DESC LIMIT 1");
    $latest = $stmt->fetch(PDO::FETCH_ASSOC);
    echo json_encode([
        'latest_id' => $latest ? (int)$latest['id'] : 0,
        'author'    => $latest ? $latest['author'] : ''
    ]);
    exit;
}

// --- フォーム処理: 新規投稿 ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'post') {
    $content = trim($_POST['content'] ?? '');
    if ($content !== '') {
        $stmt = $pdo->prepare("INSERT INTO posts (created_at, content, author) VALUES (:created_at, :content, 'user')");
        $stmt->execute([
            ':created_at' => date('Y-m-d H:i:s'),
            ':content'    => $content
        ]);
        dispatchMentions($content, $base_url);
    }
    header('Location: ' . get_my_url());
    exit;
}

// --- フォーム処理: 記事削除 ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'delete') {
    $id = (int)($_POST['id'] ?? 0);
    if ($id > 0) {
        $stmt = $pdo->prepare("DELETE FROM posts WHERE id = :id");
        $stmt->execute([':id' => $id]);
    }
    $redirect = get_my_url();
    if (!empty($_POST['return_query'])) {
        $redirect .= '?' . $_POST['return_query'];
    }
    header('Location: ' . $redirect);
    exit;
}

// --- 検索・ページネーション処理 ---
$q = trim($_GET['q'] ?? '');
$page = max(1, (int)($_GET['page'] ?? 1));
$per_page = 10;
$offset = ($page - 1) * $per_page;

$where_sql = '';
$params = [];
if ($q !== '') {
    $where_sql = 'WHERE content LIKE :q';
    $params[':q'] = '%' . $q . '%';
}

// 総件数取得
$count_stmt = $pdo->prepare("SELECT COUNT(*) FROM posts $where_sql");
$count_stmt->execute($params);
$total_posts = (int)$count_stmt->fetchColumn();
$total_pages = max(1, (int)ceil($total_posts / $per_page));

// 記事一覧取得
$list_sql = "SELECT * FROM posts $where_sql ORDER BY id DESC LIMIT :limit OFFSET :offset";
$list_stmt = $pdo->prepare($list_sql);
foreach ($params as $key => $val) {
    $list_stmt->bindValue($key, $val, PDO::PARAM_STR);
}
$list_stmt->bindValue(':limit', $per_page, PDO::PARAM_INT);
$list_stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$list_stmt->execute();
$posts = $list_stmt->fetchAll(PDO::FETCH_ASSOC);

// 現在の最新ID（JS監視の基準値）
$max_id_stmt = $pdo->query("SELECT COALESCE(MAX(id), 0) FROM posts");
$initial_latest_id = (int)$max_id_stmt->fetchColumn();

/**
 * 本文のエスケープおよびURLのリンク化（パーセントエンコードのUTF-8デコード表示）
 */
function formatPostContent(string $text): string {
    $pattern = '/(https?:\/\/[^\s<>"\'()]+)/i';
    $parts = preg_split($pattern, $text, -1, PREG_SPLIT_DELIM_CAPTURE);
    $result = '';

    foreach ($parts as $index => $part) {
        if ($index % 2 === 1) {
            // URL部分
            $href = htmlspecialchars($part, ENT_QUOTES, 'UTF-8');
            $decoded = rawurldecode($part);
            // 不正なUTF-8バイト列が含まれる場合は元の文字列にフォールバック
            if (!mb_check_encoding($decoded, 'UTF-8')) {
                $decoded = $part;
            }
            $label = htmlspecialchars($decoded, ENT_QUOTES, 'UTF-8');
            $result .= '<a href="' . $href . '" target="_blank" rel="noopener noreferrer">' . $label . '</a>';
        } else {
            // 通常テキスト部分
            $result .= htmlspecialchars($part, ENT_QUOTES, 'UTF-8');
        }
    }
    return nl2br($result);
}
?>
<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>なんでもメモ</title>
<style>
    body {
        font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Hiragino Kaku Gothic ProN", sans-serif;
        max-width: 720px;
        margin: 20px auto;
        padding: 0 16px;
        background-color: #f7f8fa;
        color: #222;
        line-height: 1.6;
    }
    header {
        display: flex;
        justify-content: space-between;
        align-items: center;
        border-bottom: 2px solid #ddd;
        padding-bottom: 10px;
        margin-bottom: 20px;
    }
    h1 {
        font-size: 1.3rem;
        margin: 0;
    }
    .lamp-container {
        display: flex;
        align-items: center;
        gap: 8px;
        font-size: 0.85rem;
        background: #fff;
        padding: 6px 12px;
        border-radius: 20px;
        border: 1px solid #ddd;
        cursor: pointer;
    }
    .lamp {
        width: 12px;
        height: 12px;
        border-radius: 50%;
        background-color: #bbb;
        transition: background-color 0.3s, box-shadow 0.3s;
    }
    .lamp.active {
        background-color: #10b981;
        box-shadow: 0 0 8px #10b981;
        animation: pulse 1.2s infinite;
    }
    @keyframes pulse {
        0% { opacity: 1; }
        50% { opacity: 0.4; }
        100% { opacity: 1; }
    }
    .card {
        background: #fff;
        border: 1px solid #e1e4e8;
        border-radius: 6px;
        padding: 14px;
        margin-bottom: 16px;
    }
    textarea {
        width: 100%;
        box-sizing: border-box;
        height: 80px;
        padding: 8px;
        border: 1px solid #ccc;
        border-radius: 4px;
        font-family: inherit;
        font-size: 0.95rem;
        resize: vertical;
    }
    .form-actions {
        display: flex;
        justify-content: space-between;
        align-items: center;
        margin-top: 8px;
    }
    .hint {
        font-size: 0.8rem;
        color: #666;
    }
    button {
        padding: 6px 14px;
        border: 1px solid #ccc;
        border-radius: 4px;
        background: #f0f0f0;
        cursor: pointer;
        font-size: 0.85rem;
    }
    button:hover {
        background: #e2e2e2;
    }
    button.primary {
        background: #2563eb;
        color: #fff;
        border-color: #1d4ed8;
    }
    button.primary:hover {
        background: #1d4ed8;
    }
    .search-form {
        display: flex;
        gap: 8px;
    }
    .search-form input[type="text"] {
        flex: 1;
        padding: 6px 10px;
        border: 1px solid #ccc;
        border-radius: 4px;
    }
    .post-item {
        background: #fff;
        border: 1px solid #e1e4e8;
        border-radius: 6px;
        padding: 12px 16px;
        margin-bottom: 12px;
    }
    .post-item.is-bot {
        border-left: 4px solid #10b981;
        background-color: #f9fdfb;
    }
    .post-header {
        display: flex;
        justify-content: space-between;
        align-items: center;
        font-size: 0.82rem;
        color: #666;
        margin-bottom: 6px;
    }
    .post-actions {
        display: flex;
        gap: 6px;
    }
    .post-actions button {
        padding: 2px 8px;
        font-size: 0.75rem;
    }
    .btn-delete {
        color: #b91c1c;
        border-color: #fca5a5;
        background: #fef2f2;
    }
    .btn-delete:hover {
        background: #fee2e2;
    }
    .post-content {
        word-break: break-all;
        font-size: 0.95rem;
    }
    .post-content a {
        color: #2563eb;
        text-decoration: underline;
    }
    .pagination {
        display: flex;
        justify-content: center;
        gap: 8px;
        margin: 24px 0;
        flex-wrap: wrap;
    }
    .pagination a, .pagination span {
        padding: 6px 12px;
        border: 1px solid #ddd;
        background: #fff;
        border-radius: 4px;
        text-decoration: none;
        color: #333;
        font-size: 0.85rem;
    }
    .pagination .current {
        background: #2563eb;
        color: #fff;
        border-color: #2563eb;
    }
</style>
</head>
<body>

<header>
    <h1>なんでもメモ</h1>
    <div class="lamp-container" id="notifyBox" title="クリックで最新表示に更新" onclick="location.href='<?= htmlspecialchars(get_my_url(), ENT_QUOTES, 'UTF-8') ?>'">
        <span class="lamp" id="notifyLamp"></span>
        <span id="notifyText">新着待機中</span>
    </div>
</header>

<!-- 投稿フォーム -->
<div class="card">
    <form method="post" action="">
        <input type="hidden" name="action" value="post">
        <textarea name="content" id="postInput" placeholder="" required></textarea>
        <div class="form-actions">
            <span class="hint">Ctrl + Enter で送信</span>
            <button type="submit" class="primary">投稿する</button>
        </div>
    </form>
</div>

<!-- 単語検索フォーム -->
<div class="card">
    <form method="get" action="" class="search-form">
        <input type="text" name="q" value="<?= htmlspecialchars($q, ENT_QUOTES, 'UTF-8') ?>" placeholder="キーワード検索...">
        <button type="submit">検索</button>
        <?php if ($q !== ''): ?>
            <a href="<?= htmlspecialchars(get_my_url(), ENT_QUOTES, 'UTF-8') ?>" style="align-self:center; font-size:0.85rem;">クリア</a>
        <?php endif; ?>
    </form>
</div>

<!-- タイムライン -->
<div id="timeline">
    <?php if (empty($posts)): ?>
        <p style="text-align:center; color:#666;">記事がありません。</p>
    <?php else: ?>
        <?php foreach ($posts as $post): ?>
            <?php
                $is_bot = ($post['author'] !== 'user');
                $raw_text_attr = htmlspecialchars($post['content'], ENT_QUOTES, 'UTF-8');
                $current_query = http_build_query(array_filter(['q' => $q, 'page' => $page > 1 ? $page : null]));
            ?>
            <article class="post-item <?= $is_bot ? 'is-bot' : '' ?>">
                <div class="post-header">
                    <span>
                        <strong><?= htmlspecialchars($post['created_at'], ENT_QUOTES, 'UTF-8') ?></strong>
                        <?php if ($is_bot): ?>
                            <span>[Bot: <?= htmlspecialchars($post['author'], ENT_QUOTES, 'UTF-8') ?>]</span>
                        <?php endif; ?>
                    </span>
                    <div class="post-actions">
                        <form method="post" action="" style="display:inline;" onsubmit="return confirm('この記事を削除しますか？');">
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="id" value="<?= (int)$post['id'] ?>">
                            <input type="hidden" name="return_query" value="<?= htmlspecialchars($current_query, ENT_QUOTES, 'UTF-8') ?>">
                            <button type="submit" class="btn-delete">DELETE</button>
                        </form>
                        <button type="button" onclick="copyText(this)" data-text="<?= $raw_text_attr ?>">COPY</button>
                    </div>
                </div>
                <div class="post-content"><?= formatPostContent($post['content']) ?></div>
            </article>
        <?php endforeach; ?>
    <?php endif; ?>
</div>

<!-- ページネーション -->
<?php if ($total_pages > 1): ?>
    <nav class="pagination">
        <?php if ($page > 1): ?>
            <a href="?<?= http_build_query(array_filter(['q' => $q, 'page' => $page - 1])) ?>">&laquo; 前へ</a>
        <?php endif; ?>

        <?php for ($p = 1; $p <= $total_pages; $p++): ?>
            <?php if ($p === $page): ?>
                <span class="current"><?= $p ?></span>
            <?php else: ?>
                <a href="?<?= http_build_query(array_filter(['q' => $q, 'page' => $p])) ?>"><?= $p ?></a>
            <?php endif; ?>
        <?php endfor; ?>

        <?php if ($page < $total_pages): ?>
            <a href="?<?= http_build_query(array_filter(['q' => $q, 'page' => $page + 1])) ?>">次へ &raquo;</a>
        <?php endif; ?>
    </nav>
<?php endif; ?>

<script>
// クリップボードへコピー
function copyText(btn) {
    const text = btn.getAttribute('data-text');
    navigator.clipboard.writeText(text).then(function() {
        const orig = btn.textContent;
        btn.textContent = 'COPIED!';
        setTimeout(function() {
            btn.textContent = orig;
        }, 1200);
    });
}

// Ctrl+Enter で投稿送信
document.getElementById('postInput').addEventListener('keydown', function(e) {
    if ((e.ctrlKey || e.metaKey) && e.key === 'Enter') {
        e.preventDefault();
        this.form.submit();
    }
});

// Bot等からの新着投稿をリアルタイム監視（ポーリング）
let currentLatestId = <?= $initial_latest_id ?>;
const scriptName = <?= json_encode(basename(__FILE__)) ?>;

function checkNewPosts() {
    fetch(scriptName + '?action=check_latest')
        .then(function(res) { return res.json(); })
        .then(function(data) {
            if (data.latest_id > currentLatestId) {
                const lamp = document.getElementById('notifyLamp');
                const label = document.getElementById('notifyText');
                lamp.classList.add('active');
                label.textContent = data.author && data.author !== 'user'
                    ? 'Bot (' + data.author + ') から返信あり！クリックで更新'
                    : '新着投稿あり！クリックで更新';
            }
        })
        .catch(function() {});
}

// 2秒ごとに新着を確認
setInterval(checkNewPosts, 2000);
</script>

</body>
</html>
