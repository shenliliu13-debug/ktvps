# LandCloud 第五步：IDCsmart 原生续费

版本：`0.5.0`  
日期：`2026-12-02`

## 目标

客户继续使用 IDCsmart 原生续费页面和原生账单。模块只把已经付款的续费子项同步到 LandCloud，不新增模块续费入口，不修改 IDCsmart 核心、主题或原表结构。

## 上游接口

```http
POST /services/{id}/renewals
Authorization: Bearer <API Key>
Content-Type: application/json
Idempotency-Key: <16-80 位稳定 ASCII>
User-Agent: LandCloudReseller/1.0
```

请求体为 `{}`。续费使用套餐锁定的 `renewal_price_cents`，一个原周期续费一次。

## 原生流程

1. 原生续费页调用模块 `durationPrice()`。
2. 模块验证产品归属、接口启用、原购买快照、交付绑定、计费周期和币种，返回本站当前商品售价。
3. 客户生成并支付 IDCsmart 原生续费账单。
4. `order_paid` 为每个 LandCloud 原生 `renew` 子项建立一条 `module_landcloud_renewal` 任务。
5. IDCsmart 原生续费回调延长本地 `host.due_time` 后，任务取得本次原生确认的预期到期时间。
6. 定时任务在确认账单已付款、未退款、子项金额一致和本地到期时间已延长后，才提交上游续费。
7. 提交时使用任务创建时生成的稳定幂等键。
8. 有任务 ID 时读取 `GET /tasks/{id}`，无论任务状态如何都以最终 `GET /services/{id}` 为完成依据。
9. 只有上游服务为 `active` 且到期时间达到本次预期后，才更新 `module_landcloud_delivery.expires_at` 并完成任务。

## 安全规则

- 同一原生续费子项唯一一条任务。
- 同一任务只允许首次提交，`attempts` 只从 `0` 变为 `1`。
- 超时、断线、500、503 或无法解析结果时进入 `uncertain`，后续只读核对。
- 提交租约过期时同样进入 `uncertain`，不会再次提交。
- 409 幂等冲突、服务身份错误、套餐变化或预期外到期时间进入人工核实。
- 明确 4xx 拒绝记录为 `failed_confirmed`，不报告续费成功。
- 同一产品出现第二笔已付款续费时，第二笔只记录 `DUPLICATE_PAID_RENEWAL`，不写上游。
- 存在未完成或待核实续费时，原生续费页不再生成新的续费账单。
- 对客页面不显示 LandCloud 品牌、域名、成本、服务 ID、任务 ID 或原始报错。

## 数据表

新增：

```text
module_landcloud_renewal
```

关键唯一约束：

- `item_id`：一个已付款原生续费子项只能有一个任务。
- `request_key`：上游幂等键全局唯一。

关键状态：

```text
awaiting_native
ready
submitting
processing
uncertain
manual_review
failed_confirmed
delivered
```

## 验证

```powershell
php tools/landcloud-validation/step5-renewal-tests.php

$env:LANDCLOUD_STEP5_TEST='1'
php tools/landcloud-validation/step5-integration.php
Remove-Item Env:LANDCLOUD_STEP5_TEST
```

离线测试覆盖规则与 API 解析。数据库联调使用伪造上游，不调用真实续费接口，并在事务中创建临时账单，结束后全部回滚。
