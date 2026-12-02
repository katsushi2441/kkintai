<?php
/**
 * Kurage Kintai — MCP サーバー（手元の PC に置くブリッジ・1ファイル・依存ライブラリなし・2026-12-03）。
 *
 * サーバーに置いた kkintai.php の AI の窓口（?api=mcp）を、HTTPS 越しに Claude Code / Claude Desktop / Codex などの AI につなぐ。
 * AI は読むだけ：社員の一覧（顔の特徴データは渡さない）・打刻・月の集計・打刻漏れや長い残業などの気になる点・監査ログ。
 * 打刻の追加・修正・削除、顔の登録はできない（勤怠の台帳は管理者だけが直す）。呼び出しはサーバーの監査ログに actor=ai で残る。
 *
 * サーバー側の準備: kkintai_config.php に合言葉を入れる（未定義・空なら窓口は閉じている）
 *   define('KKINTAI_API_TOKEN', '（php -r "echo bin2hex(random_bytes(32));" で作った文字列）');
 *
 * 手元の PC での登録（Claude Code）:
 *   claude mcp add kkintai \
 *     -e KKINTAI_URL=https://example.co.jp/kintai/kkintai.php \
 *     -e KKINTAI_TOKEN=（サーバーに入れた合言葉） \
 *     -- php /path/to/kkintai_mcp.php
 *
 * AI の名前を記録に残すとき: KKINTAI_AGENT=Claude
 * プロトコル: MCP stdio transport（JSON-RPC 2.0・1行1メッセージ）。
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$URL = getenv('KKINTAI_URL') ?: '';
$TOKEN = getenv('KKINTAI_TOKEN') ?: '';
$READONLY = true;   // 窓口そのものが読むだけ
$AGENT = getenv('KKINTAI_AGENT') ?: 'AI';

if ($URL === '' || $TOKEN === '') {
    fwrite(STDERR, "KKINTAI_URL と KKINTAI_TOKEN を環境変数で渡してください。\n例: claude mcp add kkintai -e KKINTAI_URL=https://example.co.jp/kintai/kkintai.php -e KKINTAI_TOKEN=xxxx -- php " . __FILE__ . "\n");
    exit(1);
}
if (stripos($URL, 'https://') !== 0 && stripos($URL, 'http://127.0.0.1') !== 0 && stripos($URL, 'http://localhost') !== 0) {
    fwrite(STDERR, "KKINTAI_URL は https:// で指定してください（合言葉が平文で流れるため）。\n");
    exit(1);
}

function kk_api(string $cmd, array $args): array
{
    $ch = curl_init($GLOBALS['URL'] . (strpos($GLOBALS['URL'], '?') === false ? '?' : '&') . 'api=mcp');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode(['cmd' => $cmd, 'args' => $args, 'agent' => $GLOBALS['AGENT']], JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-KKINTAI-Token: ' . $GLOBALS['TOKEN']],
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_FOLLOWLOCATION => false,
    ]);
    $body = curl_exec($ch); $err = curl_error($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    if ($body === false) { return [false, 'サーバーにつながりません: ' . $err]; }
    $j = json_decode((string)$body, true);
    if (!is_array($j)) { return [false, 'API の応答が JSON ではありません（HTTP ' . $code . '）。KKINTAI_URL が kkintai.php を指しているか確かめてください。']; }
    if (empty($j['ok'])) { return [false, (string)($j['error'] ?? 'エラー（HTTP ' . $code . '）')]; }
    return [true, json_encode($j['result'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)];
}

$S = fn(array $props, array $req = []) => ['type' => 'object', 'properties' => $props ?: new stdClass(), 'required' => $req];
$str = fn(string $d) => ['type' => 'string', 'description' => $d];
$TOOLS = [
    ['name' => 'kk_employees', 'description' => '社員の一覧（ID・名前・社員コード・在籍・顔を登録済みか・同意の日時）。顔の特徴データは返さない。', 'inputSchema' => $S([])],
    ['name' => 'kk_punches', 'description' => '期間の打刻（出勤・退勤・休憩入・休憩戻）。丸めない生データ。edited が true の打刻は管理者が直したもの。', 'inputSchema' => $S(['from' => $str('はじめの日 YYYY-MM-DD（既定は今日）'), 'to' => $str('おわりの日 YYYY-MM-DD（既定は from と同じ）'), 'employee_id' => ['type' => 'integer', 'description' => '社員のID（任意）']])],
    ['name' => 'kk_month_summary', 'description' => '月の集計（社員ごとの出勤日数・労働時間・残業・遅刻の回数・打刻漏れの日数）。給与の締めの前の確認に使う。', 'inputSchema' => $S(['month' => $str('YYYY-MM（既定は今月）')])],
    ['name' => 'kk_issues', 'description' => '月の気になる点（打刻漏れ・決めた分より長い残業・遅刻）を日付順に。直すのは管理者で、AI は打刻を変えられない。', 'inputSchema' => $S(['month' => $str('YYYY-MM（既定は今月）'), 'overtime_day_min' => ['type' => 'integer', 'description' => 'この分以上の残業の日を出す（既定120）']])],
    ['name' => 'kk_audit', 'description' => '監査ログ（打刻の修正・顔の登録や削除・AI の呼び出しなど）を新しい順に。', 'inputSchema' => $S(['limit' => ['type' => 'integer', 'description' => '件数（既定50・最大300）']])],
];
$WRITE = [];
$MAP = ['kk_employees' => 'employees', 'kk_punches' => 'punches', 'kk_month_summary' => 'month_summary', 'kk_issues' => 'issues', 'kk_audit' => 'audit'];

function reply($id, array $result): void { fwrite(STDOUT, json_encode(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result], JSON_UNESCAPED_UNICODE) . "\n"); fflush(STDOUT); }
function reply_err($id, int $code, string $msg): void { fwrite(STDOUT, json_encode(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $msg]], JSON_UNESCAPED_UNICODE) . "\n"); fflush(STDOUT); }

while (($line = fgets(STDIN)) !== false) {
    $line = trim($line);
    if ($line === '') { continue; }
    $m = json_decode($line, true);
    if (!is_array($m)) { reply_err(null, -32700, 'Parse error'); continue; }
    $id = $m['id'] ?? null;
    $method = (string)($m['method'] ?? '');
    if ($id === null) { continue; }   // 通知（notifications/initialized など）には返事をしない
    switch ($method) {
        case 'initialize':
            reply($id, ['protocolVersion' => (string)($m['params']['protocolVersion'] ?? '2025-06-18'), 'capabilities' => ['tools' => new stdClass()],
                'serverInfo' => ['name' => 'kkintai', 'version' => '1.0.0'],
                'instructions' => 'Kurage Kintai（顔打刻の勤怠）の打刻と集計を読むだけの窓口です。給与の締めの前に、打刻漏れ・長い残業・遅刻を探して人に知らせる、といった使い方をします。打刻の追加・修正・削除はできず、直すのは管理者です。顔の特徴データは渡しません。呼び出しはサーバーの監査ログに残ります。']);
            break;
        case 'ping': reply($id, []); break;
        case 'tools/list': reply($id, ['tools' => $TOOLS]); break;
        case 'tools/call':
            $name = (string)($m['params']['name'] ?? '');
            $args = (array)($m['params']['arguments'] ?? []);
            if (!isset($MAP[$name]) || (false)) {
                reply($id, ['content' => [['type' => 'text', 'text' => 'この道具は使えません: ' . $name]], 'isError' => true]); break;
            }
            [$ok, $text] = kk_api($MAP[$name], $args);
            reply($id, ['content' => [['type' => 'text', 'text' => $text]], 'isError' => !$ok]);
            break;
        default: reply_err($id, -32601, 'Method not found: ' . $method);
    }
}
