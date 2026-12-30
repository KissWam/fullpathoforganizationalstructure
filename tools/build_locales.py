#!/usr/bin/env python3
"""
Build gettext PO/MO files for the fullpathoforganizationalstructure plugin.

GLPI 12 plugin translation layout (verified on GLPI 12.0.0 / src/Plugin.php:583):
    <plugin>/locales/<lang>.mo      e.g. locales/zh_CN.mo
Domain is the plugin key; __('...', 'fullpathoforganizationalstructure') picks it up.
When the logged-in user's GLPI language is zh_CN, GLPI loads zh_CN.mo automatically.

No msgfmt on the target host, so we emit a standard GNU MO binary in pure Python.

Usage:  python tools/build_locales.py
Output: locales/fullpathoforganizationalstructure.pot
        locales/zh_CN.po
        locales/zh_CN.mo
"""

import os
import struct

HERE = os.path.dirname(os.path.abspath(__file__))
LOCALES = os.path.join(os.path.dirname(HERE), "locales")
DOMAIN = "fullpathoforganizationalstructure"
VERSION = "0.7.0"

# msgid (English source string) -> Chinese translation.
# Keep msgids byte-identical to the __('...', domain) calls in controllers/templates.
MESSAGES = {
    # ---- config.html.twig ----
    "Full path of organizational structure": "组织架构完整路径",
    "Rebuilds the GLPI group tree from LDAP group DNs so leaf groups display their full organizational path.":
        "根据 LDAP 群组 DN 重建 GLPI 群组树，使末级群组显示完整的组织路径。",
    "Enabled": "已启用",
    "Create missing parent groups": "创建缺失的父群组",
    "Create structural parent groups for missing LDAP OU levels.": "为 LDAP 中缺失的 OU 层级创建结构性父群组。",
    "Skip dc= levels": "跳过 dc= 层级",
    "Exclude domain component (dc) RDNs from the group path.": "从群组路径中排除域组件（dc）RDN。",
    "Hierarchy root OU (strip this level and above)": "层级根 OU（剥离本级及以上）",
    "Enter the directory root OU name (e.g. SHPannatek). That OU and everything above it (dc=...) are excluded; only the OU levels BELOW it form the group path. A full base DN (ou=SHPannatek,dc=example,dc=com) is also accepted as an exact suffix. Leave empty to keep all OU levels.":
        "填写目录根 OU 名称（如 SHPannatek）。该 OU 及其以上层级（dc=...）将被排除；仅其下的 OU 层级构成群组路径。也接受完整基础 DN（ou=SHPannatek,dc=example,dc=com）作为精确后缀。留空则保留所有 OU 层级。",
    "Backfill existing groups": "回填存量群组",
    "Rebuild the hierarchy for groups already imported from LDAP. The Web page shows a read-only preview first, then requires a fresh backup and explicit confirmation before writing.":
        "为已从 LDAP 导入的群组重建层级。Web 页面先显示只读预览，写入前必须有新备份并显式确认。",
    "Open backfill page": "打开回填页面",
    "Command line equivalent (read-only preview / execute):": "命令行等效方式（只读预览 / 执行）：",
    "Reconcile with LDAP": "与 LDAP 对账",
    "Use the Web page to generate a read-only diff, download CSV, and apply high-confidence ADD/RENAME. MOVE/DELETE remain CLI-only.":
        "通过 Web 页面生成只读差异、下载 CSV，并应用高置信度的 ADD/RENAME。MOVE/DELETE 仍需通过命令行处理。",
    "Open reconciliation page": "打开对账页面",
    "Command line (read-only / full apply incl. MOVE, DELETE):": "命令行（只读 / 完整应用含 MOVE、DELETE）：",

    # ---- reconcile.html.twig ----
    "LDAP group reconciliation": "LDAP 群组对账",
    "Compare LDAP groups against GLPI. Generating a diff is read-only.":
        "将 LDAP 群组与 GLPI 对比。生成差异为只读操作。",
    "LDAP server": "LDAP 服务器",
    "Entity id": "实体 ID",
    "Generate diff (read-only)": "生成差异（只读）",
    "Download CSV (read-only)": "下载 CSV（只读）",
    "Comparison result": "对账结果",
    "LDAP groups": "LDAP 群组数",
    "GLPI groups with DN": "含 DN 的 GLPI 群组数",
    "Entity": "实体",
    "No differences. LDAP and GLPI are in sync.": "无差异。LDAP 与 GLPI 已同步。",
    "Type": "类型",
    "Confidence": "置信度",
    "GLPI group": "GLPI 群组",
    "LDAP cn": "LDAP cn",
    "Old path": "原路径",
    "New path": "新路径",
    "needs manual review; CLI-only": "需人工复核；仅命令行",
    "Apply high-confidence changes (controlled)": "应用高置信度变更（受控）",
    "This writes to glpi_groups. Only high-confidence, non-review ADD and RENAME rows will be applied; MOVE and DELETE are ignored. Back up the group table before continuing.":
        "此操作将写入 glpi_groups。仅应用高置信度、无需复核的 ADD 与 RENAME 行；MOVE 与 DELETE 将被忽略。继续前请备份群组表。",
    "MOVE / DELETE actions are not applied here. Use the CLI command for those.":
        "此处不应用 MOVE / DELETE 操作。请使用命令行命令处理。",
    "I have backed up glpi_groups.": "我已备份 glpi_groups。",
    "to confirm": "以确认",
    "Apply ADD / RENAME": "应用 ADD / RENAME",

    # ---- technical tokens shown in stats/table (translated via __()) ----
    "ADD": "新增",
    "RENAME": "重命名",
    "MOVE": "移动",
    "DELETE": "删除",
    "MOVE (review)": "移动（待复核）",
    "DELETE (review)": "删除（待复核）",
    "high": "高",
    "medium": "中",
    "low": "低",
    "basedn": "基准 DN",

    # ---- controllers ----
    "Configuration saved.": "配置已保存。",
    "Confirmation phrase mismatch; nothing was written. Please enter: %s": "确认短语不匹配，未执行任何写入。请输入：%s",
    "Please confirm that glpi_groups has been backed up before continuing; nothing was written.":
        "请先确认已备份 glpi_groups，未执行任何写入。",
    "Applied: ADD %d, RENAME %d; failed %d; skipped %d. Please review group hierarchy.":
        "已应用：ADD %d，RENAME %d；失败 %d；跳过 %d。请复核群组层级。",
    "Operation failed: %s": "操作失败：%s",

    # ---- backup / risky apply / rollback (v0.4.0) ----
    "Group backup": "群组备份",
    "Snapshot the entire glpi_groups table to a private file on the server. A backup created within the last %d minutes is REQUIRED before MOVE, DELETE or rollback can run.":
        "将整个 glpi_groups 表快照保存到服务器上的私有文件。执行 MOVE、DELETE 或回滚前，必须有 %d 分钟内创建的备份。",
    "Fresh backup available": "存在有效备份",
    "groups": "个群组",
    "seconds ago": "秒前",
    "No backup created within the last hour. MOVE, DELETE and rollback are disabled until you create one.":
        "一小时内没有备份。创建备份前，MOVE、DELETE 和回滚均被禁用。",
    "Back up groups now": "立即备份群组",
    "Backup history": "备份历史",
    "File": "文件",
    "Created": "创建时间",
    "Groups": "群组数",
    "Status": "状态",
    "Checksum invalid": "校验和不匹配",
    "Fresh (under 1h)": "有效（1小时内）",
    "Expired": "已过期",
    "Backup created: %s (%d groups, %s). Valid for %d minutes.":
        "备份已创建：%s（%d 个群组，%s）。有效期 %d 分钟。",
    "Select MOVE/DELETE": "选择 MOVE/DELETE",
    "Select all": "全选",
    "Deselect all": "取消全选",
    "selected": "已选择",
    "Select row": "选择此行",
    "needs manual review": "需人工复核",
    "Apply high-confidence changes (controlled)": "应用高置信度变更（受控）",
    "Writes glpi_groups. Only high-confidence ADD and RENAME are applied; MOVE/DELETE are handled separately below.":
        "将写入 glpi_groups。仅应用高置信度的 ADD 与 RENAME；MOVE/DELETE 在下方单独处理。",
    "Open ADD / RENAME apply": "打开 ADD / RENAME 应用",
    "Apply selected MOVE / DELETE": "应用所选 MOVE / DELETE",
    "MOVE re-parents groups; DELETE PHYSICALLY removes them from glpi_groups (GLPI core moves any child groups up to the parent of the deleted group). This is IRREVERSIBLE except by restoring a backup. Both require a backup made within the last hour - review each selected row carefully.":
        "MOVE 会重新挂接群组父级；DELETE 会物理删除 glpi_groups 中的群组（GLPI 核心会把其子组上移到被删群组的父级）。此操作不可逆，只能通过恢复备份撤销。两者都需要一小时内的备份——请仔细复核每一条勾选的行。",
    "Disabled: create a fresh backup first.": "已禁用：请先创建新备份。",
    "I reviewed the selected MOVE/DELETE rows.": "我已复核所选的 MOVE/DELETE 行。",
    "No backup created within the last hour. Click \"Back up groups\" first; nothing was written.":
        "一小时内没有备份。请先点击“立即备份群组”；未写入任何内容。",
    "No backup created within the last hour. Click \"Back up groups\" first; nothing was restored.":
        "一小时内没有备份。请先点击“立即备份群组”；未恢复任何内容。",
    "Please confirm you reviewed the selected rows; nothing was written.": "请确认已复核所选行；未写入任何内容。",
    "No rows were selected; nothing was written.": "未选择任何行；未写入任何内容。",
    "Applied MOVE %d, DELETE(removed) %d; skipped %d, failed %d. DELETE physically removes groups; restore from a backup if needed.":
        "已应用 MOVE %d，DELETE（已物理删除）%d；跳过 %d，失败 %d。DELETE 为物理删除，如需恢复请从备份回滚。",
    "Please confirm you understand that ALL changes after the backup will be reverted; nothing was restored.":
        "请确认你已知悉备份后的所有变更都将被还原；未恢复任何内容。",
    "The selected backup is invalid or older than one hour; nothing was restored.": "所选备份无效或已超过一小时；未恢复任何内容。",
    "Restored glpi_groups from %s: updated %d, inserted %d, removed %d (snapshot rows %d).":
        "已从 %s 恢复 glpi_groups：更新 %d，插入 %d，删除 %d（快照行数 %d）。",
    "Roll back groups to a backup": "从备份回滚群组",
    "DESTRUCTIVE: restores the entire glpi_groups table to the selected snapshot. ALL changes made after the backup (including LDAP imports and manual edits) will be reverted. There is no undo after this step except another backup.":
        "危险操作：将整个 glpi_groups 表恢复到所选快照。备份之后的所有变更（包括 LDAP 导入和人工修改）都将被还原。此步骤之后无法撤销，除非另有备份。",
    "Backup to restore": "要恢复的备份",
    "I understand all post-backup changes will be reverted.": "我已知悉备份后的所有变更都将被还原。",
    "Restore glpi_groups from backup": "从备份恢复 glpi_groups",
    "Disabled: needs config write access and a backup created within the last hour.":
        "已禁用：需要配置写权限和一小时内的备份。",
    "Use the Web page to generate a read-only diff, download CSV, back up groups, apply ADD/RENAME and selected MOVE/DELETE, and roll back from a backup. MOVE/DELETE and rollback require a backup made within the last hour.":
        "通过 Web 页面生成只读差异、下载 CSV、备份群组、应用 ADD/RENAME 和所选 MOVE/DELETE，并从备份回滚。MOVE/DELETE 和回滚需要一小时内的备份。",

    # ---- rebuild / backfill page (v0.5.0) ----
    "Backfill existing groups": "回填存量群组",
    "Snapshot the entire glpi_groups table to a private file on the server. A backup created within the last %d minutes is REQUIRED before the rebuild can run.":
        "将整个 glpi_groups 表快照保存到服务器上的私有文件。执行回填前，必须有 %d 分钟内创建的备份。",
    "No backup created within the last hour. The rebuild is disabled until you create one.":
        "一小时内没有备份。创建备份前，回填功能被禁用。",
    "Rebuild preview (read-only)": "回填预览（只读）",
    "Flat groups with an LDAP DN will be attached to their parent group. Missing parent levels are created according to the configuration. This preview performs no writes.":
        "含 LDAP DN 的平铺群组将被挂接到父群组。缺失的父级会按配置创建。此预览不执行任何写入。",
    "Flat groups": "平铺群组",
    "Attached groups": "已挂接群组",
    "Will be attached": "将被挂接",
    "Skipped": "已跳过",
    "Limit (0 = all)": "数量上限（0 = 全部）",
    "Refresh preview (read-only)": "刷新预览（只读）",
    "Back to configuration": "返回配置",
    "Group": "群组",
    "Path after rebuild": "回填后路径",
    "Status": "状态",
    "Attach": "将挂接",
    "No LDAP DN": "无 LDAP DN",
    "No hierarchy": "无层级",
    "Top-level (no parent)": "顶级（无父级）",
    "Top-level: the group sits directly below the LDAP search base, so it has no parent to attach to.":
        "顶级：该组直接位于 LDAP 搜索根之下，没有可挂接的父级。",

    # ---- Duplicate merge (v0.6.0) ----
    "Duplicate groups (native vs plugin-created)": "重复组（原生导入 vs 插件创建）",
    "The rebuild creates shell groups for hierarchy levels. When a same-named group was already imported natively from LDAP, the shell duplicates it: shells hold the hierarchy children but no members, native groups hold the members. Merging re-parents the shell children to the native group and physically deletes the shell. Same-named groups in DIFFERENT LDAP branches are never merged automatically and are listed for manual review.":
        "回填会为各层级创建骨架组。当 LDAP 原生导入已存在同名组时就会产生重复：骨架组只挂层级子组、没有成员，原生组持有成员。合并会把骨架组的子组转挂到原生组，并物理删除骨架组。位于不同 LDAP 分支的同名组绝不自动合并，仅列出供人工判断。",
    "Name clusters": "重名簇",
    "Auto-merge eligible pairs": "可自动合并对数",
    "Shell group (plugin, will be removed)": "骨架组（插件创建，将被删除）",
    "Children": "子组数",
    "Native group (kept)": "保留的原生组",
    "Members": "成员数",
    "Native DN": "原生组 DN",
    "Select duplicate pair": "选择此重复对",
    "Shell": "骨架",
    "Native": "原生",
    "Merging physically deletes the shell groups. It is reversible only by restoring a backup from this page. Review each pair carefully.":
        "合并会物理删除骨架组。只能通过本页的备份回滚撤销。请逐对仔细复核。",
    "I reviewed the selected duplicate pairs and confirm the merge.": "我已复核所选重复对，确认执行合并。",
    "Merge selected duplicates": "合并所选重复组",
    "No auto-merge eligible duplicate pairs.": "没有可自动合并的重复对。",
    "Manual review (same name, different LDAP branch)": "需人工判断（同名但位于不同 LDAP 分支）",
    "Reason": "原因",
    "No native group at the same DN path": "同一 DN 路径上没有原生组",
    "Shell without a same-name native group": "骨架组没有同名的原生组",
    "Merge would create a cycle": "合并会造成循环层级",
    "No backup created within the last hour. Click \"Back up groups\" first; nothing was merged.":
        "一小时内没有备份。请先点击「立即备份群组」；未写入任何数据。",
    "Confirmation phrase mismatch; nothing was merged. Please enter: %s": "确认短语不匹配；未写入任何数据。请输入：%s",
    "Please confirm you reviewed the selected duplicate pairs; nothing was merged.": "请确认已复核所选重复对；未写入任何数据。",
    "No duplicate pairs were selected; nothing was merged.": "未选择任何重复对；未写入任何数据。",
    "Merged %d duplicate pairs: re-parented %d child groups, removed %d shell groups; skipped %d, failed %d.":
        "已合并 %d 对重复组：转挂子组 %d 个，删除骨架组 %d 个；跳过 %d，失败 %d。",
    "No flat groups to backfill. All groups already have a parent.": "没有需要回填的平铺群组。所有群组均已挂接父级。",
    "Execute rebuild (controlled)": "执行回填（受控）",
    "Writes glpi_groups: attaches flat groups to their parent and may create missing parent levels. This does NOT change group members. It is reversible only by restoring a backup from the reconciliation page. Review the preview above first.":
        "将写入 glpi_groups：把平铺群组挂接到父级，并可能创建缺失的父级。此操作不会改变群组成员。只能通过在对账页恢复备份来撤销。请先复核上方预览。",
    "Disabled: requires configuration write access.": "已禁用：需要配置写权限。",
    "I reviewed the preview and confirm the rebuild.": "我已复核预览并确认执行回填。",
    "Execute rebuild": "执行回填",
    "Command line equivalent:": "命令行等效方式：",
    "Preview refreshed for %d group(s); no changes were written.": "已刷新 %d 个群组的预览；未写入任何变更。",
    "Please confirm you reviewed the preview before continuing; nothing was written.": "请确认已复核预览；未写入任何内容。",
    "Rebuild complete: scanned %d, attached %d, skipped %d, failed %d. Review group hierarchy; roll back from the reconciliation page if needed.":
        "回填完成：扫描 %d，挂接 %d，跳过 %d，失败 %d。请复核群组层级；如需撤销，请到对账页从备份回滚。",

    # ---- governance.html.twig / config.html.twig ----
    "LDAP group governance overview": "LDAP 用户与群组治理总览",
    "Open governance page": "打开治理总览",
    "Three independent plugins form one chain: group hierarchy from LDAP DNs, user default group, then asset group. This page is read-only and links to each plugin settings page.":
        "三款独立插件构成一条治理链：LDAP DN → 群组层级树 → 用户默认分组 → 资产群组。本页只读，并提供各插件配置页入口。",
    "Plugin is not active.": "插件未启用。",
    "Coordination policy": "协同策略",
    "Default group selection strategy": "默认分组选择策略",
    "Respect groups_id lock": "尊重 groups_id 字段锁",
    "Protected custody group IDs": "受保护保管群组 ID",
    "Strategy diff preview (read-only)": "策略差异只读预览",
    "LDAP users whose default group differs between dynamic-first and deepest-first selection. No stock data is modified on this page.":
        "按「动态优先」与「末级优先」选出不同默认分组的 LDAP 用户。本页不修改任何存量数据。",
    "Users with differing result": "结果存在差异的用户数",
    "User ID": "用户 ID",
    "Account": "账号",
    "Current default group": "当前默认分组",

    # ---- config.html.twig guide (v0.7.0) ----
    "Configuration guide": "配置说明",
    "Scope": "作用范围",
    "Governance chain": "治理链路",
    "Injects the missing parent groups_id BEFORE a new GLPI group is stored, so CommonTreeDropdown computes level and completename from the LDAP DN. It only hooks pre_item_add on Group: it never changes group members, user default groups, or asset groups. Existing flat groups require the backfill page below.":
        "在 GLPI 新群组落库前注入缺失的父级 groups_id，由 CommonTreeDropdown 按 LDAP DN 自动计算 level 与 completename（组织全路径）。仅挂钩 Group 的 pre_item_add：不修改群组成员、用户默认分组或资产群组。已导入的平铺群组请使用下方「存量回填」页。",
    "Settings take effect immediately; no plugin deactivation or reinstall is required.":
        "设置保存后立即生效，无需停用或重装插件。",
    "Whether to inject the parent group when a new group is added. Disable only if the hierarchy is managed manually; existing groups are not modified.":
        "新增群组时是否自动注入父级群组。仅当完全手工维护层级时关闭；不会改动已存在的群组。",
    "Recommended: Yes. Creates placeholder parent groups with no members so the leaf keeps its correct depth; run duplicate merge after native groups are imported.":
        "建议选「是」：创建不含成员的占位父级，使末级群组保持正确层级深度；后续导入原生群组后可运行重名合并清理占位。",
    "Recommended: Yes, so paths start at the OU level (e.g. SHPannatek / Department / Team) instead of domain components.":
        "建议选「是」：路径从 OU 层开始（例如 SHPannatek / 部门 / 工作组），不显示域组件。",
    "Default: empty. Changes apply only to newly added groups; use the backfill page below to rebuild existing paths (backup required).":
        "默认为空。修改仅影响新加入的群组；如需重建存量路径请使用下方回填页（需先备份）。",
    "Coordination and troubleshooting": "协同与排障要点",
    "The level and completename maintained here are consumed by LDAP Default Group when selection_strategy is deepest_first. Rebuild the hierarchy before switching to that strategy.":
        "本插件维护的 level/completename 供 LDAP Default Group 的「组织层级末级优先」策略使用；切换该策略前请先完成层级回填。",
    "All write actions (backfill, reconciliation, duplicate merge) require config:UPDATE, a CSRF token, and a backup created within the last hour. See the operation guide for rollback.":
        "所有写入操作（回填、对账、重名合并）均需 config:UPDATE 权限、CSRF 令牌及 1 小时内的备份；回滚方式见操作指南。",
    "Settings are stored under context plugin:fullpathoforganizationalstructure in glpi_configs; this page requires config:READ.":
        "配置保存在 glpi_configs 的 plugin:fullpathoforganizationalstructure 上下文中；本页仅需 config:READ 权限。",
}

