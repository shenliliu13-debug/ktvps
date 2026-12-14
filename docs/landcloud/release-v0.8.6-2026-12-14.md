# KT产品对接 v0.8.6

## 本次修复

- 修复正式站购物车使用同源 iframe 时，“购买配置”切换后 CPU、内存和配置预览不同步的问题。
- CPU、内存继续使用 IDCsmart 原生配置项展示，但只能跟随“购买配置”变化，不能单独拼出上游不存在的组合。
- 上游只有 `1 核 / 1 GB` 和 `2 核 / 4 GB` 时，购物车不再允许形成 `2 核 / 1 GB`。
- 同时支持父页面配置区域和同源 iframe 配置区域，并在 iframe 加载、Vue 重绘和配置切换后重新同步。
- 不修改 IDCsmart 核心、主题或购物车模板。

## 原因

正式站商品页把原生配置区域放在 `goods_embed.htm` 的同源 iframe 中。旧版同步脚本只查询父页面，因此找不到 iframe 内的 CPU、内存和价格预览，导致原生下拉仍能单独选择。

正式站数据库核对结果：

- 商品 `#118` 的“购买配置”只包含“基础配置（1 核 / 1 GB）”和“2 核 / 4 GB”。
- CPU、内存选项用于原生展示，价格均为零。
- 真实购买配置、价格和上游下单仍由原生“购买配置”选项决定。

## 验收

- JavaScript 语法检查通过。
- `LandCloud compute preset tests passed`。
- `LandCloud upgrade tests passed`。
- 正式站 iframe 中的 CPU、内存下拉锁定。
- 选择“基础配置”显示 `1 核 / 1 GB`。
- 选择“2 核 / 4 GB”同时显示 `2 核 / 4 GB`。
- 无法形成上游不存在的 `2 核 / 1 GB`。

## 安装与回滚

- 安装包：`release/landcloud-0.8.6.zip`
- SHA-256：`D12695AC282A3779358A8C434324E633726DDC3D838C182A390DA5F3BABD869E`
- 解压覆盖以下两个目录：

```text
public/plugins/server/landcloud/
public/plugins/addon/landcloud_manager/
```

- 上一版发布包为 `landcloud-0.8.5.zip`。
