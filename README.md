# Full path of organizational structure

GLPI 群组全路径插件：从 LDAP 群组的 DN 重建 GLPI 群组父子层级，使末级群组在下拉框与列表中显示完整组织路径（`completename`）。

## 背景

GLPI 内核原生支持群组树（`Group extends CommonTreeDropdown`，字段 `groups_id` / `level` / `completename`），但 `AuthLDAP::ldapImportGroup()` 导入 LDAP 群组时只写 `ldap_group_dn`，**不写 `groups_id`**，导致导入的群组全部平铺在顶层，末级群组看不到全路径。

官方插件库与 pluginsGLPI 官方生态中无对口插件。本插件填补该空白。

## 原理

```
LDAP 导入群组 (平铺, 含 ldap_group_dn)
        │
        ▼
pre_item_add hook  ──► 解析 DN 的 OU 层级链
        │              逐级 find-or-create 父组 (原生 Group)
        │              注入 groups_id
        ▼
内核 CommonTreeDropdown 自动计算 level + completename
        │
        ▼
下拉框/列表原生显示  总部 > 研发中心 > 网络组
```

- 不新增任何数据库表，完全复用 `glpi_groups`。
- 卸载只删插件配置项，不破坏已建立的群组树（非破坏性回滚）。

## 配置

插件管理页 → 本插件「配置」按钮：

| 配置项 | 默认 | 说明 |
|---|---|---|
| Enabled | 1 | 是否启用自动层级构建 |
| Create missing parent groups | 1 | 缺失的 OU 层级是否自动创建为父组 |
| Skip dc= levels | 1 | 是否从路径中排除 `dc=` 域名组件 |
| Hierarchy root OU (`root_search_base`) | `SHPannatek` | 目录根 OU 名。该 OU 及其以上（`dc=` 等）视为目录结构剔除，**只有它下面的 OU 链才构成组织路径**。可填 OU 名或完整 DN；留空则保留全部 OU 层级 |

## 安装

在 GLPI 根目录执行（12.0 需 `--allow-superuser`，命令名无 `glpi:` 前缀）：

```bash
php bin/console plugin:install fullpathoforganizationalstructure --allow-superuser
php bin/console plugin:activate fullpathoforganizationalstructure
```

若升级过版本号导致插件停在 state=6：

```bash
php bin/console plugin:resume_execution --allow-superuser
php bin/console plugin:install fullpathoforganizationalstructure --force --allow-superuser
php bin/console plugin:activate fullpathoforganizationalstructure
```

> 用 `www-data` 执行 console 以避免 `files/_cache` 属主变 root：
> `runuser -u www-data -- php bin/console ...`
> 若已用 root 执行，务必 `chown -R www-data:www-data files/_cache`。

## 存量群组回填

对插件启用前已导入的平铺群组，提供 **Web 页面**（推荐）与 **命令行** 两种入口，二者共用同一份 `GroupRebuildService` 逻辑，行为一致。

**Web 页面**（v0.5.0）：配置页 →「打开回填页面」，或直接访问 `/plugins/fullpathoforganizationalstructure/rebuild`。

- 默认是**只读预览**：列出每个平铺群组 DN 解析出的目标路径、状态（将挂接 / 无 LDAP DN / 无层级），并展示统计（平铺数 / 已挂接数 / 将挂接 / 跳过）。
- 可设 `Limit` 限量试跑。
- **执行回填为受控写**：需 `config:UPDATE` + CSRF + **1 小时内备份** + 确认短语 `REBUILD-HIERARCHY` + 勾选确认。备份是唯一撤销路径（在对账页回滚）。
- 回填**只改 `glpi_groups` 层级，不改群组成员**（`glpi_groups_users`）。

**命令行**：

```bash
# 预览（不写库，仅展示每个群组将得到的路径）
php bin/console plugins:fullpathoforganizationalstructure:rebuild --dry-run

# 实际回填
php bin/console plugins:fullpathoforganizationalstructure:rebuild

# 限量试跑
php bin/console plugins:fullpathoforganizationalstructure:rebuild --limit=50
```

## 重名合并（v0.6.0 新增，默认只读）