HEADER_ZH = (
    "Project-Id-Version: {dom} {ver}\n"
    "Report-Msgid-Bugs-To: \n"
    "POT-Creation-Date: 2026-11-18 10:00+0800\n"
    "PO-Revision-Date: 2026-11-18 10:00+0800\n"
    "Last-Translator: KISSWAM\n"
    "Language-Team: Chinese (Simplified)\n"
    "Language: zh_CN\n"
    "MIME-Version: 1.0\n"
    "Content-Type: text/plain; charset=UTF-8\n"
    "Content-Transfer-Encoding: 8bit\n"
    "Plural-Forms: nplurals=1; plural=0;\n"
).format(dom=DOMAIN, ver=VERSION)

HEADER_POT = (
    "Project-Id-Version: {dom} {ver}\n"
    "POT-Creation-Date: 2026-11-18 10:00+0800\n"
    "MIME-Version: 1.0\n"
    "Content-Type: text/plain; charset=UTF-8\n"
    "Content-Transfer-Encoding: 8bit\n"
).format(dom=DOMAIN, ver=VERSION)

# English identity catalogue. GLPI's Plugin::loadLang (src/Plugin.php:586-598)
# falls back to the *default* language's .mo when the requested language has no
# .mo file. If the default is zh_CN, an en_GB user would otherwise see Chinese.
# Providing en_GB.mo makes the first branch match, so English stays English.
HEADER_EN = (
    "Project-Id-Version: {dom} {ver}\n"
    "Language: en_GB\n"
    "MIME-Version: 1.0\n"
    "Content-Type: text/plain; charset=UTF-8\n"
    "Content-Transfer-Encoding: 8bit\n"
    "Plural-Forms: nplurals=2; plural=(n != 1);\n"
).format(dom=DOMAIN, ver=VERSION)


