# MusePay for WooCommerce

`woocommerce` 是 `musepay-plugin` 工程下的 WordPress/WooCommerce 支付插件子目录，不放在 `musepay-trade-center` 内。插件通过 trade-center 开放接口创建支付订单、跳转 MusePay 收银台，并通过回调和主动查单同步 WooCommerce 订单状态。

> 注意：`musepay-plugin` 是独立插件仓库，WooCommerce 插件代码统一放在 `woocommerce/` 子目录，方便后续继续增加 Shopify、Magento 等其它平台插件。

## 当前定位

第一版是 MVP：

- 默认使用 `payment_method=on_line`。
- 调用 `POST /v1/order/pay` 创建 MusePay 支付单。
- 使用返回的 `checkout_url` 跳转 MusePay 收银台。
- 通过 `/?wc-api=musepay` 接收 MusePay 异步通知。
- 通过 `POST /v1/order/query` 做 return_url 兜底查询和 WP-Cron 补偿查询。
- 暂不支持 WooCommerce 后台自动退款。

## 目录结构

```text
musepay-plugin/
└── woocommerce/
    ├── musepay-woocommerce-plugin.php   # WordPress 插件入口
    ├── includes/
    │   ├── class-musepay-plugin.php     # 插件启动、hook、定时任务注册
    │   ├── class-wc-gateway-musepay.php # WooCommerce Payment Gateway
    │   ├── class-musepay-api-client.php # trade-center OpenAPI client
    │   ├── class-musepay-signer.php     # 请求签名与回调验签
    │   ├── class-musepay-order-sync.php # 回调、查单、状态映射
    │   └── class-musepay-logger.php     # WooCommerce 日志封装与脱敏
    └── README.md
```

## trade-center 接口映射

### 创建支付单

```http
POST /v1/order/pay
Content-Type: application/json
```

公共字段：

- `partner_id`
- `sign_type`
- `timestamp`
- `nonce`
- `sign`

业务字段：

- `request_id`：插件生成，格式为 `wc_{site_hash}_{order_id}_{attempt}`。
- `currency`：WooCommerce 订单币种。
- `pay_currency`：后台可选配置。
- `amount`：WooCommerce 订单总金额。
- `payment_method`：默认 `on_line`。
- `product_name`：订单商品摘要。
- `customer_ref_id`：WooCommerce customer id 或 guest 标识。
- `email`：billing email。
- `customer`：买家信息 JSON 字符串。
- `notify_url`：`https://merchant.com/?wc-api=musepay`。
- `return_url`：WooCommerce thank-you URL。

### 查询订单

```http
POST /v1/order/query
Content-Type: application/json
```

业务字段：

- `request_id`
- `order_no`，可选但插件会尽量传入。

## WooCommerce 状态映射

只把 MusePay `status=99` 作为支付成功。

| MusePay status | WooCommerce 行为 |
| --- | --- |
| `99` | 调用 `payment_complete()` |
| `44` | 未支付订单标记 `failed` |
| `88` | 未支付订单标记 `cancelled` |
| `11`/`22`/`33`/`120` | 保持 pending/on-hold，等待回调或补偿查询 |

如果 WooCommerce 订单已经 paid，后续再收到失败/关闭通知不会降级订单，只会写订单 note 和日志。

## 后台配置

WooCommerce 后台启用 MusePay 后，需要配置：

- API Base URL：trade-center 对外访问地址。
- Partner ID：商户号。
- Sign Type：`RSA2`、`RSA`、`HMAC_SHA256` 或 `MD5`。
- Private Key：RSA/RSA2 请求签名私钥。
- Webhook Public Key：MusePay 回调验签公钥。
- HMAC/MD5 Secret：HMAC 或 MD5 的共享密钥。
- Pay Currency：可选，例如 `USDT`。
- Payment Method：MVP 推荐 `on_line`。
- Debug Log：联调时开启，生产环境建议关闭。

## 安全策略

- 每次请求都会生成新的 `timestamp` 和 `nonce`，避免触发 trade-center 60 秒 nonce 去重。
- 请求签名默认规则：排除 `sign`，跳过 null/空字符串，字段名升序，`key=value` 用 `&` 拼接。
- 回调必须验签；没有验签密钥时拒绝处理。
- 回调必须校验 `partner_id`、`request_id`、`order_no`、金额、币种。
- 日志会脱敏 `sign`、密钥、nonce 等敏感字段。

> 注意：签名拼接规则需要和 trade-center `MapUtils.joinMap()` 的正式对外文档保持一致。当前插件实现的是可执行默认规则，联调时如发现差异，应优先以服务端文档为准调整 `MusePay_Signer::canonicalize()`。

## 安装方式

开发环境可将整个目录复制或软链到 WordPress：

```bash
ln -s /path/to/musepay-plugin/woocommerce /path/to/wordpress/wp-content/plugins/musepay-woocommerce-plugin
```

然后在 WordPress 后台启用插件，并到 WooCommerce 支付设置中启用 MusePay。

## 验证清单

1. PHP 语法检查：
   - `php -l musepay-woocommerce-plugin.php`
   - `find includes -name '*.php' -print0 | xargs -0 -n1 php -l`
2. WooCommerce 后台能看到 MusePay 支付方式。
3. 下单后插件调用 `/v1/order/pay` 并跳转 `checkout_url`。
4. MusePay 成功回调后 WooCommerce 订单变成 paid。
5. 重复回调不重复触发 `payment_complete()`。
6. 用户 return_url 先返回时，插件能调用 `/v1/order/query` 兜底。
7. nonce 重复、签名错误、金额不匹配时不更新订单。

本地当前环境未安装 `php` CLI，无法在 workspace 内直接执行 `php -l`。如需验证语法，请在有 PHP 的 WordPress 开发环境执行上述检查命令。

## 后续建议

- 补齐 trade-center 签名、回调 ACK、状态码、币种/渠道文档。
- 增加重新获取 checkout URL 的开放接口。
- 增加退款和退款查询开放接口后，再接 WooCommerce refund API。
- 增加支付能力查询接口后，再完善 `direct` 渠道 UI。
