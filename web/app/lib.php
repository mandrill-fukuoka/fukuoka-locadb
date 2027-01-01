<?php
// 共通処理：設定・ログイン・Supabase呼び出し・Claude呼び出し
declare(strict_types=1);

$CONFIG = require __DIR__ . '/config.php';

ini_set('session.cookie_httponly', '1');
ini_set('session.use_strict_mode', '1');
$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') || (($_SERVER['SERVER_PORT'] ?? '') == 443);
if ($isHttps) ini_set('session.cookie_secure', '1');
ini_set('session.cookie_samesite', 'Lax');
session_set_cookie_params(['path' => rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/') . '/']);
session_name('locadb');
session_start();

function cfg(string $key, $default = null) { global $CONFIG; return $CONFIG[$key] ?? $default; }
function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
// 地点名の表示：名前のない地点（「（無名）種別（町丁目）」）は「町丁目の種別」と表示する
function nm($name): string {
    $name = (string)$name;
    if (preg_match('/^（無名）(.+?)（(.+)）$/u', $name, $m)) return $m[2] . 'の' . $m[1];
    if (preg_match('/^（無名）(.+)$/u', $name, $m)) return $m[1] . '（名称なし）';
    return $name;
}

// 表示名：川・線路・海岸は町名（線路は高架・地上など）付きの label を優先（sql の spot_label）
function sn(array $s): string { return nm($s['label'] ?? ($s['name'] ?? '')); }

// ---------- 説明文の公開 ----------
// spots.summary には人が書いた・採用した説明文しか入らない（DB変更130の制約：summary_by が必須）。
// AIの文章は spot_ai_notes の下書きにあり、確認画面で人が採用したときだけ spots.summary に入る。だから説明文はそのまま出す
function summary_html(array $s, string $tag, string $class): string {
    $text = trim((string)($s['summary'] ?? ''));
    if ($text === '') return '';
    return '<' . $tag . ' class="' . h($class) . '">' . h($text) . '</' . $tag . '>';
}
// 型で組んだ説明文（作業方針 追補2）：人が採用した説明文がない地点で、計算値と承認済みの事実だけから決まった型の文を作る。
//  DBには保存しない（spots.summary は人が書いた・採用した文だけ）。住所・標高の数字は繰り返さず、材料がない項目は書かない。
//  使う言い回しは固定。自動チェック（locadb/verify.py）の書いてはいけない話題・根拠のない様子の語は使わない（tests/test_auto_summary.py）
function auto_summary(array $s, array $facts = []): string {
    $out = [];
    $sp = (($s['spatial']['status'] ?? '') === 'ok') ? $s['spatial'] : [];
    // 見えるもの：開放感・建物・道幅・水辺
    $view = [];
    $open = ['開けている' => '周りは開けています', '囲まれている' => '周りは建物などに囲まれています'][$sp['open'] ?? ''] ?? '';
    if ($open !== '') $view[] = $open;
    $built = ['少ない' => '周りの建物は少なめです', '多い' => '周りは建物が多い一帯です'][$sp['built'] ?? ''] ?? '';
    if ($built !== '') $view[] = $built;
    if (($s['slope_kind'] ?? '') === '' && in_array($sp['road'] ?? '', ['狭い道', '広い道'], true)) $view[] = 'そばの道は' . ($sp['road'] === '狭い道' ? '狭い道' : '広い道') . 'です';
    $water = WATER_KIND_LABEL[$sp['water_kind'] ?? ''] ?? '';
    if ($water !== '' && ($sp['water'] ?? '') === 'すぐそば') $view[] = $water . 'がすぐそばにあります';
    elseif ($water !== '' && ($sp['water'] ?? '') === '近い') $view[] = $water . 'の近くです';
    // 坂の向き
    if (!empty($s['slope_kind']) && isset($s['slope_bearing'])) {
        $view[] = bearing_label((int)$s['slope_bearing']) . 'の方角へ上る' . ($s['slope_kind'] === 'steps' ? '階段' : '坂道') . 'です';
    }
    foreach ($view as $v) $out[] = $v . '。';
    // 音
    $noise = array_values(array_filter((array)($s['logistics']['noise'] ?? [])));
    if ($noise) $out[] = '同録では音の確認が必要です（' . implode('、', $noise) . '）。';
    // 搬入：300m以内の駐車場・トイレ
    $near = [];
    foreach (['parking_m' => '駐車場', 'toilet_m' => 'トイレ'] as $k => $label) {
        if (isset($s['logistics'][$k]) && (int)$s['logistics'][$k] < 300) $near[] = $label;
    }
    if ($near) $out[] = '直線で300m以内に' . implode('と', $near) . 'があります。';
    // 事実：承認済みの事実カードから。注記のある事実は文にすると限定が落ちる（規模＝標高、設置団体など）ので使わず、
    //  同じ項目に値の違う事実があるときも出さない（どちらも事実の欄にはそのまま出る）
    $by = []; $skip = [];
    foreach ($facts as $f) {
        $item = (string)($f['item'] ?? ''); $value = preg_replace('/。+$/u', '', trim((string)($f['value'] ?? '')));
        if (isset($by[$item]) && $by[$item] !== $value) $skip[$item] = true;
        if (trim((string)($f['note'] ?? '')) !== '') $skip[$item] = true;
        if ($value !== '' && mb_strlen($value) <= 60) $by[$item] = $value;
    }
    foreach (['創設・開設年', '管理者・所有者', '規模'] as $item) {
        if (isset($by[$item]) && !isset($skip[$item])) $out[] = $item . 'は' . $by[$item] . 'です。';
    }
    if (!$out) return '';                              // 材料がなければ出さない（種別だけの文は作らない）
    $kind = trim((string)($s['category_name'] ?? ''));
    return ($kind !== '' ? '種類は「' . $kind . '」です。' : '') . implode('', $out);
}
const AI_SOURCE_LABEL = ['laya' => 'LAYA', 'claude' => 'Claude'];
// 事実カード（DB変更180、タスクH）：項目は固定。承認した事実だけを出す
const FACT_ITEMS = ['管理者・所有者', '創設・開設年', '規模', '現況', '指定・登録', '人口'];
const FACT_SOURCE_LABEL = ['wikipedia' => 'Wikipedia', 'web' => '公式ページ', 'osm' => 'OpenStreetMap', 'wikidata' => 'Wikidata', 'manual' => '人が入力'];

// ---------- ログイン ----------
function current_user(): ?string { return $_SESSION['user'] ?? null; }

function require_login(): void {
    if (!current_user()) { header('Location: login.php'); exit; }
}
// ログインしていない人が編集操作を送ってきたとき
function deny_unless_logged_in(): void {
    if (!current_user()) { http_response_code(403); exit('この操作にはログインが必要です'); }
}

// ---------- 利用回数の制限（ログインなしの検索・AI解釈用） ----------
// $perIp=false にすると全員の合計で数える
function rate_limit_ok(string $bucket, int $max, int $windowSec, bool $perIp = true): bool {
    $who = $perIp ? ($_SERVER['REMOTE_ADDR'] ?? 'x') : 'all';
    $file = sys_get_temp_dir() . '/locadb_rl_' . hash('sha256', $bucket . '|' . $who . '|' . (string)cfg('supabase_url', ''));
    $fp = @fopen($file, 'c+');
    if (!$fp) return true;
    flock($fp, LOCK_EX);
    $now = time();
    $ts = json_decode((string)stream_get_contents($fp), true);
    $ts = array_values(array_filter(is_array($ts) ? $ts : [], fn($t) => is_int($t) && $t > $now - $windowSec));
    $ok = count($ts) < $max;
    if ($ok) $ts[] = $now;
    ftruncate($fp, 0); rewind($fp); fwrite($fp, json_encode($ts));
    flock($fp, LOCK_UN); fclose($fp);
    return $ok;
}

function try_login(string $user, string $pass): bool {
    $users = cfg('users', []);
    if (isset($users[$user]) && password_verify($pass, $users[$user])) {
        session_regenerate_id(true);
        $_SESSION['user'] = $user;
        return true;
    }
    usleep(800000); // 総当たり対策
    return false;
}

function csrf_token(): string {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
    return $_SESSION['csrf'];
}
function csrf_field(): string { return '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">'; }
function check_csrf(): void {
    if (!hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'] ?? '')) { http_response_code(400); exit('不正なリクエストです'); }
}

// ---------- Supabase（REST / RPC） ----------
function sb_request(string $method, string $path, $body = null, int $timeout = 30) {
    $url = rtrim(cfg('supabase_url'), '/') . '/rest/v1/' . ltrim($path, '/');
    $key = cfg('supabase_service_key');
    $ch = curl_init($url);
    $headers = ['apikey: ' . $key, 'Content-Type: application/json', 'User-Agent: locadb-server/1.0'];
    // 旧形式（eyJ...のJWT）のみ Authorization にも入れる。新形式 sb_secret_... は apikey ヘッダーのみ
    if (strncmp($key, 'sb_', 3) !== 0) $headers[] = 'Authorization: Bearer ' . $key;
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_HTTPHEADER => $headers,
    ]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE));
    $res = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($res === false || $code >= 400) {
        error_log("Supabase $method $path → $code $err $res");
        throw new RuntimeException('データベースに接続できませんでした（' . $code . '）');
    }
    return $res === '' ? null : json_decode($res, true);
}
// 利用の記録（search_logs。DB変更なし）。個人を特定する情報（IP・UA・Cookie）は保存しない。
// ログイン中（自分の操作）とボットは記録しない。失敗しても画面は止めない
function usage_log(string $kind, array $f = []): void {
    if (current_user()) return;
    if (preg_match('/bot|crawl|spider|slurp|facebookexternalhit|preview|monitor|curl|wget/i', (string)($_SERVER['HTTP_USER_AGENT'] ?? ''))) return;
    try {
        sb_request('POST', 'search_logs', array_merge(['kind' => $kind], $f), 3);
    } catch (Throwable $e) { /* 記録の失敗は無視 */ }
}
function sb_rpc(string $fn, array $args = []) { return sb_request('POST', 'rpc/' . $fn, (object)$args); }
function sb_get(string $pathWithQuery) { return sb_request('GET', $pathWithQuery); }

