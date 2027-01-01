# 自建含简体中文的 ServerOS 社区版镜像

源码基于 `serveroshq/panel` 的日期发行版本（当前同步至 `v2026.12.31.1` 及之后的上游 `main` 更新），沿用上游简体中文翻译，
并为网站目录、服务链接和监控等定制功能补充译文。
本 fork 通过 `.github/workflows/community-image.yml` 构建公开社区版，
不需要上游的 `COMPOSER_AUTH`，不包含私有 `serveroshq/panel-ee`。

## 重新构建

在 GitHub 的 Actions 中选择 **Community image with Chinese**，点击
**Run workflow**，并填写本次同步对应的上游日期版本号（`YYYY.MM.DD` 格式，当前默认 `2026.12.31.1`）。
先将需要的上游变更同步到本 fork，再运行构建。工作流不会定时构建，
也不会连接或更新任何现有服务器。

构建使用上游 Dockerfile，自带其固定版本的 gateway。
AMD64、ARM64 分别使用原生 GitHub runner；每个镜像检查中文翻译、
社区版依赖、前端资源、Laravel 启动和 gateway 可执行文件后才推送。
全部成功后发布包含两种架构的统一镜像。

## 镜像地址

```text
ghcr.io/sduliu/serveros-panel:zh-main
ghcr.io/sduliu/serveros-panel:sha-<完整 Git commit SHA>
ghcr.io/sduliu/serveros-panel:<上游版本号，例如 2026.12.31.1>
```

`zh-main` 随手动成功构建更新；`sha-...` 标明本次构建对应的源码。
上游版本号 tag（例如 `2026.12.31.1`）让 `serveros-panel upgrade` 能按面板
提示的版本安全升级；镜像内 `/app/VERSION` 也是这个版本号。它仍是
包含自研补丁的个人社区版构建，不是上游正式发行版本。
包如果仍为 Private，需要登录 GHCR 拉取，或由包所有者调整可见性。

## 使用方式

新安装可以使用上游安装器的 `--image` 和 `--version` 参数选择镜像。
已有安装在 `/opt/serveros/.env` 中设置：

```dotenv
SERVEROS_IMAGE=ghcr.io/sduliu/serveros-panel:sha-<完整 Git commit SHA>
```

使用安装器时，镜像名和版本分开传递，例如
`--image=ghcr.io/sduliu/serveros-panel --version=zh-main`。
具体更新前先检查现有安装版本和备份。
本文不执行升级，也不替代有数据业务的迁移核查。
登录后在账户菜单选择 **Language → 简体中文**。
未翻译文本和 MCP 工具说明可能仍显示英文。
