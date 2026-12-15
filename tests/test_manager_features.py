"""撮影の相談先の続き：国土数値情報の公園・川・漁港の読み取り（DBなし）、地点ごとの近くの管理者（DB。ci）、文面（php-cli）"""
import json
import pathlib
import shutil
import subprocess
import tempfile

from locadb import manager_features as mf

ROOT = pathlib.Path(__file__).resolve().parent.parent


def test_park_rows_pick_manager_and_skip_outside():
    recs = [((130.40, 33.58), ["福岡県", "福岡市", "舞鶴公園", "4", "福岡県", "福岡市", 1950, 300000, 1, ""]),
            ((130.37, 33.59), ["福岡県", "", "県営大濠公園", "4", "福岡県", "福岡市", 1956, 398442, 1, ""]),
            ((130.35, 33.66), ["九州地方整備局", "", "海の中道海浜公園", "8", "福岡県", "福岡市", 1981, 2647000, 0, ""]),
            ((131.00, 33.20), ["福岡県", "", "県営筑後広域公園", "6", "福岡県", "みやま市", 2005, 333000, 2, ""])]
    rows = {r["name"]: r for r in mf.park_rows(recs)}
    assert set(rows) == {"舞鶴公園", "県営大濠公園", "海の中道海浜公園"}
    assert rows["舞鶴公園"]["manager"] == "福岡市" and rows["県営大濠公園"]["manager"] == "福岡県"
    assert rows["海の中道海浜公園"]["manager"] == "国（九州地方整備局）" and rows["舞鶴公園"]["area_m2"] == 300000


def test_river_rows_manager_by_section_and_skip_unnamed():
    line = [(130.40, 33.58), (130.41, 33.59)]
    recs = [(line, ["400017", "4000170000", "3", "那珂川"]), (line, ["400017", "4000170001", "4", "那珂川"]),
            (line, ["890920", "8909200000", "0", "名称不明"]), ([(131.0, 33.0), (131.1, 33.1)], ["1", "2", "3", "遠い川"])]
    rows = mf.river_rows(recs)
    assert [(r["name"], r["manager"], r["section"]) for r in rows] == [("那珂川", "福岡県", "3"), ("那珂川", "市町村", "4")]
    assert rows[0]["wkt"].startswith("LINESTRING(130.4 33.58,")


def test_port_rows():
    recs = [((130.2352, 33.683), ["4320140", "玄界", "40135", "2", "2", "福岡市", "1951-10-17", "福岡市", "1879", "978"])]
    assert mf.port_rows(recs) == [{"kind": "fishing_port", "name": "玄界", "manager": "福岡市", "section": "2", "coop": "福岡市",
                                    "wkt": "POINT(130.2352 33.683)"}]


# ---- DB（ci）
from test_routes import add, at  # noqa: E402


def feature(db, kind, name, manager, wkt, section=None, system_code=None, coop=None, area=None):
    db.execute("insert into manager_features (kind, name, manager, section, system_code, coop, area_m2, geom, source) "
               "values (%s,%s,%s,%s,%s,%s,%s, ST_GeogFromText('SRID=4326;' || %s), 'test')",
               (kind, name, manager, section, system_code, coop, area, wkt))
    db.commit()


def pt(dx, dy):
    lon, lat = at(dx, dy)
    return f"POINT({lon} {lat})"


def test_contacts_for_spot_picks_nearby_features(db):
    river_spot = add(db, "川べり", "river", 0, 0)
    park_spot = add(db, "大きな公園の奥", "park", 3000, 0)
    beach = add(db, "浜", "beach", 6000, 0)
    nothing = add(db, "山の中", "hill", 20000, 20000)
    (a0, b0), (a1, b1) = at(-500, 60), at(500, 60)
    feature(db, "river", "那珂川", "福岡県", f"LINESTRING({a0} {b0},{a1} {b1})", section="3", system_code="400017")
    feature(db, "park", "大濠公園", "福岡県", pt(3300, 0), area=400000)            # 中心から300m（半径約357m×1.5 以内）
    feature(db, "park", "小さな公園", "福岡市", pt(3000, 140), area=1000)          # 140m（150m 以内）。半径に対する近さでは大きな公園が勝つ
    feature(db, "fishing_port", "玄界", "福岡市", pt(7000, 0), coop="福岡市")
    c = lambda s: db.execute("select contacts_for_spot(%s) j", [s]).fetchone()["j"]  # noqa: E731
    r = c(river_spot)
    assert r["river"]["name"] == "那珂川" and r["river"]["section"] == "3" and 55 <= r["river"]["dist_m"] <= 65
    p = c(park_spot)["park"]
    assert p["name"] == "大濠公園" and p["manager"] == "福岡県"                     # 300/536 < 140/150
    assert c(beach)["fishing_port"]["name"] == "玄界" and "river" not in c(beach)
    assert c(nothing) == {}
    st = db.execute("select contacts_stats() s").fetchone()["s"]
    assert st["river_spots_with_river"] == 1 and st["park_spots_with_park"] == 1 and st["park_spots"] == 2
    assert st["sea_spots_with_port"] == 1 and st["features"]["park:福岡県"] == 1