// ---------- シーン文 → 検索条件 ----------
function interpret_scene(string $scene, array $tags, array $groups): array {
    $key = cfg('anthropic_api_key');
    if (!$key) return interpret_by_keywords($scene);

    $prompt = "映像のシーン要件をロケ地検索条件に変換してください。JSONのみ出力。\n\n# シーン\n$scene\n\n"
        . "# 景観グループ\n" . json_encode($groups, JSON_UNESCAPED_UNICODE) . "\n\n"
        . "# タグ\n" . json_encode($tags, JSON_UNESCAPED_UNICODE) . "\n"
        . "データで測れるタグ：night_ok・neon（周りのバー・飲食店の多さ）、lively・high_traffic（店の多さ）、lonely・low_traffic・calm（店が少ない・住宅地や水辺）、"
        . "narrow_street（狭い道・路地）、wide_open（開けた場所）、river_view・sea_view（川・海のそば）、skyline・futuristic（高層ビル）、"
        . "industrial_structure・inorganic・gritty（工場・港湾・倉庫）、slope_stairs（坂・階段）、greenery（公園・緑）。シーンに合うものを選ぶ。\n\n"
        . "# 出力形式\n{\"sequence\": [\"commercial\",\"water\"], \"tags\": {\"lonely\": 1.0}, "
        . "\"travel_mode\": \"walk|car|any\", \"notes\": \"解釈の要点を1文で\"}\n"
        . "sequence はシーン内で景観が移り変わる順（1〜4個）。川は river、海・海辺・港の水際は sea、砂浜は beach、池・湖・お堀は lake を使い分け、"
        . "どの水辺でもよい場合だけ water を使う。「港」は、倉庫・コンテナ・埠頭・工場の港なら port_industrial、"
        . "漁港・岸壁・堤防など水際なら sea。単独の「港」は port_industrial。sequence はシーン文に出てくる順に並べる。tags の重みは0〜1。";
    $ch = curl_init('https://api.anthropic.com/v1/messages');
    curl_setopt_array($ch, [
        CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60,
        CURLOPT_HTTPHEADER => ['x-api-key: ' . $key, 'anthropic-version: 2023-06-01', 'content-type: application/json'],
        CURLOPT_POSTFIELDS => json_encode([
            'model' => cfg('claude_model', 'claude-sonnet-5-5'),
            'max_tokens' => 1500,
            'messages' => [['role' => 'user', 'content' => $prompt]],
        ], JSON_UNESCAPED_UNICODE),
    ]);
    $res = json_decode((string)curl_exec($ch), true);
    curl_close($ch);
    $text = '';
    foreach (($res['content'] ?? []) as $b) if (($b['type'] ?? '') === 'text') $text .= $b['text'];
    $s = strpos($text, '{'); $e = strrpos($text, '}');
    $q = ($s !== false && $e !== false) ? json_decode(substr($text, $s, $e - $s + 1), true) : null;
    if (!is_array($q)) { $q = interpret_by_keywords($scene); $q['notes'] = '（AI解釈に失敗したため簡易解釈）' . $q['notes']; }
    return $q;
}

// APIキー未設定時の簡易解釈は scene.php（副作用のない関数だけ。ci で php-cli から検査する）
require_once __DIR__ . '/scene.php';

// ---------- 表示用ラベル ----------
const STATUS_LABEL = ['candidate' => '候補', 'ai_tagged' => 'AI分類済み', 'scouted' => 'ロケハン済み',
                      'verified' => '確認済み'];
const DATA_STATUS_LABEL = ['current' => '掲載中', 'needs_review' => '要確認', 'archived' => '対象外'];
const POSITION_LABEL = ['point' => 'OSMの地点の位置', 'area' => '敷地・範囲の代表点（実際の撮影位置とは限りません）',
                        'line_sample' => '線（川・線路など）の上の位置', 'standpoint' => '線（川・線路など）に近い道の上の位置',
                        'manual' => '手入力の位置'];
const TERRAIN_SRC_LABEL = ['dem5a' => '国土地理院 5mメッシュ・レーザ測量', 'dem5b' => '国土地理院 5mメッシュ・写真測量',
                           'dem10b' => '国土地理院 10mメッシュ'];
const CONF_LABEL = ['unverified' => '未確認', 'ai_estimated' => 'AI推定', 'desk_checked' => '資料確認済み',
                    'field_checked' => '現地確認済み'];
// 確認状態の段階（一覧・流れ・地点ページ共通）：現地確認済み／資料確認済み／事実あり／機械取得のみ
function conf_stage(array $s): string {
    $c = (string)($s['confidence'] ?? '');
    if ($c === 'field_checked') return '現地確認済み';
    if ($c === 'desk_checked') return '資料確認済み';
    if ((int)($s['fact_count'] ?? 0) > 0) return '事実あり';
    return $c === 'ai_estimated' ? 'AI推定' : '機械取得のみ';
}
// 写真の出典表示（作者・ライセンス・出典ページ。Wikimedia Commons の再利用の決まり：作者表示とライセンスへのリンク）
// 写真の状態（ログイン時だけ出す。has＝採用済みは写真そのものが出るので表示しない）
// 写真候補のおすすめ度（photo_suggest の値）と、不採用の理由（photo_decide の p_reason）
const PHOTO_SUGGEST_LABEL = ['high' => '採用の見込み高', 'unknown' => '判断材料なし（要確認）', 'low' => '不採用の見込み高'];
const PHOTO_REJECT_REASON = ['sign' => '看板・標識・地図', 'person' => '人が写っている', 'quality' => '画質・構図', 'wrong_place' => '別の場所',
                             'rights' => '商標・権利', 'other' => 'その他', 'closed' => '現存しない（地点を対象外にする）'];
