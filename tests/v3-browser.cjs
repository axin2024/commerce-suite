'use strict';

const assert = require('node:assert/strict');
const { randomUUID } = require('node:crypto');
const { execFileSync } = require('node:child_process');
const { join } = require('node:path');
const { chromium } = require(process.env.COMMERCE_TEST_PLAYWRIGHT || 'playwright');

const origin = new URL(process.argv[2]);
if (!['127.0.0.1', 'localhost', '[::1]'].includes(origin.hostname)) throw new Error('Use a local demo instance.');
const evidence = process.env.COMMERCE_TEST_EVIDENCE;
const shops = ['北仓选物', '池畔工房'];

async function tabTo(page, target) {
  for (let i = 0; i < 85; i++) {
    if (await target.evaluate(node => document.activeElement === node)) return;
    await page.keyboard.press('Tab');
  }
  throw new Error(`Keyboard could not reach ${await target.evaluate(node => node.outerHTML)}`);
}

async function press(page, target, key = 'Enter') {
  await tabTo(page, target);
  await page.keyboard.press(key);
}

async function type(page, target, value) {
  await tabTo(page, target);
  await page.keyboard.press('Control+a');
  await page.keyboard.insertText(value);
}

async function screenshot(locator, name, width) {
  if (evidence) await locator.screenshot({path: join(evidence, `${name}-${width}.png`)});
}

async function fit(page) {
  assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
}

async function signIn(page, email, password, register = false, shopName = '') {
  page.setDefaultTimeout(9000);
  await page.goto(new URL('/?page=account', origin).href);
  const form = page.getByRole('heading', {name: register ? '注册' : '登录', exact: true}).locator('..');
  await type(page, form.getByLabel('邮箱'), email);
  await type(page, form.getByLabel('密码'), password);
  if (shopName) await type(page, form.getByLabel(/^店铺名称/), shopName);
  await Promise.all([page.waitForNavigation(), press(page, form.getByRole('button', {name: register ? '创建账号' : '登录', exact: true}))]);
  await page.goto(new URL('/?page=account', origin).href);
  await page.getByRole('heading', {name: email, exact: true}).waitFor();
}

async function searchForSku(page, sku) {
  const navigation = page.getByRole('navigation', {name: '主导航'});
  await press(page, navigation.getByRole('link', {name: '商品目录', exact: true}));
  await type(page, page.getByRole('textbox', {name: '搜索商品名称、规格或 SKU', exact: true}), sku);
  await Promise.all([
    page.waitForURL(url => url.searchParams.get('q') === sku),
    press(page, page.getByRole('button', {name: '搜索', exact: true})),
  ]);
}