回填的骨架组与 GLPI 原生 LDAP 导入的同名组重复时（骨架组挂层级子组、原生组持有成员），在对账页「重复组（原生导入 vs 插件创建）」卡片处理：

- 自动配对条件：同名同实体，且**骨架组 DN 链与原生组 DN 链指向同一树位置**（原生组 DN 去 leaf 后等于骨架组链，兼容 `CN=X,OU=X` 同名容器）。位于**不同分支**的同名组（如两个"软件技术支持组"）绝不自动合并，列在"需人工判断"区。
- 合并动作：骨架组的直接子组逐个转挂到原生组（`Group::update` 重算 level/completename）→ 物理删除空骨架组（`Group::delete(..., purge)`）。
- 受控写：`config:UPDATE` + CSRF + **1 小时内备份** + 确认短语 `MERGE-DUPLICATES` + 逐对勾选；服务端执行前重新扫描复核，不信任 POST 内容。
- 根因修复（同版本）：回填解析父级时新增 `findReusableNative()`——创建骨架组之前先按「同名 + DN 链匹配」复用已有原生组并挂接到正确位置，避免以后再次产生重复。

## LDAP 对账工具（v0.2.0 新增，默认只读）

GLPI 原生 LDAP 群组导入是"手动 + 只增不改不删"，本命令用于检出 LDAP 侧的
新增/删除/更名/移动，产出只读 diff；写库需显式 `--apply` + 交互确认。

```bash
# 只读 diff（默认，绝不写库）——auth=glpi_authldaps 的 id，entity=实体 id
php bin/console plugins:fullpathoforganizationalstructure:reconcile --auth=1 --entity=0

# 导出 diff 到 CSV 供人工核对（仍只读）
php bin/console plugins:fullpathoforganizationalstructure:reconcile --auth=1 --csv=/tmp/fpos_diff.csv

# 应用：仅高置信度的 ADD + 同 DN 更名（交互输入 YES）
php bin/console plugins:fullpathoforganizationalstructure:reconcile --auth=1 --apply --type=ADD,RENAME

# 应用：移动（逐条二次确认，启发式判定）
php bin/console plugins:fullpathoforganizationalstructure:reconcile --auth=1 --apply --type=MOVE

# 删除：物理删除（危险，需先备份；旧 --delete 参数保留为兼容空参数）
php bin/console plugins:fullpathoforganizationalstructure:reconcile --auth=1 --apply --type=DELETE
```

**四类动作与置信度**：

| 类型 | 判定依据 | 置信度 | 默认处理 |
|---|---|---|---|
| ADD | DN 在 LDAP、不在 GLPI | 高 | 可 `--apply` 自动建组并挂父层级 |
| RENAME | 同 DN 但 CN 不同（高）；或同父链、叶子名变（中） | 高/中 | 高置信度可直接应用；中置信度需复核 |
| MOVE | 同名 CN 出现在一增一删（父链不同） | 中（启发式） | 必须逐条二次确认 |
| DELETE | DN 在 GLPI、不在 LDAP | 高 | **物理删除**（需 --apply + 逐条确认）；先备份 |

**目录范围过滤（v0.3.0+ 已实现）**：对账把 LDAP 与 GLPI **两侧都限定在
当前 `--auth` 服务器的 `basedn` 子树内**，按 DN 尾部 RDN 链大小写不敏感匹配：

- Panna（auth=1）basedn=`ou=SHPannatek,dc=panna,dc=com`：只比对 SHPannatek 下的组；
- CZ（auth=2）：只比对常州域自己的子树。

因此 `group_search_type=BOTH` + memberOf 跨枚举带出的越界组会被自动排除，不再是 ADD：
- AD 内置容器组（`CN=Domain Admins,CN=Users,DC=panna,DC=com` 等）；
- 另一台服务器的域组（`...,DC=cz,DC=panna,DC=com`）；
- 不在本服务器 basedn 下的其它 OU（如 `OU=待处理账户`）。

> 说明：过滤基准是**服务器的 basedn**，不是插件配置项 `root_search_base`。后者只控制
> 层级路径渲染（剥离 SHPannatek 及以上），不参与对账范围判定。149 修复前曾出现 5 条
> 越界 ADD，修复后 ADD=0；详见下方目录范围过滤故障记录。

