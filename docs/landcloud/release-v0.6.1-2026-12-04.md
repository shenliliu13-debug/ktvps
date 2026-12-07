# KT产品对接 v0.6.1

发布日期：`2026-12-04`

本版修复上游已明确开通失败，但 IDCsmart 客户产品详情顶部仍显示“开通中”的问题。

导入流程保持不变：上游套餐直接生成 IDCsmart 原生商品，商品配置、购物车、结账、订单和续费继续使用 IDCsmart 原生能力。

## 原因

IDCsmart 原生前台会把 `Failed` 临时显示为 `Pending`，用于普通服务器模块的开通流程展示。KT 商品使用 `idcsmart_common` 原生商品，因此数据库和采购任务已经是失败状态时，客户页仍可能显示“开通中”。

## 修复

- 仅在 KT 原生商品详情页启用状态兼容。
- 仅当当前登录客户拥有该实例，且采购任务状态为 `failed_confirmed` 时启用。
- 使用 IDCsmart 官方 `clientarea_view_append` 插件钩子加载模块脚本。
- 将原生顶部标签修正为 `Failed` 和“开通失败”。
- 不修改 IDCsmart 核心代码、客户主题、原生产品模板或购物车模板。
- 脚本为幂等更新，不会反复写入 DOM，也不会影响其他产品或正常状态。

## 部署

1. 备份以下目录：

```text
public/plugins/server/landcloud
public/plugins/addon/landcloud_manager
```

2. 使用 `landcloud-0.6.1.zip` 覆盖上述目录。
3. 清理 IDCsmart 运行缓存。
4. 刷新失败订单的原生产品详情页，确认顶部显示“开通失败”。

## 验收

- 采购状态为 `failed_confirmed` 时，产品详情顶部显示“开通失败”。
- 正常、开通中、已开通或暂停的产品不受影响。
- 未登录或其他客户访问时不会加载该实例的状态修正。
- 页面不存在持续 DOM 变更，不会造成浏览器标签卡顿。
- `php tools/landcloud-validation/release-readiness-tests.php` 全部通过。
- `node --check public/plugins/server/landcloud/template/clientarea/status-fix.js` 通过。

## 安装包

```text
release/landcloud-0.6.1.zip
SHA-256：9D90FC8CD695E54EE1A930CD2C323CDDBFCD5797B3D49AC8576CAB5F5FB66B70
```