// 誤りの連絡の種類（DB変更280 の spot_reports.kind と同じ）
const REPORT_KIND_LABEL = ['wrong_place' => '位置・住所が違う', 'wrong_name' => '名前・呼び方が違う', 'closed' => 'なくなった・使えなくなった',
                           'wrong_info' => '説明・事実が違う', 'photo' => '写真が違う・外してほしい', 'other' => 'その他'];
const PHOTO_STATE_LABEL = ['has' => '写真あり', 'cand' => '写真候補あり（未確認）', 'none' => '写真候補なし（探索済み）', 'todo' => '写真は未探索'];
function photo_state_chip(array $s): string {
    if (!current_user()) return '';
    $st = (string)($s['photo_state'] ?? '');
    return isset(PHOTO_STATE_LABEL[$st]) ? '<span class="chip dim">' . h(PHOTO_STATE_LABEL[$st]) . '</span>' : '';
}
function photo_state_filter(): string {
    $v = (string)($_GET['photo'] ?? '');
    return current_user() && isset(PHOTO_STATE_LABEL[$v]) ? $v : '';
}

function photo_credit_html(array $p): string {
    $by = trim((string)($p['author'] ?? $p['by'] ?? ''));
    $lic = (string)($p['license'] ?? '');
    $out = '写真：' . ($by !== '' ? h($by) : '作者不明');
    if ($lic !== '' && $lic !== 'own') {
        $lu = (string)($p['license_url'] ?? '');
        $out .= '・' . ($lu !== '' && strpos($lu, 'https://') === 0
            ? '<a href="' . h($lu) . '" target="_blank" rel="noopener">' . h($lic) . '</a>' : h($lic));
    }
    $src = (string)($p['source_url'] ?? '');
    if ($src !== '' && strpos($src, 'https://') === 0) {
        $out .= '・<a href="' . h($src) . '" target="_blank" rel="noopener">'
              . (strpos($src, 'https://www.mapillary.com/') === 0 ? 'Mapillary' : 'Wikimedia Commons') . '</a>';
    }
    return $out;
}
const RISK_LABEL = ['redevelopment' => '再開発', 'demolition' => '解体', 'closure' => '閉店・閉館',
                    'use_change' => '用途変更', 'none' => 'なし'];
const HISTORY_LABEL = ['created' => '新規登録', 'moved' => '位置の更新', 'renamed' => '名前の更新', 'recategorized' => '種別の更新',
    'linked' => '同じ場所のデータを統合', 'relinked' => 'OSMデータの付け替え', 'missing' => 'OSMで見つからず', 'archived' => '対象外（自動）',
    'restored' => '復帰（自動）', 'needs_review' => '要確認', 'reviewed' => '確認', 'area' => '区の更新', 'reclassify' => 'AI分類のやり直し',
    'address' => '住所', 'resolve' => '要確認を解消', 'archive' => '対象外にした', 'restore' => '掲載に戻した', 'lock' => '位置を固定',
    'unlock' => '固定を外した', 'merged' => '重複を統合', 'merged_into' => '別の地点に統合',
    'summary_to_draft' => '説明文を下書きへ移した', 'summary_accepted' => '説明文の下書きを採用', 'summary_rejected' => '説明文の下書きを却下', 'practicals' => '撮影実務の更新', 'check_dismissed' => '自動チェックの指摘を「問題なし」で閉じた'];
const PERMIT_REQUIRED_LABEL = ['required' => '許可が必要', 'consult' => '事前の相談が必要', 'not_required' => '許可は不要（公道からの撮影など）',
                               'unknown' => '不明'];
const SOURCE_KIND_LABEL = ['official' => '公式の情報', 'news' => '報道', 'field' => '現地で確認', 'review' => '確認メモ', 'legacy' => '旧版のデータ'];

// ---------- 住所（国土地理院の逆ジオコーダー。無料・キー不要）。取れなければ null（次の収集で入る） ----------
const GSI_MUNI = ['40131' => '福岡市東区', '40132' => '福岡市博多区', '40133' => '福岡市中央区', '40134' => '福岡市南区',
                  '40135' => '福岡市西区', '40136' => '福岡市城南区', '40137' => '福岡市早良区',
                  // 都市圏16市町（2026-12-15）
                  '40217' => '筑紫野市', '40218' => '春日市', '40219' => '大野城市', '40220' => '宗像市', '40221' => '太宰府市',
                  '40223' => '古賀市', '40224' => '福津市', '40230' => '糸島市', '40231' => '那珂川市', '40341' => '糟屋郡宇美町',
                  '40342' => '糟屋郡篠栗町', '40343' => '糟屋郡志免町', '40344' => '糟屋郡須恵町', '40345' => '糟屋郡新宮町',
                  '40348' => '糟屋郡久山町', '40349' => '糟屋郡粕屋町'];
// 地理院の町名。町丁目がない場所で返る横線だけの値（「－」「−」）は空にする（locadb/address.py の town_name と同じ）
function gsi_town(string $t): string {
    return preg_match('/^[\s\-‐‑‒–—―−－]*$/u', $t) ? '' : str_replace('－', '', $t);
}
function gsi_address(float $lat, float $lon): ?string {
    $ch = curl_init('https://mreversegeocoder.gsi.go.jp/reverse-geocoder/LonLatToAddress?'
                    . http_build_query(['lat' => sprintf('%.6f', $lat), 'lon' => sprintf('%.6f', $lon)]));
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8,
                            CURLOPT_HTTPHEADER => ['User-Agent: fukuoka-locadb/2.0 (location research)']]);
    $res = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($res === false || $code !== 200) return null;
    $r = json_decode((string)$res, true)['results'] ?? null;
    if (!is_array($r)) return null;
    $addr = (GSI_MUNI[$r['muniCd'] ?? ''] ?? '') . gsi_town((string)($r['lv01Nm'] ?? ''));
    return $addr !== '' ? $addr : null;
}
const MODE_LABEL = ['walk' => '徒歩', 'car' => '車', 'mixed' => '徒歩＋車', 'any' => '指定なし'];
const WARD_LABEL = ['fuk-chuo' => '中央区', 'fuk-hakata' => '博多区', 'fuk-higashi' => '東区',
                    'fuk-sawara' => '早良区', 'fuk-nishi' => '西区', 'fuk-minami' => '南区', 'fuk-jonan' => '城南区'];
// 福岡都市圏の16市町（2026-12-15。locadb/region.py の METRO と同じ）。値は表示名、郡は住所の頭だけに付く
const METRO_LABEL = ['itoshima' => '糸島市', 'nakagawa' => '那珂川市', 'kasuga' => '春日市', 'onojo' => '大野城市',
                     'chikushino' => '筑紫野市', 'dazaifu' => '太宰府市', 'munakata' => '宗像市', 'fukutsu' => '福津市',
                     'koga' => '古賀市', 'shingu' => '新宮町', 'hisayama' => '久山町', 'kasuya' => '粕屋町',
                     'sasaguri' => '篠栗町', 'shime' => '志免町', 'sue' => '須恵町', 'umi' => '宇美町'];
const AREA_LABEL = WARD_LABEL + METRO_LABEL;