**自动父组已排除**：本插件自动创建的结构父组（comment 以 `Auto-created by fullpath`
开头）不参与对账，不会被误报为 DELETE。

**必须披露的局限**：GLPI 群组表只存 DN（`ldap_group_dn` / `ldap_value`），
**不存稳定的 LDAP 对象标识（objectGUID / entryUUID）**。因此：
- 更名与跨部门移动都会改变 DN，二者只能靠 CN/父链启发式区分，存在误判可能；
- 同名 CN 的群组在不同部门间移动时，配对可能产生歧义。
所有中置信度动作均打 `needs-review` 标记（`!` 列），默认只读、逐条确认。
生产环境务必先 `--csv` 导出人工核对，并对 `glpi_groups` 备份后再 `--apply`。

## 兼容性

- GLPI 11.0.x / 12.0.x（requirements max 写 `12.0.99`，因 GLPI 的 max 判定为 `GLPI_VERSION < max`，写 `12.0` 会在 12.0.0 被判不兼容）。
- PHP 8.2+。
- 遵循 glpi-dev 硬规则：hook.php 被 setup.php 显式 require；DBAL 类使用 `Glpi\DBAL\*` 命名空间；无裸 SQL 业务查询；init 防御式 try/catch。

## 层级口径（已确认）

- 用户已确认：LDAP 中 `ou=SHPannatek` 是**目录根**，其下的部门 OU（`A-董事长办公室` … `P-商务部`）才是组织层级。
- 因此 `root_search_base` 默认填 `SHPannatek`：解析群组 DN 时定位该 OU，剥掉它及以上的目录结构，只保留其下的 OU 链。
- 示例：`cn=网络组,ou=G-合规管理部,ou=SHPannatek,dc=pannatek,dc=com`
  → 创建父组 `G-合规管理部` → 末级群组显示 `G-合规管理部 > 网络组`。
- 若要让 `SHPannatek` 本身也成为路径一级，把该配置项清空即可（此时会创建名为 `SHPannatek` 的顶层父组）。

## 群组成员归属机制（2026-11-18 已确认：保持手动对账更新）

已通过 149 只读实测确认 GLPI 的**群组成员来源与 OU 层级完全无关**：

- **成员按「用户在 LDAP 中归属的群组」加入，不按用户 DN 所在的 OU 层级自动加入。**
  GLPI 在「从 LDAP 同步用户」时读取用户条目的 `group_field` 属性，按 `glpi_groups.ldap_group_dn`
  匹配后写入 `glpi_groups_users`（149 实测 330 条成员）。单纯把用户移动到某个 OU **不会**改变其群组成员。

| LDAP 服务器 | `group_field`（读用户条目） | `group_member_field`（读组条目） | `group_search_type` | 含义 |
|---|---|---|---|---|
| Panna（id=1，默认） | `memberof` | `member` | 2 = BOTH | 读用户 `memberOf` 属性得到组 DN 列表 |
| CZ（id=2） | `ou` | `member` | 2 = BOTH | 读用户 `ou` 属性值作为组标识 |

- **层级不传递成员**：149 全部 107 个组 `recursive_membership=0`。即使 A 是 B 的父组，加入 B 也
  **不会**自动成为 A 的成员。群组父子层级（`groups_id` / `completename`）与成员关系
  （`glpi_groups_users`）是两套独立机制。
- **本插件只改层级显示**：`pre_item_add` 只注入 `groups_id`；对账只处理 `glpi_groups` 的
  ADD/RENAME/MOVE/DELETE；备份/回滚也只针对 `glpi_groups`。全程**不碰 `glpi_groups_users` 成员关系**。
- **LDAP 里的「组」不一定是 group 对象**：149 样本中既有真正的组对象
  `CN=采购组panna,OU=G-采购管理部,...`，也有直接用 OU 当组的
  `OU=软件技术支持组,OU=软件技术部,OU=E-研究院`（107 组中 38 个有 `ldap_group_dn`、
  69 个有 `ldap_field/ldap_value`）。但无论哪种，匹配依据都是**用户条目上的属性值**，不是 DN 路径展开。