async function checkout(page, width) {
  await signIn(page, `checkout-${randomUUID()}@example.test`, 'CommerceFixture-2026', true);
  for (const sku of ['NORTH-01', 'POND-01']) {
    await searchForSku(page, sku);
    await press(page, page.getByRole('button', {name: '加入购物车', exact: true}));
  }
  await press(page, page.getByRole('link', {name: /^购物车/}));
  await page.getByText('已选 2 件 · 2 家店铺 · 商品标价小计 ¥200.00', {exact: true}).waitFor();
  for (const shop of shops) await page.getByRole('region', {name: shop, exact: true}).waitFor();
  await fit(page);
  const panel = page.getByRole('region', {name: '结算', exact: true});
  await type(page, panel.getByLabel('配送地址'), '测试配送地址');
  await press(page, panel.getByRole('button', {name: '计算费用', exact: true}));
  await panel.getByRole('heading', {name: '确认订单金额'}).waitFor();
  assert.deepEqual(await panel.locator('.shop-cost').allTextContents().then(values => values.map(value => value.trim().replace(/\s+/g, ' '))),
    ['北仓选物 ¥128.00 含运费 ¥8.00', '池畔工房 ¥88.00 含运费 ¥8.00']);
  await panel.getByText('¥216.00', {exact: true}).waitFor();
  await screenshot(panel, 'checkout', width);
  await press(page, panel.getByRole('button', {name: '确认订单', exact: true}));
  const order = page.locator('article.order');
  await order.getByText('¥216.00', {exact: true}).waitFor();
  await order.getByText('配送运费 ¥16.00', {exact: true}).waitFor();
  const split = [];
  for (const [shop, amount] of [[shops[0], '¥128.00'], [shops[1], '¥88.00']]) {
    const child = order.getByRole('heading', {name: new RegExp('^' + shop)}).locator('../..');
    await child.getByText(amount, {exact: true}).waitFor();
    split.push((await child.getByText(/子订单 #\d+ · 含运费 ¥8\.00/).innerText()).match(/#(\d+)/)[1]);
  }
  assert.notEqual(split[0], split[1]);
  await press(page, order.getByRole('button', {name: '模拟支付', exact: true}));
  await order.getByRole('heading', {name: /订单 #\d+ 已付款/}).waitFor();
  await fit(page);
  await screenshot(order, 'paid-order', width);
  return {width, goods: 20000, freight: 1600, paid: 21600, shop_totals: [12800, 8800], child_orders: split};
}

async function changedQuantity(page, width) {
  await signIn(page, `change-${randomUUID()}@example.test`, 'CommerceFixture-2026', true);
  await searchForSku(page, 'NORTH-01');
  await press(page, page.getByRole('button', {name: '加入购物车', exact: true}));
  await press(page, page.getByRole('link', {name: /^购物车/}));
  const panel = page.getByRole('region', {name: '结算', exact: true});
  await page.getByLabel('履约方式').selectOption('store');
  const pickup = panel.getByLabel('北仓选物自提门店');
  const store = await pickup.locator('option').filter({hasText: '北仓河畔店'}).getAttribute('value');
  await pickup.selectOption(store);
  const calculate = panel.getByRole('button', {name: '计算费用', exact: true});
  const confirm = panel.getByRole('button', {name: '确认订单', exact: true});
  await press(page, calculate);
  await panel.getByText('¥120.00', {exact: true}).last().waitFor();
  const oldToken = await panel.locator('[name="token"]').inputValue();
  const quantity = page.getByRole('spinbutton', {name: '购买数量，填 0 移除'});
  await type(page, quantity, '2');
  await press(page, page.getByRole('button', {name: '更新', exact: true}));
  await panel.getByRole('status').filter({hasText: '原应付 ¥120.00 已失效'}).waitFor();
  assert.equal(await confirm.count(), 0);
  assert.equal(await quantity.inputValue(), '2');
  assert.equal(await pickup.inputValue(), store);
  await fit(page);
  await screenshot(panel, 'stale-quote', width);
  await press(page, calculate);
  await panel.locator('dd.checkout-total').getByText('¥240.00', {exact: true}).waitFor();
  assert.notEqual(await panel.locator('[name="token"]').inputValue(), oldToken);
  assert.equal(await pickup.inputValue(), store);
  return {width, old_total: 12000, updated_total: 24000, quantity: 2, pickup: '北仓河畔店'};
}

async function seedCouponRules(browser) {
  const page = await browser.newPage();
  const expires = new Date(Date.now() + 86_400_000).toISOString().slice(0, 16);
  const coupons = [
    {code:'v3-general-coupon', name:'两店满 150 减 12', threshold:'150', category:'全场'},
    {code:'v3-threshold-coupon', name:'两店满 260 减 12', threshold:'260', category:'全场'},
    {code:'v3-bags-coupon', name:'箱包跨店券', threshold:'100', category:'箱包'},
  ];
  try {
    await signIn(page, 'admin@example.test', 'CommerceDemo-2026');
    await page.goto(new URL('/?page=platform#marketing', origin).href);
    const editor = page.locator('details').filter({has: page.locator('summary', {hasText:'发布跨店活动'})});
    for (const coupon of coupons) {
      await press(page, editor.locator('summary'));
      await editor.getByLabel('活动编号').fill(coupon.code);
      await editor.getByLabel('活动名称').fill(coupon.name);
      await editor.getByLabel('门槛（元）').fill(coupon.threshold);
      await editor.getByLabel('固定减免或优惠上限（元）').fill('12');
      await editor.getByLabel('活动分类').selectOption({label:coupon.category});
      await editor.getByLabel('结束时间（UTC，选填）').fill(expires);
      await Promise.all([page.waitForNavigation(), press(page, editor.getByRole('button', {name:'发布活动', exact:true}))]);
      await page.locator('#marketing .record').getByText(coupon.name, {exact:true}).waitFor();
    }
  } finally {
    await page.context().close();
  }
  return {coupons, expires:expires.replace('T', ' ') + ':00 UTC'};
}

async function verifyCartCoupons(page, width, fixture) {
  await signIn(page, `coupon-${randomUUID()}@example.test`, 'CommerceFixture-2026', true);
  for (const coupon of fixture.coupons) {
    await page.goto(origin.href);
    const card = page.locator('.record').filter({has: page.getByText(coupon.name, {exact:true})});
    await press(page, card.getByRole('button', {name:'领券', exact:true}));
    await page.waitForURL(url => url.searchParams.get('page') === 'account');
  }
  await page.goto(new URL('/?page=account#coupons', origin).href);
  const [general, high, scoped] = fixture.coupons.map(coupon => coupon.name);
  const accountCard = page.getByRole('article', {name:scoped, exact:true});
  await accountCard.getByText('箱包，至少两家参与店铺', {exact:true}).waitFor();
  await accountCard.getByText('满 ¥100.00 减 ¥12.00', {exact:false}).waitFor();
  await accountCard.getByText(fixture.expires, {exact:true}).waitFor();
  await screenshot(page.locator('#coupons'), 'coupon-wallet', width);
  for (const sku of ['NORTH-01', 'POND-01']) {
    await searchForSku(page, sku);
    await press(page, page.getByRole('button', {name:'加入购物车', exact:true}));
  }
  await press(page, page.getByRole('link', {name:/^购物车/}));
  const card = name => page.getByRole('article', {name, exact:true});
  await card(general).getByText('可用，预计优惠 ¥12.00', {exact:true}).waitFor();
  await card(high).getByText('范围内已选商品 ¥200.00，尚未达到使用门槛', {exact:true}).waitFor();
  await card(scoped).getByText('适用商品未覆盖两家店铺', {exact:true}).waitFor();
  await fit(page);
  await screenshot(page.locator('.cart-coupons'), 'coupon-eligibility', width);
  const panel = page.getByRole('region', {name:'结算', exact:true});
  const select = panel.getByRole('combobox', {name:'优惠券', exact:true});
  assert.equal(await select.getByRole('option', {name:`${high} · 当前不可用`, exact:true}).isDisabled(), true);
  await select.selectOption({label:general});
  const applied = await select.inputValue();
  await type(page, panel.getByLabel('配送地址'), '测试配送地址');
  await press(page, panel.getByRole('button', {name:'计算费用', exact:true}));
  await panel.locator('dd.checkout-total').getByText('¥204.00', {exact:true}).waitFor();
  assert.equal(await select.inputValue(), applied);
  const north = page.getByRole('region', {name:'北仓选物', exact:true});
  await press(page, north.getByRole('checkbox', {name:'参加结算', exact:true}), 'Space');
  await press(page, north.getByRole('button', {name:'更新', exact:true}));
  await card(scoped).getByText('已选商品均不在适用范围内', {exact:true}).waitFor();
  await card(general).getByText('适用商品未覆盖两家店铺', {exact:true}).waitFor();
  await panel.getByRole('status').filter({hasText:'原应付 ¥204.00 已失效'}).waitFor();
  return {width, scoped_expiry:fixture.expires, active_discount_minor:1200, quoted_minor:20400, refreshed_after_deselection:true};
}

async function compareAndTrace(browser, width, fixture) {
  const buyer = await browser.newPage({viewport: {width, height: 900}});
  try {
    await signIn(buyer, 'buyer@example.test', 'CommerceDemo-2026');
    await buyer.goto(new URL(fixture.store_url, origin).href);
    const comparison = buyer.getByRole('region', {name: `询价 ${fixture.rfq} 报价对比`, exact: true});
    const bids = comparison.locator('tbody tr');
    assert.deepEqual(await bids.locator('th small').allTextContents(), [`报价 #${fixture.awarded_bid}`, `报价 #${fixture.other_bid}`]);
    for (const bid of await bids.all()) {
      assert.deepEqual(await bid.locator('.bid-specifications li').allTextContents(), ['一批 · ¥9.00 / 件', '二批 · ¥9.00 / 件']);
    }
    assert.deepEqual(await bids.nth(0).locator('td').allTextContents().then(cells => cells.slice(1, 4)), ['¥900.00', '¥0.00', '¥900.00']);
    assert.deepEqual(await bids.nth(1).locator('td').allTextContents().then(cells => cells.slice(1, 4)), ['¥900.00', '¥6.00', '¥906.00']);
    await fit(buyer);
    await screenshot(comparison, 'bid-comparison', width);
    await press(buyer, bids.nth(0).getByRole('link', {name: '查看并授标'}));
    assert.equal(new URL(buyer.url()).hash, '#bid-' + fixture.awarded_bid);
  } finally {
    await buyer.context().close();
  }

  const receiver = await browser.newPage({viewport: {width, height: 900}});
  try {
    await signIn(receiver, fixture.receiver_email, 'WarehouseFixture-2026');
    await receiver.goto(new URL(fixture.order_url, origin).href);
    const awarded = receiver.getByRole('heading', {name: new RegExp('^授标 #' + fixture.award + ' ·')}).locator('..');
    await awarded.getByText(new RegExp(`获选报价 #${fixture.awarded_bid} · 版本 1`)).waitFor();
    await awarded.getByText(new RegExp(`回执 #${fixture.receipt} · 采购行 1 · 送货单 DOCK-WEB · 实收 60`)).waitFor();
    assert.equal(await receiver.getByText(new RegExp(`报价 #${fixture.other_bid}(?:\\D|$)`)).count(), 0);
    await fit(receiver);
    await screenshot(awarded, 'awarded-receipt', width);
    return {width, sorted_totals: [90000, 90600], awarded_bid: fixture.awarded_bid, order: fixture.order, receipt: fixture.receipt, accepted: 60};
  } finally {
    await receiver.context().close();
  }
}

async function verifyQuoteCoverage(browser, width, fixture) {
  const page = await browser.newPage({viewport: {width, height: 900}});
  try {
    await signIn(page, 'buyer@example.test', 'CommerceDemo-2026');
    await page.goto(new URL(`/?page=procurement&store=${fixture.store}`, origin).href);
    const mixed = page.getByRole('region', {name: `询价 ${fixture.mixed} 报价对比`, exact: true});
    const priced = mixed.getByRole('row').filter({hasText: `报价 #${fixture.bid}`});
    assert.deepEqual(await priced.locator('td').allTextContents().then(cells => cells.slice(1, 4)), ['¥900.00', '¥6.00', '¥906.00']);
    const missing = mixed.getByRole('row').filter({hasText: '池畔工房'});
    assert.deepEqual(await missing.locator('li').allTextContents(), ['一批 · 未报价', '二批 · 未报价']);
    assert.deepEqual(await missing.locator('td').allTextContents().then(cells => cells.slice(1)), ['未报价', '未报价', '未报价', '无有效报价']);
    assert.equal(await missing.getByRole('link').count(), 0);
    const overdue = page.getByRole('region', {name: `询价 ${fixture.late} 报价对比`, exact: true});
    assert.equal(await overdue.getByRole('cell', {name: '无有效报价', exact: true}).count(), 2);
    assert.equal(await overdue.getByRole('link').count(), 0);
    await page.locator(`#bid-${fixture.archived}`).getByText(/迟到归档/).waitFor();
    await fit(page);
    await screenshot(mixed, 'quote-coverage', width);
    await press(page, priced.getByRole('link', {name: '查看并授标', exact: true}));
    assert.equal(new URL(page.url()).hash, '#bid-' + fixture.bid);
    return {width, rfq: fixture.mixed, priced: fixture.bid, missing_supplier: '池畔工房', late_archive: fixture.archived};
  } finally {
    await page.context().close();
  }
}

async function verifyReceivingBatches(browser, width, fixture) {
  const page = await browser.newPage({viewport: {width, height: 900}});
  const line = width === 1440 ? 1 : 2;
  const accepted = line === 1 ? 56 : 36;
  const delivery = `DOCK-WEEK-${line}`;
  const order = new URL(`/?page=procurement&store=${fixture.store}&order=${fixture.order}`, origin);
  try {
    await signIn(page, fixture.receiver_email, 'CommerceDemo-2026');
    await page.goto(order.href);
    const form = page.getByLabel('采购行').locator('..').locator('..');
    await form.getByLabel('采购行').selectOption(String(line));
    await form.getByLabel('送货单号').fill(delivery);
    await form.getByLabel('本批实收').fill(String(accepted));
    await form.getByLabel('本批破损').fill('4');
    await Promise.all([page.waitForNavigation(), press(page, form.getByRole('button', {name: '登记到货', exact: true}))]);
    const receipt = page.getByText(new RegExp(`^回执 #\\d+ · 采购行 ${line} · 送货单 ${delivery} · 实收 ${accepted}`));
    const receiptId = (await receipt.getAttribute('id')).replace('receipt-', '');
    assert.match(await receipt.innerText(), /破损 4 · 签收后待补 4/);

    await page.goto(new URL('/?page=procurement', origin).href);
    await page.locator('select[name="company"]').selectOption(String(fixture.company));
    await page.locator('select[name="receiving_store"]').selectOption(String(fixture.store));
    await Promise.all([page.waitForNavigation(), press(page, page.getByRole('button', {name: '查询收货', exact: true}))]);
    const summary = page.locator('summary').filter({hasText: `报价测试门店 · ${delivery} · 回执 #${receiptId}`});
    await press(page, summary);
    const batch = summary.locator('..');
    assert.deepEqual(await batch.locator('dd').allTextContents(), ['¥906.00', `${accepted} 件`, '4 件', '4 件']);
    await fit(page);
    await screenshot(batch, 'receiving-batch', width);
    await press(page, batch.getByRole('link', {name: '打开原采购行回执', exact: true}));
    await page.waitForURL(`${order.href}#receipt-${receiptId}`);
    await page.locator(`#receipt-${receiptId}`).waitFor();
    return {width, order: fixture.order, line, receipt: Number(receiptId), accepted, damaged: 4, open: 4, credit_minor: 90600};
  } finally {
    await page.context().close();
  }
}

async function buyForFulfillment(page, channel) {
  await searchForSku(page, 'NORTH-01');
  await press(page, page.getByRole('button', {name:'加入购物车', exact:true}));
  await press(page, page.getByRole('link', {name:/^购物车/}));
  const panel = page.getByRole('region', {name:'结算', exact:true});
  if (channel === 'store') {
    await panel.getByLabel('履约方式').selectOption('store');
    const pickup = panel.getByLabel('北仓选物自提门店');
    await pickup.selectOption(await pickup.locator('option').filter({hasText:'北仓河畔店'}).getAttribute('value'));
  } else {
    await type(page, panel.getByLabel('配送地址'), '测试配送地址');
  }
  await press(page, panel.getByRole('button', {name:'计算费用', exact:true}));
  const confirm = panel.getByRole('button', {name:'确认订单', exact:true});
  await press(page, confirm);
  const order = page.locator('article.order').filter({has:page.getByRole('button', {name:'模拟支付', exact:true})});
  const anchor = await order.locator('.suborder').getAttribute('id');
  await press(page, order.getByRole('button', {name:'模拟支付', exact:true}));
  await page.locator(`#${anchor} .badge`).getByText(channel === 'store' ? '待备货' : '待履约').waitFor();
  return anchor;
}

async function verifyFulfillment(browser, width) {
  const buyer = await browser.newPage({viewport:{width,height:900}});
  const merchant = await browser.newPage({viewport:{width,height:900}});
  try {
    await signIn(buyer, `fulfillment-${randomUUID()}@example.test`, 'CommerceFixture-2026', true);
    const deliveryAnchor = await buyForFulfillment(buyer, 'web');
    const pickupAnchor = await buyForFulfillment(buyer, 'store');
    const deliveryId = deliveryAnchor.replace('suborder-', '');
    const pickupId = pickupAnchor.replace('suborder-', '');
    const pickupUrl = new URL(`/?page=merchant&pickup_order=${pickupId}#pickup`, origin).href;
    await signIn(merchant, 'north@example.test', 'CommerceDemo-2026');
    await merchant.goto(new URL('/?page=merchant#fulfillment', origin).href);
    const shipForm = merchant.locator('#fulfillment form').filter({has:merchant.locator(`[name="merchant_order"][value="${deliveryId}"]`)});
    await shipForm.locator('..').locator('summary').click();
    const tracking = `V3-${width}-${deliveryId}`;
    await shipForm.getByLabel('承运商代码').fill('demo');
    await shipForm.getByLabel('运单号').fill(tracking);
    await Promise.all([merchant.waitForNavigation(), shipForm.getByRole('button', {name:'登记发货'}).click()]);
    await merchant.goto(pickupUrl);
    await Promise.all([merchant.waitForNavigation(), merchant.getByRole('button', {name:'备货完成'}).click()]);
    await buyer.reload();
    const delivery = buyer.getByRole('region', {name:'物流配送', exact:true});
    const pickup = buyer.getByRole('region', {name:'门店自提', exact:true});
    const deliveryLink = delivery.getByRole('link', {name:`北仓选物 #${deliveryId}`, exact:true});
    const pickupLink = pickup.getByRole('link', {name:`北仓选物 #${pickupId}`, exact:true});
    await deliveryLink.locator('..').getByText('待签收', {exact:true}).waitFor();
    await pickupLink.locator('..').getByText('待提货', {exact:true}).waitFor();
    const [deliveryBox, pickupBox] = await Promise.all([delivery.boundingBox(), pickup.boundingBox()]);
    assert.ok(width === 1440 ? deliveryBox.y === pickupBox.y : pickupBox.y > deliveryBox.y);
    await screenshot(buyer.locator('.order-fulfillment'), 'fulfillment-summary', width);
    await press(buyer, deliveryLink);
    assert.equal(new URL(buyer.url()).hash, `#${deliveryAnchor}`);
    const parcel = buyer.locator(`#${deliveryAnchor} ul li`).filter({hasText:tracking});
    const parcelText = await parcel.innerText();
    assert.ok(parcelText.includes(`demo ${tracking}`) && parcelText.includes('已发货'), parcelText);
    await buyer.goto(new URL('/?page=orders', origin).href);
    await press(buyer, pickupLink);
    assert.equal(new URL(buyer.url()).hash, `#${pickupAnchor}`);
    const pickupOrder = buyer.locator(`#${pickupAnchor}`);
    await Promise.all([buyer.waitForNavigation(), press(buyer, pickupOrder.getByRole('button', {name:'生成提货码', exact:true}))]);
    const pass = pickupOrder.locator('.pickup-pass');
    const barcode = pass.locator('.pickup-barcode');
    const zoom = pass.getByRole('button', {name:'放大提货码', exact:true});
    const code = await pass.locator('code').innerText();
    assert.match(code, /^[A-F0-9]{16}$/);
    assert.equal(await barcode.locator('.bar').count(), 90);
    const normal = await barcode.boundingBox();
    await press(buyer, zoom, 'Space');
    assert.equal(await zoom.getAttribute('aria-pressed'), 'true');
    const enlarged = await barcode.boundingBox();
    assert.ok(enlarged.width > normal.width && enlarged.height > normal.height);
    assert.equal(await pass.locator('code').innerText(), code);
    const ratio = await barcode.evaluate(node => node.querySelector('.wide').getBoundingClientRect().width /
      node.querySelector('span:not(.wide)').getBoundingClientRect().width);
    assert.ok(ratio > 1.9 && ratio < 2.1);
    await fit(buyer);
    if (evidence) {
      await pass.screenshot({path:join(evidence, `pickup-enlarged-${width}.png`), mask:[pass.locator('code'), barcode]});
    }
    await press(buyer, zoom);
    assert.equal(await zoom.getAttribute('aria-pressed'), 'false');
    assert.equal((await barcode.boundingBox()).width, normal.width);
    await merchant.goto(pickupUrl);
    await merchant.getByLabel('扫码或输入提货码').fill(code);
    await Promise.all([merchant.waitForNavigation(), merchant.getByRole('button', {name:'核销提货'}).click()]);
    await buyer.reload();
    await pickupLink.locator('..').getByText('已履约', {exact:true}).waitFor();
    await pickupOrder.getByText(/已提货 .* UTC/).waitFor();
    assert.equal(await pass.count(), 0);
    return {width, delivery_id:deliveryId, tracking, pickup_id:pickupId, normal_px:normal.width,
      enlarged_px:enlarged.width, barcode_ratio:ratio, redeemed:true};
  } finally {
    await Promise.all([buyer.context().close(), merchant.context().close()]);
  }
}

async function verifyShopReview(browser, width) {
  const owner = await browser.newPage({viewport:{width,height:900}});
  const admin = await browser.newPage({viewport:{width,height:900}});
  const finance = await browser.newPage({viewport:{width,height:900}});
  try {
    const shop = `入驻验收-${width}`;
    const payee = `样例商行-${width}`;
    const email = `onboarding-${randomUUID()}@example.test`;
    await signIn(owner, email, 'CommerceFixture-2026', true, shop);
    await owner.goto(new URL('/?page=merchant#business', origin).href);
    const intake = owner.locator('#business');
    await intake.getByText('缺少主体名称', {exact:true}).waitFor();
    await intake.getByText('待确认协议', {exact:true}).waitFor();
    await signIn(admin, 'admin@example.test', 'CommerceDemo-2026');
    await admin.goto(new URL('/?page=platform#shops', origin).href);
    await press(admin, admin.getByRole('link', {name:shop, exact:true}));
    await admin.getByRole('heading', {name:`${shop} · 入驻审查`, exact:true}).waitFor();
    const reviewURL = admin.url();
    const shopId = new URL(reviewURL).searchParams.get('shop');
    const subject = admin.getByRole('region', {name:`经营主体 · 店铺 #${shopId}`, exact:true});
    const history = admin.getByRole('region', {name:'审查记录', exact:true});
    await subject.getByText('缺少主体名称', {exact:true}).waitFor();
    await subject.getByText('待确认协议', {exact:true}).waitFor();
    await history.getByRole('heading', {name:/提交入驻申请 · #\d+/}).waitFor();
    assert.equal(await subject.getByRole('button', {name:'通过', exact:true}).count(), 0);
    await screenshot(subject, 'onboarding-missing', width);
    await Promise.all([admin.waitForNavigation(), press(admin, subject.getByRole('button', {name:'拒绝', exact:true}))]);
    assert.equal(admin.url(), reviewURL);
    await history.getByRole('heading', {name:/入驻拒绝 · #\d+/}).waitFor();
    await owner.reload();
    await type(owner, intake.getByLabel('收款主体名称'), payee);
    await Promise.all([owner.waitForNavigation(), press(owner, intake.getByRole('button', {name:'确认协议并提交审核'}))]);
    await intake.getByText(payee, {exact:true}).waitFor();
    await admin.reload();
    await subject.getByText(payee, {exact:true}).waitFor();
    await Promise.all([admin.waitForNavigation(), press(admin, subject.getByRole('button', {name:'通过', exact:true}))]);
    assert.equal(admin.url(), reviewURL);
    await history.getByRole('heading', {name:/入驻通过 · #\d+/}).waitFor();
    const audit = await history.getByRole('heading', {level:3}).allTextContents();
    assert.deepEqual(audit.map(item => item.split(' · #')[0]), ['入驻通过', '提交结算协议', '入驻拒绝', '提交入驻申请']);
    await history.getByText(`收款主体 ${payee}`, {exact:true}).waitFor();
    assert.ok((await history.innerText()).includes(email));
    await fit(admin);
    await screenshot(history, 'onboarding-record', width);
    assert.equal((await admin.request.get(new URL('/?page=shop_review&shop=2147483647', origin).href)).status(), 404);
    assert.equal((await owner.request.get(reviewURL)).status(), 403);
    await signIn(finance, 'finance@example.test', 'CommerceDemo-2026');
    assert.equal((await finance.request.get(reviewURL)).status(), 403);
    return {width, shop:shopId, audit, owner_http:403, finance_http:403};
  } finally {
    await Promise.all([owner.context().close(), admin.context().close(), finance.context().close()]);
  }
}

async function verifyReturnLedger(browser, width, fixture) {
  const page = await browser.newPage({viewport:{width,height:900}});
  try {
    await signIn(page, 'finance@example.test', 'CommerceDemo-2026');
    const receiptID = `return-receipt-${fixture.return_id}`;
    await page.goto(new URL(`/?page=platform&return_receipt=${fixture.return_id}#${receiptID}`, origin).href);
    const receipt = page.locator(`#${receiptID}`);
    const timeline = receipt.getByRole('list', {name:'售后时间线', exact:true});
    assert.equal(await timeline.getByRole('listitem').count(), 5);
    await timeline.getByText(/现金冲正 −¥120\.00/).waitFor();
    await fit(page);
    await screenshot(receipt, 'refund-timeline', width);
    for (const [label, entry, key, amount] of [
      ['原销售分录', fixture.sale_entry, /^sale-\d+$/, '¥120.00'],
      ['退款冲正分录', fixture.reversal_entry, new RegExp(`^refund-${fixture.return_id}$`), '−¥120.00'],
    ]) {
      const entryID = `ledger-entry-${entry}`;
      await Promise.all([page.waitForURL(url => url.hash === `#${entryID}`),
        press(page, receipt.getByRole('link', {name:`${label} #${entry}`, exact:true}))]);
      const row = page.locator(`#${entryID}`);
      await row.getByText(key).waitFor();
      await row.getByRole('cell', {name:amount, exact:true}).first().waitFor();
      assert.equal(await page.locator('#ledger tbody tr').count(), 1);
      assert.equal(await row.evaluate(node => node === document.activeElement), true);
      await fit(page);
      const back = page.getByRole('link', {name:`返回退款回执 #${fixture.return_id}`, exact:true});
      await press(page, back);
      assert.equal(await receipt.evaluate(node => node === document.activeElement), true);
    }
    return {width, refund_id:fixture.return_id, originals:[fixture.sale_entry, fixture.reversal_entry], keyboard:true};
  } finally { await page.context().close(); }
}

async function verifyProcurementApproval(browser, width, fixture) {
  const page = await browser.newPage({viewport: {width, height: 900}});
  try {
    await signIn(page, 'buyer@example.test', 'CommerceDemo-2026');
    await page.goto(new URL(fixture.url, origin).href);
    const card = page.locator(`#award-${fixture.award}`);
    const summary = card.locator('[data-approval-budget]');
    const first = card.getByRole('spinbutton', {name: /^一批 · 批准数量/});
    const second = card.getByRole('spinbutton', {name: /^二批 · 批准数量/});
    const reason = card.getByRole('textbox', {name: '核减或驳回理由'});
    const confirm = card.getByRole('button', {name: '确认审批', exact: true});
    const balance = expected => summary.locator('output').filter({hasText: expected}).waitFor();
    await summary.getByText('¥906.00', {exact: true}).waitFor();
    await summary.getByText('¥1,094.00', {exact: true}).first().waitFor();
    await balance('¥1,094.00');
    await type(page, first, '0');
    await type(page, second, '0');
    await balance('¥2,000.00');
    assert.equal(await reason.evaluate(node => node.validity.valid), false);
    await type(page, first, '60');
    await balance('¥1,454.00');
    await type(page, reason, '二批待供应商补件');
    assert.equal(await reason.evaluate(node => node.validity.valid), true);
    assert.ok(await summary.evaluate(node => node.getBoundingClientRect().bottom <= node.nextElementSibling.getBoundingClientRect().top));
    await fit(page);
    await screenshot(summary, 'approval-preview', width);
    await Promise.all([page.waitForNavigation(), press(page, confirm)]);
    const receipt = card.getByText(/审批回执 #\d+ · 审批后余额 ¥1,454\.00/);
    await receipt.waitFor();
    await card.getByText('审批意见 · 二批待供应商补件', {exact: true}).waitFor();
    await card.getByText('一批 · 已批准 60 / 60 件', {exact: true}).waitFor();
    await card.getByText('二批 · 已批准 0 / 40 件', {exact: true}).waitFor();
    await fit(page);
    await screenshot(card.getByRole('list').filter({hasText: '已批准 0'}), 'approval-quantities', width);
    return {width, award: fixture.award, decision_id: Number((await receipt.innerText()).match(/#(\d+)/)[1]),
      remaining_minor: 145400, keyboard: true};
  } finally { await page.context().close(); }
}

async function verifyProcurementAllocation(browser, width, fixture, reference) {
  const page = await browser.newPage({viewport: {width, height: 900}});
  try {
    await signIn(page, 'finance@example.test', 'CommerceDemo-2026');
    await page.goto(new URL(fixture.url, origin).href);
    const drawer = page.locator('details.procurement-allocation').filter({hasText: reference});
    await press(page, drawer.locator('summary'));
    assert.deepEqual(await drawer.locator('dl').first().locator('dd').allTextContents(), ['¥300.00','¥0.00','¥300.00']);
    for (const [index, amount] of ['5000','15000'].entries()) {
      const line = fixture.lines[index];
      await press(page, drawer.getByRole('checkbox', {name: new RegExp(`应收行 #${line} ·`)}), 'Space');
      await type(page, drawer.getByRole('spinbutton', {name: `分配到应收 #${line}（分）`, exact:true}), amount);
    }
    await drawer.locator('output[data-allocation-total]').getByText('¥200.00', {exact:true}).waitFor();
    await drawer.locator('output[data-allocation-left]').getByText('¥100.00', {exact:true}).waitFor();
    await fit(page);
    await screenshot(drawer, 'procurement-allocation-preview', width);
    await Promise.all([page.waitForNavigation(), press(page, drawer.getByRole('button', {name: '确认分摊'}))]);
    const notice = page.getByText(/核销回执 #\d+、#\d+ 已保存/);
    await notice.waitFor();
    assert.equal(await drawer.evaluate(node => node.open), true);
    assert.deepEqual(await drawer.locator('dl').first().locator('dd').allTextContents(), ['¥300.00','¥200.00','¥100.00']);
    const receipts = drawer.getByRole('list', {name:'已入账的核销回执'});
    assert.equal(await receipts.getByRole('link', {name:`原账单 #${fixture.statement}`, exact:true}).count(), 2);
    for (const line of fixture.lines) {
      const id = `proc-receivable-${line}`;
      await Promise.all([page.waitForURL(url => url.hash === `#${id}`),
        press(page, receipts.getByRole('link', {name:`应收行 #${line}`, exact:true}))]);
      assert.equal(await page.locator(`#${id}`).evaluate(node => node === document.activeElement), true);
    }
    await screenshot(receipts, 'procurement-allocation-receipts', width);
    return {width, allocation_ids:(await notice.innerText()).match(/\d+/g).map(Number), unapplied_minor:10000,
      statement:fixture.statement, lines:fixture.lines};
  } finally { await page.context().close(); }
}

async function verifyProcurementScope(browser, width, fixture) {
  const viewport = {width, height:900};
  const manager = await browser.newPage({viewport});
  const approver = await browser.newPage({viewport});
  try {
    const email = `approver-${randomUUID()}@example.test`;
    await signIn(approver,email,'CommerceFixture-2026',true);
    const orderURL = new URL(fixture.order_url,origin).href;
    const westURL = new URL(`/?page=procurement&store=${fixture.west}`,origin).href;
    assert.equal((await approver.goto(orderURL)).status(),404);
    await signIn(manager,'buyer@example.test','CommerceDemo-2026');
    await manager.goto(new URL(fixture.url,origin).href);
    const scope = manager.locator('.procurement-scope').filter({has:manager.locator(`input[name=company][value="${fixture.company}"]`)});
    await press(manager,scope.locator('summary'));
    await type(manager,scope.getByLabel('审批人邮箱'),email);
    const branch = value => scope.locator(`input[name=branch][value="${value}"]`);
    await press(manager,branch('all'),'Space');
    const preview = () => Promise.all([manager.waitForNavigation(),press(manager,scope.getByRole('button',{name:'预览审批范围'}))]);
    const save = () => Promise.all([manager.waitForNavigation(),press(manager,scope.getByRole('button',{name:'保存审批范围'}))]);
    await preview();
    const change = scope.getByRole('region',{name:'审批范围变更'});
    await change.getByText('此前未授权 → 变更后可审批',{exact:true}).nth(1).waitFor();
    assert.equal((await approver.goto(orderURL)).status(),404);
    await save();
    await change.getByText('已保存的审批范围',{exact:true}).waitFor();
    assert.equal((await approver.goto(westURL)).status(),200);
    assert.equal((await approver.goto(orderURL)).status(),200);
    const order = approver.locator('section[id^="award-"]').filter({
      has:approver.getByRole('link',{name:`采购订单 #${fixture.order}`,exact:true}),
    });
    const path = await order.getByText('发起门店',{exact:false}).textContent();
    assert.match(path.replace(/\s+/g,' '),new RegExp(`发起门店 #${fixture.east} · 收货门店 .+ #${fixture.east} · 结算法人 .+ #${fixture.company}`));
    assert.equal(await approver.getByRole('button',{name:'登记到货'}).count(),0);
    assert.equal(await approver.getByRole('button',{name:'发送询价'}).count(),0);
    await screenshot(order,'procurement-scope-order',width);
    await press(manager,branch('all'),'ArrowDown');
    assert.equal(await branch(fixture.east).isChecked(),true);
    await preview();
    const west = change.getByRole('listitem').filter({hasText:'西区门店'});
    await west.getByText('此前可审批 → 变更后未授权',{exact:true}).waitFor();
    await fit(manager);
    await screenshot(change,'procurement-scope-preview',width);
    await save();
    assert.equal((await approver.goto(westURL)).status(),404);
    assert.equal((await approver.goto(orderURL)).status(),200);
    return {width,buyer_org_id:fixture.east,billing_org_id:fixture.company,order:fixture.order,removed_store:fixture.west};
  } finally {
    await Promise.all([manager.context().close(),approver.context().close()]);
  }
}

async function run() {
  const browser = await chromium.launch({executablePath: process.env.COMMERCE_TEST_CHROME, headless: true});
  try {
    const fixture = process.argv[3] ? JSON.parse(process.argv[3]) : null;
    const proof = [];
    const couponFixture = process.env.COMMERCE_TEST_COUPONS ? await seedCouponRules(browser) : null;
    const quotes = process.env.COMMERCE_TEST_QUOTE_COVERAGE || process.env.COMMERCE_TEST_RECEIVING_BROWSER ?
      JSON.parse(execFileSync('php', ['-d', 'extension=pdo_mysql', join(__dirname, 'v3-quote-coverage.php')], {encoding: 'utf8'})) : null;
    for (const width of [1440, 390]) {
      if (process.env.COMMERCE_TEST_SCOPE_BROWSER) {
        proof.push(await verifyProcurementScope(browser, width, fixture));
      } else if (process.env.COMMERCE_TEST_ALLOCATION_BROWSER) {
        proof.push(await verifyProcurementAllocation(browser, width, fixture, fixture.references[width === 1440 ? 0 : 1]));
      } else if (process.env.COMMERCE_TEST_APPROVAL_BROWSER) {
        proof.push(await verifyProcurementApproval(browser, width, fixture.approvals[width === 1440 ? 0 : 1]));
      } else if (process.env.COMMERCE_TEST_RETURN_BROWSER) {
        proof.push(await verifyReturnLedger(browser, width, fixture));
      } else if (quotes) {
        if (process.env.COMMERCE_TEST_QUOTE_COVERAGE) proof.push(await verifyQuoteCoverage(browser, width, quotes));
        if (process.env.COMMERCE_TEST_RECEIVING_BROWSER) proof.push(await verifyReceivingBatches(browser, width, quotes));
      } else if (process.env.COMMERCE_TEST_FULFILLMENT) {
        proof.push(await verifyFulfillment(browser, width));
      } else if (process.env.COMMERCE_TEST_SHOP_REVIEW) {
        proof.push(await verifyShopReview(browser, width));
      } else if (couponFixture) {
        const buyer = await browser.newPage({viewport:{width,height:900}});
        try { proof.push(await verifyCartCoupons(buyer, width, couponFixture)); }
        finally { await buyer.context().close(); }
      } else if (fixture) {
        proof.push(await compareAndTrace(browser, width, fixture));
      } else {
        const page = await browser.newPage({viewport: {width, height: 900}});
        try { proof.push(await checkout(page, width)); }
        finally { await page.context().close(); }
        const changed = await browser.newPage({viewport: {width, height: 900}});
        try { proof.push(await changedQuantity(changed, width)); }
        finally { await changed.context().close(); }
      }
    }
    console.log(JSON.stringify({chromium: browser.version(), proof}));
  } finally {
    await browser.close();
  }
}

run().catch(error => {
  console.error(error);
  process.exitCode = 1;
});
