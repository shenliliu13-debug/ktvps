# KT产品对接 v0.6.0

发布日期：`2026-12-04`

本版采用唯一导入路径：选择供应商套餐后，直接生成 IDCsmart 原生商品。商品绑定 `idcsmart_common`，商品详情、配置、加入购物车、购物车、结账、订单、主机、到期和续费全部使用 IDCsmart 原生页面。不修改 IDCsmart 核心代码、客户主题或购物车模板。

## 版本

| 组件 | 版本 |
| --- | --- |
| 服务模块 `public/plugins/server/landcloud` | `0.6.0` |
| 后台入口 `public/plugins/addon/landcloud_manager` | `0.6.0` |

安装包只包含以上两个目录。旧的资源适配器、私有商品页、私有报价和旧后台入口不再保留。

## 导入流程

1. 在 IDCsmart 接口管理中添加并启用 KT 供应商接口。
2. 打开“KT产品对接”，选择供应商。
3. 选择上游商品组和本站二级商品分组。
4. 勾选套餐，填写本站商品名和售价。
5. 确认导入后，直接生成 IDCsmart 原生商品和原生规格、周期、价格。

重复导入同一供应商套餐时返回已有商品，不重复创建。商品名称、售价、规格和上下架状态可在 IDCsmart 原生商品管理中继续编辑。

## 本版能力

- 上游套餐直接生成 `idcsmart_common` 原生商品。
- 原生商品创建 CPU、内存、硬盘、带宽、流量、地区和计费周期配置。
- 原生购物车、结账、订单和续费。
- 付款前冻结上游套餐、周期、成本与本站售价。
- 付款后持久化采购、轮询、交付和到期同步。
- 零库存仍允许导入和下单付款，付款后等待上游补货。
- 到期时间异常检测和原生续费幂等处理。
- 不向客户展示供应商名称、域名、成本、订单号或服务 ID。

## 部署

1. 备份以下两个目录：

```text
public/plugins/server/landcloud
public/plugins/addon/landcloud_manager
```

2. 使用发布包覆盖这两个目录。
3. 如果站点仍有旧资源适配器目录，可在停用后删除。
4. 进入 IDCsmart 接口管理，关闭“上下游专用”并保存 KT 供应商接口。
5. 在 IDCsmart 网站根目录配置每 5 分钟执行一次的计划任务：`php cron/cron.php`。
6. 打开“KT产品对接”，确认页面显示 `v0.6.0`。

数据库只需保留直接原生导入所需的 `module_landcloud_` 表。本地开发站中的旧测试商品、预览记录和历史映射可以直接清除，不参与新流程。

计划任务必须保持运行。付款后的上游下单、开通状态轮询、交付、续费和到期异常任务都由 IDCsmart 原生五分钟任务继续推进；计划任务停止时，订单会停留在“开通中”。

## 发布前检查

```powershell
php tools/landcloud-validation/step1-tests.php
php tools/landcloud-validation/step3-api-tests.php
php tools/landcloud-validation/step4-expiry-tests.php
php tools/landcloud-validation/step5-renewal-tests.php
php tools/landcloud-validation/release-readiness-tests.php
$env:LANDCLOUD_DIRECT_IMPORT_TEST='1'
php tools/landcloud-validation/direct-native-import-tests.php
Remove-Item Env:LANDCLOUD_DIRECT_IMPORT_TEST
$env:LANDCLOUD_STEP3_TEST='1'
php tools/landcloud-validation/step3-integration.php
Remove-Item Env:LANDCLOUD_STEP3_TEST
node --check public/plugins/addon/landcloud_manager/template/admin/manager.js
```

联调使用模拟上游和数据库事务回滚，不调用真实采购、扣费或续费接口。

安装包构建后执行：

```powershell
php tools/landcloud-validation/release-package-audit.php release/landcloud-0.6.0.zip
```

检查项包括 ZIP 路径穿越、越界目录、缺失关键文件、版本和私钥泄露。

本次安装包已通过审计：

```text
文件数：39
SHA-256：1B53F1D24B3FF764C8C22E5E33D33336058DAB581F247289767D9C42C669DD0B
```

## 当前边界

- 暂停、恢复、删除、重装、开关机和 VNC 尚未接通。
- 不修改 IDCsmart 核心代码。
- 前端发布状态以实际测试结果和安装包 SHA-256 为准。