# ---- 文面（php-cli）
SCRIPT = r"""<?php
$_SERVER['SCRIPT_NAME'] = '/x/index.php'; $_SERVER['REQUEST_METHOD'] = 'GET';
require __DIR__ . '/lib.php';
$c = ['park' => ['name' => '舞鶴公園', 'manager' => '福岡市'], 'river' => ['name' => '瑞梅寺川', 'section' => '3', 'system_code' => '400010'],
      'fishing_port' => ['name' => '玄界', 'manager' => '福岡市', 'coop' => '福岡市']];
echo json_encode([
  'park' => contact_hints('park', $c, 'fuk-chuo'),
  'pref_park' => park_hint(['name' => '県営大濠公園', 'manager' => '福岡県'], 'fuk-chuo'),
  'river' => contact_hints('river', $c, 'fuk-nishi'),
  'naka' => river_hint(['name' => '那珂川', 'section' => '3', 'system_code' => '400017'], 'fuk-hakata'),
  'daily' => river_hint(['name' => '七隈川', 'section' => '3'], 'fuk-jonan'),
  'small' => river_hint(['name' => '一本松川', 'section' => '4'], 'fuk-sawara'),
  'port' => contact_hints('sea', $c, 'fuk-nishi'),
  'none' => contact_hints('park', [], 'fuk-chuo'), 'road' => contact_hints('road', $c, 'fuk-chuo'),
  'wards' => array_keys(WARD_MAINT), 'labels' => array_keys(WARD_LABEL),
  'metro_park' => park_hint(['name' => '白糸の滝ふれあいの里', 'manager' => '糸島市'], 'itoshima'),
  'metro_small' => river_hint(['name' => '小さな川', 'section' => '4'], 'umi'),
  'metro_river' => river_hint(['name' => '雷山川', 'section' => '3', 'system_code' => '400009'], 'itoshima')], JSON_UNESCAPED_UNICODE);
"""


def php():
    d = pathlib.Path(tempfile.mkdtemp())
    try:
        for f in ("lib.php", "scene.php"):
            shutil.copy(ROOT / "web/app" / f, d / f)
        (d / "config.php").write_text("<?php return ['base_url' => 'https://example.test/locadb/'];")
        (d / "t.php").write_text(SCRIPT)
        r = subprocess.run(["php", str(d / "t.php")], capture_output=True, text=True, check=True)
        return json.loads(r.stdout)
    finally:
        shutil.rmtree(d)


def test_hints_text():
    o = php()
    assert "舞鶴公園" in o["park"] and "中央区役所 管理調整課" in o["park"] and "目安" in o["park"]
    assert "県営公園" in o["pref_park"] and "指定管理者" in o["pref_park"]
    assert "前原支所" in o["river"] and "二級河川" in o["river"]
    assert "福岡県土整備事務所" in o["naka"] and "番托井堰" in o["naka"] and "前原" not in o["naka"]
    assert "城南区役所 維持管理課" in o["daily"] and "日常の管理は福岡市" in o["daily"]
    assert "管理者は福岡市" in o["small"] and "早良区役所 維持管理課" in o["small"]
    assert "玄界漁港" in o["port"] and "福岡市漁協" in o["port"]
    assert o["none"] == "" and o["road"] == ""
    assert sorted(o["wards"]) == sorted(o["labels"])
    assert "糸島市の公園" in o["metro_park"] and "担当課" in o["metro_park"]
    assert "管理者は宇美町" in o["metro_small"] and "宇美町役場の担当課" in o["metro_small"]
    assert "県土整備事務所" in o["metro_river"] and "前原" not in o["metro_river"]