// エリアの正式な頭（福岡市の区は「福岡市中央区」、町は「糟屋郡宇美町」）
function area_full_name(?string $code): string {
    $code = $code ?? '';
    if (isset(WARD_LABEL[$code])) return '福岡市' . WARD_LABEL[$code];
    if (isset(METRO_LABEL[$code])) return (str_ends_with(METRO_LABEL[$code], '町') ? '糟屋郡' : '') . METRO_LABEL[$code];
    return '';
}

// エリアの選択肢（福岡市の区／都市圏の市町の2段）
function area_options(string $selected): string {
    $h = '';
    foreach (['福岡市' => WARD_LABEL, '福岡都市圏' => METRO_LABEL] as $g => $list) {
        $h .= '<optgroup label="' . h($g) . '">';
        foreach ($list as $k => $v) $h .= '<option value="' . h($k) . '"' . ($selected === $k ? ' selected' : '') . '>' . h($v) . '</option>';
        $h .= '</optgroup>';
    }
    return $h;
}

// 道路使用許可の窓口の目安：地点の区から所轄の警察署の名前を出す（福岡県警。市内は7署。町丁目ごとの公式の管轄表は見つかっていないので、区ごとの目安）
const POLICE_BY_AREA = ['fuk-higashi' => '東警察署', 'fuk-hakata' => '博多警察署', 'fuk-chuo' => '中央警察署', 'fuk-minami' => '南警察署',
                        'fuk-jonan' => '城南警察署', 'fuk-sawara' => '早良警察署', 'fuk-nishi' => '西警察署',
                        // 都市圏（2026-12-15）：春日署＝春日・大野城・那珂川、筑紫野署＝筑紫野・太宰府、粕屋署＝古賀市と糟屋郡7町
                        'kasuga' => '春日警察署', 'onojo' => '春日警察署', 'nakagawa' => '春日警察署',
                        'chikushino' => '筑紫野警察署', 'dazaifu' => '筑紫野警察署', 'itoshima' => '糸島警察署',
                        'munakata' => '宗像警察署', 'fukutsu' => '宗像警察署', 'koga' => '粕屋警察署',
                        'umi' => '粕屋警察署', 'sasaguri' => '粕屋警察署', 'shime' => '粕屋警察署', 'sue' => '粕屋警察署',
                        'shingu' => '粕屋警察署', 'hisayama' => '粕屋警察署', 'kasuya' => '粕屋警察署'];
function police_hint(?string $areaCode): string {
    $name = POLICE_BY_AREA[$areaCode ?? ''] ?? '';
    if ($name === '') return '';
    if (isset(METRO_LABEL[$areaCode])) return 'この地点（' . METRO_LABEL[$areaCode] . '）では、' . $name . 'が窓口になるのが目安です。';
    return 'この地点の区（' . (AREA_LABEL[$areaCode] ?? '') . '）では、' . $name . 'が窓口になるのが目安です。町によっては隣の署の管轄になります。'
         . '博多港の港湾内は博多臨港警察署、福岡空港の周辺は福岡空港警察署になる場合があります。';
}

// 公園・川・漁港の相談先の目安（DB変更295。contacts_for_spot の結果から文面を組む）。
//  区の窓口は福岡市の案内（準用河川・普通河川・公園の行為許可）：各区の維持管理課。博多区・中央区・西区は管理調整課
const WARD_MAINT = ['fuk-higashi' => '東区役所 維持管理課', 'fuk-hakata' => '博多区役所 管理調整課', 'fuk-chuo' => '中央区役所 管理調整課',
                    'fuk-minami' => '南区役所 維持管理課', 'fuk-jonan' => '城南区役所 維持管理課', 'fuk-sawara' => '早良区役所 維持管理課',
                    'fuk-nishi' => '西区役所 管理調整課'];
// 二級河川のうち、日常の管理を福岡市が行っている川（福岡市 道路下水道局の案内）
const RIVER_CITY_DAILY = ['唐の原川', '綿打川', '吉塚新川', '上牟田川', '薬院新川', '若久川', '七隈川', '名柄川', '七寺川', '江ノ口川',
                          '周船寺川', '水崎川', '下の谷川'];

function ward_maint(?string $areaCode): string {
    if (isset(METRO_LABEL[$areaCode ?? ''])) return METRO_LABEL[$areaCode] . (str_ends_with(METRO_LABEL[$areaCode], '町') ? '役場' : '役所') . 'の担当課';
    return WARD_MAINT[$areaCode ?? ''] ?? '区役所の維持管理課（博多区・中央区・西区は管理調整課）';
}

function park_hint(?array $p, ?string $areaCode): string {
    if (!$p || empty($p['name'])) return '';
    $n = $p['name']; $m = (string)($p['manager'] ?? '');
    if (str_starts_with($m, '国')) return "近くの公園：{$n}（国営公園）。撮影は公園の管理センターに相談してください。";
    if ($m === '福岡県') return "近くの公園：{$n}（県営公園）。業としての撮影は、福岡県が委ねた指定管理者への許可申請になります。";
    if ($m === '福岡市') return "近くの公園：{$n}（福岡市の公園）。業としての撮影は公園内行為許可が要り、窓口は" . ward_maint($areaCode)
                              . '（公園係）が目安です。指定管理者がいる公園は指定管理者が受け付けます。';
    if (preg_match('/[市町]$/u', $m)) return "近くの公園：{$n}（{$m}の公園）。撮影は{$m}の公園の担当課に相談するのが目安です。";
    return "近くの公園：{$n}（管理者：{$m}）。";
}

function river_hint(?array $r, ?string $areaCode): string {
    if (!$r || empty($r['name'])) return '';
    $n = $r['name']; $sec = (string)($r['section'] ?? '');
    if ($sec === '1' || $sec === '5') return "近くの川：{$n}（一級河川の直轄区間。管理者は国）。国土交通省の河川事務所に確認してください。";
    $metro = isset(METRO_LABEL[$areaCode ?? '']);
    if ($sec === '4' || $sec === '8') return "近くの川：{$n}（準用河川・普通河川など。管理者は" . ($metro ? METRO_LABEL[$areaCode] : '福岡市') . '）。窓口は' . ward_maint($areaCode) . 'が目安です。';
    if ($sec !== '2' && $sec !== '3' && $sec !== '6') return '';
    $kind = $sec === '3' ? '二級河川' : '一級河川の指定区間';
    if (in_array($n, RIVER_CITY_DAILY, true))
        return "近くの川：{$n}（{$kind}。管理者は福岡県）。日常の管理は福岡市が行っているので、まず" . ward_maint($areaCode) . 'へ相談するのが目安です。';
    if ($metro) return "近くの川：{$n}（{$kind}。管理者は福岡県）。窓口は福岡県の県土整備事務所（地域ごとに分かれる）が目安です。";
    $office = (($r['system_code'] ?? '') === '400010' || $n === '桜井川') ? '福岡県 福岡県土整備事務所 前原支所' : '福岡県 福岡県土整備事務所';
    $up = in_array($n, ['御笠川', '那珂川'], true) ? '（御笠川の金島橋・那珂川の番托井堰より上流は那珂県土整備事務所）' : '';
    return "近くの川：{$n}（{$kind}。管理者は福岡県）。窓口は{$office}{$up}が目安です。";
}

function port_hint(?array $f): string {
    if (!$f || empty($f['name'])) return '';
    $coop = trim((string)($f['coop'] ?? ''));
    $coopText = $coop === '' ? '' : '関係する漁協は' . (str_ends_with($coop, '漁協') ? $coop : $coop . '漁協') . '。';
    return "近くの漁港：{$f['name']}漁港（管理者：{$f['manager']}）。{$coopText}";
}