**决定（2026-11-18）：群组成员保持手动对账更新，不开发自动同步。**
即 LDAP 侧成员变更（用户加入/退出群组）仍按 GLPI 原生「从 LDAP 同步用户」的手动流程处理，
本插件不新增成员自动同步功能。理由：GLPI 原生 LDAP 同步本就是手动 + 只增不改不删，成员关系与
层级解耦，自动同步会引入越权与误判风险；层级树仍由本插件自动维护，两者互不干扰。

## 149 验证工具（GLPI-TEST）

`verify/` 目录提供只读优先的验证工具，**不含任何针对生产 45 的操作**：

```bash
cd <GLPI_ROOT>
# 只读检查：php -l + 插件状态 + 配置提示 + dry-run（不写库）
GLPI_ROOT=/var/www/glpi bash plugins/fullpathoforganizationalstructure/verify/verify-on-149.sh

# 确认只读检查通过后，才执行真实回填（交互式二次确认 YES）
GLPI_ROOT=/var/www/glpi bash plugins/fullpathoforganizationalstructure/verify/verify-on-149.sh --apply
```

SQL 真值核对（只读）：`verify/149-sql-checks.sql`，覆盖配置、闭合度、路径异常、中间父组、hook 实时测试、样例。
六关验证方法与判定标准见工作日志；核心判定是 `completename` 闭合 + 新导入群组由 hook 自动挂父组。

## 149 实测结果（2026-11-18，GLPI 12.0.0 / PHP 8.3.36）

| 项目 | 实测值 | 判定 |
|---|---|---|
| php -l（5 个 PHP 文件） | 全部 No syntax errors | ✅ |
| 插件 state | 0.1.3 已启用 | ✅ |
| 配置 `root_search_base` | `SHPannatek` | ✅ |
| dry-run 路径 | `J-人力资源部 > HRBP组`，无 SHPannatek/dc | ✅ |
| 全量回填 | 扫描 89 / 更新 80 / 跳过 9 / 失败 0 | ✅ |
| 真值闭合 | total=118, flat=17(顶层 OU), attached=101 | ✅ |
| 层级分布 | L1=17, L2=70, L3=24, L4=7 | ✅ |
| 路径泄漏（SHPannatek/dc） | 0 行 | ✅ |
| 相邻重复段（X > X） | 0 行 | ✅ |
| 自动父组功能标志 | 23/23 全部 assign=req=notify=0 | ✅ |
| hook 实时测试 | 新建组自动挂父组，completename 当场生成 | ✅ |

**实测中发现并修正的两处 GLPI 12.0.0 结构差异**（与线上文档/分支源码不符）：
1. 父组字段为 `groups_id`，不是 `groups_id_parent`；
2. `glpi_groups` 无 `is_deleted` 列。

另修正 LDAP `CN=X,OU=X` 同名导致的 `X > X` 重复层级（v0.1.3）。

### 对账命令实测（v0.2.0，2026-11-18）

`reconcile --auth=1 --entity=0`（只读）在 149 实测：LDAP 88 组 / GLPI 95 组（已排除 23 自动父组），
检出 ADD=5 / RENAME=1 / MOVE=0 / DELETE=12。抽查 5 个 DELETE 的 DN 逐一 `ldap_read` 验证，
均为 LDAP 中真实不存在（`MISSING`），证明删除判定准确；自动父组误报问题已修复（35→12）。
`--apply` 中止门实测有效（输入 n → Aborted，未写库）。CSV 导出正常。**本次未执行任何写库 apply。**

## Web 对账页面（v0.3.0 新增）

除 CLI 外，提供浏览器端对账页面：`/plugins/fullpathoforganizationalstructure/reconcile`（从配置页「打开对账页面」按钮进入）。

