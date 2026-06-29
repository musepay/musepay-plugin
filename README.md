# MusePay Plugin

`musepay-plugin` 是 MusePay 对外插件的独立工程仓库，用于统一管理不同平台的插件实现。

## 目录结构

```text
musepay-plugin/
└── woocommerce/        # WordPress / WooCommerce 支付插件
```

## 当前子工程

- `woocommerce/`：通过 MusePay trade-center 开放接口，为 WooCommerce 提供收银台跳转支付能力。

## 开发约定

- 各平台插件放在独立子目录中，避免不同生态的构建产物、依赖和发布包互相影响。
- 子目录内保留各自的 README、入口文件和忽略规则。
- 发布某个平台插件时，优先在对应子目录内完成语法检查、打包和联调验证。
