# KT产品对接 v0.8.5

## 本次修复

- 修复正式站升级到 `v0.8.4` 后“会员中心菜单”仍只显示占位项的问题。
- 后台样式和脚本缓存参数改为跟随当前模块版本，避免浏览器继续使用旧版 `manager.js`。
- 保留原有的可选原生菜单和“新建云服务器菜单”功能，不修改 IDCsmart 核心、主题或购物车模板。

## 原因

正式站磁盘中的 `v0.8.4` 脚本已经是新版，但静态资源缓存参数仍为旧值，且 Nginx 对脚本设置了 12 小时缓存。浏览器因此继续执行不含菜单渲染逻辑的旧脚本。

## 验收

- 菜单绑定回归测试会检查后台脚本和样式缓存参数必须等于当前模块版本。
- 全部 LandCloud 回归测试、PHP/JavaScript 语法检查和 `git diff --check` 通过。
- 本机站刷新后台后应显示“新建云服务器菜单”和可用的原生会员中心菜单。

## 安装与回滚

- 安装包：`release/landcloud-0.8.5.zip`
- SHA-256：`856E818393F925D09B41F4782C123C18786FF6EB2DE4887EF1D7C6E35B7AA44E`
- 解压覆盖以下两个目录：

```text
public/plugins/server/landcloud/
public/plugins/addon/landcloud_manager/
```

- 上一版发布包为 `landcloud-0.8.4.zip`。