**安全模型（默认只读 + 受控写）**：
- 查看 diff / 下载 CSV：需 `config:READ` 权限；只在用户点「生成对账」时才连 LDAP。
- **ADD / RENAME 应用**：需 `config:UPDATE` + CSRF + 确认短语 `APPLY-ADD-RENAME` + 勾选「已备份」。服务端重新对账，仅应用 `confidence=high` 且 `needs_review=false` 的行。
- **MOVE / DELETE 应用**（v0.4.0+）：需 `config:UPDATE` + CSRF + **1 小时内备份** + 确认短语 `APPLY-MOVE-DELETE` + 勾选「已复核所选行」+ 逐条勾选。DELETE **物理删除**群组，仅能靠恢复备份撤销。详见下节。
- **回滚**（v0.4.0）：需 `config:UPDATE` + CSRF + **1 小时内备份** + 确认短语 `ROLLBACK-GROUPS` + 勾选风险确认。详见下节。
- 不信任浏览器传来的任何行数据（id/DN/type）；apply 只接受行索引，并以服务端重新计算的 diff 为准。
- 每次 Web 写操作写 `files/_log/fpos.log`（操作人、auth、entity、各计数）。

配置项保存页同样要求 `config:UPDATE` 权限，表单带标准 `_glpi_csrf_token`。

> 控制器必须位于 `src/Controller/` 且命名空间为 `...\Controller`（见下方故障记录）。

## 群组备份、MOVE/DELETE 与回滚（v0.4.0 新增）

对账页顶部提供「群组备份」卡片，把高风险写操作与一个**强制的、带时效的备份门禁**绑定。

### 备份（`GroupBackupService`）
- 点「立即备份群组」→ 生成整个 `glpi_groups` 表的 **JSON 行快照**（每行所有列原值），含 SHA256 校验和、操作人、时间戳。
- 存储位置：`GLPI_ROOT/files/_fpos_backups/`，目录权限 700、文件 600、属主 www-data。GLPI 12 单入口架构下 `files/` 不在 Web 根，HTTP 无法直接访问（实测 `/files/...` 返回 404）。
- 仅保留最近 10 份，防止磁盘无限增长。
- 有效期 **1 小时**（`MAX_AGE_SECONDS=3600`）；备份历史表显示 有效/过期/校验失败 三态。

### MOVE / DELETE 逐条应用（硬门禁）
- 前置条件全部满足才允许：① `config:UPDATE`；② CSRF；③ **存在 1 小时内且校验通过的备份**；④ 确认短语 `APPLY-MOVE-DELETE`；⑤ 勾选「已复核」；⑥ 至少勾选一行。
- 复选框只出现在 MOVE / DELETE 行；提交的是**行索引**而非行内容，服务端据此重建 diff 并复核类型后应用，绝不信任浏览器传来 DN/id/type。
- **MOVE**：调用 `applyMoveOrRename()` 重挂父级并更新 DN/名称，使 `completename` 反映新位置。
- **DELETE**：调用 `hardDelete()`，**物理删除**群组（GLPI 核心 `CommonTreeDropdown::pre_deleteItem()` 会把子组上移到被删群组的父级，不级联删除子树）。**不可逆**，只能靠 1 小时内备份整表回滚撤销。CLI 的 `--delete` 参数保留为兼容空参数，不再改变行为。
- 旧版 `markDelete()` 方法仍保留在代码中（CLI/其他地方未再调用），仅作历史兼容；对账流程已不再使用软标记。
- ADD / RENAME 不能走此路径（apply 时类型不符直接跳过）。

### 回滚（整表恢复到备份点）
- 前置条件：① `config:UPDATE`；② CSRF；③ 选定一份**列表内、1 小时内、校验通过**的备份；④ 确认短语 `ROLLBACK-GROUPS`；⑤ 勾选「知悉备份后所有变更将被还原」。
- 实现为**差异式事务恢复**（`beginTransaction` / `commit` / `rollBack`）：
  - 快照中有、当前也有 → 逐列 `update` 回快照值；
  - 快照中有、当前没有 → `insert`；
  - 当前有、快照没有（备份后新增，含期间 LDAP 导入组）→ `delete`。
- 全程用 DBAL，无裸 SQL；任一异常 `rollBack`，不留半恢复状态。
- ⚠️ **破坏性**：会还原备份点之后的所有变更（含 LDAP 导入与人工编辑），且除另做备份外无法再撤销。

### 149 端到端验证（只读诊断 + 受控写测试，未动 45）
| 验证项 | 结果 |
|---|---|
| 备份 118 行 + SHA256 | 生成成功，`getFreshBackup()` 返回 valid=1/fresh=1 ✅ |
| 回滚有效性 | 加测试组 118→119，回滚后 updated=118/removed=1/118 行，测试组消失 ✅ |
| 无备份门禁 | 备份清空后 `getFreshBackup()=NULL`，MOVE/DELETE 与回滚在写库前即被拒 ✅ |
| 模板编译 | reconcile / config 均 COMPILE OK ✅ |
| php -l / 路由 / state | 全通过 / config 与 reconcile 均 302 / v0.3.0 state=1 ✅ |