def po_escape(s: str) -> str:
    return s.replace("\\", "\\\\").replace('"', '\\"').replace("\n", "\\n")


def write_po(path: str, header: str, rows: dict) -> None:
    lines = ['msgid ""', 'msgstr ""']
    for ln in header.splitlines():
        lines.append('"{}"'.format(po_escape(ln + "\n")))
    lines.append("")
    for msgid, msgstr in rows.items():
        lines.append('msgid "{}"'.format(po_escape(msgid)))
        lines.append('msgstr "{}"'.format(po_escape(msgstr)))
        lines.append("")
    with open(path, "w", encoding="utf-8", newline="\n") as f:
        f.write("\n".join(lines))
    print("WROTE", path, os.path.getsize(path), "bytes")


def write_mo(path: str, messages: dict) -> None:
    """Emit a GNU gettext MO binary (little-endian, no hash table)."""
    keys = sorted(messages.keys())
    n = len(keys)
    data_offset = 28 + n * 16
    ids = b""
    id_table = []
    for k in keys:
        kb = k.encode("utf-8")
        id_table.append((len(kb), data_offset + len(ids)))
        ids += kb + b"\x00"
    # strs data begins right after ids data
    strs_base = data_offset + len(ids)
    strs = b""
    str_table = []
    pos = strs_base
    for k in keys:
        vb = messages[k].encode("utf-8")
        str_table.append((len(vb), pos))
        pos += len(vb) + 1
        strs += vb + b"\x00"

    out = bytearray()
    out += struct.pack("<7I", 0x950412DE, 0, n, 28, 28 + n * 8, 0, data_offset)
    for length, offset in id_table:
        out += struct.pack("<2I", length, offset)
    for length, offset in str_table:
        out += struct.pack("<2I", length, offset)
    out += ids
    out += strs
    with open(path, "wb") as f:
        f.write(out)
    print("WROTE", path, os.path.getsize(path), "bytes,", n, "messages")


