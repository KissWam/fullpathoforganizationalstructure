-- 149-sql-checks.sql — READ-ONLY truth checks for fullpathoforganizationalstructure
-- Run on the GLPI-TEST (149) database. No UPDATE/DELETE statements are present.
--
--   mysql -u <user> -p <dbname> < 149-sql-checks.sql
--
-- NOTE (verified on GLPI 12.0.0 / 149): the parent-group column is `groups_id`,
-- and glpi_groups has NO `is_deleted` column.

-- (0) Config: root_search_base must be 'SHPannatek'.
SELECT '0-config' AS section, name, value
FROM glpi_configs
WHERE context = 'plugin:fullpathoforganizationalstructure';

-- (1) Closure: flat groups should drop, attached should rise after backfill.
--     'flat' may remain > 0 only for manually-created groups without a DN.
SELECT '1-closure' AS section,
       COUNT(*) AS total,
       SUM(groups_id = 0) AS flat,
       SUM(groups_id > 0) AS attached
FROM glpi_groups;

-- (2) Anomaly: MUST return 0 rows. Any row means the root OU / dc leaked in.
SELECT '2-anomaly' AS section, id, name, completename
FROM glpi_groups
WHERE completename LIKE '%SHPannatek%' OR completename LIKE '%dc=%';

-- (3) Auto-created structural parents: must be non-assignable so they do not
--     pollute ticket actor dropdowns (is_assign / is_requester / is_notify = 0).
SELECT '3-auto-parents' AS section, id, name, completename,
       is_assign, is_requester, is_notify, level
FROM glpi_groups
WHERE comment LIKE 'Auto-created by fullpath%'
ORDER BY level;

-- (4) Hook live test: replace <NEW_GROUP_NAME> with a freshly imported LDAP group.
--     PASS: groups_id > 0 AND completename is already a full path.
--     If parent = 0, check _log/fpos.log for 'pre_item_add failed'.
SELECT '4-hook-live' AS section, id, name, groups_id, level, completename, ldap_group_dn
FROM glpi_groups
WHERE name = '<NEW_GROUP_NAME>';

-- (5) Sample hierarchy view for visual confirmation.
SELECT '5-sample' AS section, id, name, groups_id, level, completename
FROM glpi_groups
WHERE groups_id > 0
ORDER BY level DESC, completename
LIMIT 50;
