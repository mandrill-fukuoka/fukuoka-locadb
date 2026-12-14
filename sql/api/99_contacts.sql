-- 撮影の相談先の続き（DB変更295）。tools/migrate.py が毎回作り直す
do $$
declare f record;
begin
  for f in select p.oid::regprocedure as sig from pg_proc p join pg_namespace n on n.oid = p.pronamespace
            where n.nspname = 'public' and p.proname in ('contacts_for_spot','contacts_stats')
  loop execute format('drop function %s', f.sig); end loop;
end $$;

-- 地点の近くの公園・川・漁港と、その管理者（公開用）。見つからない項目は入れない。文面は画面（web/app/lib.php）で組む
--  - 川：名前のある流路のうち 150m 以内で一番近いもの
--  - 公園：公園の中心点から「max(150m, 面積の円の半径×1.5)」以内のもののうち、その半径に対して一番近いもの（大きな公園を優先しすぎない）
--  - 漁港：1.5km 以内で一番近いもの
create function contacts_for_spot(p_id bigint) returns jsonb language sql stable as $$
with s as (select geom from spots where id = p_id)
select jsonb_strip_nulls(jsonb_build_object(
  'river', (select jsonb_build_object('name', m.name, 'manager', m.manager, 'section', m.section, 'system_code', m.system_code,
                                     'dist_m', round(ST_Distance(m.geom, s.geom)))
              from manager_features m, s
             where m.kind = 'river' and ST_DWithin(m.geom, s.geom, 150)
             order by ST_Distance(m.geom, s.geom) limit 1),
  'park', (select jsonb_build_object('name', m.name, 'manager', m.manager, 'section', m.section, 'area_m2', m.area_m2,
                                    'dist_m', round(ST_Distance(m.geom, s.geom)))
             from manager_features m, s
            where m.kind = 'park' and ST_DWithin(m.geom, s.geom, 2000)
              and ST_Distance(m.geom, s.geom) <= greatest(150, 1.5 * sqrt(coalesce(m.area_m2, 0) / pi()))
            order by ST_Distance(m.geom, s.geom) / greatest(150, 1.5 * sqrt(coalesce(m.area_m2, 0) / pi())) limit 1),
  'fishing_port', (select jsonb_build_object('name', m.name, 'manager', m.manager, 'coop', m.coop,
                                            'dist_m', round(ST_Distance(m.geom, s.geom)))
                     from manager_features m, s
                    where m.kind = 'fishing_port' and ST_DWithin(m.geom, s.geom, 1500)
                    order by ST_Distance(m.geom, s.geom) limit 1)
));
$$;

-- 取り込みの確認用（読み取りのみ）：種類ごとの件数と、相談先が付く地点の数（種別のまとまりごと）
create function contacts_stats() returns jsonb language sql stable as $$
with c as (
  select s.category, contacts_for_spot(s.id) j from spots s where s.data_status <> 'archived'
)
select jsonb_build_object(
  'features', (select jsonb_object_agg(k, n) from (select kind || ':' || manager k, count(*) n from manager_features group by 1) x),
  'spots', (select count(*) from c),
  'park_spots_with_park', (select count(*) from c where category in ('park','hill','pond') and j ? 'park'),
  'park_spots', (select count(*) from c where category in ('park','hill','pond')),
  'river_spots_with_river', (select count(*) from c where category = 'river' and j ? 'river'),
  'river_spots', (select count(*) from c where category = 'river'),
  'sea_spots_with_port', (select count(*) from c where category in ('coast','beach','port','fishing_port','island') and j ? 'fishing_port'),
  'sea_spots', (select count(*) from c where category in ('coast','beach','port','fishing_port','island')),
  'park_managers', (select jsonb_object_agg(k, n) from (select j->'park'->>'manager' k, count(*) n from c
                      where category in ('park','hill','pond') and j ? 'park' group by 1) x),
  'river_sections', (select jsonb_object_agg(k, n) from (select j->'river'->>'section' k, count(*) n from c
                      where category = 'river' and j ? 'river' group by 1) x)
);
$$;