function contact_hints(string $permitKind, array $contacts, ?string $areaCode): string {
    $t = match ($permitKind) {
        'park'  => park_hint($contacts['park'] ?? null, $areaCode),
        'river' => river_hint($contacts['river'] ?? null, $areaCode),
        'sea'   => port_hint($contacts['fishing_port'] ?? null),
        default => '',
    };
    return $t === '' ? '' : $t . '（国土数値情報の古い版にもとづく目安）';
}

// アクセス解析（Cloudflare Web Analytics。Cookieなし・個人を特定しない）。トークン未設定、またはログイン中（自分の閲覧）は出さない
function analytics_tag(): string {
    $t = (string)cfg('cf_analytics_token', '');
    if ($t === '' || current_user()) return '';
    return '<script defer src="https://static.cloudflareinsights.com/beacon.min.js" data-cf-beacon=\'{"token": "' . h($t) . '"}\'></script>';
}

// サイトの公開URL（サイトマップ・canonical・共有表示用）。config の base_url があればそれ、なければ今のアクセスから作る
function site_base(): string {
    $b = trim((string)cfg('base_url', ''));
    if ($b !== '') return rtrim($b, '/');
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $host = preg_replace('/[^A-Za-z0-9.:\-]/', '', (string)($_SERVER['HTTP_HOST'] ?? ''));
    return ($https ? 'https' : 'http') . '://' . $host . rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/');
}
// 検索エンジンに載せてよいか：config の allow_indexing が true で、ページが index を求め、ログイン中でないとき
function indexing_allowed(array $meta): bool {
    return (bool)cfg('allow_indexing', false) && !empty($meta['index']) && !current_user();
}
// 地点ページの説明文（検索結果・共有時の表示）。事実と、人が採用した説明文だけで作る。撮影の可否・評判は書かない
function seo_description(array $s, array $facts = [], int $max = 140): string {
    $area = area_full_name($s['area_code'] ?? null) ?: '福岡市';
    $parts = [trim($area . 'の' . ($s['category_name'] ?? '場所'))];
    if (!empty($s['address'])) $parts[] = (string)$s['address'];
    if (!empty($s['summary'])) $parts[] = trim(preg_replace('/\s+/u', ' ', (string)$s['summary']));
    foreach (array_slice($facts, 0, 2) as $f) $parts[] = ($f['item'] ?? '') . '：' . ($f['value'] ?? '');
    $text = implode('。', array_map(fn($x) => preg_replace('/。+$/u', '', $x), array_filter($parts))) . '。';
    return mb_strlen($text) > $max ? mb_substr($text, 0, $max - 1) . '…' : $text;
}

// $meta：index（検索エンジンに載せてよいページ）／description／canonical（このサイト内の相対URL。例 spot.php?id=3）／image（共有時の画像のURL）
function page_header(string $title, string $active = '', array $meta = []): void {
    $nav = ['index.php' => '場所を探す', 'flow.php' => '流れで探す', 'flows.php' => 'おすすめの流れ', 'list.php' => 'ロケハンリスト'];
    if (current_user()) $nav += ['spots.php' => '地点の確認', 'risks.php' => '変化リスク', 'runs.php' => '収集の記録', 'usage.php' => '利用の記録',
                                 'reports.php' => '誤りの連絡', 'edit.php' => '＋地点を追加'];
    $robots = indexing_allowed($meta) ? 'index,follow' : 'noindex,nofollow';
    if (!headers_sent()) header('X-Robots-Tag: ' . $robots);
    $full = $title . ' | FUKUOKA LOCATIONS';
    $seo = '<meta name="robots" content="' . $robots . '">';
    if (!empty($meta['description'])) $seo .= '<meta name="description" content="' . h($meta['description']) . '">';
    if (!empty($meta['canonical'])) {
        $url = site_base() . '/' . ltrim((string)$meta['canonical'], '/');
        $seo .= '<link rel="canonical" href="' . h($url) . '">'
              . '<meta property="og:url" content="' . h($url) . '">';
    }
    if (indexing_allowed($meta)) {
        $seo .= '<meta property="og:site_name" content="FUKUOKA LOCATIONS"><meta property="og:type" content="website">'
              . '<meta property="og:title" content="' . h($full) . '">'
              . (!empty($meta['description']) ? '<meta property="og:description" content="' . h($meta['description']) . '">' : '')
              . (!empty($meta['image']) && preg_match('#^https://#', (string)$meta['image']) ? '<meta property="og:image" content="' . h($meta['image']) . '"><meta name="twitter:card" content="summary_large_image">' : '<meta name="twitter:card" content="summary">');
    }
    echo '<!doctype html><html lang="ja"><head><meta charset="utf-8">'
       . '<meta name="viewport" content="width=device-width,initial-scale=1">'
       . $seo
       . '<title>' . h($full) . '</title>'
       . '<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>'
       . '<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500&family=Noto+Sans+JP:wght@400;500&family=Shippori+Mincho:wght@600;700&display=swap">'
       . '<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.9.4/leaflet.min.css">'
       . '<link rel="stylesheet" href="assets/style.css">'
       . analytics_tag() . '</head><body>'
       . '<header class="top"><a class="brand" href="index.php">FUKUOKA LOCATIONS<span class="beta" title="β版です。内容・表示は予告なく変わります">β</span></a>';
    echo '<nav class="mainnav">';
    foreach ($nav as $href => $label) echo '<a href="' . $href . '"' . ($active === $href ? ' class="on" aria-current="page"' : '') . '>' . $label . '</a>';
    echo current_user()
        ? '<a href="logout.php" class="out">ログアウト</a>'
        : '<a href="login.php" class="out' . ($active === 'login.php' ? ' on' : '') . '">ログイン</a>';
    echo '</nav>';
    echo '</header><main>';
}

