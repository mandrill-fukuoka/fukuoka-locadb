"""撮影の相談先の続き：国土数値情報の都市公園・河川・漁港から、公園・川・漁港の管理者を取り込む（DB変更295。AIなし・費用ゼロ）

  python -m locadb.manager_features --dry-run [--out DIR]   取り込んだ場合の件数を出す（本番DBには書かない：試しに入れて取り消す）
  python -m locadb.manager_features --apply   [--out DIR]   manager_features を作り直す（件数の安全装置つき）

- データ：国土交通省 国土数値情報（CC BY 4.0 互換の利用条件。出典：国土交通省 国土数値情報）
    都市公園 P13（2011年。点・管理者）／河川 W05（2007年。線・区間種別：1 一級直轄・2 一級指定・3 二級・4 指定区間外）／漁港 C09（2006年。点・管理者・関係漁協）
  どれも古い版しかないので、画面では「目安」として出す。新しい版が出たら URLS を差し替える。
- 福岡市の周り（BBOX）だけを使う。名前のない流路（名称不明）は入れない。
- 年に1回も変わらないので、月次の取り込みには入れていない（手動の manager-import ワークフロー）。
"""
import argparse
import io
import json
import zipfile
from pathlib import Path

from .db import connect, job

BBOX = (130.15, 33.43, 130.52, 33.75)           # lon_min, lat_min, lon_max, lat_max（福岡市7区と島を含む箱）
BASE = "https://nlftp.mlit.go.jp/ksj/gml/data/"
URLS = {"park": BASE + "P13/P13-11/P13-11_40_GML.zip",
        "river": BASE + "W05/W05-07/W05-07_40_GML.zip",
        "fishing_port": BASE + "C09/C09-06/C09-06_GML.zip"}
SHP = {"park": "P13-11_40.shp", "river": "_Stream.shp", "fishing_port": "_FishingPort.shp"}
MIN = {"park": 1000, "river": 100, "fishing_port": 5}     # これ未満なら取得の失敗とみる（2026-12 の確認：公園 1,600 前後・名前のある流路 約250・漁港 11）
RIVER_MANAGER = {"1": "国", "2": "福岡県", "3": "福岡県", "4": "市町村", "5": "国", "6": "福岡県", "8": "市町村"}


def fetch(url: str) -> bytes:
    import requests
    r = requests.get(url, headers={"User-Agent": "fukuoka-locadb/2.0"}, timeout=180)
    if r.status_code != 200 or r.content[:2] != b"PK":
        raise SystemExit(f"国土数値情報の zip を取れませんでした（{url} → {r.status_code}）")
    return r.content


def reader(zip_bytes: bytes, suffix: str):
    """zip の中の shp を読む（文字コードは Shift_JIS）"""
    import shapefile
    z = zipfile.ZipFile(io.BytesIO(zip_bytes))
    shp = next((n for n in z.namelist() if n.endswith(suffix)), None)
    if not shp:
        raise SystemExit(f"{suffix} が zip に入っていません")
    base = shp[:-4]
    return shapefile.Reader(shp=io.BytesIO(z.read(base + ".shp")), shx=io.BytesIO(z.read(base + ".shx")),
                            dbf=io.BytesIO(z.read(base + ".dbf")), encoding="cp932")


def inside(x: float, y: float) -> bool:
    x0, y0, x1, y1 = BBOX
    return x0 <= x <= x1 and y0 <= y <= y1


def clean(v) -> str:
    return str(v or "").strip()


def park_rows(recs) -> list[dict]:
    """P13：[P13_001 管理都道府県・整備局, 002 管理市区町村, 003 公園名, 004 種別, 005 所在都道府県, 006 所在市区町村, 007 供用開始年, 008 面積, …]"""
    out = []
    for (x, y), r in recs:
        if not inside(x, y) or not clean(r[2]):
            continue
        pref, city = clean(r[0]), clean(r[1])
        manager = city or (f"国（{pref}）" if pref.endswith("整備局") else pref)
        out.append({"kind": "park", "name": clean(r[2]), "manager": manager, "section": clean(r[3]) or None,
                    "area_m2": int(r[7]) if str(r[7]).strip().isdigit() else None, "wkt": f"POINT({x} {y})"})
    return out


