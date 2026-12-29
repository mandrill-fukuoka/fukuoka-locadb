<?php
// 地点の詳細：位置・住所・周辺・撮影の目安（日の出・日の入り、相談先の目安）・出典。URLで共有できる
require __DIR__ . '/bootstrap.php';

$id = (int)($_GET['id'] ?? 0);
$msg = ''; $error = '';

// ログインした人の操作（要確認の解消・対象外・戻す・位置の固定）
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'report') {
        // 誤りの連絡（ログインなしでも送れる。名前・連絡先は取らない。回数を制限し、見えない欄に入力があれば捨てる）
        $note = trim((string)($_POST['note'] ?? ''));
        $kind = (string)($_POST['kind'] ?? '');
        if (trim((string)($_POST['website'] ?? '')) !== '') { header('Location: spot.php?id=' . $id . '&done=reported'); exit; }
        if (!array_key_exists($kind, REPORT_KIND_LABEL)) $error = '連絡の種類を選んでください';
        elseif ($note === '' || mb_strlen($note) > 1000) $error = '内容を1,000字以内で入れてください';
        elseif (!rate_limit_ok('report', 5, 3600) || !rate_limit_ok('report_all', 200, 86400, false)) $error = '送信が続いたため、しばらくしてからもう一度お試しください';
        else {
            try {
                sb_rpc('report_submit', ['p_spot_id' => $id ?: null, 'p_kind' => $kind, 'p_note' => $note]);
                header('Location: spot.php?id=' . $id . '&done=reported'); exit;
            } catch (Throwable $e) { $error = '送信できませんでした。時間をおいてお試しください'; }
        }
    } else deny_unless_logged_in();
    if (in_array($action, ['resolve', 'archive', 'restore', 'lock', 'unlock'], true)) {
        try {
            sb_rpc('set_spot_state', ['p_id' => $id, 'p_action' => $action, 'p_user' => current_user(),
                                      'p_note' => trim((string)($_POST['note'] ?? '')) ?: null]);
            $msg = ['resolve' => '要確認を解消しました', 'archive' => '対象外にしました', 'restore' => '掲載に戻しました',
                    'lock' => '位置・名前を固定しました（自動では変わりません）', 'unlock' => '固定を外しました'][$action];
        } catch (Throwable $e) { $error = $e->getMessage(); }
    } elseif (in_array($action, ['ai_accept', 'ai_reject'], true)) {
        // AIの説明文の下書き：採用（そのまま／直して）・却下
        try {
            sb_rpc('ai_review', ['p_note_id' => (int)($_POST['note_id'] ?? 0), 'p_action' => $action === 'ai_accept' ? 'accept' : 'reject',
                                 'p_user' => current_user(), 'p_text' => trim((string)($_POST['text'] ?? '')) ?: null]);
            $msg = $action === 'ai_accept' ? '説明文を採用しました（公開されます）' : '下書きを却下しました';
        } catch (Throwable $e) { $error = preg_replace('/^.*?ERROR:\s*/su', '', $e->getMessage()); }
    } elseif ($action === 'fact_revoke') {
        // 事実カードの取り消し（行は残る。公開の画面から消える）
        try {
            sb_rpc('fact_revoke', ['p_id' => (int)($_POST['fact_id'] ?? 0), 'p_user' => current_user(),
                                   'p_note' => trim((string)($_POST['note'] ?? '')) ?: null]);
            $msg = '事実を取り消しました（公開の画面から消えます）';
        } catch (Throwable $e) { $error = preg_replace('/^.*?ERROR:\s*/su', '', $e->getMessage()); }
    } elseif ($action === 'practicals') {
        // 撮影実務（撮影実績は1行に1件）
        $req = (string)($_POST['permit_required'] ?? '');
        $past = array_values(array_filter(array_map('trim', preg_split('/\R/u', (string)($_POST['past_productions'] ?? '')))));
        try {
            sb_rpc('save_practicals', [
                'p_id' => $id, 'p_permit_required' => array_key_exists($req, PERMIT_REQUIRED_LABEL) ? $req : null,
                'p_permit_contact' => trim((string)($_POST['permit_contact'] ?? '')) ?: null,
                'p_restrictions' => trim((string)($_POST['restrictions'] ?? '')) ?: null,
                'p_past_productions' => $past, 'p_notes' => trim((string)($_POST['notes'] ?? '')) ?: null,
                'p_user' => current_user(),
            ]);
            $msg = '撮影実務を保存しました';
        } catch (Throwable $e) { $error = $e->getMessage(); }
    }
}
$msg = $msg ?: (['created' => '地点を追加しました（手入力の地点として、自動収集では変わりません）',
                 'edited' => '保存しました',
                 'reported' => 'ご連絡ありがとうございます。内容を確認します（お返事はしていません）。'][$_GET['done'] ?? ''] ?? '');