> 注：本功能未改 `setup.php` 版本号（仍 0.3.0），避免触发 GLPI 的 state=6 停用重装流程；0.4.0 为功能版本号，记录于文档与代码注释。
> 备份目录若在别的 GLPI 版本下可被 Web 访问，需另行加 `.htaccess` 拒绝；149 上已实测 `/files/*` 返回 404。

## 中文界面与语言自动切换（v0.3.0 i18n 增强）

插件所有用户可见字符串均通过 `__('...', 'fullpathoforganizationalstructure')` 包裹，翻译文件遵循 GLPI 12 标准位置：

```
locales/
├── fullpathoforganizationalstructure.pot   # 字符串模板
├── zh_CN.po / zh_CN.mo                      # 简体中文
└── en_GB.mo                                 # 英文（identity，防止回退中文）
```

**跟随机制**：GLPI 内核 `Plugin::loadLang()`（src/Plugin.php:583-598）按当前登录用户的会话语言自动加载 `<会话语言>.mo`——用户在「个人资料 → 语言」切换中/英文，插件配置页、对账页的文案即时跟随，无需插件内做任何切换开关。

- 中文会话 → 显示中文（如「LDAP 服务器」「打开对账页面」「新增/高」）。
- 英文会话 → 显示英文原文；`en_GB.mo` 用 identity 翻译，避免 GLPI 默认语言为中文时英文用户被回退成中文（`Plugin.php:591-595` 的回退顺序：会话语言 → 默认语言 → en_GB）。
- 技术动作代号 ADD / RENAME / MOVE / DELETE 与置信度 high / medium / low 也一并本地化；CSV 导出仍保留英文原值以稳定字段名。
- 中文字体栈：`config.html.twig` / `reconcile.html.twig` 引入 `.fpos-pages` 字体栈（PingFang SC / 微软雅黑 / Noto Sans CJK / 思源黑体等），跨平台回退，拉丁文本不受影响。

**重新生成语言包**（149 上无 msgfmt，用 Python 直接编译标准 MO）：

```bash
python3 plugins/fullpathoforganizationalstructure/tools/build_locales.py
python3 plugins/fullpathoforganizationalstructure/tools/check_i18n.py   # 校验 msgid 全覆盖
# 改了 .mo 后必须清 GLPI 缓存，否则翻译缓存命中旧内容：
runuser -u www-data -- php bin/console cache:clear
```

149 实测（GLPI 12.0.0）：zh_CN 会话全部返回中文、en_GB 会话全部返回英文原文；两页路由 302、8 个 PHP `php -l` 全通过。

## 故障记录：配置页「请求项未找到」（v0.2.0 修复）

现象：149 插件管理页点「配置」扳手 → 404「请求项未找到」。

排查结论（149 实测，逐项排除）：
- **不是权限问题**：插件全部文件/目录属主均为 `www-data:www-data`，www-data 读取全部 READ-OK；插件目录与 `files/_cache` 内 root 属主文件数均为 0（排除了 Twig 缓存属主坑）。以 www-data 身份访问仍是 404。
- **真正根因**：GLPI 12 的 `PluginContainer` 只加载插件 `src/Controller/` 目录下、命名空间为 `GlpiPlugin\<Key>\Controller\` 的控制器服务（`PluginContainer.php:176-179`）。原 `ConfigController.php` 放在 `src/` 根目录且命名空间为 `GlpiPlugin\Fullpathoforganizationalstructure`（缺 `\Controller`），控制器未被注册为 service，路由 `/plugins/<key>/config` 未加载 → 404。

修复：
- 控制器移至 `src/Controller/ConfigController.php`，命名空间改为 `GlpiPlugin\Fullpathoforganizationalstructure\Controller`（`setup.php` 的 `config_page => 'config'` 写法不变，`#[Route('/config')]` 不变）。
- 部署后以 www-data 清缓存，路由从 404 → 302（未登录跳转登录页，与 aiagent 配置页行为一致）。
- 端到端验证：`CLASS_EXISTS=YES`；模板 `TEMPLATE_FOUND=YES / COMPILE=OK`；插件 state=1、配置项完好。

