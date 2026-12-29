"""型で組んだ説明文（追補2）：web/app/lib.php の auto_summary を php-cli で検査する（DBなし）"""
import itertools
import json
import pathlib
import shutil
import subprocess
import tempfile

from locadb import verify

ROOT = pathlib.Path(__file__).resolve().parent.parent

SCRIPT = r"""<?php
$_SERVER['SCRIPT_NAME'] = '/x/spot.php'; $_SERVER['REQUEST_METHOD'] = 'GET';
require __DIR__ . '/lib.php';
$cases = json_decode(file_get_contents('php://stdin'), true);
echo json_encode(array_map(fn($c) => auto_summary($c[0], $c[1]), $cases), JSON_UNESCAPED_UNICODE);
"""


def run(cases):
    d = pathlib.Path(tempfile.mkdtemp())
    try:
        for f in ("lib.php", "scene.php"):
            shutil.copy(ROOT / "web/app" / f, d / f)
        (d / "config.php").write_text("<?php return [];")
        (d / "t.php").write_text(SCRIPT)
        r = subprocess.run(["php", str(d / "t.php")], input=json.dumps(cases), capture_output=True, text=True, check=True)
        return json.loads(r.stdout)
    finally:
        shutil.rmtree(d)


FULL = {"category_name": "坂道・階段坂", "slope_kind": "steps", "slope_bearing": 270,
        "spatial": {"status": "ok", "open": "開けている", "built": "少ない", "road": "狭い道",
                    "water": "すぐそば", "water_kind": "coast"},
        "logistics": {"parking_m": 80, "toilet_m": 900, "noise": ["線路が近い"]},
        "address": "福岡市西区今津1", "elevation_m": 12.3}


def test_full_material():
    text = run([[FULL, [{"item": "創設・開設年", "value": "1990年"}]]])[0]
    assert text == ("種類は「坂道・階段坂」です。周りは開けています。周りの建物は少なめです。海がすぐそばにあります。"
                    "西の方角へ上る階段です。同録では音の確認が必要です（線路が近い）。直線で300m以内に駐車場があります。"
                    "創設・開設年は1990年です。")
    assert "今津" not in text and "12" not in text          # 住所・標高は繰り返さない


def test_no_material_means_no_text():
    out = run([[{"category_name": "公園"}, []],
               [{"category_name": "公園", "spatial": {"status": "low"}, "logistics": {"toilet_m": 900, "noise": []}}, []],
               [{"category_name": "公園", "spatial": {"status": "ok", "open": "ふつう", "built": "中くらい", "water": "なし"}}, []]])
    assert out == ["", "", ""]


def test_templates_never_use_words_the_checker_rejects():
    cases = []
    for open_, built, road, water, kind, slope in itertools.product(
            ["開けている", "ふつう", "囲まれている"], ["少ない", "中くらい", "多い"], ["狭い道", "広い道", None],
            ["すぐそば", "近い", "なし"], ["river", "coast", "pond", "beach"], [None, "road", "steps"]):
        cases.append([{"category_name": "公園", "slope_kind": slope, "slope_bearing": 45,
                       "spatial": {"status": "ok", "open": open_, "built": built, "road": road, "water": water, "water_kind": kind},
                       "logistics": {"parking_m": 10, "toilet_m": 10,
                                     "noise": ["線路がやや近い", "幹線道路が近い", "空港の滑走路が近い"]}}, []])
    for text in run(cases):
        for rule in (verify.UNSUPPORTED, verify.FORBIDDEN, verify.NEEDS_SOURCE):
            assert not rule.search(text), text


def test_facts_keep_multibyte_endings_and_qualifiers():
    f = lambda *rows: [{"category_name": "公園"}, list(rows)]
    out = run([f({"item": "管理者・所有者", "value": "福岡市"}),                     # 末尾の「市」が壊れない
               f({"item": "管理者・所有者", "value": "福岡市。"}),
               f({"item": "規模", "value": "100.4m", "note": "標高"}),                # 注記のある事実は文にしない
               f({"item": "規模", "value": "27.39ヘクタール"}, {"item": "規模", "value": "17.0ヘクタール"})])
    assert out[0] == out[1] == "種類は「公園」です。管理者・所有者は福岡市です。"
    assert out[2:] == ["", ""]


def test_three_hundred_metres_is_not_overstated():
    # logistics_view は10m単位に丸めるので、300 は実際には 304m のことがある
    out = run([[{"category_name": "公園", "logistics": {"toilet_m": 300}}, []],
               [{"category_name": "公園", "logistics": {"toilet_m": 290}}, []]])
    assert out == ["", "種類は「公園」です。直線で300m以内にトイレがあります。"]