def river_rows(recs) -> list[dict]:
    """W05：[W05_001 水系コード, 002 河川コード, 003 区間種別, 004 河川名, …]。線のどこかが BBOX に入るもの"""
    out = []
    for pts, r in recs:
        name, sec = clean(r[3]), clean(r[2])
        if not name or name == "名称不明" or sec not in RIVER_MANAGER or len(pts) < 2:
            continue
        if not any(inside(x, y) for x, y in pts):
            continue
        out.append({"kind": "river", "name": name, "manager": RIVER_MANAGER[sec], "section": sec, "system_code": clean(r[0]),
                    "wkt": "LINESTRING(" + ",".join(f"{x} {y}" for x, y in pts) + ")"})
    return out


def port_rows(recs) -> list[dict]:
    """C09：[C09_001 コード, 002 漁港名, 003 行政コード, 004 種別, 005 管理者区分, 006 管理者名, 007 指定日, 008 関係漁協, …]"""
    out = []
    for (x, y), r in recs:
        if not inside(x, y) or not clean(r[1]):
            continue
        out.append({"kind": "fishing_port", "name": clean(r[1]), "manager": clean(r[5]) or "不明", "section": clean(r[3]) or None,
                    "coop": clean(r[7]) or None, "wkt": f"POINT({x} {y})"})
    return out


def parse(kind: str, zip_bytes: bytes) -> list[dict]:
    r = reader(zip_bytes, SHP[kind])
    if kind == "river":                                   # 線は部分（parts）ごとに分ける
        lines = []
        for s, rec in zip(r.shapes(), r.records()):
            ends = list(s.parts[1:]) + [len(s.points)]
            lines += [(s.points[a:b], rec) for a, b in zip(s.parts, ends)]
        return river_rows(lines)
    rows = [(s.points[0], rec) for s, rec in zip(r.shapes(), r.records()) if s.points]
    return park_rows(rows) if kind == "park" else port_rows(rows)


def load(conn, rows: list[dict], sources: dict) -> None:
    conn.execute("delete from manager_features")
    with conn.cursor() as cur:
        cur.executemany(
            "insert into manager_features (kind, name, manager, section, system_code, coop, area_m2, geom, source) "
            "values (%s,%s,%s,%s,%s,%s,%s, ST_GeogFromText('SRID=4326;' || %s), %s)",
            [(r["kind"], r["name"], r["manager"], r.get("section"), r.get("system_code"), r.get("coop"), r.get("area_m2"),
              r["wkt"], sources[r["kind"]]) for r in rows])


def main(argv=None):
    ap = argparse.ArgumentParser()
    g = ap.add_mutually_exclusive_group(required=True)
    g.add_argument("--dry-run", action="store_true")
    g.add_argument("--apply", action="store_true")
    ap.add_argument("--out", default=None)
    a = ap.parse_args(argv)

    rows, counts, sources = [], {}, {}
    for kind, url in URLS.items():
        got = parse(kind, fetch(url))
        counts[kind] = len(got)
        sources[kind] = url.rsplit("/", 1)[-1].split("_")[0]
        rows += got
    short = {k: n for k, n in counts.items() if n < MIN[k]}
    if short:
        raise SystemExit(f"件数が少なすぎます（取得の失敗とみて止めます）: {short}")

    with connect() as conn:
        if a.dry_run:
            load(conn, rows, sources)
            stats = conn.execute("select contacts_stats() s").fetchone()["s"]
            conn.rollback()                                   # 試しに入れて数えただけ。本番には残さない
        else:
            with job(conn, "manager-import") as st:
                load(conn, rows, sources)
                stats = conn.execute("select contacts_stats() s").fetchone()["s"]
                st.update({"counts": counts, "stats": stats})
    summary = {"mode": "apply" if a.apply else "dry_run", "counts": counts, "sources": sources, "stats": stats}
    if a.out:
        Path(a.out).mkdir(parents=True, exist_ok=True)
        Path(a.out, "rows.json").write_text(json.dumps(rows[:3000], ensure_ascii=False, indent=1))
    print(json.dumps(summary, ensure_ascii=False))


if __name__ == "__main__":
    main()