> 开发铁律补充：GLPI 11/12 插件的 Symfony 控制器**必须**放在 `src/Controller/` 且用 `...\Controller` 命名空间；放 `src/` 根目录不会报错，但路由静默不注册，表现为配置页 404。

## 故障记录：对账 ADD 出现目录树外的群组（v0.3.0 修复）

现象：Web 对账页生成 diff，新增区出现 `Users > Domain Admins`、`Users > Enterprise Admins`、
`常州警语 > 常州采购/制造中心/品质部` 等不在 `OU=SHPannatek` 组织树内的组。

根因（149 只读诊断实证）：`enumerateLdap()` 直接调用 `AuthLDAP::getGroupsFromLDAP` 枚举，
该 API 在 `group_search_type=BOTH` + `group_field=memberof` 下沿 memberOf/referral 扫描整个
域，返回**超出服务器 basedn 的组**。原实现对全量结果直接对账，未按 basedn 限定范围。
5 条越界 ADD 的真实 DN：3 条属 CZ 域 `...,DC=cz,DC=panna,DC=com`，2 条属 AD 内置
`CN=...,CN=Users,DC=panna,DC=com`。所有合法动作的 DN 都在 `OU=SHPannatek` 下。

修复（`LdapGroupReconciler`）：
- 新增 `isInSubtree()`：按 DN 尾部 RDN 链与服务器 basedn 做大小写不敏感后缀匹配。
- `enumerateLdap()` 用**当前服务器 basedn** 过滤 LDAP 侧组（不是插件的 `root_search_base`），
  越界组丢弃并写入 warnings。
- `loadGlpi()` 接受同一 `scopeRdns` 参数，对 GLPI 侧同样过滤——否则只过滤 LDAP 会把
  basedn 外的 GLPI 组变成**假 DELETE**（实测曾使 DELETE 从 12 虚增到 14）。
- 过滤数计入 `ldap_count` / `glpi_count`，CLI 与 Web 两个入口共用 `buildDiff()`，一处修复两处生效。

149 修复前后对照（只读，未写库）：

| 项 | 修复前 | 修复后 |
|---|---|---|
| ADD | 5（含 5 条越界） | **0** |
| LDAP 组数 | 88 | 81 |
| GLPI 组数 | 95 | 94（排除 1 条 `待处理账户` 越界组）|
| MOVE | 3（含 1 条 CZ 域误报） | 2 |
| DELETE | 12 | 13（4 条全在 SHPannatek 子树内）|

> 设计说明：对账范围以**每台 LDAP 服务器自身的 basedn** 为准，Panna/CZ 各自限定自己的子树，
> 互不串组；插件配置项 `root_search_base` 仅用于层级路径渲染，与对账范围无关。

## 故障记录：应用 MOVE/DELETE 报 InputBag::get() 非标量参数（v0.4.0 修复）

现象：Web 对账页勾选 MOVE/DELETE 行并点击「应用所选 MOVE / DELETE」后，页面报：

```
操作失败： Expected a scalar value as a 2nd argument to
"Symfony\Component\HttpFoundation\InputBag::get()", "array" given.
```

根因（149 实测 Symfony 7.4.20，Playground 验证）：`InputBag::get()` 对**默认值**和**参数值**
都要求是标量。原代码用 `$request->request->get('selected', [])` 读取复选框——`[]` 作为第二参数
直接抛 `InvalidArgumentException`；即使不传默认值，`selected[]` 提交的是数组也会抛
`BadRequestException: Input value "selected" contains a non-scalar value`。异常在写库前抛出，
因此**未造成任何部分写入**。

149 实测三种读取方式：

| 调用 | 结果 |
|---|---|
| `get('selected', [])` | 抛 `InvalidArgumentException`（默认值非标量）|
| `get('selected')` | 抛 `BadRequestException`（参数值非标量）|
| `all('selected')` | 返回 `["1","3","5"]`；字段不存在时返回 `[]`，不抛异常 ✅ |