$s = null; $nearby = [];
try {
    $s = $id ? sb_rpc('spot_detail', ['p_id' => $id, 'p_with_history' => (bool)current_user()]) : null;
    if ($s) $nearby = sb_rpc('spots_nearby', ['p_id' => $id, 'p_radius' => 600]) ?? [];
} catch (Throwable $e) { $error = $e->getMessage(); }
$similar = [];                                         // 似た場所（同じ種類。取れなくてもページは出す）
if ($s) { try { $similar = sb_rpc('spots_similar', ['p_id' => $id, 'p_limit' => 6]) ?? []; } catch (Throwable $e) { $similar = []; } }
$facts = [];                                           // 承認済みの事実（DB変更180。誰にでも出す）。取れなくてもページは出す
if ($s) { try { $facts = sb_rpc('facts_for_spot', ['p_id' => $id]) ?? []; } catch (Throwable $e) { $facts = []; } }
$contacts = [];                                        // 近くの公園・川・漁港の管理者（DB変更295）。取れなくてもページは出す
if ($s) { try { $contacts = sb_rpc('contacts_for_spot', ['p_id' => $id]) ?? []; } catch (Throwable $e) { $contacts = []; } }

if (!$s || (($s['data_status'] ?? '') === 'archived' && !current_user())) {
    http_response_code(404);
    page_header('地点が見つかりません');
    echo '<section class="card"><h1>地点が見つかりません</h1><p class="muted">対象外になったか、URLが正しくありません。<a href="index.php">場所を探す</a></p></section>';
    page_footer(); exit;
}

// 撮影の相談先の目安（種別ごと）。正式な窓口・手続きは必ず各管理者に確認する
const PERMIT_HINTS = [
    'road'     => ['道路上での撮影', '道路使用許可は所轄の警察署。歩道・車道に機材を置く、人を止める場合に必要になることがあります。'],
    'shop'     => ['商店街・店舗の前', '商店街の振興組合や、店舗・建物の管理者への事前相談が必要です。'],
    'park'     => ['公園', '公園の管理者（福岡市の公園管理の窓口、または指定管理者）への申請が必要な場合があります。'],
    'river'    => ['川・河川敷', '河川の管理者（国・福岡県・市町のいずれか。川によって異なります）への確認が必要です。護岸・河川敷への立入にも注意してください。'],
    'sea'      => ['港・海岸・砂浜', '港湾・海岸・漁港の管理者（博多港は福岡市港湾空港局など）や漁協への確認が必要です。岸壁・ふ頭は立入制限があります。'],
    'facility' => ['学校・病院・公共施設', '敷地外からの外観撮影が前提です。敷地内・建物内は施設管理者の許可が必要です。病院・学校周辺では利用者への配慮が必要です。'],
    'store'    => ['店舗・飲食店', '営業中の店舗は店主・運営会社の許可が必要です（チェーン店は本部への申請になることが多い）。店内の撮影、客や従業員が写る場合の肖像、看板・商標・メニューの扱いにも注意してください。'],
    'temple'   => ['寺社・歴史的建造物', '寺社・所有者への事前相談が必要です。文化財は撮影条件が決まっている場合があります。'],
    'rail'     => ['駅・線路', '駅構内・線路敷地は鉄道事業者の許可が必要です（線路内への立入は禁止）。周辺の道路からの撮影は道路の扱いになります。'],
    'private'  => ['建物・施設・土地', '所有者・管理会社への事前相談が必要です。私有地への立入は許可を得てからにしてください。'],
];
const PERMIT_BY_CATEGORY = [
    'alley' => ['road'], 'shotengai' => ['shop', 'road'], 'public_space' => ['road', 'private'], 'bridge_overpass' => ['road'],
    'park' => ['park'], 'hill' => ['park'], 'pond' => ['park'], 'river' => ['river', 'road'],
    'coast' => ['sea'], 'beach' => ['sea'], 'port' => ['sea'], 'fishing_port' => ['sea'], 'island' => ['sea'],
    'restaurant' => ['store', 'road'], 'cafe' => ['store', 'road'], 'bar' => ['store', 'road'], 'fashion_shop' => ['store', 'road'],
    'bookstore' => ['store', 'road'], 'zakka_shop' => ['store', 'road'], 'supermarket' => ['store', 'road'], 'other_shop' => ['store', 'road'],
    'school' => ['facility'], 'hospital' => ['facility'], 'civic' => ['facility'],
    'shrine_temple' => ['temple'], 'heritage' => ['temple'], 'station' => ['rail', 'road'], 'railway' => ['rail', 'road'],
];
$permits = PERMIT_BY_CATEGORY[$s['category']] ?? ['private', 'road'];

$lat = (float)$s['lat']; $lon = (float)$s['lon'];
$embedKey = cfg('google_maps_embed_key');
$streetView = 'https://www.google.com/maps/@?' . http_build_query(['api' => 1, 'map_action' => 'pano', 'viewpoint' => "$lat,$lon"]
    + (isset($s['slope_bearing']) && $s['slope_bearing'] !== null ? ['heading' => (int)$s['slope_bearing']] : []));   // 坂は上りの方を向く
$gmaps = place_link_url($s);
$osmUrl = fn($f) => $f['kind'] === 'element'
    ? 'https://www.openstreetmap.org/' . ['n' => 'node', 'w' => 'way', 'r' => 'relation'][$f['osm_type']] . '/' . $f['osm_id']
    : (!empty($f['way_ids'][0]) ? 'https://www.openstreetmap.org/way/' . $f['way_ids'][0] : '');
$lineName = ($s['shape'] ?? '') === 'line' ? preg_replace('/^（無名）.*/u', '', (string)($s['osm'][0]['name'] ?? '')) : '';

