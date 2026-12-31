# 变更日志

## [0.8.0]
- 新建群组递归属性改为继承（不再写死 `is_recursive = 0`）：优先继承父群组，顶层群组取同实体既有群组的多数设定，无既有群组时保持 GLPI 默认 0
- `LdapGroupReconciler::applyAdd` 新建群组不再强制 `is_recursive = 0`，交由 `pre_item_add` 钩子继承
- 群组层级重建（`GroupRebuildService`）创建缺失父级时按实体惯例取递归值，附加平铺群组时同步继承父群组的 `is_recursive`
- 修复：子实体内新建/对账新增的群组因 `is_recursive = 0` 不在实体群组下拉中出现

## [0.7.0]
- `setup.php` 版本与功能版本对齐至 0.7.0
- 新增只读统一治理入口 `/governance`：三插件启用状态与版本、配置页互链、协同策略摘要、默认分组策略差异预览
- 配置页新增配置说明、治理链路、逐项参数释义与协同排障要点，适配暗色主题对比度
- 补齐 13 条中文翻译（共 181 条）并重编译 `.mo`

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
