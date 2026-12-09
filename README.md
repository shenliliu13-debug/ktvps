# ktvps

KT 供应商 IDCsmart 模块发布仓库。

当前版本：`0.8.2`

换电脑、继续开发、部署和了解未完成事项，请先阅读 [HANDOFF.md](HANDOFF.md)。

## 安装包

- [landcloud-0.8.2.zip](release/landcloud-0.8.2.zip)
- SHA-256：`B244AB2100B6AB0DB437736550DD691233E68F952810A8C479283C0705739035`

安装包包含以下两个目录：

- `public/plugins/server/landcloud/`
- `public/plugins/addon/landcloud_manager/`

## 功能

- 将 KT 上游套餐导入为 IDCsmart 原生商品。
- 客户使用 IDCsmart 原生商品页、购物车、订单、续费和产品详情。
- 修改会员中心导航后，会自动把有效 KT 商品恢复到“云服务器”菜单。
- 付款后通过持久任务采购上游服务器，并同步状态、到期时间、连接资料和库存。
- 下游续费付款后自动提交上游续费；未完成续费时禁止“拉取信息”回滚到期时间。
- 后台可填写已有上游服务编号并拉取绑定；自定义标示保存后不会被详情刷新或拉取失败覆盖。
- 使用 IDCsmart 原生 OS 配置显示 Debian 13 图标和版本。
- 新购时可选择上游开放的 CPU/内存配置，已有实例可通过 IDCsmart 原生升级流程升级。
- 支持开机、关机、重启、改密、重装、VNC、取消和自动续费。
- 后台每 30 分钟自动检测 GitHub 新版本，并支持超级管理员手动上传 ZIP 安装包更新。
- 在线和手动更新都会先校验包结构、备份两个模块目录；安装失败自动回滚。

## 发布记录

详细变更与回滚说明见 [docs/landcloud/](docs/landcloud/)。
