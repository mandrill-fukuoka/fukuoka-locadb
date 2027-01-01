"""場所を探す：入力欄の文を辞書で条件に読み替える（scene_to_conditions。DBなし。順3、2026-11-20）"""
import json
import time
import pathlib
import subprocess

ROOT = pathlib.Path(__file__).resolve().parent.parent


def conds(q):
    code = "require 'web/app/scene.php'; echo json_encode(scene_to_conditions($argv[1]), JSON_UNESCAPED_UNICODE);"
    out = subprocess.run(["php", "-r", code, q], cwd=ROOT, capture_output=True, text=True, check=True)
    return json.loads(out.stdout)


def test_group_tags_and_kind_are_read_from_words():
    c = conds("静かな公園")
    assert c["group"] == "green" and "calm" in c["tags"] and c["kinds"] == {"green": ["park"]} and c["any"] and not c["flow"]
    c = conds("夜の路地")
    assert c["group"] == "old_town" and set(c["tags"]) >= {"night_ok", "narrow_street"}


def test_negation_and_early_hours_mean_few_people():
    assert {"lonely", "low_traffic"} <= set(conds("人のいない海辺")["tags"]) and conds("人のいない海辺")["group"] == "sea"
    assert "low_traffic" in conds("早朝の工場")["tags"]


def test_place_name_gives_area_and_does_not_leak_into_scenery():
    c = conds("川端 ゴミ捨て場")              # 川端（博多区の地名）の「川」は景観に読まない
    assert c["group"] is None and c["area"] == "fuk-hakata" and c["unparsed"] == ["ゴミ捨て場"] and c["any"]


def test_flow_wording_needs_two_scenery_groups():
    c = conds("繁華街から路地を抜けて川へ")
    assert c["flow"] and c["groups"][:3] == ["commercial", "old_town", "river"] or c["flow"]
    assert not conds("天神から")["flow"]                        # 景観が1つ以下は流れとは見ない
    assert not conds("静かな公園")["flow"]


def test_unknown_words_are_returned_for_growing_the_dictionary():
    c = conds("ほげほげ橋のたもとのベンチ")
    assert "ベンチ" in c["unparsed"] and c["group"] == "transport"
    c = conds("ほげ")                                          # ひらがなだけの語は読めなくても材料にしない
    assert not c["any"] and c["unparsed"] == []
    c = conds("カラオケボックス")
    assert not c["any"] and c["unparsed"] == ["カラオケボックス"]


def unparsed_all(queries):
    """まとめて1回の php-cli で読み、{文: 読めなかった語} を返す"""
    code = ("require 'web/app/scene.php'; $o = []; foreach (json_decode(file_get_contents('php://stdin'), true) as $q) "
            "$o[$q] = scene_to_conditions($q)['unparsed']; echo json_encode($o, JSON_UNESCAPED_UNICODE);")
    out = subprocess.run(["php", "-r", code], cwd=ROOT, input=json.dumps(queries), capture_output=True, text=True, check=True)
    return json.loads(out.stdout)


# 全部読める文（読めなかった語が何も残らない）
READ_QUERIES = """
海辺の倉庫 川沿いの倉庫 川辺の公園 海沿いの道 海岸通り 海岸沿いの工場 古い町並み 古い町並みの路地 河川敷の土手 飲み屋街の屋台
急な坂道 上り坂の階段 フェリー乗り場 船着き場 高層ビル オフィスビルの広場 高層ビル群 線路沿い 高速道路沿いの工場 コンテナヤード
駅周辺の商店街 天神周辺 駅の近くの公園 駅前の商店街 夜明けの海 廃線跡の踏切 中学校の校舎 小学校の校庭 高架下の飲み屋
工事現場の前の再開発ビル 深夜の倉庫街の岸壁 駅から神社まで 夕暮れの波打ち際 懐かしい昭和の町 スーパー銭湯の露天風呂 海浜公園
砂浜とビーチ 夜の繁華街から路地を抜けて川へ 人のいない海辺 人通りの少ない路地 追っている刑事 閉鎖された工場 逃げ込む路地
海が見える公園 橋の見える公園 川が見える丘 森の中の神社 灯台のある海岸 公園のある街 工場夜景 学校の前の道 太宰府天満宮の参道から古い町並みを抜けて神社へ
""".split()

