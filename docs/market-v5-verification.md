# 商城 V5 技术验收

2026-12-01 在 Windows、本机 MySQL 8.4 和 Chrome 验证。以下命令按顺序在新的演示测试库执行，库名以 `_test` 结尾。浏览器基址指向同一测试库的 PHP 服务。

| 场景 | 验证入口 | 实测结果 |
| --- | --- | --- |
| COM5-01、02 | `php tests/market_venues.php`、`python tests/market_venues_web.py <base-url>` | 09:59 与 10:00 切换会场，停售商品消失。桌面发布后手机可见；切换外套尺码后可自提门店随之变化。 |
| COM5-03 | `php tests/market_venues.php` | 缺货商品补货，同一批库存重放共一条提醒。退订后再次补货无新增。 |
| COM5-04 | `php tests/market_venues.php`、`php tests/capacity.php venue` | 两个独立 PHP 进程从同一时间屏障提交最后一个活动名额，一人付款成功并落入对应子单，另一人需按普通价重新报价。活动已用额为 1，取消重放只返还一个名额。 |
| COM5-05 | `php tests/market_exchanges.php --browser-fixture`、`python tests/market_exchanges_web.py <base-url>` | 原件 120 元，三种替换件价格为 135、100、120 元。独立回读差价分别为 +15、−20、0 元，三组均只退入一件、发出一件。取消释放预留，原订单行不能重复退款。 |
| COM5-06 | `php tests/venue_funnel.php` | 10 名访客、4 人加购、2 人付款，转化率为 20%。两笔订单拆成三张子单。付款重放未增单，补收的 15 元单列，过期点击及前一会场均无新增成交。 |
| COM5-07 | `python tests/market_journey_web.py <base-url>` | 从桌面发布的同一会场进入，手机买家订阅并收到新的站内提醒，在两家店一次结算。按原单号核到两张子单、换货的两段运单、其中一家店铺的 15 元差价和对应账单行。 |
| COM5-08 | 换货业务及浏览器测试、经营漏斗测试 | 独立模拟渠道成功后退出进程，另起 PHP 进程查单恢复。实收共 15 元，替换件仅出库一次。另一家店读详情返回 404，指定他店读取报表返回 403。 |

浏览器验收使用 390 px 手机视口及独立桌面会话。资金来自本地演示渠道，物流签收使用本地签名回调。生产渠道需具备换货差价的收款、退还或查单适配。报表按 UTC 访问日选人群，付款归给此前七天内最后一次有效会场点击，汇总参展店铺子单的金额和后续已入账的售后流水。

## 重跑顺序

1. 在演示环境开启 `APP_DEMO=1`，设置随机生成、至少 32 字节的 `COMMERCE_SANDBOX_SHIPPING_SECRET`，让 CLI 和 Web 连接同一个全新测试库。执行 `php bin/commerce.php migrate` 和 `php bin/commerce.php seed`。
2. 依次运行 `tests/market_venues.php`、`tests/market_venues_web.py`、`tests/market_exchanges.php --browser-fixture`、`tests/market_exchanges_web.py`、`tests/market_journey_web.py`、`tests/venue_funnel.php`、`tests/capacity.php venue`。Python 脚本接收本地 Web 基址。跨店剧本沿用前面桌面运营发布的会场与已上架的替换件。

## V4 升级与恢复

从 V4 提交 `665512eef6eda1d99ceee753d27a7fe38e01d86f` 建库并运行 `tests/market_v4_upgrade.php seed <V4源码目录> <摘要文件>`，生成已支付的混合履约单和占用库存的待付款单。备份使用 MySQL 8.4.13 的 `mysqldump --single-transaction --hex-blob`。本次备份 SHA-256 为 `4EA00404D76DE048F056BA4F8C06F452357B5291E8F8310D3FCB2BDB63EE8172`。

原库执行 V5 迁移，再运行脚本的 `resume` 阶段并指定 V5 源码目录。将同一备份恢复至第二个空库，用 V4 源码执行 `restored` 阶段。两次均逐表比对 71 张 V4 业务表的行内容摘要、核销原提货单、按原金额续付待付单。独立测试库执行原有集成回归 621 项、混合履约回归 24 项。

V4 店面浏览器回归 `python tests/storefront_web.py <base-url>` 在新的演示库中验证了店面发布和权限、手机筛选、SKU 图片及 190 元混合结算。V5 最后一轮跨店样例为订单 #7、北仓子单 #7、换货 #10；并发样例中两名买家的起跑偏移分别为 7.859 和 7.997 毫秒，最终使用一个活动名额。