if ($_SERVER['REQUEST_METHOD'] === 'GET') usage_log('spot_view', ['start_spot' => $id]);   // 利用の記録（どの地点が見られたか）
$seoImg = '';
foreach ($s['photos'] ?? [] as $ph0) { if (preg_match('#^https://#', (string)($ph0['url'] ?? ''))) { $seoImg = $ph0['url']; break; } }
page_header(sn($s) . '（' . ($s['category_name'] ?? '') . '・' . (AREA_LABEL[$s['area_code'] ?? ''] ?? '福岡市') . '）', '', [
    'index' => !empty($s['indexable']), 'canonical' => 'spot.php?id=' . (int)$s['id'],
    'description' => seo_description($s, $facts), 'image' => $seoImg]);   // 材料のない地点・名前のない地点は index にしない（DBの spot_is_indexable）
?>
<article class="spotpage">
  <p class="crumb small muted"><a href="index.php?grp=<?= h($s['grp_code']) ?>"><?= dot($s['grp_code']) ?><?= h($s['grp']) ?></a>
    ／ <a href="index.php?cat=<?= h($s['category']) ?>"><?= h($s['category_name']) ?></a>
    ／ <a href="index.php?area=<?= h($s['area_code']) ?>"><?= h(AREA_LABEL[$s['area_code']] ?? '') ?></a>
    <span class="code"><?= h($s['code']) ?></span></p>
  <h1><?= h(sn($s)) ?></h1>
  <?php if (!empty($s['parent']['id'])): ?><p class="small muted"><a href="spot.php?id=<?= (int)$s['parent']['id'] ?>"><?= h(nm($s['parent']['name'])) ?></a>の<?= h($s['parent']['word']) ?></p><?php endif; ?>
  <p class="lead">
    <?php if ($s['address']): ?><span><?= h($s['address']) ?></span><?php endif; ?>
    <?php foreach ($s['extra_categories'] ?? [] as $x): ?><span class="chip"><?= h($x) ?></span><?php endforeach; ?>
    <?php if ($s['confidence'] !== 'field_checked'): ?><span class="chip dim"><?= h(conf_stage($s)) ?></span><?php else: ?><span class="chip ok">現地確認済み</span><?php endif; ?><?= photo_state_chip($s) ?>
    <?php if ($s['data_status'] === 'needs_review'): ?><span class="chip warn" title="<?= h($s['review_reason']) ?>">データ要確認</span><?php endif; ?>
    <?php if ($s['data_status'] === 'archived'): ?><span class="chip warn">対象外：<?= h(preg_replace('/^(auto|manual):/', '', (string)$s['archived_reason'])) ?></span><?php endif; ?>
    <?php if (!empty($s['risks'])): ?><span class="chip warn">変化リスク</span><?php endif; ?>
    <?php if ($s['ffc_registered']): ?><span class="chip">FFC登録</span><?php endif; ?>
  </p>
  <?php if ($msg): ?><p class="ok"><?= h($msg) ?></p><?php endif; ?>
  <?php if ($error): ?><p class="error"><?= h($error) ?></p><?php endif; ?>

  <div class="spot-grid">
    <div class="spot-main">
      <?php if ($embedKey): ?>
        <iframe class="map spotmap" loading="lazy" referrerpolicy="no-referrer-when-downgrade" allowfullscreen
          src="<?= h('https://www.google.com/maps/embed/v1/view?' . http_build_query(['key' => $embedKey, 'center' => "$lat,$lon", 'zoom' => 17, 'maptype' => 'roadmap', 'language' => 'ja', 'region' => 'JP'])) ?>"></iframe>
      <?php else: ?>
        <div class="map spotmap" data-spots='<?= h(json_encode([['lat' => $lat, 'lon' => $lon, 'name' => $s['name']]], JSON_UNESCAPED_UNICODE)) ?>' data-line="0"></div>
      <?php endif; ?>
      <p class="card-foot">
        <a class="gmaps-btn" target="_blank" rel="noopener" href="<?= h($gmaps) ?>">Googleマップで開く</a>
        <a class="gmaps-btn" target="_blank" rel="noopener" href="<?= h($streetView) ?>">ストリートビュー</a>
        <a class="gmaps-btn addlist" href="#" data-id="<?= (int)$s['id'] ?>">＋ロケハンリスト</a>
        <a class="gmaps-btn" href="flow.php?<?= h(http_build_query(['start' => $s['id'], 'start_name' => nm($s['name'])])) ?>">ここから流れを探す</a>
      </p>
      <p class="small muted">位置：<?= h(POSITION_LABEL[$s['position_kind']] ?? '') ?>。<?= h(number_format($lat, 5)) ?>, <?= h(number_format($lon, 5)) ?>
        <?php if ($s['position_kind'] === 'standpoint'): ?>（線上の位置から近くの道に寄せています）<?php endif; ?></p>
      <?php if (($s['terrain_status'] ?? null) === 'ok'): ?>
        <p class="small terrain">地形：標高 <?= h(number_format((float)$s['elevation_m'], 1)) ?>m
          <?php if ($s['relief_m'] !== null): $r = (float)$s['relief_m']; ?>・周り（半径150m）より<?= h(($r >= 0 ? '＋' : '−') . number_format(abs($r), 1)) ?>m<?php endif; ?>
          <?php if ($s['slope_pct'] !== null): ?>・最大の傾き <?= h(number_format((float)$s['slope_pct'], 0)) ?>%<?php endif; ?>
          <span class="muted">（建物を除いた地面の高さ。<?= h(TERRAIN_SRC_LABEL[$s['terrain_src']] ?? '') ?>）</span></p>
      <?php elseif (($s['terrain_status'] ?? null) === 'no_data'): ?>
        <p class="small muted terrain">地形：標高データなし（海上など）</p>
      <?php endif; ?>
      <?php if (!empty($s['slope_kind'])): ?>
        <p class="small terrain">坂：<?= $s['slope_kind'] === 'steps' ? '階段' : '道' ?>
          長さ<?= h(number_format((float)$s['slope_len_m'], 0)) ?>m・平均<?= h(number_format((float)$s['slope_grade_pct'], 0)) ?>%・高低差<?= h(number_format((float)$s['slope_rise_m'], 0)) ?>m・<?= h(bearing_label((int)$s['slope_bearing'])) ?>へ上る
          <span class="muted">（OpenStreetMapの道と国土地理院の標高から計算した目安）</span></p>
      <?php endif; ?>

      <?php if (!empty($s['spatial'])): ?>
        <?php if (($s['spatial']['status'] ?? '') === 'ok'): ?>
          <p class="small terrain">周辺の特徴（推定）：<?= h(spatial_line($s['spatial'])) ?>
            <span class="muted">（OpenStreetMapの建物・道・水辺から計算した目安）</span></p>
        <?php else: ?>
          <p class="small muted terrain">周辺の特徴：未判定（周りに建物のデータが少ない）</p>
        <?php endif; ?>
      <?php endif; ?>

      <?php if (!empty($s['logistics'])): $lgLine = logistics_line($s['logistics']); $lgNoise = $s['logistics']['noise'] ?? []; ?>
        <?php if ($lgLine !== ''): ?><p class="small terrain">最寄りの施設（推定）：<?= h($lgLine) ?>
          <span class="muted">（OpenStreetMapの直線距離。載っていない施設は出ません）</span></p><?php endif; ?>
        <?php if ($lgNoise): ?><p class="small terrain">同録の注意（推定）：<?= h(implode('・', $lgNoise)) ?>
          <span class="muted">（音は実際に確かめてください）</span></p><?php endif; ?>
      <?php endif; ?>

      <?php if (!empty($s['drone'])): ?>
        <p class="small terrain">ドローンの目安：<?= !empty($s['drone']['did']) ? '人口集中地区の中です（飛行には許可・承認が必要になる場合があります）' : '人口集中地区の外です' ?><?= !empty($s['drone']['airport_near']) ? '。福岡空港に近く、空港周辺の空域の制限に当たる可能性があります' : '' ?>
          <span class="muted">（国土数値情報の人口集中地区（平成27年）と滑走路からの距離による目安。飛行の可否は判断しません。実際の飛行は<a href="https://www.mlit.go.jp/koku/info/" target="_blank" rel="noopener">国土交通省</a>の最新の情報で確認してください）</span></p>
      <?php endif; ?>
      <?php if (!empty($s['aed']) && is_array($s['aed']) && !isset(METRO_LABEL[$s['area_code'] ?? ''])): $aed = $s['aed']; $aedLines = aed_lines($aed); $aedSrc = $aed['source'] ?? []; ?>
        <p class="small terrain"><?php if ($aedLines): ?>近くのAED（福岡市に登録された施設・半径<?= (int)($aed['radius_m'] ?? 300) ?>m以内、近い順）：<br><?= implode('<br>', array_map('h', $aedLines)) ?><?php
              if ((int)($aed['total'] ?? 0) > count($aedLines)): ?><br>ほか <?= (int)$aed['total'] - count($aedLines) ?> 件<?php endif; ?>
          <?php else: ?>近くのAED：半径<?= (int)($aed['radius_m'] ?? 300) ?>m以内に、福岡市に登録された施設のAEDはありません<?php endif; ?>
          <span class="muted">（福岡市「AED設置施設登録制度」に登録された情報で、登録時点のものです。実際に使えるか・使える時間は現地で確かめてください。登録されていないAEDもあります。急な病気やけがは119番へ<?php
            if (!empty($aedSrc['url'])): ?>。出典：<a href="<?= h($aedSrc['url']) ?>" target="_blank" rel="noopener"><?= h($aedSrc['title'] ?? 'BODIK ODCS') ?></a>（<?= h($aedSrc['license'] ?? 'CC BY 4.0') ?>）<?php endif; ?>）</span></p>
      <?php endif; ?>
      <?php if (!empty($s['tide']) && !empty($s['tide']['days'])): ?>
        <p class="small terrain">潮（博多の予報）：<?= h(implode('　／　', tide_lines($s['tide']))) ?>
          <span class="muted">（出典：気象庁ホームページ「潮位表」博多。気象庁の予報値を当サイトで表示用に整理したもの。地点の実際の潮位とは差があります。高さは潮位表の基準面から）</span></p>
      <?php endif; ?>

      <?= summary_html($s, 'p', 'summary') ?>
      <?php $auto = trim((string)($s['summary'] ?? '')) === '' ? auto_summary($s, $facts) : ''; ?>
      <?php if ($auto !== ''): ?>
        <p class="summary"><?= h($auto) ?></p>
        <p class="small muted"><span class="chip dim">自動生成</span> 地図・地形のデータと出典のある事実から、決まった型で組んだ文です。周りの様子や道幅は推定です。現地で確かめてください。</p>
      <?php endif; ?>
      <?php // 自動チェックの未対応の指摘（ログイン時だけ。DB変更170）
        $openChecks = [];
        if (current_user()) {
            try { $openChecks = sb_get('spot_checks?select=id,target,severity,label,detail,note_id&status=eq.open&spot_id=eq.' . (int)$s['id']
                                       . '&order=severity.desc,id') ?? []; } catch (Throwable $e) { $openChecks = []; }
        }
        $spotChecks = array_values(array_filter($openChecks, fn($c) => empty($c['note_id'])));
        $noteChecks = [];
        foreach ($openChecks as $c) if (!empty($c['note_id'])) $noteChecks[(int)$c['note_id']][] = $c; ?>
      <?php if ($spotChecks): ?>
        <p class="checks small">自動チェック：<?php foreach ($spotChecks as $c): ?>
          <span class="chip <?= $c['severity'] === 'warn' ? 'warn' : 'dim' ?>"><?= h($c['label']) ?>：<?= h($c['detail']) ?></span><?php endforeach; ?>
          <a href="spots.php?queue=checks&amp;q=<?= h(urlencode((string)$s['code'])) ?>">一覧で閉じる</a></p>
      <?php endif; ?>
      <?php if (current_user() && !empty($s['drafts'])): ?>
        <section class="drafts">
          <?php foreach ($s['drafts'] as $d): ?>
            <form method="post" class="draft"><?= csrf_field() ?><input type="hidden" name="note_id" value="<?= (int)$d['id'] ?>">
              <p class="small muted">説明文の下書き（<?= h(AI_SOURCE_LABEL[$d['source']] ?? $d['source']) ?><?= $d['model'] ? '・' . h($d['model']) : '' ?>・<?= h(substr((string)$d['at'], 0, 10)) ?>）
                <span class="chip dim">未採用・ログイン時のみ表示</span></p>
              <?php foreach (($noteChecks[(int)$d['id']] ?? []) as $c): ?><span class="chip <?= $c['severity'] === 'warn' ? 'warn' : 'dim' ?>"><?= h($c['label']) ?>：<?= h($c['detail']) ?></span><?php endforeach; ?>
              <textarea name="text" rows="3"><?= h($d['body']) ?></textarea>
              <p class="actions"><button name="action" value="ai_accept" class="small-btn">採用する（直した内容で）</button>
                <button name="action" value="ai_reject" class="secondary small-btn">却下</button>
                <span class="small muted">採用すると、この説明文がログインなしの画面にも出ます。</span></p>
            </form>
          <?php endforeach; ?>
        </section>
      <?php endif; ?>
      <?php // タグ：人が付けたものは誰にでも、AIの推定はログイン時だけ（説明文と同じく、人が確認するまで公開しない）
        $humanTags = array_values(array_filter($s['tags'] ?? [], fn($t) => ($t['origin'] ?? '') === 'human'));
        $aiTags = current_user() ? array_values(array_filter($s['tags'] ?? [], fn($t) => ($t['origin'] ?? '') !== 'human')) : []; ?>
      <?php if ($humanTags): ?><p><?php foreach ($humanTags as $t): ?><span class="chip"><?= h($t['name']) ?></span><?php endforeach; ?>
        <span class="small muted">（人が確認）</span></p><?php endif; ?>
      <?php if ($aiTags): ?><p><?php foreach ($aiTags as $t): ?><span class="chip dim"><?= h($t['name']) ?></span><?php endforeach; ?>
        <span class="small muted">（AIの推定・ログイン時のみ表示）</span></p><?php endif; ?>

      <?php if ($facts): ?>
      <section class="block facts-block">
        <h2>事実</h2>
        <dl class="facts">
          <?php foreach ($facts as $f): ?>
            <dt><?= h($f['item']) ?></dt>
            <dd><?= h($f['value']) ?><?php if (!empty($f['as_of'])): ?><span class="muted small">（<?= h($f['as_of']) ?>）</span><?php endif; ?><?php if (!empty($f['note'])): ?><span class="muted small">・<?= h($f['note']) ?></span><?php endif; ?>
              <span class="src">出典：<?php if (!empty($f['source_url'])): ?><a href="<?= h($f['source_url']) ?>" target="_blank" rel="noopener"><?= h($f['source_title'] ?: (FACT_SOURCE_LABEL[$f['source_kind']] ?? $f['source_kind'])) ?></a><?php else: ?><?= h(FACT_SOURCE_LABEL[$f['source_kind']] ?? $f['source_kind']) ?><?php endif; ?><?php if (!empty($f['license'])): ?>（<?= h($f['license']) ?>）<?php endif; ?></span>
              <?php if (current_user()): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="fact_id" value="<?= (int)$f['id'] ?>">
                <button name="action" value="fact_revoke" class="secondary small-btn" onclick="return confirm('この事実を取り消しますか？（公開の画面から消えます）')">取り消す</button></form><?php endif; ?></dd>
          <?php endforeach; ?>
        </dl>
        <p class="facts-note">出典ページの記載をもとに人が承認した事実です。現在の状況と異なることがあります。撮影の可否を示すものではありません。</p>
      </section>
      <?php endif; ?>

      <section class="block">
        <h2>光の目安</h2>
        <div class="sunbox" data-lat="<?= h($lat) ?>" data-lon="<?= h($lon) ?>">
          <label class="inline-label">日付 <input type="date" class="sun-date"></label>
          <dl class="sun"></dl>
          <p class="small muted">太陽の方角は真北から時計回り。建物や地形による日陰は考慮していません。</p>
        </div>
      </section>

      <section class="block">
        <h2>撮影の相談先の目安</h2>
        <ul class="permits">
          <?php foreach ($permits as $k): [$t, $d] = PERMIT_HINTS[$k]; ?>
            <li><strong><?= h($t) ?></strong><span><?= h($d) ?><?= $k === 'road' ? ' ' . h(police_hint($s['area_code'] ?? null)) : '' ?><?php $ch = contact_hints($k, $contacts, $s['area_code'] ?? null); ?><?= $ch !== '' ? ' ' . h($ch) : '' ?></span></li>
          <?php endforeach; ?>
          <?php if (isset(METRO_LABEL[$s['area_code'] ?? ''])): ?>
          <li><strong>まとめて相談</strong><span><?= h(METRO_LABEL[$s['area_code']]) ?>のロケは、<?= h(ward_maint($s['area_code'])) ?>（観光・商工の担当など）が最初の相談先の目安です。</span></li>
          <?php else: ?>
          <li><strong>まとめて相談</strong><span>福岡市内のロケは、福岡フィルムコミッションが撮影の相談・調整の窓口になれる場合があります。<?php if (cfg('ffc_url')): ?><a href="<?= h(cfg('ffc_url')) ?>" target="_blank" rel="noopener">サイト</a><?php endif; ?></span></li>
          <?php endif; ?>
        </ul>
        <?php $p = $s['practical'] ?? null; $past = is_array($p['past_productions'] ?? null) ? $p['past_productions'] : []; ?>
        <?php if ($p && ($p['permit_required'] || $p['permit_contact'] || $p['restrictions'] || $p['notes'] || $past)): ?>
          <h3 class="subhead">この地点の撮影実務</h3>
          <dl class="practical">
            <?php if (!empty($p['permit_required'])): ?><dt>許可</dt><dd><?= h(PERMIT_REQUIRED_LABEL[$p['permit_required']] ?? $p['permit_required']) ?></dd><?php endif; ?>
            <?php foreach (['permit_contact' => '窓口', 'restrictions' => '制約・注意', 'notes' => 'メモ'] as $k => $v): if (!empty($p[$k])): ?>
              <dt><?= h($v) ?></dt><dd><?= nl2br(h($p[$k])) ?></dd><?php endif; endforeach; ?>
            <?php if ($past): ?><dt>撮影実績</dt><dd><?= implode('<br>', array_map('h', $past)) ?></dd><?php endif; ?>
          </dl>
          <?php if (!empty($p['updated_at'])): ?><p class="small muted">更新 <?= h(substr((string)$p['updated_at'], 0, 10)) ?><?= current_user() && !empty($p['updated_by']) ? '（' . h($p['updated_by']) . '）' : '' ?></p><?php endif; ?>
        <?php endif; ?>
        <p class="small muted">一般的な目安です。撮影の可否・手続きは各管理者に必ず確認してください。</p>
        <?php if (current_user()): ?>
          <details class="practical-edit"<?= ($_POST['action'] ?? '') === 'practicals' && $error ? ' open' : '' ?>>
            <summary class="small">撮影実務を<?= $p ? '直す' : '入力する' ?></summary>
            <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="practicals">
              <label>許可<select name="permit_required"><option value="">—</option>
                <?php foreach (PERMIT_REQUIRED_LABEL as $k => $v): ?><option value="<?= $k ?>" <?= ($p['permit_required'] ?? '') === $k ? 'selected' : '' ?>><?= h($v) ?></option><?php endforeach; ?></select></label>
              <label>窓口<input name="permit_contact" value="<?= h($p['permit_contact'] ?? '') ?>" placeholder="例：寺務所（電話で事前相談）"></label>
              <label>制約・注意<textarea name="restrictions" rows="2" placeholder="例：法要の日は不可。境内は三脚禁止"><?= h($p['restrictions'] ?? '') ?></textarea></label>
              <label>撮影実績（1行に1件）<textarea name="past_productions" rows="2" placeholder="例：映画「〇〇」（2024）"><?= h(implode("\n", $past)) ?></textarea></label>
              <label>メモ<textarea name="notes" rows="2"><?= h($p['notes'] ?? '') ?></textarea></label>
              <button class="secondary small-btn">撮影実務を保存</button>
            </form>
          </details>
        <?php endif; ?>
      </section>
    </div>

    <aside class="spot-side">
      <?php $phs = array_values(array_filter(array_slice($s['photos'] ?? [], 0, 3), function ($ph) { return !empty($ph['url']); })); ?>
      <?php if ($phs): ?><section class="block spotphotos">
        <?php foreach ($phs as $ph): ?>
          <figure class="spotphoto">
            <img src="<?= h($ph['url']) ?>" alt="<?= h(nm($s['name'])) ?>" loading="lazy" referrerpolicy="no-referrer">
            <figcaption class="small muted"><?= photo_credit_html($ph) ?></figcaption>
          </figure>
        <?php endforeach; ?>
      </section><?php endif; ?>
      <?php if (!empty($s['children'])): ?>
      <section class="block">
        <h2><?= h($s['children_word']) ?>の地点（<?= count($s['children']) ?>）</h2>
        <ul class="nearby compact">
          <?php foreach ($s['children'] as $c): ?>
            <li><?= dot($c['grp_code'] ?? '') ?><a class="plain" href="spot.php?id=<?= (int)$c['id'] ?>"><?= h(nm($c['name'])) ?></a>
              <span class="muted small"><?= h($c['category']) ?>・<?= (int)$c['meters'] ?>m</span></li>
          <?php endforeach; ?>
        </ul>
        <p class="small muted">OpenStreetMapの<?= h($s['children_word']) ?>の形の中にある地点です（一覧では同じ景観のものをこの地点にまとめています）。</p>
      </section>
      <?php endif; ?>

      <?php if ($similar): ?>
      <section class="block">
        <h2>似た場所</h2>
        <ul class="nearby compact">
          <?php foreach ($similar as $n): ?>
            <li><?= dot($n['grp_code'] ?? '') ?><a class="plain" href="spot.php?id=<?= (int)$n['id'] ?>"><?= h(sn($n)) ?></a>
              <span class="muted small"><?= h($n['category']) ?>・<?= h(AREA_LABEL[$n['area_code']] ?? '') ?>・<?= $n['meters'] >= 1000 ? number_format($n['meters'] / 1000, 1) . 'km' : (int)$n['meters'] . 'm' ?></span></li>
          <?php endforeach; ?>
        </ul>
        <p class="small muted">同じ種類の場所を、雰囲気の共通点の多い順・代表的な順に並べています。</p>
      </section>
      <?php endif; ?>

      <section class="block">
        <h2>周辺の景観（600m）</h2>
        <?php if (!$nearby): ?><p class="muted small">周辺に登録地点がありません。</p><?php else: ?>
        <ul class="nearby compact">
          <?php foreach (array_slice($nearby, 0, 14) as $n): ?>
            <li><?= dot($n['grp_code'] ?? $n['grp']) ?><a class="plain" href="spot.php?id=<?= (int)$n['id'] ?>"><?= h(sn($n)) ?></a>
              <span class="muted small"><?= (int)$n['meters'] ?>m</span></li>
          <?php endforeach; ?>
        </ul>
        <p class="small"><a href="index.php?near=<?= (int)$s['id'] ?>">周辺を地図で見る</a></p>
        <?php endif; ?>
      </section>

      <?php if ($lineName && (int)$s['line_count'] > 1): ?>
      <section class="block">
        <h2><?= h($lineName) ?></h2>
        <p class="small">この<?= h($s['category_name']) ?>には <?= (int)$s['line_count'] ?> か所の地点があります。
          <a href="index.php?<?= h(http_build_query(['q' => $lineName, 'cat' => $s['category']])) ?>">一覧</a></p>
      </section>
      <?php endif; ?>

      <?php if (!empty($s['flows'])): ?>
      <section class="block">
        <h2>この地点を含む流れ</h2>
        <ul class="compact"><?php foreach ($s['flows'] as $f): ?><li class="small"><?= h($f['label']) ?>（<?= h(MODE_LABEL[$f['mode']] ?? '') ?>）</li><?php endforeach; ?></ul>
        <p class="small"><a href="flows.php?f=saved">保存した流れ</a></p>
      </section>
      <?php endif; ?>

      <?php if (!empty($s['risks'])): ?>
      <section class="block">
        <h2>変化リスク</h2>
        <?php foreach ($s['risks'] as $r): ?>
          <p class="small"><span class="chip warn"><?= h(RISK_LABEL[$r['type']] ?? $r['type']) ?><?= $r['verified'] ? '' : '（要確認）' ?></span>
            <?php if (preg_match('#^https?://#', (string)$r['url'])): ?><a href="<?= h($r['url']) ?>" target="_blank" rel="noopener">出典</a><?php endif; ?></p>
        <?php endforeach; ?>
      </section>
      <?php endif; ?>

      <section class="block">
        <h2>出典</h2>
        <ul class="compact small">
          <?php foreach ($s['osm'] as $f): $u = $osmUrl($f); ?>
            <li>OpenStreetMap <?php if ($u): ?><a href="<?= h($u) ?>" target="_blank" rel="noopener"><?= h($f['kind'] === 'element' ? $f['osm_type'] . $f['osm_id'] : '線のデータ') ?></a><?php endif; ?>
              <?= $f['role'] === 'secondary' ? '<span class="muted">（同じ場所の別データ）</span>' : '' ?></li>
          <?php endforeach; ?>
          <?php if (($s['origin'] ?? '') === 'manual'): ?>
            <li>手入力（<?= h(substr((string)$s['created_at'], 0, 10)) ?><?= current_user() && !empty($s['created_by']) ? '・' . h($s['created_by']) : '' ?>）</li>
          <?php endif; ?>
          <?php foreach ($s['sources'] ?? [] as $src): if ($src['kind'] === 'review') continue; ?>
            <li><?= h($src['title'] ?: (SOURCE_KIND_LABEL[$src['kind']] ?? $src['kind'])) ?><?php if (!empty($src['note'])): ?><span class="muted">：<?= h($src['note']) ?></span><?php endif; ?><?php if (preg_match('#^https?://#', (string)$src['url'])): ?> <a href="<?= h($src['url']) ?>" target="_blank" rel="noopener">↗</a><?php endif; ?></li>
          <?php endforeach; ?>
          <?php if ($s['address']): ?><li>住所：国土地理院 逆ジオコーダー</li><?php endif; ?>
          <?php if (($s['terrain_status'] ?? null) === 'ok'): ?><li>地形：<a href="https://maps.gsi.go.jp/development/ichiran.html" target="_blank" rel="noopener">国土地理院 標高タイル</a></li><?php endif; ?>
        </ul>
        <p class="small muted">更新 <?= h(substr((string)$s['updated_at'], 0, 10)) ?></p>
      </section>

      <section class="block">
        <details class="reportbox"<?= $error && ($_POST['action'] ?? '') === 'report' ? ' open' : '' ?>>
          <summary>この情報は違う</summary>
          <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="report">
            <p class="small muted">位置・名前・説明・写真などの誤りをお知らせください。お名前や連絡先は不要です（お返事はできません）。</p>
            <p><select name="kind" required><option value="">何が違いますか</option>
              <?php foreach (REPORT_KIND_LABEL as $k => $v): ?><option value="<?= h($k) ?>" <?= ($_POST['kind'] ?? '') === $k ? 'selected' : '' ?>><?= h($v) ?></option><?php endforeach; ?></select></p>
            <p><textarea name="note" maxlength="1000" required placeholder="どこがどう違うか（例：入口は反対側です）"><?= h((string)($_POST['note'] ?? '')) ?></textarea></p>
            <p class="hp" aria-hidden="true"><label>入力しないでください<input name="website" tabindex="-1" autocomplete="off"></label></p>
            <p><button class="secondary small-btn">送る</button></p>
          </form>
        </details>
      </section>

      <?php if (current_user()): ?>
      <section class="block admin">
        <h2>管理</h2>
        <p class="small">状態：<?= h(STATUS_LABEL[$s['status']] ?? $s['status']) ?>／<?= h(DATA_STATUS_LABEL[$s['data_status']] ?? '') ?><?= $s['locked'] ? '／位置固定' : '' ?>
          <?php if ($s['review_reason']): ?><br><span class="error">要確認の理由：<?= h($s['review_reason']) ?></span><?php endif; ?></p>
        <form method="post" class="admin-actions"><?= csrf_field() ?>
          <input name="note" placeholder="メモ（任意）">
          <?php if ($s['data_status'] === 'needs_review'): ?><button name="action" value="resolve" class="secondary small-btn">要確認を解消</button><?php endif; ?>
          <?php if ($s['data_status'] !== 'archived'): ?><button name="action" value="archive" class="secondary small-btn">対象外にする</button>
          <?php else: ?><button name="action" value="restore" class="secondary small-btn">掲載に戻す</button><?php endif; ?>
          <button name="action" value="<?= $s['locked'] ? 'unlock' : 'lock' ?>" class="secondary small-btn"><?= $s['locked'] ? '固定を外す' : '位置・名前を固定' ?></button>
        </form>
        <p class="small"><a href="edit.php?id=<?= (int)$s['id'] ?>">位置・名前・種別を直す</a>
          ・<a href="spots.php?<?= h(http_build_query(['q' => $s['name'], 'queue' => 'all'])) ?>">確認画面で編集</a></p>
        <?php if (!empty($s['history'])): ?>
          <details class="history"><summary class="small">変更履歴（<?= count($s['history']) ?>）</summary>
            <ol class="compact small">
              <?php foreach ($s['history'] as $hst): ?>
                <li><?= h(substr((string)$hst['at'], 0, 16)) ?> <?= h(HISTORY_LABEL[$hst['event']] ?? $hst['event']) ?>
                  <span class="muted"><?= h($hst['actor'] === 'pipeline' ? '自動' : $hst['actor']) ?></span>
                  <?php $d = $hst['detail'] ?? []; if (!empty($d['reason'])): ?><span class="muted">：<?= h($d['reason']) ?></span><?php endif; ?>
                  <?php if (!empty($d['m'])): ?><span class="muted">（<?= (int)$d['m'] ?>m）</span><?php endif; ?>
                  <?php if (!empty($d['to']) && is_string($d['to'])): ?><span class="muted">→ <?= h($d['to']) ?></span><?php endif; ?>
                  <?php if (!empty($d['note']) && is_string($d['note'])): ?><span class="muted">「<?= h($d['note']) ?>」</span><?php endif; ?></li>
              <?php endforeach; ?>
            </ol></details>
        <?php endif; ?>
      </section>
      <?php endif; ?>
    </aside>
  </div>
</article>
<script src="assets/sun.js"></script>
<script src="assets/lightbox.js"></script>
<?php leaflet_script(false); page_footer();