def verify_mo(path: str, sample: str) -> None:
    """Minimal MO reader to self-check the binary we just wrote."""
    with open(path, "rb") as f:
        data = f.read()
    magic, rev, n, o_off, t_off, hsz, hoff = struct.unpack_from("<7I", data, 0)
    assert magic == 0x950412DE, "bad magic"
    found = None
    for i in range(n):
        ln, off = struct.unpack_from("<2I", data, o_off + i * 8)
        key = data[off:off + ln].decode("utf-8")
        if key == sample:
            tlen, toff = struct.unpack_from("<2I", data, t_off + i * 8)
            found = data[toff:toff + tlen].decode("utf-8")
            break
    print("VERIFY {}: magic=OK messages={} '{}' -> '{}'".format(
        os.path.basename(path), n, sample, found))
    assert found is not None, "sample msgid missing"


def main():
    os.makedirs(LOCALES, exist_ok=True)
    pot_rows = {k: "" for k in MESSAGES}
    write_po(os.path.join(LOCALES, DOMAIN + ".pot"), HEADER_POT, pot_rows)
    write_po(os.path.join(LOCALES, "zh_CN.po"), HEADER_ZH, MESSAGES)
    mo = {"": HEADER_ZH}
    mo.update(MESSAGES)
    zh_mo = os.path.join(LOCALES, "zh_CN.mo")
    write_mo(zh_mo, mo)
    verify_mo(zh_mo, "LDAP server")

    # en_GB: identity translations so English users never inherit zh_CN fallback.
    en = {"": HEADER_EN}
    en.update({k: k for k in MESSAGES})
    en_mo = os.path.join(LOCALES, "en_GB.mo")
    write_mo(en_mo, en)
    verify_mo(en_mo, "LDAP server")


if __name__ == "__main__":
    main()
