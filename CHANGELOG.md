# 变更日志

## [0.3.0]
- 适配 GLPI 12（current)
- 新增重复群组合并服务 `MergeDuplicatesService`
- 新增 LDAP 群组协调器 `LdapGroupReconciler`
- 命令化重建与对账（`RebuildHierarchyCommand` / `ReconcileCommand`）

## [0.2.0]
- 群组备份服务 `GroupBackupService`，重建前可回滚
- 新增 `reconcile` 对账页面，闭合 LDAP DN 与 GLPI 群组层级
- 完善 i18n（中英双语）

## [0.1.0]
- 首次发布：从 LDAP 群组 DN 重建 GLPI 群组父子层级，使末级群组显示完整组织路径（`completename`）
- 解决 LDAP 导入群组只写 `ldap_group_dn`、不写 `groups_id` 导致层级平铺的问题
- 提供重建页面与只读验证脚本
