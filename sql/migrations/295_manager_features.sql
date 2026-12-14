-- 撮影の相談先の続き（順7・公園・川・港の管理者。2026-12-14。AIなし・費用ゼロ）
--  国土数値情報（国土交通省。都市公園 P13・河川 W05・漁港 C09）から、福岡市の周りの公園・川・漁港の名前・位置・管理者だけを保存し、
--  地点の詳細の「撮影の相談先の目安」で、近くの公園・川・漁港の管理者を出す（contacts_for_spot。地点ごとの表は持たず、見るときに計算する）
create table manager_features (
  id          bigserial primary key,
  kind        text not null check (kind in ('river', 'park', 'fishing_port')),
  name        text not null,
  manager     text not null,                         -- 管理者（国・福岡県・福岡市 など。河川の指定区間外は「市町村」）
  section     text,                                  -- 河川：区間種別（1 一級直轄・2 一級指定・3 二級・4 指定区間外）／公園：種別コード／漁港：種別
  system_code text,                                  -- 河川：水系コード
  coop        text,                                  -- 漁港：関係漁業協同組合
  area_m2     integer,                               -- 公園：供用済面積
  geom        geography not null,                    -- 河川は線、公園・漁港は点
  source      text not null,                         -- P13-11 など
  updated_at  timestamptz not null default now()
);
create index manager_features_geom_idx on manager_features using gist (geom);
create index manager_features_kind_idx on manager_features (kind);
