# ktvps

KT 供应商 IDCsmart 模块发布仓库。

当前版本：`0.7.12`

## 安装包

- [landcloud-0.7.12.zip](release/landcloud-0.7.12.zip)
- SHA-256：`CC8BB7259AC2333FD21A82E141C26B28ADAA042A0005D4E4BAE603BE89E040FE`

安装包包含以下两个目录：

- `public/plugins/server/landcloud/`
- `public/plugins/addon/landcloud_manager/`

## 功能

- 将 KT 上游套餐导入为 IDCsmart 原生商品。
- 客户使用 IDCsmart 原生商品页、购物车、订单、续费和产品详情。
- 付款后通过持久任务采购上游服务器，并同步状态、到期时间、连接资料和库存。
- 使用 IDCsmart 原生 OS 配置显示 Debian 13 图标和版本。
- 支持开机、关机、重启、改密、重装、VNC、取消和自动续费。

## 发布记录

详细变更与回滚说明见 [docs/landcloud/](docs/landcloud/)。
