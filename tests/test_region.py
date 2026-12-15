"""都市圏への拡張（2026-12-15）：範囲・市町の境界・画面のエリア表示（DBなし）"""
import json
import pathlib
import re
import shutil
import subprocess
import tempfile

from locadb import osm_source, region, verify

ROOT = pathlib.Path(__file__).resolve().parent.parent


def test_metro_boundaries_cover_their_town_halls():
    g = region.metro_geoms()
    assert set(g) == set(region.METRO) and len(g) == 16
    from shapely.geometry import Point
    halls = {"itoshima": (130.1955, 33.5574), "dazaifu": (130.5235, 33.5126), "munakata": (130.5404, 33.8054),
             "umi": (130.5113, 33.5675), "kasuga": (130.4700, 33.5326), "shingu": (130.4467, 33.7155)}
    for code, (lon, lat) in halls.items():
        assert g[code].covers(Point(lon, lat)), code
        assert region.in_bbox(lon, lat)
    for code, geom in g.items():
        x0, y0, x1, y1 = geom.bounds
        assert region.in_bbox(x0, y0) and region.in_bbox(x1, y1), code       # 箱に収まる（沖ノ島は除いてある）
        assert y1 < 34.0


def test_areas_list_wards_first_then_metro():
    codes = list(osm_source.AREAS)
    assert codes[:7] == ["fuk-chuo", "fuk-hakata", "fuk-higashi", "fuk-sawara", "fuk-nishi", "fuk-minami", "fuk-jonan"]
    assert set(codes[7:]) == set(region.METRO)
    assert all(osm_source.AREAS[c][1] is None for c in region.METRO)
    assert region.stage_of("itoshima") == 2 and region.stage_of("fuk-chuo") == 1
    x0, y0, x1, y1 = region.BBOX
    cx0, cy0, cx1, cy1 = osm_source.CLIP_BBOX
    assert cx0 <= x0 and cy0 <= y0 and cx1 >= x1 and cy1 >= y1


def test_address_area_names():
    assert verify.ward_of_address("糟屋郡宇美町宇美1丁目") == "宇美町"
    assert verify.ward_of_address("糸島市志摩芥屋") == "糸島市"
    assert verify.ward_of_address("福岡市博多区中洲") == "博多区"
    assert region.MUNI_NAMES["40349"] == "糟屋郡粕屋町" and region.MUNI_NAMES["40230"] == "糸島市"


SCRIPT = r"""<?php
$_SERVER['SCRIPT_NAME'] = '/x/index.php'; $_SERVER['REQUEST_METHOD'] = 'GET';
require __DIR__ . '/lib.php';
echo json_encode([
  'metro' => METRO_LABEL, 'full_umi' => area_full_name('umi'), 'full_chuo' => area_full_name('fuk-chuo'), 'full_x' => area_full_name('x'),
  'police_umi' => police_hint('umi'), 'police_onojo' => police_hint('onojo'), 'police_chuo' => police_hint('fuk-chuo'),
  'opts' => area_options('itoshima'), 'gsi' => GSI_MUNI,
  'route' => route_area_label(['area_code' => 'itoshima'], [['address' => '糸島市志摩'], ['address' => '福岡市西区今宿'], ['address' => '糟屋郡新宮町']]),
], JSON_UNESCAPED_UNICODE);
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


def test_web_area_labels_match_region():
    o = php()
    assert o["metro"] == {c: n for c, (n, _cd, _g) in region.METRO.items()}
    assert o["full_umi"] == "糟屋郡宇美町" and o["full_chuo"] == "福岡市中央区" and o["full_x"] == ""
    assert "粕屋警察署" in o["police_umi"] and "宇美町" in o["police_umi"] and "春日警察署" in o["police_onojo"]
    assert "中央警察署" in o["police_chuo"] and "博多臨港" in o["police_chuo"]
    assert '<optgroup label="福岡都市圏">' in o["opts"] and re.search(r'value="itoshima" selected', o["opts"])
    for name, cd, gun in region.METRO.values():
        assert o["gsi"][cd] == (gun or "") + name
    assert o["route"] == "糸島市・西区・新宮町"


def test_code_prefix_unique_and_matches_sql():
    pre = {c: region.code_prefix(c) for c in osm_source.AREAS}
    assert pre["fuk-chuo"] == "FUK-CHU" and pre["fuk-jonan"] == "FUK-JON" and pre["itoshima"] == "MET-ITO"
    assert len(set(pre.values())) == len(pre)                         # 重ならない（kasuga/kasuya、shime/shingu）
    sql = (ROOT / "sql/api/30_manual.sql").read_text()
    for c, p in region.METRO_PREFIX.items():
        assert f'"{c}":"{p}"' in sql


def test_unnamed_coastline_becomes_coast_line():
    from locadb.categories import categories_of
    assert "coast" in categories_of({"natural": "coastline"}, "w", False)
    assert "coast" in categories_of({"natural": "coastline", "name": "博多湾"}, "w", False)