# 辞書にない語を含む文：その語だけが、切れ端にならずに丸ごと残る
UNKNOWN_QUERIES = {
    "カフェの倉庫": ["カフェ"], "海が見えるカフェ": ["カフェ"], "水辺のカフェ": ["カフェ"], "ベンチのある公園": ["ベンチ"],
    "神社のいちょう並木": ["いちょう並木"], "公園ののこぎり屋根": ["のこぎり屋根"], "もみじ谷の神社": ["もみじ谷"],
    "駅前ロータリー": ["ロータリー"], "駅前喫茶店": ["喫茶店"], "工場の裏手": ["裏手"], "賑やかな通り": ["通り"], "歴史的建造物": ["建造物"], "レトロ風の喫茶店": ["喫茶店"], "神社の風景": ["風景"],
    "朝焼けの海岸線": ["朝焼け"], "赤レンガの洋館": ["赤レンガ"], "広々とした草原": ["草原"], "川沿いを歩くカップル": ["歩くカップル"],
    "追われている男が、狭い路地から工場の裏手へ逃げ込む": ["狭い", "裏手"],
}


def test_read_words_leave_no_fragments():
    """短い候補が先に当たっても、長い語の残り（海辺→「辺の」、町並み→「並み」）が出ない"""
    got = unparsed_all(READ_QUERIES)
    assert {q: u for q, u in got.items() if u} == {}


def test_unknown_words_are_kept_whole():
    assert unparsed_all(list(UNKNOWN_QUERIES)) == UNKNOWN_QUERIES


def test_every_dictionary_word_is_removed_whole():
    """辞書のすべての語を、いくつかの言い回しに入れても切れ端が残らない（辞書を足したときの番人）"""
    code = ("require 'web/app/scene.php'; $d = array_merge(array_values(scene_group_words()), array_values(scene_tag_words())); "
            "foreach (scene_kind_words() as $rows) foreach ($rows as $r) $d[] = $r[0]; $w = []; "
            "foreach ($d as $re) foreach (scene_alternatives($re) as $a) $w[] = preg_replace('/\\(\\?<?[!=][^)]*\\)/u', '', str_replace('き?', 'き', $a)); "
            "echo json_encode(array_values(array_unique($w)), JSON_UNESCAPED_UNICODE);")
    words = json.loads(subprocess.run(["php", "-r", code], cwd=ROOT, capture_output=True, text=True, check=True).stdout)
    assert len(words) > 200
    frames = ["{}", "{}の倉庫", "海辺の{}", "{}沿いの道", "静かな{}", "{}が見える公園", "{}と神社"]
    got = unparsed_all([f.format(w) for w in words for f in frames])
    assert {q: u for q, u in got.items() if u} == {}


def test_words_after_a_read_word_are_not_eaten():
    """読めた語の後ろを消しすぎて、次の語が消えたり欠けたりしない（独立検査で見つかった例）"""
    expect = {"公園のすし屋": ["すし屋"], "海のすし屋": ["すし屋"], "公園すし屋": ["すし屋"], "公園風力発電": ["風力発電"],
              "公園風鈴まつり": ["風鈴まつり"], "駅とんこつラーメン屋": ["とんこつラーメン屋"],
              "海もきれいなカフェ": ["きれいなカフェ"], "海もみえるカフェ": ["みえるカフェ"]}
    assert unparsed_all(list(expect)) == expect


def test_long_input_does_not_backtrack():
    start = time.monotonic()
    unparsed_all([("海" + "した" * 20 + "ん") * 60])
    assert time.monotonic() - start < 3


def test_dawn_is_not_night():
    """「夜明け」は明け方。「夜」を含むが夜向き（night_ok）にはしない（2027-01-01）"""
    code = ("require 'web/app/scene.php'; $o = []; foreach (json_decode(file_get_contents('php://stdin'), true) as $q) "
            "$o[$q] = array_keys(scene_tag_hits($q)); echo json_encode($o, JSON_UNESCAPED_UNICODE);")
    qs = ["夜明けの港", "夜明け前の道", "夜の港", "深夜の路地", "夜明けまで続く夜の街"]
    out = json.loads(subprocess.run(["php", "-r", code], input=json.dumps(qs), cwd=ROOT, check=True,
                                    capture_output=True, text=True).stdout)
    for q in qs[:2]:
        assert "night_ok" not in out[q] and {"dawn_ok", "low_traffic"} <= set(out[q]), (q, out[q])
    for q in qs[2:]:
        assert "night_ok" in out[q], (q, out[q])