// ---------- 景観グループの色（色ドット・ピンに使う） ----------
const GROUP_COLOR = [
    'commercial' => '#C8423A', 'old_town' => '#D27A2C', 'urban_new' => '#7A5BA6', 'residential' => '#B9547F',
    'institution' => '#4F5DA8', 'transport' => '#2F8DA0', 'rail' => '#2B6F8A', 'port_industrial' => '#6B6F72', 'river' => '#3478C6',
    'sea' => '#1F4E8C', 'beach' => '#C49A45', 'lake' => '#2E8C7E', 'water' => '#3478C6', 'green' => '#4F8A4E',
    'historic' => '#8C6A4F', 'vacant' => '#9C978E', 'slope' => '#8A8A2E', 'shop' => '#C0602F', 'bath' => '#D9667A',
];
const HIGH_GROUND_M = 10;     // 「高台」：周り（半径150m）の平均より何m以上高いか（タスクF。実データの上位約5%）
// 周辺の特徴（spatial_view の段階）を1行の言葉にする。段階の境界は sql/api/10_spots.sql にある
const WATER_KIND_LABEL = ['river' => '川', 'coast' => '海', 'pond' => '池', 'beach' => '砂浜'];
function spatial_line(array $sp): string {
    $kind = WATER_KIND_LABEL[$sp['water_kind'] ?? ''] ?? '水辺';
    $w = $sp['water'] ?? 'なし';
    if ($w === 'すぐそば') $water = $kind . 'がすぐそば';
    elseif ($w === '近い') $water = $kind . 'が近い';
    else $water = '150m以内に水辺なし';
    $parts = ['開放感 ' . ($sp['open'] ?? ''), '建物 ' . ($sp['built'] ?? ''), $water];
    if (!empty($sp['road'])) $parts[] = $sp['road'];
    return implode('・', $parts);
}
// ロジ情報・同録の騒音の目安（logistics_view）。OSMに載っていない施設は「近くにない」ではなく「見つからず」とする
function logistics_line(array $lg): string {
    $parts = [];
    foreach (['toilet_m' => 'トイレ', 'convenience_m' => 'コンビニ', 'parking_m' => '駐車場'] as $k => $n) {
        if (!isset($lg[$k])) continue;
        $m = (int)$lg[$k];
        if ($m > 2000) continue;
        $parts[] = $n . ' 約' . ($m >= 1000 ? number_format($m / 1000, 1) . 'km' : $m . 'm');
    }
    return implode('・', $parts);
}
// 近くのAED（aed_view。DB変更230）：1件ずつの表示用の文。「名称 約30m（設置位置／利用時間など）」
function aed_lines(array $aed): array {
    $out = [];
    foreach ($aed['items'] ?? [] as $a) {
        $notes = array_values(array_filter([trim((string)($a['place'] ?? '')), trim((string)($a['hours'] ?? ''))], fn($x) => $x !== ''));
        $out[] = (string)$a['name'] . ' 約' . (int)$a['meters'] . 'm' . (!empty($a['approx']) ? '（位置は住所からの目安）' : '')
               . ($notes ? '（' . implode('／', $notes) . '）' : '');
    }
    return $out;
}
// 潮位（tide_view）：今日・明日の満潮・干潮。気象庁 潮位表 博多（QF）の予報
function tide_lines(array $tide): array {
    $out = [];
    foreach ($tide['days'] ?? [] as $i => $d) {
        $fmt = function (array $xs): string {
            return $xs ? implode('・', array_map(fn($x) => $x['t'] . '（' . (int)$x['cm'] . 'cm）', $xs)) : 'なし';
        };
        $out[] = ($i === 0 ? '今日' : '明日') . '　満潮 ' . $fmt($d['highs'] ?? []) . '　干潮 ' . $fmt($d['lows'] ?? []);
    }
    return $out;
}
const BEARING_LABEL = ['北', '北東', '東', '南東', '南', '南西', '西', '北西'];
function bearing_label(int $deg): string { return BEARING_LABEL[(int)round(($deg % 360) / 45) % 8]; }
// 景観グループ名（表示名）→ 色。表示名しか持たないデータ（ルートの地点など）用
function group_color(string $nameOrCode): string {
    static $byName = null;
    if (isset(GROUP_COLOR[$nameOrCode])) return GROUP_COLOR[$nameOrCode];
    if ($byName === null) {
        $byName = [];
        try {
            foreach (sb_get('landscape_groups?select=code,name') ?? [] as $g) $byName[$g['name']] = GROUP_COLOR[$g['code']] ?? '';
        } catch (Throwable $e) {}
    }
    return $byName[$nameOrCode] ?? '#9C978E';
}
function dot(string $nameOrCode): string {
    return '<i class="dot" style="--c:' . h(group_color($nameOrCode)) . '" aria-hidden="true"></i>';
}
// ---------- Googleマップ：地点1か所の埋め込みURL ----------
// 名前のある地点は「名前＋区名」で検索させ、Googleの施設情報（写真・住所など）を表示する。
// 無名の地点や道路名などは座標で表示する。
function place_embed_url(array $s, string $areaCode = ''): string {
    $name = (string)($s['name'] ?? '');
    $useName = $name !== '' && strpos($name, '（無名）') !== 0
        && !preg_match('/(号線|線路|道路|通り)$/u', $name);
    $q = $useName ? $name . ' ' . (area_full_name($areaCode ?: ($s['area_code'] ?? null)) ?: '福岡市')
                  : $s['lat'] . ',' . $s['lon'];
    return 'https://www.google.com/maps/embed/v1/place?' . http_build_query([
        'key' => cfg('google_maps_embed_key'), 'q' => $q,
        'center' => $s['lat'] . ',' . $s['lon'], 'zoom' => 17, 'language' => 'ja', 'region' => 'JP']);
}
// 周辺地図（小）：座標を中心にした地図＋中央にピン。押すとGoogleマップで開く
// Googleキーがあれば Embed API（view モード・無料）、なければ OpenStreetMap
function minimap_html(array $s, int $zoom = 16): string {
    $lat = (float)$s['lat']; $lon = (float)$s['lon'];
    $link = place_link_url($s);
    $style = !empty($s['grp_code']) ? ' style="--c:' . h(group_color((string)$s['grp_code'])) . '"' : '';
    $key = (string)cfg('google_maps_embed_key', '');
    if ($key !== '') {
        $src = 'https://www.google.com/maps/embed/v1/view?' . http_build_query([
            'key' => $key, 'center' => $lat . ',' . $lon, 'zoom' => $zoom, 'maptype' => 'roadmap', 'language' => 'ja', 'region' => 'JP']);
        return '<a class="minimap"' . $style . ' href="' . h($link) . '" target="_blank" rel="noopener" title="Googleマップで開く">'
             . '<iframe loading="lazy" tabindex="-1" referrerpolicy="no-referrer-when-downgrade" src="' . h($src) . '"></iframe>'
             . '<span class="pin" aria-hidden="true"></span><span class="open">Googleマップで開く ↗</span></a>';
    }
    return '<a class="minimap"' . $style . ' href="' . h($link) . '" target="_blank" rel="noopener" title="地図で開く">'
         . '<span class="osm" data-lat="' . $lat . '" data-lon="' . $lon . '" data-zoom="' . $zoom . '"></span>'
         . '<span class="pin" aria-hidden="true"></span><span class="open">地図で開く ↗</span></a>';
}
function place_link_url(array $s): string {
    return 'https://www.google.com/maps/search/?' . http_build_query(['api' => 1, 'query' => $s['lat'] . ',' . $s['lon']]);
}

// 流れの点数の内訳（ログイン時だけ表示）。例：「短さ 0.8・名前 1.0」
const SCORE_PART_LABEL = ['signal' => '条件', 'typical' => '景観らしさ', 'tag' => '雰囲気', 'short' => '短さ',
                          'named' => '名前', 'checked' => '確認'];
function score_parts_line(array $parts): string {
    $out = [];
    foreach (SCORE_PART_LABEL as $k => $label) {
        if (isset($parts[$k])) $out[] = $label . ' ' . number_format((float)$parts[$k], 1);
    }
    return $out ? '（' . implode('・', $out) . '）' : '';
}

// 流れの見出しの区名：最初の地点の区だけでなく、通る区を順に並べる（区をまたぐ流れで、見出しと説明が食い違って見えるため）。
// 区は各地点の住所（「福岡市博多区…」）から取る。住所のない地点は数えず、1つも取れなければ最初の地点の区にする
function route_area_label(array $r, array $spots): string {
    $wards = [];
    foreach ($spots as $s) {
        if (preg_match('/^(?:福岡市(東区|博多区|中央区|南区|西区|城南区|早良区)|(?:糟屋郡)?(' . implode('|', METRO_LABEL) . '))/u', (string)($s['address'] ?? ''), $m)) {
            $w = ($m[1] ?? '') !== '' ? $m[1] : ($m[2] ?? '');
            if ($w !== '' && !in_array($w, $wards, true)) $wards[] = $w;
        }
    }
    return $wards ? implode('・', $wards) : (AREA_LABEL[$r['area_code'] ?? ''] ?? '');
}