修复：`ReconcileController::apply_risky` 改用 `$request->request->all('selected')`。
删除了服务端对客户端内容的任何信任——行索引仍由 `applyRisky()` 用 `filter_var(..., FILTER_VALIDATE_INT)`
逐项校验，并针对服务端重建的 diff 复核类型为 MOVE/DELETE，未改变任何安全门禁。

> 开发铁律补充：Symfony 6+/7 的 `InputBag` 中，`foo[]` 这类数组表单字段**只能**用
> `$request->request->all('foo')` 读取；`get()` 只接受标量。
> 若某台服务器 basedn 配置过宽（如直接设为根域），越界过滤不会生效——应修正该服务器的 basedn。

## 作者

KISSWAM

## 版本

- **0.7.0（setup.php 同步升级至 0.7.0）** — 新增只读统一治理入口 `/governance`（三插件状态、协同策略摘要、策略差异预览与配置页互链）；配置页新增配置说明、治理链路、逐项参数释义与协同排障要点；补齐 13 条中文翻译（共 181 条）并重编译 `.mo`。
- **0.5.0（功能版本，setup.php 当时标 0.3.0 以避开 state=6 重装）** — 新增 Web 存量回填页 `/rebuild`（只读预览 + 1 小时备份门禁 + 确认短语 `REBUILD-HIERARCHY` 的受控执行）；回填逻辑抽为 `GroupRebuildService`，CLI 与 Web 共用，避免行为漂移。
- **0.5.1（功能版本，同日）** — 回填预览新增「顶级（无父级）」状态：GLPI 存的 `ldap_group_dn` 为相对搜索根的相对 DN，顶级 OU 单 RDN（如 `OU=制造中心`）原先被误标为「无 LDAP DN」，现单独标识并在 CLI dry-run 同步区分；纯文案改进，行为不变。起因：AD 一级部门改名后回填全部跳过引发误读（2026-11-19，45 实测确认层级已正确重建）。
- **0.6.0（功能版本）** — 新增重名合并：对账页「重复组」卡片，检测回填骨架组与原生导入组的同名重复（45 实测 48 个骨架组、约 22 对重复），自动配对（DN 链同位置）→ 子组转挂 + 物理删除骨架，不同分支同名组列人工判断区；受控写（`MERGE-DUPLICATES` + 1h 备份门禁）。同时修复回填 `findGroup` 复用失败导致的重复成因（新增 `findReusableNative()` 按 DN 链复用原生组）。
- **0.4.0（功能版本，setup.php 仍标 0.3.0 以避开 state=6 重装）** — 新增群组备份（整表 JSON 快照 + SHA256）、1 小时备份硬门禁、MOVE/DELETE 逐条勾选应用（DELETE 初版为可逆软标记，**同日改为物理删除**）、整表差异式事务回滚；两模板与配置页文案同步更新；对账表格增加「全选/取消全选」按钮；修复 Web 应用 MOVE/DELETE 的 `InputBag::get()` 非标量参数报错。
- **2026-11-18 运维决定** — 群组成员保持**手动对账更新**，不开发自动同步（详见「群组成员归属机制」一节）。
- **2026-11-18 生产发布** — 在 45（GLPI 12.0.0）首次安装并激活本插件；45 安装前基线：96 组 / 344 成员 / 755 用户 / 0 父子层级。发布只部署插件文件与配置，未回填层级、未改动任何成员或群组数据。
- 0.3.0 — 新增 Web 对账页面（只读 diff/CSV + 受控写 ADD/RENAME）、i18n 中英文自动切换，配置页与对账页补权限校验与 CSRF；修复对账越界目录过滤。
0.2.0 — 新增 LDAP 群组对账命令 `reconcile`（默认只读 diff，两段式 apply）；作者改为 KISSWAM。
0.1.3 — 修正同名 OU 导致的重复层级（CN=X,OU=X 场景跳过同名父 OU）。
0.1.2 — 字段适配 GLPI 12.0.0 实测结构：父组字段 `groups_id`（非 groups_id_parent），移除不存在的 `is_deleted` 条件。
0.1.1 — 支持按 OU 名定位层级根；默认 `root_search_base = SHPannatek`。
