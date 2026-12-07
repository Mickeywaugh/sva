# SymfonyVueAdmin

## 项目简介

SymfonyVueAdmin 是一套基于 **Symfony 8.1** 后端框架 + **Vue 3** 前端框架 + **Element-Plus** UI 组件库开发的前后端分离式后台管理模板。该项目由 Mickeywaugh 开发维护，提供完整的用户管理、角色权限、部门组织、系统配置等核心功能。

**演示站点**: [https://www.mickeywu.cc:8101](https://www.mickeywu.cc:8101)

## 项目特色

- **前后端分离架构**：前端 Vue 3 + Vite + TypeScript，后端 Symfony 8.1
- **完善的用户权限体系**：基于 JWT 认证，支持角色、菜单、按钮级权限控制
- **完整的系统管理模块**：用户管理、角色管理、部门管理、菜单管理、字典管理、系统配置、API管理、操作日志等
- **实时通知系统**：基于 Server-Sent Events (SSE) 和 Mercure 实现实时推送
- **多语言支持**：内置中文、英文国际化方案
- **暗色主题**：支持亮色/暗色主题切换
- **响应式布局**：支持多种布局模式（左侧菜单、顶部菜单、混合布局）

## 软件架构

```
sva/
├── vea/   # 前端项目 (Vue 3 + Vite + TypeScript + Element-Plus)
└── api/   # 后端项目 (Symfony 8.1 + PHP 8.1+)
```

### 前端技术栈

- Vue 3 + Composition API
- Vite (构建工具)
- TypeScript
- Element-Plus (UI 组件库)
- Pinia (状态管理)
- Vue Router (路由管理)
- Vue i18n (国际化)
- ECharts (图表)
- WangEditor (富文本编辑器)

### 后端技术栈

- Symfony 8.1
- PHP 8.1+
- Doctrine (ORM)
- LexikJWTAuthentication (JWT 认证)
- Mercure (实时推送)
- MySQL (数据库)
- Redis (缓存)

## 环境准备

### 前端环境

- Node.js 18+
- pnpm (推荐) 或 npm 或 yarn

### 后端环境

- PHP 8.1+
- Composer
- MySQL 5.7+
- Redis (可选，用于缓存和实时推送)

## 项目启动

### 1. 克隆代码

```bash
git clone https://gitee.com/mickeywaugh/sva.git
cd sva
```

### 2. 安装前端依赖

```bash
cd vea
pnpm install
```

### 3. 安装后端依赖

```bash
cd api
composer install
```

### 4. 配置环境变量

复制环境配置文件：

```bash
# 后端配置
cp api/.env.example api/.env
```

编辑 `api/.env` 文件，配置数据库连接等信息。

### 5. 生成 JWT 密钥

```bash
cd api
php bin/console lexik:jwt:generate-keypair
```

### 6. 导入数据库

导入 `mysql/sva.sql` 文件到 MySQL 数据库。

### 7. 启动项目

**开发环境：**

```bash
# 启动 Symfony 后端 (HTTP 协议)
cd api
symfony server:start -d --listen=0.0.0.0:8000 --no-tls=true

# 启动 Vue 开发服务器
cd vea
pnpm run dev
```

**生产环境：**

```bash
# 1. 启动 Symfony (HTTPS 协议)
cd api
symfony server:start -d --listen=0.0.0.0:8000

# 2. 编译前端代码
cd vea
pnpm run build
# 或使用构建脚本
sh build.sh

# 3. 将 dist/ 目录下所有文件部署到 Web 服务器（Nginx/Apache）站点目录
```

## 配置文件说明

| 配置文件 | 用途 |
|---------|------|
| `api/.env` | Symfony 生产环境配置（数据库连接等） |
| `api/.env.example` | Symfony 环境配置样例 |
| `vea/.env.development` | Vue 开发环境配置 |
| `vea/.env.production` | Vue 生产环境配置 |

## 系统模块

### 核心功能模块

- **用户管理**：用户的增删改查、密码重置、头像上传、角色分配
- **角色管理**：角色权限配置、菜单授权
- **部门管理**：组织架构树形管理
- **菜单管理**：动态菜单配置、路由权限控制
- **字典管理**：系统字典数据维护
- **系统配置**：系统参数配置
- **操作日志**：记录用户操作行为
- **API 管理**：接口文档同步、接口测试

### 实时功能

- **在线用户统计**：实时显示在线用户数量
- **系统通知**：通过 SSE 实时推送通知
- **字典同步**：字典数据变更实时同步

## 项目文档

更多详细文档请访问项目主页或查看各模块对应的 Vue 组件源码。

## 提交规范

本项目遵循 Conventional Commits 规范：

- `✨ feat`: 新功能
- `🐛 fix`: Bug 修复
- `♻️ refactor`: 代码重构
- `📦️ build`: 构建相关
- `⚙️ ci`: CI 配置
- `⬆️ chore`: 依赖更新
- `🚀 pref`: 性能优化

## 交流讨论

如有问题或建议，欢迎提交 Issue 或 Pull Request。

---

**License**: MIT License