// ---------- ルートカード（流れで探す・おすすめの流れで共通） ----------
// $opt: save_key（保存ボタン）, saved（保存済み表示）, archive_id（外すボタン）, extra（メタ情報の追記）
function render_route_card(array $r, int $i, array $opt = []): void {
    $spots = $r['spots'] ?? [];
    if (!$spots) return;
    $pts = array_map(fn($s) => $s['lat'] . ',' . $s['lon'], $spots);
    $gmode = ($r['travel_mode'] ?? '') === 'car' ? 'driving' : 'walking';
    $dir = ['origin' => $pts[0], 'destination' => end($pts)];
    if (count($pts) > 2) $dir['waypoints'] = implode('|', array_slice($pts, 1, -1));
    $routeUrl = 'https://www.google.com/maps/dir/?' . http_build_query(['api' => 1] + $dir + ['travelmode' => $gmode]);
    $embedKey = cfg('google_maps_embed_key');
    $modeLabel = MODE_LABEL[$r['travel_mode'] ?? ''] ?? '';
    ?>
    <article class="route">
      <div class="route-head">
        <div class="grow">
          <div class="route-no">ROUTE <?= sprintf('%02d', $i + 1) ?></div>
          <h3 class="route-title">
            <?php foreach ($spots as $k => $s): ?><?php if ($k): ?><span class="arr" aria-label="から">→</span><?php endif; ?><span class="g"><?= dot((string)($s['grp_code'] ?? $s['group'] ?? '')) ?><?= h($s['group'] ?? '') ?></span><?php endforeach; ?>
          </h3>
          <p class="meta">
            <span><?= h(route_area_label($r, $spots)) ?></span>
            <span><?= h($modeLabel) ?><?php if (count($spots) > 1): ?> 約<?= h(round((float)($r['total_minutes'] ?? 0))) ?>分<span class="muted">（直線距離からの目安）</span><?php else: ?>（単独の地点）<?php endif; ?></span>
            <?php if (!empty($r['needs_review'])): ?><span class="chip warn" title="<?= h($r['review_note'] ?? '') ?>">地点に変化あり・要再確認</span><?php endif; ?>
            <?php if (isset($r['match'])): ?><span>適合度 <?= h(round((float)$r['match'] * 100)) ?>%<?php if (current_user() && !empty($r['score_parts'])): ?> <span class="muted small" title="各項目は0〜1。データのない項目は除き、重みを残りに割り戻しています"><?= h(score_parts_line((array)$r['score_parts'])) ?></span><?php endif; ?></span><?php endif; ?>
            <?= $opt['extra'] ?? '' ?></p>
        </div>
        <div class="head-actions">
        <?php if (!empty($opt['saved'])): ?>
          <span class="chip ok">★ 保存済み</span>
        <?php elseif (!empty($opt['save_key'])): ?>
          <form method="post" class="inline"><?= csrf_field() ?>
            <input type="hidden" name="action" value="save"><input type="hidden" name="route_key" value="<?= h($opt['save_key']) ?>">
            <button class="secondary small-btn">☆ おすすめに保存</button></form>
        <?php endif; ?>
        <?php if (!empty($opt['archive_id'])): ?>
          <form method="post" class="inline"><?= csrf_field() ?>
            <input type="hidden" name="action" value="archive"><input type="hidden" name="id" value="<?= (int)$opt['archive_id'] ?>">
            <button class="secondary small-btn">外す</button></form>
        <?php endif; ?>
        </div>
      </div>
      <ol class="cuts" style="--n:<?= max(count($spots), 3) ?>">
        <?php foreach ($spots as $k => $s): $c = group_color((string)($s['grp_code'] ?? $s['group'] ?? '')); ?>
          <li class="cut" style="--c:<?= h($c) ?>">
            <div class="shot">
              <?php if (!empty($s['photo_url'])): ?>
                <img src="<?= h($s['photo_url']) ?>" alt="<?= h(nm($s['name'])) ?>" loading="lazy">
              <?php else: ?>
                <?= minimap_html($s, 16) ?>
              <?php endif; ?>
              <span class="cutno">CUT <?= $k + 1 ?></span>
            </div>
            <?php if ($k > 0): ?><span class="hop"><?= h($modeLabel) ?> <?= h($s['minutes_from_prev'] ?? '') ?>分</span><?php endif; ?>
            <div class="cap">
              <span class="grp"><i class="dot" aria-hidden="true"></i><?= h($s['group'] ?? '') ?></span>
              <strong class="name"><?php if (!empty($s['id'])): ?><a class="plain" href="spot.php?id=<?= (int)$s['id'] ?>"><?= h(sn($s)) ?></a><?php else: ?><?= h(sn($s)) ?><?php endif; ?></strong>
              <span class="flags"><?php if (!empty($s['risk'])): ?><span class="chip warn">変化リスク</span><?php endif; ?><?php if (($s['data_status'] ?? '') === 'archived'): ?><span class="chip warn">対象外</span><?php endif; ?><?php if (($s['confidence'] ?? '') !== 'field_checked'): ?><span class="chip dim"><?= h(conf_stage($s)) ?></span><?php endif; ?></span>
              <?php if (!empty($s['vibe'])): ?><span class="small muted vibe"><?= h($s['vibe']) ?></span><?php endif; ?>
              <?= summary_html($s, 'span', 'desc') ?>
              <?php if (!empty($s['id'])): ?><span class="links"><a href="spot.php?id=<?= (int)$s['id'] ?>">詳細</a><a href="index.php?near=<?= (int)$s['id'] ?>">周辺の景観</a><a href="#" class="addlist" data-id="<?= (int)$s['id'] ?>">＋リスト</a></span><?php endif; ?>
            </div>
          </li>
        <?php endforeach; ?>
      </ol>
      <?php if ($embedKey && count($spots) === 1): ?>
        <iframe class="map" loading="lazy" referrerpolicy="no-referrer-when-downgrade" allowfullscreen
          src="<?= h(place_embed_url($spots[0], (string)($r['area_code'] ?? ''))) ?>"></iframe>
      <?php elseif ($embedKey): ?>
        <iframe class="map" loading="lazy" referrerpolicy="no-referrer-when-downgrade" allowfullscreen
          src="<?= h('https://www.google.com/maps/embed/v1/directions?' . http_build_query(['key' => $embedKey] + $dir
            + ['mode' => $gmode, 'language' => 'ja', 'region' => 'JP'])) ?>"></iframe>
      <?php else: ?>
        <div class="map" data-spots='<?= h(json_encode($spots, JSON_UNESCAPED_UNICODE)) ?>'></div>
      <?php endif; ?>
      <?php if (count($spots) > 1): ?>
        <p class="card-foot"><a class="gmaps-btn" target="_blank" rel="noopener" href="<?= h($routeUrl) ?>">Googleマップでルートを開く</a></p>
      <?php else: ?>
        <p class="card-foot"><a class="gmaps-btn" target="_blank" rel="noopener" href="<?= h(place_link_url($spots[0])) ?>">Googleマップで開く</a>
          <span class="muted small">景観が1つだけの検索です。流れにするには、景観を2つ以上指定してください。</span></p>
      <?php endif; ?>
    </article>
    <?php
}

// OpenStreetMap表示（Googleキー未設定時、または複数地点の一覧地図）
function leaflet_script(bool $line = true): void { ?>
<script src="https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.9.4/leaflet.min.js"></script>
<script>
document.querySelectorAll('div.map[data-spots]').forEach(el => {
  const spots = JSON.parse(el.dataset.spots);
  if (!spots.length) return;
  const map = L.map(el, { scrollWheelZoom: false });
  L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png',
    { attribution: '© OpenStreetMap contributors', maxZoom: 19 }).addTo(map);
  const pts = spots.map(s => [s.lat, s.lon]);
  spots.forEach((s, i) => {
    const label = document.createElement('span');
    label.textContent = (i + 1) + '. ' + s.name;
    L.marker([s.lat, s.lon]).addTo(map).bindTooltip(label);
  });
  <?php if ($line): ?>if (el.dataset.line !== '0') L.polyline(pts, { weight: 4, opacity: .7 }).addTo(map);<?php endif; ?>
  if (pts.length === 1) map.setView(pts[0], 16); else map.fitBounds(pts, { padding: [24, 24] });
});
document.querySelectorAll('.minimap .osm').forEach(el => {
  if (el.dataset.ready) return; el.dataset.ready = '1';
  const m = L.map(el, { zoomControl: false, dragging: false, scrollWheelZoom: false, doubleClickZoom: false, boxZoom: false,
    keyboard: false, touchZoom: false, attributionControl: false })
   .setView([+el.dataset.lat, +el.dataset.lon], +el.dataset.zoom || 16);
  L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19 }).addTo(m);
});
</script>
<?php }

