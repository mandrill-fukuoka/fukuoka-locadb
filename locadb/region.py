"""対象の範囲（福岡市7区＋福岡都市圏16市町。2026-12-15 都市圏への拡張）

- 福岡市の7区（stage 1）は OSM の区の行政界（osm_source.AREAS の relation）。
- 都市圏の16市町（stage 2）は、国土数値情報 行政区域データ N03（2024年1月1日。出典：国土交通省 国土数値情報）を
  約10mに簡略化した data/region/metro_areas.geojson（宗像市の沖ノ島＝北緯34度より北は除く）。OSM の市町の relation 番号に頼らない。
- 取り込みの「箱」（BBOX）はここだけに書く。各取り込みはここから読む。
"""
import json
from functools import lru_cache
from pathlib import Path

GEOJSON = Path(__file__).resolve().parent.parent / "data" / "region" / "metro_areas.geojson"

# 都市圏の16市町：code → (名前, 全国地方公共団体コード5桁, 郡)
METRO = {
    "chikushino": ("筑紫野市", "40217", None), "kasuga": ("春日市", "40218", None), "onojo": ("大野城市", "40219", None),
    "munakata": ("宗像市", "40220", None), "dazaifu": ("太宰府市", "40221", None), "koga": ("古賀市", "40223", None),
    "fukutsu": ("福津市", "40224", None), "itoshima": ("糸島市", "40230", None), "nakagawa": ("那珂川市", "40231", None),
    "umi": ("宇美町", "40341", "糟屋郡"), "sasaguri": ("篠栗町", "40342", "糟屋郡"), "shime": ("志免町", "40343", "糟屋郡"),
    "sue": ("須恵町", "40344", "糟屋郡"), "shingu": ("新宮町", "40345", "糟屋郡"), "hisayama": ("久山町", "40348", "糟屋郡"),
    "kasuya": ("粕屋町", "40349", "糟屋郡"),
}

# 箱：lon_min, lat_min, lon_max, lat_max（福岡市7区・小呂島・玄界島と、都市圏16市町。宗像市の大島・地島まで）
BBOX = (129.97, 33.38, 130.66, 33.93)
# OSM の切り出し（少し広めに取り、境界付近の線を切らない）
CLIP_BBOX = (129.95, 33.37, 130.68, 33.94)


# 地点・流れのコードの頭（福岡市の区は今までどおり FUK-<区の頭3字>。市町は MET-<3字>。頭3字が重なる市町があるので表で持つ）
#  SQL の area_code_prefix（sql/api/30_manual.sql）と同じ表
METRO_PREFIX = {"chikushino": "CKS", "kasuga": "KSG", "onojo": "ONJ", "munakata": "MNK", "dazaifu": "DZF", "koga": "KOG",
                "fukutsu": "FKT", "itoshima": "ITO", "nakagawa": "NKG", "umi": "UMI", "sasaguri": "SSG", "shime": "SHM",
                "sue": "SUE", "shingu": "SNG", "hisayama": "HSY", "kasuya": "KSY"}


def code_prefix(area_code: str) -> str:
    if area_code in METRO_PREFIX:
        return "MET-" + METRO_PREFIX[area_code]
    return "FUK-" + area_code.split("-")[1][:3].upper()


def stage_of(code: str) -> int:
    return 2 if code in METRO else 1


@lru_cache(maxsize=1)
def metro_geoms() -> dict:
    """{code: shapely の面（経緯度）}"""
    from shapely.geometry import shape
    d = json.loads(GEOJSON.read_text(encoding="utf-8"))
    out = {f["properties"]["code"]: shape(f["geometry"]) for f in d["features"]}
    missing = set(METRO) - set(out)
    if missing:
        raise RuntimeError(f"都市圏の境界が {GEOJSON.name} にありません: {sorted(missing)}")
    return out


def in_bbox(lon: float, lat: float, bbox=BBOX) -> bool:
    x0, y0, x1, y1 = bbox
    return x0 <= lon <= x1 and y0 <= lat <= y1


# 住所の先頭（国土地理院の逆ジオコーダーの市区町村コード → 表示名）
MUNI_NAMES = {cd: (gun or "") + name for name, cd, gun in METRO.values()}