// ---------- 全体地図（複数地点にピン） ----------
// Googleマップ（Maps JavaScript API）で表示。使えない場合は自動で OpenStreetMap に切り替える。
// $points: [['lat','lon','name','sub'], ...]  一覧の項目は id="{$id}-item-{番号}" にしておく。
function overview_map(array $points, string $id = 'ovmap', string $class = 'map tall'): void {
    $pts = [];
    foreach (array_values($points) as $i => $p) {
        $pts[] = ['lat' => (float)$p['lat'], 'lon' => (float)$p['lon'], 'name' => (string)($p['name'] ?? ''),
                  'sub' => (string)($p['sub'] ?? ''), 'n' => $i + 1,
                  'c' => !empty($p['grp']) ? group_color((string)$p['grp']) : '#1B1B1B'];
    }
    echo '<div id="' . h($id) . '" class="' . h($class) . ' ovmap" data-points=\'' . h(json_encode($pts, JSON_UNESCAPED_UNICODE)) . '\'></div>';
}
function overview_map_script(): void {
    $key = (string)cfg('google_maps_embed_key', '');
    $useGoogle = $key !== '' && cfg('google_maps_js', true) !== false;
    ?>
<script src="https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.9.4/leaflet.min.js"></script>
<script>
(function () {
  const maps = {};
  const els = () => Array.from(document.querySelectorAll('div.ovmap'));
  const ptsOf = el => JSON.parse(el.dataset.points || '[]');
  window.ovFocus = (id, n) => { if (maps[id]) maps[id].focus(n); };

  function onPick(id, n) {
    document.querySelectorAll('.picked').forEach(e => e.classList.remove('picked'));
    const li = document.getElementById(id + '-item-' + n);
    if (!li) return;
    li.classList.add('picked');
    const a = li.querySelector('a.showmap');
    const f = document.getElementById('placeMap');
    if (a && f && a.dataset.src) f.src = a.dataset.src;
  }
  function infoNode(p) {           // 名前はテキストとして表示
    const d = document.createElement('div');
    const b = document.createElement('strong'); b.textContent = p.n + '. ' + p.name; d.appendChild(b);
    if (p.sub) { const s = document.createElement('div'); s.style.fontSize = '12px'; s.textContent = p.sub; d.appendChild(s); }
    return d;
  }
  function initLeaflet() {
    els().forEach(el => {
      const pts = ptsOf(el); if (!pts.length || el.dataset.ready) return;
      el.dataset.ready = '1';
      const map = L.map(el, { scrollWheelZoom: false });
      L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png',
        { attribution: '© OpenStreetMap contributors', maxZoom: 19 }).addTo(map);
      const mks = pts.map(p => {
        const icon = L.divIcon({ className: 'numpin', html: '<span style="background:' + p.c + '">' + p.n + '</span>', iconSize: [24, 24], iconAnchor: [12, 12] });
        const mk = L.marker([p.lat, p.lon], { icon }).addTo(map).bindPopup(infoNode(p));
        mk.on('click', () => onPick(el.id, p.n));
        return mk;
      });
      if (pts.length === 1) map.setView([pts[0].lat, pts[0].lon], 16);
      else map.fitBounds(pts.map(p => [p.lat, p.lon]), { padding: [30, 30] });
      maps[el.id] = { focus: n => { const mk = mks[n - 1]; if (!mk) return; map.setView(mk.getLatLng(), 17); mk.openPopup(); onPick(el.id, n); } };
    });
  }
  window.initGoogleOv = function () {
    els().forEach(el => {
      const pts = ptsOf(el); if (!pts.length) return;
      const map = new google.maps.Map(el, { mapTypeControl: false, streetViewControl: false, gestureHandling: 'cooperative' });
      const bounds = new google.maps.LatLngBounds();
      const iw = new google.maps.InfoWindow();
      const mks = pts.map(p => {
        const mk = new google.maps.Marker({ position: { lat: p.lat, lng: p.lon }, map, title: p.name,
          icon: { path: google.maps.SymbolPath.CIRCLE, scale: 11, fillColor: p.c, fillOpacity: 1, strokeColor: '#fff', strokeWeight: 2 },
          label: { text: String(p.n), color: '#fff', fontSize: '11px', fontWeight: '700' } });
        mk.addListener('click', () => { iw.setContent(infoNode(p)); iw.open({ anchor: mk, map }); onPick(el.id, p.n); });
        bounds.extend(mk.getPosition());
        return mk;
      });
      if (pts.length === 1) { map.setCenter(bounds.getCenter()); map.setZoom(16); } else map.fitBounds(bounds, 40);
      maps[el.id] = { focus: n => { const mk = mks[n - 1]; if (!mk) return; map.panTo(mk.getPosition()); map.setZoom(17); google.maps.event.trigger(mk, 'click'); } };
    });
  };
  // Google側で使えない（API未有効・キー制限など）ときは OpenStreetMap に切り替え
  window.gm_authFailure = function () {
    els().forEach(el => { const n = el.cloneNode(false); n.removeAttribute('style'); delete n.dataset.ready; el.replaceWith(n); });
    initLeaflet();
  };
  // 周辺地図（小）の OpenStreetMap 版
  const io = 'IntersectionObserver' in window ? new IntersectionObserver(es => es.forEach(e => {
    if (!e.isIntersecting) return; io.unobserve(e.target); makeMini(e.target);
  }), { rootMargin: '200px' }) : null;
  function makeMini(el) {
    if (el.dataset.ready) return; el.dataset.ready = '1';
    const m = L.map(el, { zoomControl: false, dragging: false, scrollWheelZoom: false, doubleClickZoom: false,
      boxZoom: false, keyboard: false, touchZoom: false, attributionControl: false })
      .setView([+el.dataset.lat, +el.dataset.lon], +el.dataset.zoom || 16);
    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19 }).addTo(m);
  }
  document.querySelectorAll('.minimap .osm').forEach(el => io ? io.observe(el) : makeMini(el));

  <?php if ($useGoogle): ?>
  const sc = document.createElement('script');
  sc.src = 'https://maps.googleapis.com/maps/api/js?' + new URLSearchParams({
    key: <?= json_encode($key) ?>, callback: 'initGoogleOv', language: 'ja', region: 'JP', loading: 'async' });
  sc.async = true; sc.onerror = window.gm_authFailure;
  document.head.appendChild(sc);
  <?php else: ?>
  initLeaflet();
  <?php endif; ?>
})();
</script>
<?php }

function page_footer(): void {
    echo '</main><footer>'
       . '<p class="beta-note"><strong>このサイトはβ版です。</strong>'
       . '掲載している情報は、公開データなどから機械的に集めたものを含みます。誤りや古い情報が含まれることがあり、内容・表示は予告なく変わります。'
       . '撮影の可否、立入、許可の要否は保証しません。利用の前に、必ず現地と各管理者に確認してください。'
       . '誤りに気づいたら、地点のページの「この情報は違う」からお知らせください。</p>'
       . '<p>候補は組み合わせの提案です。地点の位置はOpenStreetMapのデータに基づく手がかりで、移動時間は直線距離からの目安です。'
       . '地図データ © Google / <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap contributors</a>（ODbL）'
       . '・住所 国土地理院</p>'
       . '<p><a href="privacy.php">記録の取り扱い・利用の決まり</a>　<a href="updates.php">更新の記録</a></p></footer>'
       . '<script src="assets/list.js"></script></body></html>';
}
