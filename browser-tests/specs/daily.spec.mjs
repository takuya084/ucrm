import {assertRegisteredChoiceClipboard} from '../choice-clipboard-check.mjs'
import { test, expect } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import {mkdirSync,readFileSync,statSync} from 'node:fs';
import { fileURLToPath } from 'node:url';

const fixturePath = fileURLToPath(new URL('../fixture.php', import.meta.url));
const fixture = command => JSON.parse(execFileSync('php', [fixturePath, command], {encoding:'utf8', timeout:30_000}));
const snapshot = () => fixture('snapshot');
const password = 'Fixture-password-123!';
let seeded;
let pageErrors;
let serverErrors;
let unexpectedExternal;


async function openPanel(panel){
 const outer=panel.locator('xpath=ancestor::details[@data-testid="supplements"]')
 if(await outer.count())await openPanel(outer)
 const summary=panel.locator(':scope > summary')
 if(await panel.getAttribute('open')===null)await summary.click()
 await expect(panel).toHaveAttribute('open','')
}
async function enableBatch(page){
 await expect(page.getByTestId('batch-toggle')).toHaveAttribute('aria-pressed','false')
 await page.getByTestId('batch-toggle').click()
 await expect(page.getByTestId('batch-toggle')).toHaveAttribute('aria-pressed','true')
}
async function showAction(page,label){
 await expect(page.getByTestId("billing-agenda")).toBeVisible()
 if(!(await page.getByRole('button',{name:label,exact:true}).count()))await openPanel(page.getByTestId('other-actions'))
}
async function boardAction(page,label){
 await showAction(page,label)
 await page.getByRole('button',{name:label,exact:true}).first().click();
 const modal=page.getByRole('dialog');await expect(modal).toBeVisible();
 // 提出を止めない未確認がある確定は、件数を示したチェックを入れないと実行できない
 const ack=modal.getByRole('checkbox',{name:/^未確認 \d+件を残して確定することを了承します/});
 if(await ack.count()){await modal.getByRole('button',{name:'確定してZIPを作る',exact:true}).click();await expect(modal).toBeVisible();await ack.check();}
 await modal.getByRole('button',{name:label==='確定して提出データを作る'?'確定してZIPを作る':label,exact:true}).click();
 await expect(modal).not.toBeVisible();
}
async function boardCloseAndCalculate(page){await boardAction(page,'実績を締める');await boardAction(page,'請求を計算する');}

async function isolate(context) {
  await context.route('**/*', route => {
    const u = new URL(route.request().url());
    if (u.origin === 'http://127.0.0.1:8765') return route.continue();
    // Fonts and the globally included Stripe script are deliberately not tested here.
    if (!['fonts.googleapis.com','fonts.gstatic.com','js.stripe.com'].includes(u.hostname)) unexpectedExternal.push(u.hostname);
    return route.abort('blockedbyclient');
  });
  context.on('page', trackPage);
}
function trackPage(page) {
  page.on('pageerror', e => pageErrors.push(e.message));
  page.on('response', r => { if (r.url().startsWith('http://127.0.0.1:8765/') && r.status() >= 500) serverErrors.push(r.status()); });
}
async function login(page, role='admin', tenant='a') {
  const response = await page.goto('/login');
  expect(response.status()).toBe(200);
  await page.locator('#email').fill(`${role}-${tenant}@example.test`);
  await page.locator('#password').fill(password);
  const blocked = role === 'inactive'
    ? page.waitForResponse(r=>new URL(r.url()).pathname==='/dashboard' && r.status()===403) : null;
  await page.getByRole('button', {name:'ログイン', exact:true}).click();
  if (blocked) { await blocked; return; }
  await expect(page.getByRole('heading', {name:'今日の業務', exact:true})).toBeVisible();
}
async function visit(page, path, heading) {
  const r = await page.goto(path);
  expect(r.status(), path).toBe(200);
  if (heading) await expect(page.getByRole('heading', {name:heading,exact:true})).toBeVisible();
}
async function openModule(page, label) {
  await expect(page.locator('.workspace-shell')).toBeVisible();
  const nav=page.getByRole('navigation',{name:'業務メニュー',exact:true}).filter({visible:true});
  if (!(await nav.isVisible())) await page.getByRole('button',{name:'メニュー',exact:true}).click();
  const destination=nav.getByRole('link',{name:label,exact:true});
  if(!await destination.isVisible()) await destination.locator('xpath=ancestor::details/summary').click();
  await destination.click();
}
function field(page, label, control='input') {
  return page.locator('form label').filter({hasText:new RegExp(`^${label}(?: \\*)?$`)}).locator('..').locator(control);
}
function ownChild() { return seeded.children.find(c=>c.name==='架空児童a-active'); }
function foreignChild() { return seeded.children.find(c=>c.name==='架空児童b-active'); }
function school(tenant) { return seeded.schools.find(s=>s.name===`架空学校${tenant}`); }
async function csrfRequest(page, method, path, data) {
  // Login regenerates the session token; Inertia does not replace the head meta tag.
  const cookie = (await page.context().cookies()).find(c=>c.name==='XSRF-TOKEN');
  expect(cookie).toBeDefined();
  return page.request.fetch(path, {method,data, headers:{Accept:'application/json','X-XSRF-TOKEN':decodeURIComponent(cookie.value)},maxRedirects:0});
}

test.beforeEach(async ({context,page}) => {
  seeded = fixture('reset');
  pageErrors=[]; serverErrors=[]; unexpectedExternal=[];
  await isolate(context); trackPage(page);
});
test.afterEach(() => {
  expect(pageErrors, 'uncaught browser exceptions').toEqual([]);
  expect(serverErrors, 'unexpected server failures').toEqual([]);
  expect(unexpectedExternal, 'unplanned external requests').toEqual([]);
});

test('attendance time picker reopens all choices without clearing saved times and saves each reselection once', async ({page}) => {
  fixture('attendance-roster');await login(page,'staff');await visit(page,'/usage-records?date=2026-12-02','日別の出欠・利用実績');
  await expect(page.getByRole('link',{name:'月別の利用実績・請求確認',exact:true})).toHaveCount(0);
  const inputs=page.locator('[data-attendance-time]');
  const arrival=inputs.nth(0),departure=inputs.nth(1);
  let saves=0;page.on('request',r=>{if(new URL(r.url()).pathname==='/usage-records/bulk-store'&&r.method()==='POST')saves++});
  const toggleFor=async input=>page.getByRole('button',{name:(await input.getAttribute('aria-label'))+'の候補をすべて表示',exact:true});
  const optionsFor=async input=>page.getByRole('listbox',{name:(await input.getAttribute('aria-label'))+'の候補',exact:true});
  const choose=async(input,time)=>{
    await (await toggleFor(input)).click();const list=await optionsFor(input);
    await expect(list.getByRole('option')).toHaveCount(288);
    const saved=page.waitForResponse(r=>new URL(r.url()).pathname==='/usage-records/bulk-store'&&r.request().method()==='POST');
    await list.getByRole('option',{name:time,exact:true}).click();expect((await saved).status()).toBe(200);
    await expect(input).toHaveValue(time);await expect(list).toBeHidden();
  };
  await choose(arrival,'15:00');expect(saves).toBe(1);
  await (await toggleFor(arrival)).click();const list=await optionsFor(arrival);
  await expect(arrival).toHaveValue('15:00');await expect(list.getByRole('option')).toHaveCount(288);
  await expect(list.getByRole('option',{name:'09:00',exact:true})).toHaveCount(1);
  const bounds=await list.boundingBox();const view=page.viewportSize();expect(bounds.x).toBeGreaterThanOrEqual(0);expect(bounds.x+bounds.width).toBeLessThanOrEqual(view.width);
  await arrival.press('Escape');await expect(list).toBeHidden();await expect(arrival).toHaveValue('15:00');expect(saves).toBe(1);
  await choose(arrival,'15:05');expect(saves).toBe(2);
  await choose(departure,'17:30');expect(saves).toBe(3);await expect(arrival).toHaveValue('15:05');
  await page.reload();await expect(inputs.nth(0)).toHaveValue('15:05');await expect(inputs.nth(1)).toHaveValue('17:30');
  await (await toggleFor(inputs.nth(0))).click();await expect((await optionsFor(inputs.nth(0))).getByRole('option')).toHaveCount(288);
  await page.goto('/children');await expect(page.getByRole('listbox')).toHaveCount(0);
});

test('school times and inquiry timestamps use the same picker and preserve one minute precision',async({page,context})=>{
 await context.grantPermissions(['clipboard-read','clipboard-write']);await login(page);
 await visit(page,'/schools/create');const schoolTime=page.getByRole('combobox',{name:'通常下校時刻',exact:true});
 await schoolTime.fill('14:31');await schoolTime.press('Tab');await expect(schoolTime).toHaveValue('14:31');
 await page.getByRole('button',{name:'通常下校時刻の候補をすべて表示',exact:true}).click();
 const list=page.getByRole('listbox',{name:'通常下校時刻の候補',exact:true});await expect(list.getByRole('option')).toHaveCount(1440);
 await expect(schoolTime).toHaveValue('14:31');await schoolTime.press('Escape');
 fixture('school-times');await visit(page,`/schools/${school('a').id}/edit`);
 await expect(page.getByRole('combobox',{name:'通常下校時刻',exact:true})).toHaveValue('14:31');
 await page.getByRole('button',{name:'更新する',exact:true}).click();await expect(page).toHaveURL(/\/schools$/);
 await visit(page,'/inquiries/create');const date=page.getByLabel('問い合わせ日時の日付',{exact:true});const time=page.getByRole('combobox',{name:'問い合わせ日時の時刻',exact:true});
 await date.fill('2026-07-01');await time.fill('09:31');await time.press('Tab');await expect(date).toHaveValue('2026-07-01');
 await page.evaluate(()=>navigator.clipboard.writeText('９：３２'));await time.focus();await time.press('Control+V');await expect(time).toHaveValue('09:32');
 await time.fill('');await time.press('Tab');await expect(date).toHaveValue('2026-07-01');expect(await time.evaluate(el=>el.validity.valueMissing)).toBe(true);
 await time.fill('09:33');await time.press('Tab');await expect(date).toHaveValue('2026-07-01');await expect(time).toHaveValue('09:33');
 await expect(page.locator('input[type="time"],input[type="datetime-local"]')).toHaveCount(0);
});

test('monthly review includes unchecked records and daily entry is the single editor with a round trip back to the same month',async({page,context})=>{
 fixture('monthly-review');await context.grantPermissions(['clipboard-read','clipboard-write']);await login(page,'admin');
 await visit(page,'/billing/daily-records?month=2026-12','月別の利用実績・請求確認');
 await expect(page.locator('tbody tr')).toHaveCount(3);await expect(page.locator('tbody').getByText('対象外',{exact:true})).toHaveCount(2);
 await expect(page.locator('[data-attendance-time],tbody input,tbody select')).toHaveCount(0);
 await expect(page.getByRole('button',{name:'変更を保存',exact:true})).toHaveCount(0);
 await page.locator('tbody').getByRole('link',{name:'2026-12-02',exact:true}).first().click();
 await expect(page.getByRole('heading',{name:'日別の出欠・利用実績',exact:true})).toBeVisible();
 const arrival=page.locator('[data-attendance-time]').first();
 const saved=page.waitForResponse(r=>new URL(r.url()).pathname==='/usage-records/bulk-store'&&r.request().method()==='POST');
 await page.evaluate(()=>navigator.clipboard.writeText('10:05\t17:35'));await arrival.focus();await arrival.press('Escape');await arrival.press('Control+V');expect((await saved).status()).toBe(200);
 await page.getByRole('link',{name:'月別の利用実績・請求確認',exact:true}).click();
 await expect(page).toHaveURL(/\/billing\/daily-records\?month=2026-12/);
 await expect(page.locator('tbody').getByText('10:05',{exact:true})).toHaveCount(1);await expect(page.locator('tbody').getByText('17:35',{exact:true})).toHaveCount(1);
 await expect(page.locator('tbody tr')).toHaveCount(3);
});

test('billing board shows affected children without duplicate steps and edits actual times inline',async({page})=>{
 fixture('billing-workflow-issues');await login(page,'admin');await visit(page,'/billing/workflow?month=2026-07','請求ボード');
 await expect(page.getByText('次に行うこと',{exact:true})).toHaveCount(1);
 await expect(page.getByRole('navigation',{name:'請求業務のステップ'})).toHaveCount(0);
 await expect(page.getByText('実績の修正が必要',{exact:true})).toHaveCount(2);
 await expect(page.getByRole('button',{name:'実績を締める',exact:true})).toHaveCount(0);
 const child=page.getByRole('article',{name:'架空配布児童 01の請求',exact:true});
 await child.getByRole('button',{name:'詳細',exact:true}).click();
 await child.getByRole('button',{name:'修正',exact:true}).click();
 await child.getByLabel('実際の退所',{exact:true}).fill('17:05');
 await child.getByRole('button',{name:'この実績を保存',exact:true}).click();
 await expect(page.getByRole('button',{name:'実績を締める',exact:true}).first()).toBeVisible();
 await expect(page.getByText('実績の修正が必要',{exact:true})).toHaveCount(1);
});

test('board recalculation retains correction references and paid invoices without the legacy calculate button',async({page})=>{
 fixture('billing-recalculate');const before=fixture('billing-recalculate-state').billing_recalculation;
 // Phase 5: the legacy month page is read-only and points to the board.
 await login(page,'admin');await visit(page,'/billing?month=2026-07','月次請求');
 await expect(page.getByRole('button',{name:'計算実行',exact:true})).toHaveCount(0);await expect(page.getByTestId('billing-board-redirect')).toBeVisible();
 await visit(page,'/billing/workflow?month=2026-07','請求ボード');
 await boardCloseAndCalculate(page);await expect(page.locator('[role=alert]')).toHaveCount(0);
 const after=fixture('billing-recalculate-state').billing_recalculation;
 expect(after.invoices).toEqual(before.invoices);expect(after.errors).toEqual(before.errors);expect(after.details.map(d=>d.id)).toEqual(before.details.map(d=>d.id));expect(after.foreign_keys).toEqual([]);
 fixture('billing-recalculate-change-paid');await page.reload();await boardCloseAndCalculate(page);
 await expect(page.locator('main')).toContainText('入金記録のある請求書の利用者負担額が変わるため');
 const changed=fixture('billing-recalculate-state').billing_recalculation;expect(changed.invoices).toEqual(before.invoices);expect(changed.foreign_keys).toEqual([]);
});

test('billing board guides closing then calculation before cap paperwork',async({page})=>{
 fixture('billing-workflow-no-bill');await login(page,'admin');await visit(page,'/billing/workflow?month=2026-07','請求ボード');
 await boardAction(page,'実績を締める');await expect(page.getByRole('button',{name:'請求を計算する',exact:true})).toBeVisible();
 await boardAction(page,'請求を計算する');await expect(page.locator('article[data-progression="ready"]')).toHaveCount(2);await expect(page.getByText('照合事項あり',{exact:true})).toHaveCount(2);await expect(page.getByText('提出可',{exact:true})).toHaveCount(0);
 await expect(page.locator('[role=alert]')).toHaveCount(0);
});

test('interoffice review records zero separately from missing actuals and retains prior evidence', async ({page}) => {
  fixture('billing-paperwork')
  await login(page)
  await visit(page, '/billing/workflow?month=2026-07', '請求ボード')
  await openPanel(page.getByTestId('reference-checks'))
 await page.getByTestId('interoffice-board').getByRole('link').click()
  await page.getByRole('link', {name: /架空配布児童 01/}).click()
  const usage = page.getByRole('region', {name: '他事業所の利用実績'})
  await expect(usage.getByText('未確認', {exact: true})).toBeVisible()
  await usage.getByRole('button', {name: '実績を記録'}).click()
  await usage.getByLabel('確認資料・照会先と確認内容').fill('架空の受領資料')
  await usage.getByRole('button', {name: '利用日を追加'}).click()
  await usage.getByLabel('利用日', {exact: true}).fill('2026-07-01')
  await usage.getByLabel('サービス種別').selectOption('houday')
  await usage.getByRole('button', {name: '実績を保存'}).click()
  await expect(page.getByText(/支給決定市町村に算定の取扱いを確認/)).toBeVisible()
  await usage.getByRole('button', {name: '実績を記録'}).click()
  await usage.getByRole('button', {name: '利用実績 1 を削除'}).click()
  await usage.getByLabel('確認範囲').selectOption('complete')
  await usage.getByLabel('資料で対象月の利用が0日と確認した').check()
  await usage.getByLabel('確認資料・照会先と確認内容').fill('架空の訂正資料で利用0日を確認')
  await usage.getByRole('button', {name: '実績を保存'}).click()
  await expect(usage.getByText('全実績を確認済み（利用0日）')).toBeVisible()
  await usage.getByText('確認履歴（2件）').click()
  await expect(usage.getByText('架空の受領資料', {exact: true})).toBeVisible()
  await expect(page.getByRole('region', {name: '上限管理書類の送付・受領'})).toContainText('利用者負担額一覧表の受領')
})

test('reservation review shows separate start and end offsets and records their reason', async ({page}) => {
  fixture('billing-reservation-review')
  await login(page)
  await visit(page, '/billing/workflow?month=2026-07', '請求ボード')
  await openPanel(page.getByTestId('reference-checks'))
 await page.getByTestId('reservation-board').getByRole('link').click()
  await expect(page.getByRole('link', {name: '請求ボードへ戻る'})).toHaveCount(1)
  await page.getByRole('link', {name: /架空配布児童 01/}).click()
  await expect(page).toHaveURL(/child_id=\d+/)
  const row = page.getByRole('article').filter({has: page.getByRole('heading', {name: /2026-07-01\s+架空配布児童 01/})})
  await expect(row).toContainText('5分遅い')
  await expect(row).toContainText('10分遅い')
  await row.getByRole('button', {name: '時刻差の理由を記録'}).click()
  await row.getByLabel('時刻差の理由').fill('架空の記録。授業終了が遅れたため。')
  await row.getByRole('button', {name: '理由を保存'}).click()
  await expect(row).toContainText('記録した理由')
  await row.getByText('理由の履歴（1件）').click()
  await expect(row.getByText('予約 15:00〜16:55、実績 15:05〜17:05')).toBeVisible()
})

test('monthly reduction shows rounding differences and records an authority answer', async ({page}) => {
  fixture('billing-monthly-reduction')
  await login(page)
  await visit(page, '/billing/reductions?month=2026-07', '減算の確認')
  await page.getByRole('link', {name:'架空配布児童 01', exact:true}).first().click()
  const monthly = page.locator('#monthly-reduction')
  await expect(monthly.getByText('候補間の単位数の差 1単位', {exact:false})).toBeVisible()
  await monthly.getByText(/算定候補 1/).click()
  await expect(monthly.getByText(/計算前 650.*減算分 7単位/)).toBeVisible()
  await monthly.getByLabel('照会先').selectOption('nhif')
  await monthly.getByLabel('回答日').fill('2026-08-01')
  await monthly.getByLabel('回答元（機関名・担当部署）').fill('架空県国保連 請求担当')
  await monthly.getByLabel('根拠資料（資料名・版・ページまたは回答記録）').fill('架空照会票 令和8年8月1日回答')
  await monthly.getByLabel('回答内容と単位数の計算根拠').fill('架空の回答資料で6単位の減算と記載方法を確認しました。')
  const units = monthly.getByLabel('業務継続計画未策定減算（63Z061）')
  const zeroLine = monthly.getByLabel('0単位の明細の扱い（63Z061）')
  await units.fill('0')
  await expect(zeroLine).toBeVisible()
  await expect(zeroLine).toHaveValue('')
  await zeroLine.selectOption('include')
  await units.fill('6')
  await expect(zeroLine).toHaveCount(0)
  await monthly.getByRole('button', {name:'照会結果と単位数を記録'}).click()
  await expect(monthly.getByText('照会結果に基づく単位数を記録済みです。明細との一致を確定前に確認します。')).toBeVisible()
  await expect(page.getByText('保存済みの明細が確認済みの月単位減算と一致していません。請求ボードで再計算してください。', {exact:true})).toHaveCount(2)
  await expect(monthly.getByText(/保存済みの明細.*明細行なし/)).toBeVisible()
  await expect(monthly.getByText(/確認済みの結果.*-6単位/)).toBeVisible()
  await expect(monthly.getByRole('link', {name:'請求ボードで明細を再計算'})).toBeVisible()
  await monthly.getByText('照会結果の履歴（1件）').click()
  await expect(monthly.getByText(/架空県国保連 請求担当/)).toBeVisible()
})

test('confirmed preflight opens the monthly reduction answer used at confirmation', async ({page}) => {
  fixture('billing-workflow')
  fixture('billing-confirmed-monthly-answer')
  await login(page)
  await visit(page, '/billing/workflow/preflight?month=2026-07', '請求前の総合チェック')
  await page.getByRole('link', {name: /架空配布児童 02/}).click()
  await page.getByText(/架空職員a-admin.*確定時に再判定/).click()
  await page.getByRole('link', {name: '請求確定時の照会回答を開く'}).click()
  await expect(page).toHaveURL(/#monthly-answer-\d+$/)
  const history = page.locator('#monthly-reduction')
  const used = history.getByRole('listitem').filter({has: page.getByText(/請求確定時に使用した照会回答/)})
  await expect(used).toHaveCount(1)
  await expect(used).toBeInViewport()
  await expect(used.getByText('架空照会回答 第2版', {exact: true})).toBeVisible()
  await expect(history.getByText(/以前の確認記録/)).toHaveCount(1)
})

test('designation review shows both versions of the office evidence', async ({page}) => {
  fixture('billing-designation-history')
  await login(page)
  await visit(page, '/billing/reductions?month=2026-07', '減算の確認')
  const designation = page.locator('#new-designation-rate')
  const historyHeading = designation.getByText('事業所の確認履歴（直近20件）', {exact:true})
  await historyHeading.click()
  const versions = historyHeading.locator('..').getByRole('listitem')
  await expect(versions).toHaveCount(2)
  await expect(versions.nth(0)).toContainText('架空事業所台帳 第2版')
  await expect(versions.nth(1)).toContainText('架空事業所台帳 第1版')
})

test('preflight history identifies the office evidence for the designation exemption', async ({page}) => {
  fixture('billing-workflow')
  fixture('billing-designation-history')
  await login(page)
  await visit(page, '/billing/workflow/preflight?month=2026-07', '請求前の総合チェック')
  await page.getByRole('link', {name: /架空配布児童 02/}).click()
  await page.getByRole('button', {name: 'この確認結果を記録'}).click()
  const entry = page.locator('details').filter({has: page.getByText(/架空職員a-admin.*担当者が確認/)})
  await entry.locator('summary').click()
  await expect(entry.getByText(/新規指定事業所の報酬特例.*適用対象外/)).toBeVisible()
  await expect(entry.getByText('架空事業所台帳 第2版', {exact: true})).toBeVisible()
  await expect(entry.getByText('2020-04-02', {exact: true})).toBeVisible()
})

test('transport reconciliation shows unmatched claims on the billed child', async ({page}) => {
  fixture('billing-workflow')
  fixture('billing-unmatched-transport')
  await login(page)
  await visit(page, '/billing/daily-records?month=2026-07&transport=alerts', '月別の利用実績・請求確認')
  const row = page.locator('#transport-reconciliation').getByRole('row').filter({hasText:'利用日を特定できません'})
  await expect(row).toHaveCount(1)
  await expect(row).toContainText('架空配布児童 02')
  await expect(row).toContainText('迎え')
  await expect(row).toContainText('対応する利用実績なし')
  await expect(row.getByRole('link', {name:'請求ボードを開く'})).toHaveAttribute('href', /\/billing\/workflow\?/)
  const aggregate = page.locator('#transport-reconciliation').getByRole('row').filter({hasText:'利用月全体'})
  await expect(aggregate).toContainText('提出明細のサービスコード・単位数・回数が日別の算定記録と一致しません。')
  await expect(aggregate).toContainText('架空配布児童 02')
})

test('preflight from the billing board shows dated reasons and records who reviewed', async ({page}) => {
  fixture('billing-workflow')
  await login(page)
  await visit(page, '/billing/workflow?month=2026-07', '請求ボード')
  await openPanel(page.getByTestId('reference-checks'))
 await page.getByRole('link', {name: '請求前の総合チェック', exact: true}).click()
  await page.getByRole('link', {name: /架空配布児童 02/}).click()
  await expect(page.getByRole('heading', {name: '分野ごとの確認結果'})).toBeVisible()
  await page.getByRole('button',{name:'全分野を見る',exact:true}).click()
  await expect(page.locator('#preflight-areas + ul').getByRole('listitem')).toHaveCount(8)
  await page.getByText('2026-07-01', {exact: true}).click()
  await expect(page.getByText('保護者による利用実績の確認を記録していません。')).toBeVisible()
  await expect(page.getByRole('link', {name: '確認・修正画面を開く'}).filter({visible:true}).first()).toBeVisible()
  await page.getByRole('button', {name: 'この確認結果を記録'}).click()
  await expect(page.getByText('総合チェックの確認結果を記録しました。')).toBeVisible()
  await expect(page.getByText(/同じ内容の照合は記録済み/)).toBeVisible()
  await expect(page.getByRole('button',{name:'この確認結果を記録'})).toHaveCount(0)
  await expect(page.getByText(/架空職員a-admin.*担当者が確認/)).toBeVisible()
  await expect(page.getByRole('link', {name: '請求ボードへ戻る', exact:true})).toHaveCount(1)
})

test('extension review checks actual staff coverage and keeps corrective evidence', async ({page}) => {
  fixture('billing-extension-review')
  await login(page)
  await visit(page, '/billing/workflow?month=2026-07', '請求ボード')
  await openPanel(page.getByTestId('reference-checks'))
 await page.getByTestId('extension-support-board').getByRole('link').click()
  await page.getByRole('link', {name: '実配置を確認'}).click()
  const form = page.locator('#extension-staffing')
  await form.getByLabel('確認した資料と根拠').fill('架空の出勤簿・延長支援記録を照合')
  await form.getByLabel('延長支援の開始').fill('17:00')
  await form.getByLabel('延長支援の終了').fill('18:00')
  await form.getByLabel('従事した職員').selectOption({label:'架空職員a-leader'})
  await expect(form.getByText('勤務シフト 日勤 14:00　／　保育士')).toBeVisible()
  await form.getByLabel('従事開始').fill('17:00')
  await form.getByLabel('従事終了').fill('18:00')
  await form.getByLabel('基準職員として配置').check()
  await form.getByRole('button', {name:'従事した職員を追加'}).click()
  await form.getByLabel('従事した職員').nth(1).selectOption({label:'架空職員a-staff'})
  await form.getByLabel('従事開始').nth(1).fill('17:15')
  await form.getByLabel('従事終了').nth(1).fill('18:00')
  await form.getByRole('button', {name:'実配置を保存'}).click()
  await expect(form.getByText(/17:00〜17:15.*従事 1人/)).toBeVisible()
  await form.getByLabel('従事開始').nth(1).fill('17:00')
  await form.getByRole('button', {name:'実配置を保存'}).click()
  await expect(form.getByText('延長時間帯の実配置を確認済み')).toBeVisible()
  await expect(form.getByText('確認履歴（2件）')).toBeVisible()
})

test('login rejects wrong password, permits real login and logout', async ({page,isMobile}) => {
  await visit(page,'/login');
  await page.locator('#email').fill('admin-a@example.test');
  await page.locator('#password').fill('wrong-password');
  const rejection = page.waitForResponse(r=>new URL(r.url()).pathname==='/login' && r.request().method()==='POST');
  await page.getByRole('button',{name:'ログイン',exact:true}).click();
  await rejection;
  await expect(page).toHaveURL(/\/login$/);
  await expect(page.locator('form')).toBeVisible();
  await login(page);
  if (isMobile) await page.getByRole('button',{name:'メニュー',exact:true}).click();
  else await page.getByRole('button',{name:'架空職員a-admin',exact:true}).click();
  await page.getByRole('button',{name:'ログアウト',exact:true}).filter({visible:true}).click();
  await expect(page).toHaveURL('http://127.0.0.1:8765/');
  await page.goto('/children');
  await expect(page).toHaveURL(/\/login$/);
});

test('register child through form, persist dates, school and weekly schedule', async ({page}) => {
  await login(page);
  await visit(page,'/children','児童情報');
  await page.getByRole('link',{name:'＋ 新規登録',exact:true}).click();
  await page.getByPlaceholder('例：山田 太郎').fill('架空新規児童');
  await page.getByPlaceholder('例：ヤマダ タロウ').fill('カクウシンキジドウ');
  await field(page,'生年月日').fill('2018-05-06');
  await field(page,'契約開始日').fill('2026-07-01');
  await field(page,'学校','select').selectOption(String(school('a').id));
  await page.locator('input[type="checkbox"][value="mon"]').locator('..').click();
  await expect(page.locator('input[type="checkbox"][value="mon"]')).toBeChecked();
  await page.getByRole('button',{name:'登録する',exact:true}).click();
  await expect(page).toHaveURL(/\/children$/);
  await expect(page.getByRole('link',{name:'架空新規児童',exact:true})).toBeVisible();
  const s=snapshot(), child=s.children.find(c=>c.name==='架空新規児童');
  expect(child.facility_id).toBe(seeded.facilities[0].id);
  expect(child.school_id).toBe(school('a').id);
  expect(child.birthdate.slice(0,10)).toBe('2018-05-06');
  expect(child.contract_start_date.slice(0,10)).toBe('2026-07-01');
  expect(s.schedules.filter(r=>r.child_id===child.id).map(r=>r.day_of_week)).toEqual(['mon']);
});

test('edit displays existing dates and persists an unrelated change without losing them', async ({page}) => {
  await login(page);
  await visit(page,`/children/${ownChild().id}/edit`);
  await expect(field(page,'生年月日')).toHaveValue('2017-04-02');
  await expect(field(page,'契約開始日')).toHaveValue('2026-04-01');
  await field(page,'児童名').fill('架空児童変更後');
  await field(page,'学校','select').selectOption('');
  await page.getByRole('button',{name:'更新する',exact:true}).click();
  await expect(page.getByRole('heading',{name:'架空児童変更後',exact:true})).toBeVisible();
  await page.reload();
  await expect(page.getByRole('heading',{name:'架空児童変更後',exact:true})).toBeVisible();
  const c=snapshot().children.find(c=>c.id===ownChild().id);
  expect(c.school_id).toBeNull(); expect(c.birthdate.slice(0,10)).toBe('2017-04-02');
  expect(c.contract_start_date.slice(0,10)).toBe('2026-04-01');
});

test('invalid child form reports errors and writes no child', async ({page}) => {
  await login(page); await visit(page,'/children/create');
  await page.getByPlaceholder('例：ヤマダ タロウ').fill('invalid kana');
  await page.getByRole('button',{name:'登録する',exact:true}).click();
  await expect(page.locator('li').filter({hasText:'児童名'}).first()).toBeVisible();
  expect(snapshot().children).toEqual(seeded.children);
});

test('child search, contract filter and school choices stay within the facility', async ({page}) => {
  await login(page); await visit(page,'/children','児童情報');
  await expect(page.locator('tbody')).not.toContainText('架空児童b');
  await page.getByPlaceholder('名前・カナで検索').fill('架空児童a-ended');
  await page.getByRole('button',{name:'検索',exact:true}).click();
  await expect(page.locator('tbody')).toContainText('架空児童a-ended');
  await expect(page.locator('tbody')).not.toContainText('架空児童a-active');
  await page.getByPlaceholder('名前・カナで検索').fill('');
  await page.locator('select').selectOption('active');
  await expect(page.locator('tbody')).toContainText('架空児童a-active');
  await expect(page.locator('tbody')).not.toContainText('架空児童a-ended');
  await visit(page,'/children/create');
  await expect(field(page,'学校','select').locator('option')).toHaveText(['選択してください','架空学校a']);
});

test('school creation through UI is scoped and visible after reload', async ({page}) => {
  await login(page); await visit(page,'/schools/create','学校登録');
  await field(page,'学校名').fill('架空追加学校');
  await page.getByRole('button',{name:'登録する',exact:true}).click();
  await expect(page).toHaveURL(/\/schools$/); await page.reload();
  await expect(page.locator('tbody')).toContainText('架空追加学校');
  await expect(page.locator('tbody')).not.toContainText('架空学校b');
  expect(snapshot().schools.find(s=>s.name==='架空追加学校').facility_id).toBe(seeded.facilities[0].id);
});

test('admin can add a staff member without exposing the other facility', async ({page}) => {
  await login(page); await visit(page,'/staff','職員管理');
  await expect(page.locator('tbody')).not.toContainText('架空職員b');
  await page.getByRole('link',{name:'＋ 職員追加',exact:true}).click();
  await page.getByPlaceholder('例：山田太郎').fill('架空追加職員');
  await page.getByPlaceholder('例：yamada@example.com').fill('added@example.test');
  await page.getByRole('button',{name:'登録する',exact:true}).click();
  await expect(page).toHaveURL(/\/staff$/);
  await expect(page.locator('tbody')).toContainText('架空追加職員');
  const staff=snapshot().staff.find(s=>s.name==='架空追加職員');
  expect(staff.facility_id).toBe(seeded.facilities[0].id); expect(staff.role).toBe('staff');
});

test('leader can edit own child but cannot open staff management', async ({page}) => {
  await login(page,'leader'); await visit(page,`/children/${ownChild().id}/edit`);
  await field(page,'児童名').fill('架空児発管編集');
  await page.getByRole('button',{name:'更新する',exact:true}).click();
  await expect(page.getByRole('heading',{name:'架空児発管編集',exact:true})).toBeVisible();
  expect((await page.goto('/staff')).status()).toBe(403);
});

test('ordinary staff can read but cannot create edit or delete a child', async ({page}) => {
  await login(page,'staff'); await visit(page,'/children','児童情報');
  await expect(page.getByRole('link',{name:'＋ 新規登録',exact:true})).toHaveCount(0);
  await page.getByRole('link',{name:ownChild().name,exact:true}).click();
  await expect(page.getByRole('button',{name:'削除',exact:true})).toHaveCount(0);
  const r=await csrfRequest(page,'POST','/children',{name:'拒否対象',contract_status:'active'});
  expect(r.status()).toBe(403);
  expect((await page.goto(`/children/${ownChild().id}/edit`)).status()).toBe(403);
  expect(snapshot().children).toEqual(seeded.children);
});

test('direct foreign child and school paths cannot disclose or modify records', async ({page}) => {
  await login(page);
  const rejected=await csrfRequest(page,'PATCH',`/children/${foreignChild().id}`,{name:'改ざん',contract_status:'active'});
  expect(rejected.status()).toBe(403);
  expect((await page.goto(`/children/${foreignChild().id}`)).status()).toBe(403);
  await expect(page.locator('body')).not.toContainText('架空児童b');
  expect((await page.goto(`/schools/${school('b').id}/edit`)).status()).toBe(403);
  expect(snapshot().children).toEqual(seeded.children);
});

test('inactive staff cannot load business data even with correct login credentials', async ({page}) => {
  await login(page,'inactive');
  expect((await page.goto('/children')).status()).toBe(403);
  await expect(page.locator('body')).not.toContainText('架空児童a');
});

test('admin deactivation blocks an already logged-in staff member on next request', async ({page,browser}) => {
  const other=await browser.newContext({baseURL:'http://127.0.0.1:8765',serviceWorkers:'block'});
  await isolate(other);
  try {
    const staffPage=await other.newPage(); await login(staffPage,'staff');
    await visit(staffPage,'/children','児童情報');
    await login(page);
    const member=seeded.staff.find(s=>s.name==='架空職員a-staff');
    await visit(page,`/staff/${member.id}/edit`,'職員編集');
    await page.locator('label').filter({hasText:/^\s*無効\s*$/}).click();
    await page.getByRole('button',{name:'更新する',exact:true}).click();
    await expect(page).toHaveURL(/\/staff$/);
    expect(snapshot().staff.find(s=>s.id===member.id).is_active).toBe(false);
    expect((await staffPage.reload()).status()).toBe(403);
  } finally { await other.close(); }
});

test('attendance save and support record survive navigation and reload', async ({page}) => {
  await login(page,'staff');
  await visit(page,'/usage-records?date=2026-07-01','日別の出欠・利用実績');
  await expect(page.locator('main')).not.toContainText('架空児童b');
  const saved=page.waitForResponse(r=>new URL(r.url()).pathname==='/usage-records/bulk-store' && r.request().method()==='POST');
  await page.getByRole('button',{name:'この日の利用予定を保存',exact:true}).click();
  expect((await saved).status()).toBe(200);
  await page.reload();
  await expect(page.locator('main').getByRole('link',{name:'記録・連絡帳を入力',exact:true})).toHaveCount(0);
  await openModule(page,'記録・連絡帳');
  await page.getByRole('link',{name:'記録・連絡帳を入力',exact:true}).click();
  await page.getByPlaceholder('今日の行動・様子を記入してください').fill('架空の支援記録です');
  const message=page.getByPlaceholder('今日の様子を保護者向けの表現で記入してください（AI下書きも利用できます）');
  await message.fill('架空の保護者向けメッセージです');
  await page.getByRole('checkbox',{name:'保存と同時に保護者へ公開する'}).check();
  await page.getByRole('button',{name:'記録を保存',exact:true}).scrollIntoViewIfNeeded();
  const createScroll=await page.evaluate(()=>window.scrollY);
  expect(createScroll).toBeGreaterThan(100);
  await page.getByRole('button',{name:'記録を保存',exact:true}).click();
  await expect(page).toHaveURL(/\/support-records\/\d+\/edit$/);
  const editUrl=page.url();
  await expect(page.getByRole('status')).toHaveText('支援記録を保存しました。');
  expect(Math.abs(await page.evaluate(()=>window.scrollY)-createScroll)).toBeLessThan(100);
  await expect(message).toHaveValue('架空の保護者向けメッセージです');
  await expect(page.getByText('公開済み',{exact:true})).toBeVisible();
  const id=snapshot().support[0].id;
  await page.getByPlaceholder('今日の行動・様子を記入してください').fill('架空の支援記録に追記しました');
  await message.fill('架空の保護者向けメッセージに追記しました');
  await page.getByRole('button',{name:'記録を保存',exact:true}).scrollIntoViewIfNeeded();
  const updateScroll=await page.evaluate(()=>window.scrollY);
  await page.getByRole('button',{name:'記録を保存',exact:true}).click();
  await expect(page.getByRole('status')).toHaveText('支援記録を更新しました。');
  await expect(page).toHaveURL(editUrl);
  expect(Math.abs(await page.evaluate(()=>window.scrollY)-updateScroll)).toBeLessThan(10);
  await expect(page.getByRole('button',{name:'記録を保存',exact:true})).toBeEnabled();
  await page.reload();
  await expect(page.getByPlaceholder('今日の行動・様子を記入してください')).toHaveValue('架空の支援記録に追記しました');
  await expect(message).toHaveValue('架空の保護者向けメッセージに追記しました');
  await page.getByRole('link',{name:'← 記録・連絡帳へ',exact:true}).click();
  await expect(page).toHaveURL(/\/contact-notes\?date=2026-07-01$/);
  await page.getByRole('link',{name:'記録・連絡帳を編集',exact:true}).click();
  await expect(page.getByPlaceholder('今日の行動・様子を記入してください')).toHaveValue('架空の支援記録に追記しました');
  const s=snapshot(); expect(s.usage).toHaveLength(1); expect(s.support).toHaveLength(1);
  expect(s.support[0].id).toBe(id);
  expect(s.usage[0].status).toBe('attended'); expect(s.usage[0].facility_id).toBe(seeded.facilities[0].id);
  expect(s.support[0].child_id).toBe(ownChild().id); expect(s.support[0].usage_record_id).toBe(s.usage[0].id);
});

test('attendance time options use five minutes and save, reload and clear', async ({page}) => {
  await login(page,'staff');
  await visit(page,'/usage-records?date=2026-07-01','日別の出欠・利用実績');
  const arrival=page.getByRole('combobox',{name:ownChild().name+'の来所時刻',exact:true});
  const departure=page.getByRole('combobox',{name:ownChild().name+'の退所時刻',exact:true});
  const expected=Array.from({length:288},(_,i)=>`${String(Math.floor(i/12)).padStart(2,'0')}:${String(i%12*5).padStart(2,'0')}`);
  await page.getByRole('button',{name:ownChild().name+'の来所時刻の候補をすべて表示',exact:true}).click();
  const options=page.getByRole('listbox',{name:ownChild().name+'の来所時刻の候補',exact:true}).getByRole('option');
  expect(await options.allTextContents()).toEqual(expected);
  await expect(options.filter({hasText:'15:01'})).toHaveCount(0);await arrival.press('Escape');
  async function choose(control,value) {
    const saved=page.waitForResponse(r=>new URL(r.url()).pathname==='/usage-records/bulk-store' && r.request().method()==='POST');
    await control.fill(value); await control.press('Tab'); expect((await saved).status()).toBe(200);
  }
  await choose(arrival,'15:05'); await choose(departure,'17:35');
  await page.reload();
  await expect(arrival).toHaveValue('15:05'); await expect(departure).toHaveValue('17:35');
  expect(snapshot().usage[0]).toMatchObject({check_in_time:'15:05',check_out_time:'17:35'});
  await choose(arrival,''); await choose(departure,''); await page.reload();
  await expect(arrival).toHaveValue(''); await expect(departure).toHaveValue('');
  expect(snapshot().usage[0]).toMatchObject({check_in_time:null,check_out_time:null});
});

test('existing minute-precision attendance is displayed and preserved until explicitly changed', async ({page}) => {
  fixture('legacy-attendance-times');
  await login(page,'staff');
  await visit(page,'/usage-records?date=2026-07-01','日別の出欠・利用実績');
  const arrival=page.getByRole('combobox',{name:ownChild().name+'の来所時刻',exact:true});
  const departure=page.getByRole('combobox',{name:ownChild().name+'の退所時刻',exact:true});
  await expect(arrival).toHaveValue('14:31'); await expect(departure).toHaveValue('17:33');
  await expect(arrival).toHaveValue('14:31');
  const saved=page.waitForResponse(r=>new URL(r.url()).pathname==='/usage-records/bulk-store' && r.request().method()==='POST');
  await page.getByPlaceholder('メモ',{exact:true}).fill('既存時刻の保持確認');
  await page.getByPlaceholder('メモ',{exact:true}).press('Tab');
  expect((await saved).status()).toBe(200);
  await page.reload();
  expect(snapshot().usage[0]).toMatchObject({check_in_time:'14:31',check_out_time:'17:33'});
  const changed=page.waitForResponse(r=>new URL(r.url()).pathname==='/usage-records/bulk-store' && r.request().method()==='POST');
  await arrival.fill('14:35'); await arrival.press('Tab'); expect((await changed).status()).toBe(200); await page.reload();
  await expect(arrival).toHaveValue('14:35'); await expect(page.locator('#attendance-time-options option[value="14:31"]')).toHaveCount(0);
  await expect(departure).toHaveValue('17:33');
});

test('invalid CSV rejects all rows rather than saving a partial import', async ({page}) => {
  await login(page); await visit(page,'/children/bulk');
  await page.locator('input[type="file"]').setInputFiles({name:'fixture.csv',mimeType:'text/csv',buffer:Buffer.from('name,name_kana,school_name\n架空CSV児童,カクウジドウ,架空学校a\n別児童,ベツジドウ,架空学校b\n')});
  await page.getByRole('button',{name:'一括登録',exact:true}).click();
  await expect(page.getByText('エラーが見つかったため、登録は行われませんでした。').first()).toBeVisible();
  expect(snapshot().children).toEqual(seeded.children);
});

test('cancel deletion keeps child, confirm deletion soft-deletes only that child', async ({page}) => {
  await login(page); await visit(page,`/children/${ownChild().id}`);
  page.once('dialog',d=>d.dismiss()); await page.getByRole('button',{name:'削除',exact:true}).click();
  expect(snapshot().children).toEqual(seeded.children);
  page.once('dialog',d=>d.accept()); await page.getByRole('button',{name:'削除',exact:true}).click();
  await expect(page).toHaveURL(/\/children$/);
  const s=snapshot(); expect(s.children.find(c=>c.id===ownChild().id).deleted_at).not.toBeNull();
  expect(s.children.filter(c=>c.id!==ownChild().id)).toEqual(seeded.children.filter(c=>c.id!==ownChild().id));
});

test('major admin pages render actual Vue without server or JavaScript failures', async ({page}) => {
  await login(page);
  for (const [path,heading] of [['/children','児童情報'],['/staff','職員管理'],['/schools','学校管理']]) await visit(page,path,heading);
  for (const path of ['/transport','/daily-activities','/programs','/inquiries','/contact-notes','/shifts','/shift-labels','/external-facilities','/facility/edit','/billing','/billing/invoices','/billing/returns','/billing/error-claims','/billing/expenses','/billing/cap-management']) {
    await visit(page,path); await expect(page.locator('main')).toBeVisible();
    await expect(page.locator('#app')).not.toBeEmpty();
    await expect(page.locator('.workspace-shell')).toBeVisible();
    expect(await page.evaluate(()=>document.documentElement.scrollWidth<=window.innerWidth), path).toBe(true);
  }
});

test('forged foreign school is rejected by real session and CSRF validation', async ({page}) => {
  await login(page); await visit(page,'/children/create');
  const r=await csrfRequest(page,'POST','/children',{name:'不正学校',contract_status:'active',school_id:school('b').id});
  expect(r.status()).toBe(422); expect((await r.json()).errors).toHaveProperty('school_id');
  expect(snapshot().children).toEqual(seeded.children);
});

test('missing CSRF token is rejected without creating a child', async ({page}) => {
  await login(page);
  const r=await page.request.post('/children',{data:{name:'CSRF対象',contract_status:'active'},headers:{Accept:'application/json'},maxRedirects:0});
  expect(r.status()).toBe(419); expect(snapshot().children).toEqual(seeded.children);
});

test('contact publication can be withdrawn and republished without deleting history', async ({page}) => {
  const data=fixture('contact-notes');
  const own=data.notes.find(n=>n.child_id===ownChild().id);
  const foreign=data.notes.find(n=>n.facility_id!==own.facility_id);
  await login(page);
  await visit(page,'/contact-notes?date=2026-07-01','記録・連絡帳');
  page.once('dialog',d=>d.dismiss());
  await page.getByRole('button',{name:'公開を取り下げる',exact:true}).click();
  expect(snapshot().notes.find(n=>n.id===own.id).status).toBe('published');
  page.once('dialog',d=>d.accept());
  const withdrawing=page.waitForResponse(r=>new URL(r.url()).pathname===`/contact-notes/${own.id}/unpublish` && r.request().method()==='POST');
  await page.getByRole('button',{name:'公開を取り下げる',exact:true}).click();
  expect((await withdrawing).status()).toBe(302);
  await expect(page.getByText('取り下げ連携待ち・要確認',{exact:true})).toBeVisible();
  await page.reload();
  expect(snapshot().notes.find(n=>n.id===own.id)).toMatchObject({status:'draft',published_at:null,guardian_message:'架空の公開連絡帳',guardian_comment:'架空の家庭返信'});
  const forbidden=await csrfRequest(page,'POST',`/contact-notes/${foreign.id}/unpublish`,{});
  expect(forbidden.status()).toBe(403);
  expect(snapshot().notes.find(n=>n.id===foreign.id).status).toBe('published');
  page.once('dialog',d=>d.accept());
  const publishing=page.waitForResponse(r=>new URL(r.url()).pathname===`/contact-notes/${own.id}/publish` && r.request().method()==='POST');
  await page.getByRole('button',{name:'保護者に公開',exact:true}).click();
  expect((await publishing).status()).toBe(302);
  await expect(page.getByRole('button',{name:'公開を取り下げる',exact:true})).toBeVisible();
  expect(snapshot().notes.find(n=>n.id===own.id)).toMatchObject({status:'published',withdrawn_at:null,guardian_comment:'架空の家庭返信'});
});

test('staff reviews the morning family entry before any support record is written',async({page})=>{
  fixture('morning-entry'); await login(page,'staff');
  await visit(page,'/contact-notes?date=2026-07-01','記録・連絡帳');
  await expect(page.getByText('架空の利用前の体調連絡',{exact:true})).toBeVisible();
  await expect(page.getByText('体温：36.6',{exact:false})).toBeVisible();
  await expect(page.getByText('保護者確認印済み',{exact:false})).toHaveCount(0);
  await page.getByRole('button',{name:'家庭からの連絡を確認した',exact:true}).click();
  await expect(page.getByText(/事業所確認済み /)).toBeVisible();
  await page.reload(); await expect(page.getByText(/事業所確認済み /)).toBeVisible();
  expect(snapshot().notes[0].guardian_checked_at).not.toBeNull();
  expect(snapshot().notes[0].status).toBe('draft');
});



test('categorized navigation has one child entry, preserves tabs and date', async ({page,isMobile}) => {
  await login(page);
  if (isMobile) {
    const trigger=page.getByRole('button',{name:'メニュー',exact:true});
    await trigger.click();
    await expect(page.getByRole('dialog',{name:'メニュー',exact:true})).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(trigger).toBeFocused();
    await trigger.click();
  }
  const nav=page.getByRole('navigation',{name:'業務メニュー',exact:true}).filter({visible:true});
  for(const name of ['ホーム','日々の業務','児発管・管理者業務','請求・会計','事業所運営','設定']) await expect(nav.locator('summary').filter({hasText:name})).toBeVisible();
  await expect(nav.getByRole('link',{name:'支援計画・モニタリング',exact:true})).toHaveCount(0);
  await expect(nav.getByRole('link',{name:'受給者証・利用契約',exact:true})).toHaveCount(0);
  await expect(nav.locator('a[href*="/children"]')).toHaveCount(1);
  await nav.locator('summary').filter({hasText:'児発管・管理者業務'}).click();
  await nav.getByRole('link',{name:'児童情報',exact:true}).click();
  await expect(page).toHaveURL(/\/children$/);
  const childNav=page.getByRole('navigation',{name:'業務メニュー',exact:true}).filter({visible:true});
  if(!await childNav.isVisible()) await page.getByRole('button',{name:'メニュー',exact:true}).click();
  await expect(childNav.getByRole('link',{name:'児童情報',exact:true})).toHaveAttribute('aria-current','page');
  if(isMobile) await page.getByRole('button',{name:'閉じる',exact:true}).click();
  await page.getByRole('link',{name:ownChild().name,exact:true}).click();
  await page.getByRole('button',{name:/^支援計画/}).click();
  await expect(page.getByRole('heading',{name:'個別支援計画',exact:true})).toBeVisible();
  await page.reload();
  await expect(page.getByRole('heading',{name:'個別支援計画',exact:true})).toBeVisible();
  await visit(page,'/usage-records?date=2026-07-01','日別の出欠・利用実績');
  await expect(page.getByRole('navigation',{name:'同じ日の業務',exact:true})).toHaveCount(0);
  await openModule(page,'記録・連絡帳');
  await expect(page).toHaveURL(/\/contact-notes\?date=2026-07-01$/);
  expect(await page.evaluate(()=>document.documentElement.scrollWidth<=window.innerWidth)).toBe(true);
  await visit(page,'/dashboard?date=2026-07-01','今日の業務');
  await page.locator('#management-work').getByRole('link',{name:'学校日・休業日設定',exact:true}).click();
  await expect(page).toHaveURL(/\/school-calendar\?month=2026-07$/);
  await expect(page.locator('input[type=month]')).toHaveValue('2026-07');
});

test('daily work leads staff from family review to one saved record without losing input', async ({page,isMobile}) => {
  fixture('morning-entry');fixture('legacy-attendance-times');
  await login(page,'staff');
  if(isMobile) await page.getByRole('button',{name:'メニュー',exact:true}).click();
  const nav=page.getByRole('navigation',{name:'業務メニュー',exact:true}).filter({visible:true});
  await expect(nav.locator('summary').filter({hasText:'請求・会計'})).toHaveCount(0);
  await expect(nav.getByRole('link',{name:'事業所設定',exact:true})).toHaveCount(0);
  if(isMobile) await page.getByRole('button',{name:'閉じる',exact:true}).click();
  await visit(page,'/dashboard?date=2026-07-01','今日の業務');
  await expect(page.locator('a[href*="/school-calendar"]')).toHaveCount(0);
  await expect(page.getByRole('navigation', {name:'この日の確認順',exact:true})).toHaveCount(0);
  await expect(page.getByRole('heading',{name:'利用・欠席',exact:true})).toBeVisible();
  await expect(page.getByRole('link',{name:/連絡帳の連携未完了/})).toBeVisible();
  await expect(page.locator('.workspace-shell')).toBeVisible();
  expect(await page.evaluate(()=>document.documentElement.scrollWidth<=window.innerWidth)).toBe(true);
  await expect(page.locator('main')).not.toContainText(foreignChild().name);
  const home=page.locator('main');
  await expect(home.getByRole('heading',{name:'未対応業務',exact:true})).toBeVisible();
  await expect(home.getByRole('heading',{name:'対応が必要な児童',exact:true})).toHaveCount(0);
  await expect(home.getByText('児童別の状況',{exact:true})).toHaveCount(0);
  await expect(home.getByRole('button',{name:/全児童の状況/})).toHaveCount(0);
  await expect(home.getByRole('link',{name:'家庭の連絡が未確認 1人',exact:true})).toBeVisible();
  await home.getByRole('link',{name:'支援記録未入力 1人',exact:true}).click();
  await expect(page).toHaveURL(/\/contact-notes\?date=2026-07-01&task=record$/);
  await expect(page.getByRole('status')).toContainText('支援記録未入力');
  await page.getByRole('link',{name:'記録・連絡帳を入力',exact:true}).click();
  const behavior=page.getByPlaceholder('今日の行動・様子を記入してください');
  await behavior.fill('家庭の連絡を読みながら入力した架空の記録');
  const family=page.getByRole('region',{name:'家庭からの連絡',exact:true});
  await expect(family).toContainText('架空の利用前の体調連絡');
  await family.getByRole('button',{name:'家庭からの連絡を確認した',exact:true}).click();
  await expect(family).toContainText('事業所確認済み');
  await expect(behavior).toHaveValue('家庭の連絡を読みながら入力した架空の記録');
  await page.getByRole('button',{name:'記録を保存',exact:true}).click();
  await expect(page).toHaveURL(/\/support-records\/\d+\/edit$/);
  await expect(page.getByRole('status')).toHaveText('支援記録を保存しました。');
  await visit(page,'/dashboard?date=2026-07-01','今日の業務');
  await expect(home.getByRole('link',{name:'家庭の連絡が未確認 0人',exact:true})).toBeVisible();
  await expect(home.getByRole('link',{name:'支援記録未入力 0人',exact:true})).toBeVisible();
  await home.getByRole('link',{name:'連絡帳未入力 1人',exact:true}).click();
  await expect(page).toHaveURL(/\/contact-notes\?date=2026-07-01&task=report$/);
  await page.getByRole('link',{name:'記録・連絡帳を編集',exact:true}).click();
  await expect(behavior).toHaveValue('家庭の連絡を読みながら入力した架空の記録');
  expect(snapshot().support).toHaveLength(1);
  expect(await page.evaluate(()=>document.documentElement.scrollWidth<=window.innerWidth)).toBe(true);
});

test('candidate button shows every staff member without clearing current value; search, keyboard and saving work', async ({page}) => {
  await login(page)
  await visit(page,'/transport?date=2026-07-01','送迎一覧')
  const { checkPicker } = await import('../picker-check.mjs')
  await checkPicker(page, expect)
})


test('dashboard shows all staff transport read-only and editing has one sidebar entry', async ({page}) => {
  fixture('morning-entry'); fixture('legacy-attendance-times');
  await login(page);
  await visit(page,'/dashboard?date=2026-07-01','今日の業務');
  const transport=page.locator('#transport-work');
  await expect(transport.getByText('送迎一覧を開く',{exact:true})).toBeVisible();
  await expect(transport.getByText('送迎担当を割り当てる',{exact:true})).toHaveCount(0);
  await expect(page.locator('main a[href*="/support-records/"]')).toHaveCount(0);
  await expect(transport.getByRole('link',{name:'送迎一覧を開く',exact:true})).toBeVisible();
  await openModule(page,'送迎一覧');
  await expect(page).toHaveURL(/\/transport\?date=2026-07-01$/);
  await page.getByText('送迎担当を割り当てる',{exact:true}).click();
  const form=page.locator('main form');
  await form.getByLabel('児童',{exact:true}).selectOption(String(ownChild().id));
  await form.getByLabel('担当職員',{exact:true}).selectOption(String(seeded.staff.find(s=>s.name==='架空職員a-staff').id));
  await form.getByLabel('時刻',{exact:true}).fill('14:30');
  await form.getByLabel('場所',{exact:true}).fill('学校');
  await form.getByRole('button',{name:'保存',exact:true}).click();
  await expect(page.getByRole('status')).toHaveText('送迎担当を更新しました。');
  await expect(page).toHaveURL(/\/transport\?date=2026-07-01$/);
  await openModule(page,'今日の業務');
  await expect(transport.getByRole('cell',{name:'架空職員a-staff',exact:true})).toBeVisible();
  await expect(transport.getByRole('button',{name:'担当変更',exact:true})).toHaveCount(0);
  const headerBox=await transport.locator('.transport-section-header').boundingBox();
  const tableBox=await transport.locator('table').first().boundingBox();
  await expect(transport.getByRole('region',{name:'迎えの送迎',exact:true})).toBeVisible();
  await expect(transport.getByRole('region',{name:'送りの送迎',exact:true})).toBeVisible();
  expect(await transport.locator('table').first().locator('thead th').allTextContents()).toEqual(['時間','場所','担当職員','児童']);
  expect(tableBox.y-headerBox.y-headerBox.height).toBeGreaterThanOrEqual(12);
  await expect(transport).not.toContainText('p-yoyakuと共通の担当です');
});


test('secondary export tools stay closed, open by keyboard, and retain input when closed', async ({page}) => {
  await login(page);
  await openModule(page,'記録・連絡帳');
  const trigger=page.getByRole('button',{name:'年間PDF出力（記録の保存用）',exact:true});
  await expect(trigger).toHaveAttribute('aria-expanded','false');
  const year=page.getByLabel('出力する年',{exact:true});
  await expect(year).not.toBeVisible();
  await trigger.focus(); await page.keyboard.press('Enter');
  await expect(trigger).toHaveAttribute('aria-expanded','true');
  await expect(year).toBeVisible();
  const value=await year.inputValue();
  await trigger.click();
  await expect(year).not.toBeVisible();
  await expect(page.locator('#annual-contact-export')).toHaveAttribute('inert','');
  await trigger.press('Enter');
  await expect(year).toHaveValue(value);
  await page.emulateMedia({reducedMotion:'reduce'});
  expect(await page.locator('#annual-contact-export').evaluate(el=>getComputedStyle(el).transitionDuration)).toBe('0s');
});


test('overview names, menu guidance, no-op allergy notes and role sections stay clear', async ({page,isMobile}) => {
  fixture('no-special-notes');
  await login(page);
  await visit(page,'/dashboard?date=2026-07-01','今日の業務');
  await expect(page.locator('.workspace-brand-mark')).toHaveCount(0);
  await expect(page.locator('main')).not.toContainText('ここで未対応を把握し');
  await expect(page.locator('main')).not.toContainText('保存済みの出欠');
  await expect(page.locator('#daily-visits').locator('..')).toContainText('利用児童');
  const visits=page.getByRole('region',{name:'利用・欠席',exact:true});
  await expect(visits).not.toContainText('特記事項なし');
  await expect(visits).toContainText('卵アレルギー');
  for (const [id,heading] of [['staff-work','職員の確認事項'],['management-work','管理者・児発管の確認事項'],['office-work','事務の確認事項']]) {
    await expect(page.locator('#'+id).getByRole('heading',{name:heading,exact:true})).toBeVisible();
  }
  const colors=await page.locator('.workspace-role-header').evaluateAll(nodes=>nodes.map(node=>getComputedStyle(node).backgroundColor));
  expect(new Set(colors).size).toBe(3);
  expect(await page.locator('.workspace-jump').evaluateAll(nodes=>nodes.map(node=>getComputedStyle(node).backgroundColor))).toEqual(colors);
  await visits.getByRole('link',{name:'日別の出欠・利用実績を開く',exact:true}).click();
  await expect(page).toHaveURL(/\/usage-records\?date=2026-07-01$/);
  await expect(page.locator('.workspace-page-header')).toHaveCSS('background-color',colors[0]);
  await expect(page.getByRole('article',{name:ownChild().name+'の出席記録',exact:true})).not.toContainText('特記事項なし');
  await expect(page.getByRole('group',{name:ownChild().name+'の利用時間',exact:true})).toBeVisible();
  await expect(page.getByRole('group',{name:ownChild().name+'の送迎・請求',exact:true})).toBeVisible();
  expect(await page.evaluate(()=>document.documentElement.scrollWidth<=window.innerWidth)).toBe(true);
  await openModule(page,'今日の業務');
  await expect(page.getByRole('heading',{name:'今日の業務',exact:true})).toBeVisible();
  if(isMobile) await expect(page.getByRole('dialog',{name:'メニュー',exact:true})).not.toBeVisible();
});

test('activity edit and delete align and the editor retains its content', async ({page}) => {
  fixture('daily-activity');
  await login(page);
  await visit(page,'/daily-activities?date=2026-07-01','療育予定・年間行事');
  const actions=page.locator('.workspace-row-actions').first();
  const edit=actions.getByRole('link',{name:'編集',exact:true});
  const remove=actions.getByRole('button',{name:'削除',exact:true});
  const e=await edit.boundingBox(), d=await remove.boundingBox();
  expect(Math.abs(e.y-d.y)).toBeLessThan(1);expect(Math.abs(e.height-d.height)).toBeLessThan(1);
  expect(d.x).toBeGreaterThan(e.x+e.width);
  await edit.click();
  await expect(page.getByRole('button',{name:'予定を編集',exact:true})).toHaveAttribute('aria-expanded','true');
  await expect(page.getByPlaceholder('プログラム選択時は省略可')).toHaveValue('架空の読み聞かせ');
  expect(await page.evaluate(()=>document.documentElement.scrollWidth<=window.innerWidth)).toBe(true);
});


test('absence contacts keep drafts, appear below visits in one card and are reversible with audit retention', async ({page}) => {
  fixture('morning-entry');
  await login(page);
  await visit(page,'/absences?date=2026-07-01','欠席連絡・相談記録');
  let board=page.locator('.ab-board');
  await expect(board.getByText('営業日を設定・確認',{exact:true})).toHaveCount(0);
  const refresh=board.getByRole('button',{name:'最新の状態に更新',exact:true});
  await expect(refresh).toHaveCSS('border-top-width','0px');
  await expect(refresh).toHaveCSS('background-color','rgba(0, 0, 0, 0)');
  await refresh.click();await expect(board.locator('..')).toHaveAttribute('aria-busy','false');await expect(board.locator('[data-child-select]')).toBeVisible();
  const selector=await board.locator('[data-child-select]').boundingBox(),add=await board.getByRole('button',{name:'欠席記録を追加',exact:true}).boundingBox();
  expect(Math.abs(selector.y-add.y)).toBeLessThan(1);expect(Math.abs(selector.height-add.height)).toBeLessThan(1);
  await board.getByRole('link',{name:'事業所設定',exact:true}).click();
  await expect(page).toHaveURL(/\/facility\/edit#absence-calendar$/);
  const calendar=page.getByRole('region',{name:'欠席判定に使う営業日',exact:true});
  for(const day of ['月','火','水','木','金','土','日']) await calendar.getByLabel(day,{exact:true}).check();
  await calendar.getByLabel('臨時休業日（1行に1日、YYYY-MM-DD）',{exact:true}).fill('2026-07-06');
  await calendar.getByRole('button',{name:'営業日を確認して保存',exact:true}).click();
  await expect(calendar.getByRole('status')).toHaveText('営業日を保存しました。');
  await page.reload();await expect(calendar.getByLabel('月',{exact:true})).toBeChecked();
  await expect(calendar.getByLabel('臨時休業日（1行に1日、YYYY-MM-DD）',{exact:true})).toHaveValue('2026-07-06');
  await visit(page,'/absences?date=2026-07-01','欠席連絡・相談記録');
  board=page.locator('.ab-board');
  await board.locator('[data-child-select]').selectOption(String(ownChild().id));
  await board.getByRole('button',{name:'欠席記録を追加',exact:true}).click();
  const form=board.locator('form[data-child]');
  await form.getByLabel('欠席理由',{exact:true}).fill('発熱のため自宅で休養');
  await form.getByLabel('連絡日時（日本時間）の日付',{exact:true}).fill('2026-07-01');
  await form.getByRole('combobox',{name:'連絡日時（日本時間）の時刻',exact:true}).fill('09:00');
  await form.getByRole('combobox',{name:'連絡日時（日本時間）の時刻',exact:true}).press('Tab');
  await form.getByLabel('連絡手段',{exact:true}).selectOption('line');
  await form.getByLabel('連絡者（母・父など）',{exact:true}).fill('母');
  await form.getByRole('button',{name:'この記録を保存',exact:true}).click();
  await expect(board.getByRole('status')).toHaveText('保存しました。');
  await expect(board.locator('summary').first()).toContainText('記録不足');
  await visit(page,'/dashboard?date=2026-07-01','今日の業務');
  const summary=page.getByRole('region',{name:'利用・欠席',exact:true});
  const counts=page.locator('[aria-label="利用・欠席の集計"]');
  await expect(counts).toContainText('契約中');
  await expect(counts).toContainText('利用');
  await expect(counts).toContainText('欠席 1人');
  await expect(counts).not.toContainText('出席');
  await expect(summary).toContainText(ownChild().name);
  await expect(summary).toContainText('発熱のため自宅で休養');
  await expect(summary).toContainText('LINE');
  await expect(summary.locator('.daily-visits-list').getByText(ownChild().name,{exact:true})).toHaveCount(0);
  const countsY=await counts.boundingBox(), summaryY=await summary.boundingBox(), visitsY=await page.locator('#daily-visits').boundingBox(), absencesY=await page.locator('#daily-absences').boundingBox(), transportY=await page.locator('#staff-transport').boundingBox(), activityY=await page.locator('#activity-preparation').boundingBox();
  expect(countsY.y+countsY.height).toBeLessThanOrEqual(summaryY.y);expect(visitsY.y).toBeLessThan(absencesY.y);expect(summaryY.y+summaryY.height).toBeLessThanOrEqual(transportY.y);expect(transportY.y).toBeLessThan(activityY.y);
  await visit(page,'/absences?date=2026-07-01','欠席連絡・相談記録');
  await board.locator('.ab-record > summary').click();
  await form.getByLabel('欠席として記録する（解除すると欠席取消。記録は保持）',{exact:true}).uncheck();
  await form.getByRole('button',{name:'この記録を保存',exact:true}).click();
  await expect(board.getByRole('status')).toHaveText('保存しました。');
  await expect(board.locator('.ab-record > summary')).toContainText('欠席取消');
  expect(await page.evaluate(()=>document.documentElement.scrollWidth<=window.innerWidth)).toBe(true);
});


test('repeated absence clicks stay on the same child, highlight immediately and persist only that child', async ({page}) => {
  fixture('attendance-roster');
  const before=snapshot();
  await login(page,'staff');
  await visit(page,'/usage-records?date=2026-12-02','日別の出欠・利用実績');
  const cards=page.locator('.attendance-entry');
  const order=await cards.evaluateAll(rows=>rows.map(r=>r.getAttribute('aria-label')));
  expect(order).toHaveLength(3);
  const first=cards.first();
  const targetName=(await first.getAttribute('aria-label')).replace(/の出席記録$/,'');
  const target=before.children.find(c=>c.name===targetName);
  await expect(page.locator('main')).not.toContainText('アレルギー');
  await expect(page.locator('main')).not.toContainText('架空の配慮情報');
  const button=first.getByRole('button',{name:'欠席（連絡あり）',exact:true});
  await button.scrollIntoViewIfNeeded();
  const rect=await button.boundingBox();
  const saved=page.waitForResponse(r=>new URL(r.url()).pathname==='/usage-records/bulk-store' && r.request().method()==='POST');
  // The reported failure is repeated clicks at the same physical position.
  for(let i=0;i<5;i++) { await page.mouse.click(rect.x+rect.width/2,rect.y+rect.height/2); }
  expect((await saved).status()).toBe(200);
  expect(await cards.evaluateAll(rows=>rows.map(r=>r.getAttribute('aria-label')))).toEqual(order);
  await expect(button).toHaveAttribute('aria-pressed','true');
  await expect(button).toHaveClass(/bg-amber-50/);
  await expect(button).toHaveCSS('background-color','rgb(255, 251, 235)');
  const counts=page.locator('.grid.grid-cols-4').first().locator(':scope > div');
  await expect(counts.nth(1).locator('.text-2xl')).toHaveText('2');
  await expect(counts.nth(2).locator('.text-2xl')).toHaveText('1');
  await expect(cards.locator('[aria-pressed="true"]').filter({hasText:'欠席（連絡あり）'})).toHaveCount(1);
  for(const row of before.usage) expect(snapshot().usage.find(r=>r.id===row.id)).toMatchObject({status:row.child_id===target.id?'absent_notice':row.status});
  await page.reload();
  const targetCard=page.getByRole('article',{name:targetName+'の出席記録',exact:true});
  await expect(targetCard.getByRole('button',{name:'欠席（連絡あり）',exact:true})).toHaveAttribute('aria-pressed','true');
  // Each choice affects this child only, including returning to attended.
  for(const [label,status] of [['無断欠席','absent'],['キャンセル','cancel'],['出席','attended']]) {
    const response=page.waitForResponse(r=>new URL(r.url()).pathname==='/usage-records/bulk-store' && r.request().method()==='POST');
    await targetCard.getByRole('button',{name:label,exact:true}).click();
    expect((await response).status()).toBe(200);
    await expect(targetCard).toHaveAttribute('data-attendance-status',status);
    for(const row of before.usage) expect(snapshot().usage.find(r=>r.id===row.id)).toMatchObject({status:row.child_id===target.id?status:row.status});
  }
});

test('rapid attendance edits wait for the preceding save and persist the latest selection', async ({page}) => {
  fixture('attendance-roster');
  await login(page,'staff');await visit(page,'/usage-records?date=2026-12-02','日別の出欠・利用実績');
  let release;
  const gate=new Promise(resolve=>{release=resolve});
  const writes=[];
  await page.route('**/usage-records/bulk-store',async route=>{
    writes.push(route.request().postDataJSON());
    const response=await route.fetch();
    if(writes.length===1) await gate;
    await route.fulfill({response});
  });
  const row=page.getByRole('article',{name:ownChild().name+'の出席記録',exact:true});
  try {
    await row.getByRole('button',{name:'欠席（連絡あり）',exact:true}).click();
    await expect.poll(()=>writes.length).toBe(1);
    await row.getByRole('button',{name:'出席',exact:true}).click();
    await row.getByRole('button',{name:'無断欠席',exact:true}).click();
    await row.getByRole('button',{name:'欠席（連絡あり）',exact:true}).click();
    await expect(row.getByRole('button',{name:'欠席（連絡あり）',exact:true})).toHaveAttribute('aria-pressed','true');
    expect(writes).toHaveLength(1);
  } finally { release(); }
  await expect.poll(()=>writes.length).toBe(2);
  await expect(page.getByText('✓ 保存完了',{exact:true}).first()).toBeVisible();
  expect(writes[1].records).toEqual([{child_id:ownChild().id,status:'absent_notice'}]);
  expect(writes[1].records.find(r=>r.child_id===ownChild().id).status).toBe('absent_notice');
  await page.reload();await expect(row).toHaveAttribute('data-attendance-status','absent_notice');
  expect(snapshot().usage.filter(r=>r.status!=='attended').map(r=>r.child_id)).toEqual([ownChild().id]);
});

test('failed attendance save keeps the edit visible and can be explicitly retried', async ({page}) => {
  fixture('attendance-roster');await login(page,'staff');await visit(page,'/usage-records?date=2026-12-02','日別の出欠・利用実績');
  let fail=true;
  await page.route('**/usage-records/bulk-store',route=>fail?route.fulfill({status:419,contentType:'application/json',body:'{"message":"expired"}'}):route.continue());
  const row=page.getByRole('article',{name:ownChild().name+'の出席記録',exact:true});
  await row.getByRole('button',{name:'欠席（連絡あり）',exact:true}).click();
  await expect(page.getByRole('alert')).toContainText('入力内容は画面に残っています');
  await expect(page.locator('header').getByText('保存済み',{exact:true})).toHaveCount(0);
  page.once('dialog',dialog=>dialog.dismiss());
  await page.getByRole('button',{name:'▶',exact:true}).click();
  await expect(page.getByLabel('利用日',{exact:true})).toHaveValue('2026-12-02');
  await expect(row).toHaveAttribute('data-attendance-status','absent_notice');
  expect(snapshot().usage.find(r=>r.child_id===ownChild().id).status).toBe('attended');
  fail=false;
  await page.getByRole('button',{name:'再保存',exact:true}).click();
  await expect(page.getByText('✓ 保存完了',{exact:true}).first()).toBeVisible();
  await page.reload();await expect(row).toHaveAttribute('data-attendance-status','absent_notice');
});


test('contact delivery shows safe reasons, retries without changing publication and refreshes completion', async ({page}) => {
  fixture('contact-delivery');
  await login(page,'staff');
  await visit(page,'/contact-notes?date=2026-07-01','記録・連絡帳');
  const row=page.locator('#child-'+ownChild().id);
  await expect(row).toContainText('p-yoyakuで認証されませんでした。');
  await expect(page.locator('body')).not.toContainText('synthetic-private-token');
  const before=snapshot().notes.find(n=>n.child_id===ownChild().id);
  page.once('dialog',d=>d.dismiss());
  await row.getByRole('button',{name:'連携を再試行',exact:true}).click();
  await expect(row.getByRole('button',{name:'連携を再試行',exact:true})).toBeEnabled();
  page.once('dialog',d=>d.accept());
  await row.getByRole('button',{name:'連携を再試行',exact:true}).click();
  await expect(row).toContainText('送信処理の完了待ち');
  await expect(row.getByRole('button',{name:'連携を再試行',exact:true})).toBeDisabled();
  const after=snapshot().notes.find(n=>n.id===before.id);
  expect(after).toMatchObject({status:before.status,published_at:before.published_at,guardian_message:before.guardian_message});
  fixture('contact-delivery-complete');
  await page.getByRole('button',{name:'最新の状態に更新',exact:true}).click();
  await expect(row.getByText('連携完了',{exact:true})).toBeVisible();
  await expect(row.getByRole('button',{name:'連携を再試行',exact:true})).toHaveCount(0);
  await expect(page).toHaveURL(/\/contact-notes\?date=2026-07-01$/);
  expect(await page.evaluate(()=>document.documentElement.scrollWidth<=window.innerWidth)).toBe(true);
});


test('monthly school calendar supports cells, Excel paste and bulk settings and attendance is read-only',async({page})=>{
  fixture('school-calendar');await login(page);
  await visit(page,'/school-calendar?month=2026-07','学校日・休業日設定');
  const filterBox=await page.getByLabel('学校で絞り込み',{exact:true}).boundingBox();
  const bulkBox=await page.getByRole('button',{name:'一括設定・コピペの使い方',exact:true}).boundingBox();
  expect(filterBox.y+filterBox.height).toBeLessThan(bulkBox.y);
  const first=page.getByRole('checkbox',{name:ownChild().name+' 2026-07-01',exact:true});
  await expect(page.getByText('✓ 学校日　□ 休業日',{exact:true})).toBeVisible();
  await expect(page.locator('main')).not.toContainText('未設定');
  await expect(first).toHaveJSProperty('indeterminate',false);
  await expect(first).not.toBeChecked();
  await first.check();
  await first.uncheck();
  await expect(first).toHaveJSProperty('indeterminate',false);
  await first.evaluate(node=>{const data=new DataTransfer();data.setData('text/plain','学校日\t休業日');node.dispatchEvent(new ClipboardEvent('paste',{clipboardData:data,bubbles:true,cancelable:true}))});
  await expect(first).toBeChecked();
  await expect(page.getByRole('checkbox',{name:ownChild().name+' 2026-07-02',exact:true})).not.toBeChecked();
  await page.getByRole('button',{name:'変更をまとめて保存',exact:true}).click();
  await expect(page.getByRole('status')).toHaveText('学校日・休業日を保存しました。');
  await page.reload();await expect(first).toBeChecked();
  await first.evaluate(node=>{
    const data = new DataTransfer();
    data.setData('text/plain','学校日');
    node.dispatchEvent(new ClipboardEvent('paste',{clipboardData:data,bubbles:true,cancelable:true}));
  });
  await expect(page.getByRole('status')).toHaveText('変更はありません。');
  await expect(page.getByRole('button',{name:'変更をまとめて保存',exact:true})).toBeDisabled();
  const schoolFilter=page.getByLabel('学校で絞り込み',{exact:true});
  const selectAll=page.getByRole('checkbox',{name:'表示中の児童を全選択',exact:true});
  await schoolFilter.selectOption('学校未登録');await selectAll.check();
  await schoolFilter.selectOption('');await expect(selectAll).not.toBeChecked();
  await expect(page.getByRole('checkbox',{name:ownChild().name+'を選択',exact:true})).not.toBeChecked();
  await expect(first).toBeChecked();
  await page.getByRole('checkbox',{name:ownChild().name+'を選択',exact:true}).check();
  await page.getByRole('button',{name:'一括設定・コピペの使い方',exact:true}).click();
  await page.getByLabel('開始日',{exact:true}).fill('2026-07-03');await page.getByLabel('終了日',{exact:true}).fill('2026-07-03');
  await page.getByRole('button',{name:'選択した児童に適用',exact:true}).click();
  await expect(page.getByRole('checkbox',{name:ownChild().name+' 2026-07-03',exact:true})).toBeChecked();
  await page.getByRole('button',{name:'変更をまとめて保存',exact:true}).click();
  await expect(page.getByRole('status')).toHaveText('学校日・休業日を保存しました。');
  expect(await page.evaluate(()=>document.documentElement.scrollWidth<=window.innerWidth)).toBe(true);
  await visit(page,'/usage-records?date=2026-07-02','日別の出欠・利用実績');
  const article=page.getByRole('article',{name:ownChild().name+'の出席記録',exact:true});
  await expect(article.getByText('休業日',{exact:true})).toBeVisible();
  await expect(article.getByText('放課後等デイサービス',{exact:true})).toBeVisible();
  await expect(article.getByRole('checkbox',{name:'学校日',exact:true})).toHaveCount(0);
  await expect(article.getByRole('combobox',{name:ownChild().name+'のサービス種別',exact:true})).toHaveCount(0);
});

test('monthly school calendar preserves unsaved edits on a revision conflict and refresh needs consent',async({page})=>{
  fixture('school-calendar');await login(page);
  await visit(page,'/school-calendar?month=2026-07','学校日・休業日設定');
  const first=page.getByRole('checkbox',{name:ownChild().name+' 2026-07-01',exact:true});
  await test.step('select school day',async()=>{await first.check()});await test.step('simulate concurrent update',async()=>{fixture('school-calendar-concurrent')});
  await test.step('save with conflicting revision',async()=>{await page.getByRole('button',{name:'変更をまとめて保存',exact:true}).click()});
  await expect(page.getByRole('alert')).toContainText('他の職員が更新しました');await expect(first).toBeChecked();
  await test.step('cancel refresh and retain edits',async()=>{page.once('dialog',d=>d.dismiss());await page.getByRole('button',{name:'最新の状態に更新',exact:true}).click()});
  await expect(first).toBeChecked();
  await test.step('accept refresh and load saved holiday',async()=>{page.once('dialog',d=>d.accept());await page.getByRole('button',{name:'最新の状態に更新',exact:true}).click()});
  await expect(first).not.toBeChecked();await expect(first).toHaveJSProperty('indeterminate',false);await expect(page.getByRole('button',{name:'変更をまとめて保存',exact:true})).toBeDisabled();
});

test('school bulk settings cover December 1 through 31 and preserve dates and children outside a later range',async({page})=>{
  fixture('school-calendar-bulk');await login(page);
  await visit(page,'/school-calendar?month=2026-12','学校日・休業日設定');
  const cell=(name,day)=>page.getByRole('checkbox',{name:`${name} 2026-12-${String(day).padStart(2,'0')}`,exact:true});
  await page.getByRole('checkbox',{name:ownChild().name+'を選択',exact:true}).check();
  await page.getByRole('button',{name:'一括設定・コピペの使い方',exact:true}).click();
  await page.getByRole('button',{name:'すべての曜日',exact:true}).click();
  await page.getByRole('button',{name:'選択した児童に適用',exact:true}).click();
  for(let day=1;day<=31;day++)await expect(cell(ownChild().name,day)).toBeChecked();
  await expect(cell('架空の一括設定対象外児童',1)).toHaveJSProperty('indeterminate',false);
  await expect(cell('架空の一括設定対象外児童',1)).not.toBeChecked();
  await page.getByLabel('開始日',{exact:true}).fill('2026-12-07');
  await page.getByLabel('終了日',{exact:true}).fill('2026-12-11');
  await page.getByLabel('設定値',{exact:true}).selectOption('holiday');
  await page.getByRole('button',{name:'選択した児童に適用',exact:true}).click();
  await page.getByRole('button',{name:'変更をまとめて保存',exact:true}).click();
  await expect(page.getByRole('status')).toHaveText('学校日・休業日を保存しました。');
  await page.reload();
  for(let day=1;day<=31;day++){
    await expect(cell(ownChild().name,day)).toHaveJSProperty('checked',day<7||day>11);
    await expect(cell(ownChild().name,day)).toHaveJSProperty('indeterminate',false);
    await expect(cell('架空の一括設定対象外児童',day)).toHaveJSProperty('indeterminate',false);
    await expect(cell('架空の一括設定対象外児童',day)).not.toBeChecked();
  }
  await cell(ownChild().name,7).check();await cell(ownChild().name,1).uncheck();
  await page.getByRole('button',{name:'変更をまとめて保存',exact:true}).click();
  await expect(page.getByRole('status')).toHaveText('学校日・休業日を保存しました。');await page.reload();
  await expect(cell(ownChild().name,7)).toBeChecked();await expect(cell(ownChild().name,1)).not.toBeChecked();
  await expect(cell(ownChild().name,1)).toHaveJSProperty('indeterminate',false);
  expect(await cell(ownChild().name,1).locator('..').evaluate(node=>node.closest('td').getBoundingClientRect().width)).toBeLessThan(65);
  expect(await page.evaluate(()=>document.documentElement.scrollWidth<=window.innerWidth)).toBe(true);
});


test('transport overview separates directions and shows matching trip details once with all children', async ({page}) => {
  fixture('transport-summary');await login(page,'staff');
  await visit(page,'/dashboard?date=2026-07-01','今日の業務');
  const transport=page.locator('#transport-work');
  for(const [direction,time,location] of [['迎え','14:30','架空学校a'],['送り','17:30','自宅']]) {
    const section=transport.getByRole('region',{name:direction+'の送迎',exact:true});
    expect(await section.locator('thead th').allTextContents()).toEqual(['時間','場所','担当職員','児童']);
    await expect(section.locator('tbody tr')).toHaveCount(1);
    await expect(section.getByRole('cell',{name:time,exact:true})).toHaveCount(1);
    await expect(section.getByRole('cell',{name:location,exact:true})).toHaveCount(1);
    await expect(section.locator('tbody tr td').nth(2)).toContainText('架空職員a-staff');
    await expect(section.locator('tbody tr td').nth(2)).toContainText('架空職員a-leader');
    await expect(section.locator('tbody li')).toHaveCount(2);
    await expect(section).toContainText(ownChild().name);
    await expect(section).toContainText('同乗の第二児童');
  }
  await expect(transport.getByRole('button',{name:/担当変更/})).toHaveCount(0);
  expect(await page.evaluate(()=>document.documentElement.scrollWidth<=window.innerWidth)).toBe(true);
});

test('setup checklist persists locally and secondary menu opens on demand', async ({page,isMobile}) => {
  await login(page);
  const setup=page.locator('details').filter({has:page.locator('summary').filter({hasText:'初めて使うときの準備'})});
  await setup.locator('summary').click();
  const check=setup.getByRole('checkbox').first();
  await check.check();await page.reload();
  await setup.locator('summary').click();await expect(setup.getByRole('checkbox').first()).toBeChecked();
  if(isMobile)await page.getByRole('button',{name:'メニュー',exact:true}).click();
  const nav=page.getByRole('navigation',{name:'業務メニュー'}).filter({visible:true});
  await expect(nav.getByRole('link',{name:'請求ボード',exact:true})).not.toBeVisible();
  await nav.locator('summary').filter({hasText:'請求・会計'}).click();
  await expect(nav.getByRole('link',{name:'請求ボード',exact:true})).toBeVisible();
});

test('public-body preview excludes private records and cannot publish', async ({page}) => {
  await login(page,'staff');
  await visit(page,'/usage-records?date=2026-07-01','日別の出欠・利用実績');
  const saved=page.waitForResponse(r=>new URL(r.url()).pathname==='/usage-records/bulk-store' && r.request().method()==='POST');
  await page.getByRole('button',{name:'この日の利用予定を保存',exact:true}).click();await saved;
  await openModule(page,'記録・連絡帳');
  await page.getByRole('link',{name:'記録・連絡帳を入力',exact:true}).click();
  await page.getByPlaceholder('今日の行動・様子を記入してください').fill('職員専用の架空記録');
  await page.getByPlaceholder('今日の様子を保護者向けの表現で記入してください（AI下書きも利用できます）').fill('保護者向けの架空本文');
  await page.getByRole('button',{name:'保護者向け本文をプレビュー',exact:true}).click();
  const preview=page.getByRole('region',{name:'保護者向け本文プレビュー'});
  await expect(preview).toContainText('保護者向けの架空本文');
  await expect(preview).not.toContainText('職員専用の架空記録');
  await expect(page.getByRole('checkbox',{name:'保存と同時に保護者へ公開する'})).not.toBeChecked();
  expect(snapshot().support).toHaveLength(0);
});

async function loginShiftDemo(page) {
  const demo=fixture('shift-demo').shift_demo
  await visit(page,'/login')
  await page.locator('#email').fill(demo.email)
  await page.locator('#password').fill(password)
  await page.getByRole('button',{name:'ログイン',exact:true}).click()
  await expect(page.getByRole('heading',{name:'今日の業務',exact:true})).toBeVisible()
  return demo
}
async function nativePaste(page, cell, text) {
  await page.evaluate(value=>navigator.clipboard.writeText(value),text)
  await cell.focus()
  await cell.press('Control+V')
}

test('work patterns keep dropdowns and accept native clipboard ranges; invalid paste is atomic',async({page,context})=>{
  await context.grantPermissions(['clipboard-read','clipboard-write'])
  const demo=await loginShiftDemo(page)
  const roster=snapshot().staff.filter(s=>s.facility_id===demo.facility_id)
  const admin=roster.find(s=>s.role==='admin')
  await visit(page,`/staff/${admin.id}/work-patterns`)
  const first=page.locator('[data-clip-row="0"][data-clip-col="0"]')
  const time=page.locator('[data-clip-row="0"][data-clip-col="1"]')
  await nativePaste(page,first,'遅番\t10:15\n早番\t9:00')
  await expect(first).toHaveValue('遅番');await expect(time).toHaveValue('10:15')
  await first.focus();await first.press('Shift+ArrowRight');await first.press('Control+C')
  expect(await page.evaluate(()=>navigator.clipboard.readText())).toBe('遅番\t10:15')
  let alert='';page.once('dialog',async d=>{alert=d.message();await d.accept()})
  await nativePaste(page,first,'早番\t09:10')
  await expect.poll(()=>alert).toContain('選択できない時刻')
  await expect(first).toHaveValue('遅番');await expect(time).toHaveValue('10:15')
  await page.getByRole('button',{name:'保存する',exact:true}).click()
  await expect(page.getByText('勤務パターンを保存しました。')).toBeVisible()
  await page.reload();await expect(first).toHaveValue('遅番');await expect(time).toHaveValue('10:15')
  await page.getByRole('button',{name:'月曜日 開始時刻の候補をすべて表示',exact:true}).click()
  const candidates=page.getByRole('listbox',{name:'月曜日 開始時刻の候補',exact:true})
  await expect(candidates.getByRole('option')).toHaveCount(68);await expect(time).toHaveValue('10:15');await time.press('Escape')
  await time.fill('11:1');await nativePaste(page,time,'10:15');await expect(time).toHaveValue('10:15');await time.press('Escape')
})

test('ten staff monthly grid pastes across staff and days, rejects unknown labels and overflow, and persists',async({page,context,isMobile})=>{
  await context.grantPermissions(['clipboard-read','clipboard-write'])
  const demo=await loginShiftDemo(page)
  await visit(page,`/shifts/${demo.shifts[0].id}/edit`)
  await expect(page.locator('.shift-table thead th')).toHaveCount(13)
  if (isMobile) expect(await page.locator('.shift-table').evaluate(t=>t.parentElement.scrollWidth>t.parentElement.clientWidth)).toBe(true)
  const first=page.locator('[data-clip-row="0"][data-clip-col="0"]')
  await nativePaste(page,first,'遅番\t10:15\t早番\t09:30\n早番\t08:30\t遅番\t10:45')
  await expect(page.locator('[data-clip-row="1"][data-clip-col="3"]')).toHaveValue('10:45')
  for(const [text,message] of [['早番\t09:00\t未登録\t10:00','未登録'],[Array(32).fill('早番').join('\n'),'はみ出します']]) {
    let alert='';page.once('dialog',async d=>{alert=d.message();await d.accept()})
    await nativePaste(page,first,text);await expect.poll(()=>alert).toContain(message)
    await expect(first).toHaveValue('遅番');await expect(page.locator('[data-clip-row="0"][data-clip-col="1"]')).toHaveValue('10:15')
  }
  await page.getByRole('button',{name:'保存',exact:true}).click()
  await expect(page.getByText('シフトを保存しました。')).toBeVisible()
  await page.reload();await expect(first).toHaveValue('遅番')
  await expect(page.locator('[data-clip-row="1"][data-clip-col="3"]')).toHaveValue('10:45')
})

test('sample covers two months, paid leave, part time, drivers and visible shortage examples',async({page})=>{
  const demo=await loginShiftDemo(page)
  for(const s of demo.shifts) {
    await visit(page,`/shifts/${s.id}/edit`)
    await expect(page.locator('.shift-table thead th')).toHaveCount(13)
    await expect(page.locator('select[data-shift-cell]').filter({has:page.locator('option[value="有給"]')})).not.toHaveCount(0)
    for(const message of ['職員不足の警告例','児発管不在の警告例','有資格者不足の警告例']) {
      expect(await page.locator('.shift-table input').evaluateAll((inputs,text)=>inputs.filter(i=>i.value.includes(text)).length,message)).toBe(1)
    }
    const shortage=page.locator('.shift-table tbody tr').nth(Number(s.examples.shortage.slice(-2))-1)
    await expect(shortage.getByText('職員1名不足',{exact:false})).toBeVisible()
    await expect(shortage.getByText('配置1',{exact:true})).toBeVisible()
    for(const [key,message] of [['no-leader','児発管不在'],['no-qualified','有資格者不足']]) {
      const row=page.locator('.shift-table tbody tr').nth(Number(s.examples[key].slice(-2))-1)
      await expect(row.locator('.shift-staffing-summary').getByText(message,{exact:false})).toBeVisible()
    }
    await expect(page.locator('.shift-table thead').getByText('【デモ】05 午前パート',{exact:true})).toBeVisible()
  }
})

test('all native selects share registered clipboard behavior, including an actual child form and dynamic controls',async({page,context})=>{
  await login(page)
  await visit(page,'/children/create')
  await assertRegisteredChoiceClipboard(page,context)
  const schoolSelect=page.locator('select').filter({has:page.locator('option',{hasText:'架空学校a'})}).first()
  await page.evaluate(()=>navigator.clipboard.writeText('架空学校a'))
  await schoolSelect.focus();await schoolSelect.press('Control+V')
  await expect(schoolSelect).toHaveValue(String(school('a').id))
})


test('shift print excludes operation help and wraps names inside all ten staff columns', async ({page}) => {
  const demo=await loginShiftDemo(page)
  await visit(page,`/shifts/${demo.shifts[0].id}/edit`)
  await page.setViewportSize({width:1047,height:740})
  await page.locator('.shift-staff-name').first().evaluate(el=>{el.textContent='AlexandraVeryLongUnbrokenFamilyNameExample'})
  await page.locator('.shift-table tbody tr input').first().fill('印刷用の長い備考です。途中で切れずに印刷します。')
  await page.emulateMedia({media:'print'})
  await expect(page.locator('#shift-copy-help')).toBeHidden()
  await expect(page.locator('#staffing-rules')).toBeHidden()
  await expect(page.locator('.workspace-sidebar')).toBeHidden()
  await expect(page.locator('.workspace-accountbar')).toBeHidden()
  await expect(page.locator('.shift-table select').first()).toBeHidden()
  const tableStyle=await page.locator('.shift-table').evaluate(el=>({font:parseFloat(getComputedStyle(el).fontSize),padding:parseFloat(getComputedStyle(el.querySelector('td')).paddingTop),fits:el.getBoundingClientRect().right<=document.documentElement.clientWidth+1}))
  expect(tableStyle.font).toBeLessThan(10)
  expect(tableStyle.padding).toBeLessThan(2)
  expect(tableStyle.fits).toBe(true)
  const geometry=await page.locator('.shift-staff-name').evaluateAll(names=>names.map(el=>{
    const r=el.getBoundingClientRect(),p=el.closest('th').getBoundingClientRect()
    return {fits:el.scrollWidth<=el.clientWidth+1 && r.left>=p.left && r.right<=p.right+1,height:r.height,line:parseFloat(getComputedStyle(el).lineHeight)}
  }))
  expect(geometry).toHaveLength(10)
  expect(geometry.every(g=>g.fits)).toBe(true)
  expect(geometry[0].height).toBeGreaterThan(geometry[0].line*1.5)
  await expect(page.locator('.shift-print-notes').first()).toHaveText('印刷用の長い備考です。途中で切れずに印刷します。')
  const text=await page.locator('body').innerText()
  expect(text).not.toContain('コピー・貼り付けの使い方')
  expect(text).not.toContain('配置基準チェックのルール')
  const pdf=await page.pdf({format:'A4',landscape:true,preferCSSPageSize:true})
  expect(pdf.subarray(0,4).toString()).toBe('%PDF')
})


test('attendance time clipboard saves a rectangular paste once and rejects invalid ranges atomically', async ({page, context}) => {
  fixture('attendance-roster'); await context.grantPermissions(['clipboard-read','clipboard-write']);
  await login(page,'staff'); await visit(page,'/usage-records?date=2026-12-02','日別の出欠・利用実績');
  const inputs=page.locator('[data-attendance-time]');
  let saves=0; page.on('request',r=>{if(new URL(r.url()).pathname==='/usage-records/bulk-store' && r.method()==='POST') saves++});
  const paste=async text=>{
    await page.evaluate(value=>navigator.clipboard.writeText(value),text);
    await inputs.first().focus();await inputs.first().press('Escape');await inputs.first().press('Control+V');
  };
  const saved=page.waitForResponse(r=>new URL(r.url()).pathname==='/usage-records/bulk-store' && r.request().method()==='POST');
  await paste('9:05\t17:35\r\n１０：１０\t18:00:00\r\n'); expect((await saved).status()).toBe(200);
  expect(saves).toBe(1);
  await expect(inputs.nth(0)).toHaveValue('09:05');await expect(inputs.nth(1)).toHaveValue('17:35');
  await expect(inputs.nth(2)).toHaveValue('10:10');await expect(inputs.nth(3)).toHaveValue('18:00');
  const retained=snapshot().usage;
  for(const invalid of ['09:05\t17:35\n10:03\t18:00','24:00','09:00\t10:00\t11:00','09:00\n10:00\n11:00\n12:00']) {
    const warning=page.waitForEvent('dialog');const action=paste(invalid);const dialog=await warning;
    expect(dialog.message()).toContain('変更していません');await dialog.accept();await action;
    expect(snapshot().usage).toEqual(retained);expect(saves).toBe(1);
  }
  await page.reload(); await expect(inputs.nth(0)).toHaveValue('09:05');await expect(inputs.nth(3)).toHaveValue('18:00');
  await inputs.first().focus();await inputs.first().press('Escape');await inputs.first().press('Shift+ArrowRight');await inputs.first().press('Shift+ArrowDown');
  await inputs.first().press('Control+C');expect(await page.evaluate(()=>navigator.clipboard.readText())).toBe('09:05\t17:35\n10:10\t18:00');
  await inputs.first().press('Escape');
  const cleared=page.waitForResponse(r=>new URL(r.url()).pathname==='/usage-records/bulk-store' && r.request().method()==='POST');
  await paste('\t\n\t');expect((await cleared).status()).toBe(200);await page.reload();
  for(let i=0;i<4;i++) await expect(inputs.nth(i)).toHaveValue('');
});

test('invalid typed attendance time is restored without a save',async({page})=>{
  fixture('legacy-attendance-times'); await login(page,'staff');await visit(page,'/usage-records?date=2026-07-01','日別の出欠・利用実績');
  const arrival=page.getByRole('combobox',{name:ownChild().name+'の来所時刻',exact:true});
  let saves=0;page.on('request',r=>{if(new URL(r.url()).pathname==='/usage-records/bulk-store' && r.method()==='POST') saves++});
  await arrival.fill('14:32');const warning=page.waitForEvent('dialog');const action=arrival.press('Tab');
  const dialog=await warning;expect(dialog.message()).toContain('5分刻み');await dialog.accept();await action;
  await expect(arrival).toHaveValue('14:31');expect(saves).toBe(0);expect(snapshot().usage[0].check_in_time).toBe('14:31');
});


test('billing conditions preserve actual transport defaults and save shortening and extension evidence',async({page})=>{
 fixture('billing-evidence');await login(page,'staff');await visit(page,'/usage-records?date=2026-07-01','日別の出欠・利用実績');
 const pickup=page.getByRole('combobox',{name:'迎え実績',exact:true});
 const dropoff=page.getByRole('combobox',{name:'送り実績',exact:true});
 await expect(pickup).toHaveValue('auto');await expect(dropoff).toHaveValue('auto');
 await page.getByText('請求条件（短縮・延長）',{exact:true}).click();
 async function change(action){const saved=page.waitForResponse(r=>new URL(r.url()).pathname==='/usage-records/bulk-store'&&r.request().method()==='POST');await action();expect((await saved).status()).toBe(200)}
 await change(()=>page.getByLabel('支援が計画より短くなった理由',{exact:true}).selectOption('facility'));
 await page.reload();await page.getByText('請求条件（短縮・延長）',{exact:true}).click();await expect(page.getByLabel('支援が計画より短くなった理由',{exact:true})).toHaveValue('facility');
 await change(()=>page.getByLabel('延長支援の算定を確認する',{exact:true}).check());
 await page.getByLabel('基本支援の後 延長実績（分）',{exact:true}).fill('60');
 await change(()=>page.getByLabel('基本支援の後 延長実績（分）',{exact:true}).press('Tab'));
 await page.reload();await page.getByText('請求条件（短縮・延長）',{exact:true}).click();await expect(page.getByLabel('基本支援の後 延長実績（分）',{exact:true})).toHaveValue('60');
 expect(snapshot().usage[0].billing_context).toMatchObject({shortening_reason:'facility',extension_requested:true,after_minutes:60});
 await change(()=>pickup.selectOption('none'));
 await page.reload();await expect(pickup).toHaveValue('none');await expect(dropoff).toHaveValue('auto');
});

test('administrator can add a future dated billing rule and keeps the previous rule visible',async({page})=>{
 await login(page,'admin');await visit(page,'/billing/settings/rules','算定ルール');
 const tomorrow=new Date(Date.now()+86400000*60).toISOString().slice(0,10);await page.getByLabel('適用開始日',{exact:true}).fill(tomorrow);
 await page.getByLabel('学校日の基本支援上限（分）',{exact:true}).fill('240');
 await page.getByRole('button',{name:'適用開始日を確認して追加',exact:true}).click();
 await expect(page.getByText('適用開始日付きの算定ルールを追加しました。',{exact:true})).toBeVisible();
 await expect(page.locator('tbody tr')).toHaveCount(2);await expect(page.locator('tbody')).toContainText('2024-04-01');await expect(page.locator('tbody')).toContainText(tomorrow);
});

test('guardian printing supports child packets and all children performance-only in one PDF',async({page})=>{
 fixture('guardian-print');await login(page,'admin');await visit(page,'/billing/guardian-print?month=2026-07','保護者資料の印刷');
 await expect(page.getByText('2人選択',{exact:true})).toBeVisible();
 await page.getByRole('button',{name:'実績記録票のみ',exact:true}).click();
 await expect(page.getByRole('radio',{name:'資料の種類ごとにまとめる'})).toBeChecked();
 await page.getByRole('button',{name:'印刷内容を確認',exact:true}).click();
 const preview=page.getByRole('region',{name:'印刷内容の確認'});
 await expect(preview.getByText('出力 2件 ／ 対象外 0件 ／ 要確認 0件',{exact:true})).toBeVisible();
 const responsePromise=page.waitForResponse(r=>r.url().endsWith('/billing/guardian-print/pdf')&&r.request().method()==='POST');
 await page.getByRole('button',{name:'印刷用PDFを作成',exact:true}).click();
 const response=await responsePromise;expect(response.status()).toBe(200);expect(response.headers()['content-type']).toContain('application/pdf');
 expect((await response.body()).subarray(0,4).toString()).toBe('%PDF');expect(response.headers()['x-print-documents']).toBe('2');
 await expect(page.getByRole('link',{name:'PDFを開いて印刷',exact:true})).toBeVisible();
 await page.getByRole('button',{name:'月次配布セット',exact:true}).click();
 await expect(page.getByRole('link',{name:'PDFを開いて印刷',exact:true})).toHaveCount(0);
 await expect(page.getByRole('radio',{name:'児童ごとにまとめる'})).toBeChecked();
 await page.getByRole('button',{name:'印刷内容を確認',exact:true}).click();
 await expect(preview.getByText('出力 7件 ／ 対象外 1件 ／ 要確認 0件',{exact:true})).toBeVisible();
 await expect(preview.getByText('入金日・入金額のある領収書のみ出力します。',{exact:true})).toBeVisible();
 await page.getByRole('checkbox',{name:'全員を選択',exact:true}).uncheck();
 await expect(page.getByRole('button',{name:'印刷内容を確認',exact:true})).toBeDisabled();
});

test('billing board exposes one next action and preserves month across details',async({page})=>{
 fixture('billing-workflow');await login(page,'admin');await visit(page,'/billing/workflow?month=2026-07','請求ボード');
 await expect(page.getByText('2026年7月利用分（8月10日提出）',{exact:true})).toBeVisible();
 const originalViewport = page.viewportSize();
 const flowStages = page.getByTestId('billing-flow-map').getByRole('list');
 // 仕様変更: 広い画面（1280px以上）では9工程を1行の工程バーにする。タブレットでは3列のまま
 await page.setViewportSize({width: 1280, height: 900});
 await expect(flowStages).toHaveCSS('grid-template-columns', /^(?:[\d.]+px ){8}[\d.]+px$/);
 await page.setViewportSize({width: 820, height: 1024});
 await expect(flowStages).toHaveCSS('grid-template-columns', /^(?:[\d.]+px ){2}[\d.]+px$/);
await enableBatch(page)
  const selectAll = page.getByRole('checkbox', {name: '表示中の児童をすべて選択', exact: true});
 const child = page.getByRole('article').filter({has: page.getByRole('checkbox')}).first();
 const selectChild = child.getByRole('checkbox');
 await expect(selectAll).toBeVisible();
 await selectAll.check();
 await expect(selectChild).toBeChecked();
 await selectAll.uncheck();
 await expect(selectChild).not.toBeChecked();
 await expect(page.getByTestId('stage-actions')).toHaveCount(0)
 await page.getByTestId('batch-toggle').click()
 await expect(page.getByTestId('batch-toggle')).toHaveAttribute('aria-pressed','false')
 await page.setViewportSize(originalViewport);
 await expect(page.getByText('次に行うこと',{exact:true})).toHaveCount(1);
 await boardCloseAndCalculate(page);await expect(page.locator('article[data-progression="ready"]')).toHaveCount(2);await expect(page.locator('article[data-assessment="unknown"]').getByText('照合事項あり',{exact:true})).toHaveCount(1);await expect(page.locator('article[data-progression="ready"]:not([data-assessment])').getByText('照合結果なし',{exact:true})).toHaveCount(1);await expect(page.getByText('提出可',{exact:true})).toHaveCount(0);
 await page.reload();await expect(page.locator('article[data-progression="ready"]')).toHaveCount(2);await expect(page.locator('article[data-assessment="unknown"]').getByText('照合事項あり',{exact:true})).toHaveCount(1);await expect(page.locator('article[data-progression="ready"]:not([data-assessment])').getByText('照合結果なし',{exact:true})).toHaveCount(1);await expect(page.getByText('提出可',{exact:true})).toHaveCount(0);
 await openPanel(page.getByTestId('supplements'))
 await page.getByText('書類の一括印刷・出力履歴・詳しい設定',{exact:true}).click();
 await page.getByRole('link',{name:'上限管理の明細',exact:true}).click();
 await expect(page.locator('input[type=month]')).toHaveValue('2026-07');
 await page.getByRole('link',{name:'請求ボードへ戻る',exact:true}).click();
 await expect(page).toHaveURL(/\/billing\/workflow\?month=2026-07/);
});


test('board receives a partner list, calculates management automatically and records result delivery',async({page})=>{
 fixture('billing-paperwork');await login(page,'admin');await visit(page,'/billing/workflow?month=2026-07','請求ボード');await boardCloseAndCalculate(page);await page.getByRole('button',{name:/^待ち/}).click();
 const child=page.getByRole('article',{name:'架空配布児童 01の請求',exact:true});await child.getByRole('button',{name:'必要な書類を確認',exact:true}).click();
 const card=child.getByRole('region',{name:'架空配布児童 01 ／ 架空書類連携先の確認記録',exact:true});
 await expect(card).toContainText('自事業所の上限管理前の負担額：100円 ／ 月額上限 4,600円');
 await card.getByText('一覧表の提出が不要になった場合',{exact:true}).click();await expect(card.getByRole('checkbox',{name:'一覧表の提出不要を相手へ連絡済み',exact:true})).toBeDisabled();
 await card.getByLabel('相手事業所の総費用額（円）',{exact:true}).fill('15000');await card.getByLabel('相手事業所の利用者負担額（円）',{exact:true}).fill('1500');
 page.once('dialog',d=>d.accept());await card.getByRole('button',{name:'一覧表の受領を記録',exact:true}).click();
 await expect(child.locator('.billing-editor')).toHaveCount(0)
 await child.getByRole('button',{name:'必要な書類を確認',exact:true}).click()
 await expect(child.getByRole('button',{name:'管理結果を請求へ反映',exact:true})).toHaveCount(0);
 page.once('dialog',d=>d.accept());await child.getByRole('button',{name:'管理結果票の送付を記録',exact:true}).click();
 await expect(child.locator('.billing-editor')).toHaveCount(0)
 await page.getByTestId('billing-flow-map').locator('[data-stage="submission"]').click()
 await page.getByRole('button',{name:/^要対応/}).click();await expect(child).toHaveAttribute('data-progression','ready');await expect(child.getByText('照合事項あり',{exact:true})).toBeVisible();await expect(child.getByText('提出可',{exact:true})).toHaveCount(0);
 fixture('billing-ux-change-cap');await page.reload();await child.getByRole('button',{name:'計算条件を確認',exact:true}).click();await expect(child).toContainText('受給者証・上限管理先が前回確認時と異なります');await expect(child).toContainText('関連データ最終更新：');
});

test('board records actual no-list contact separately from ordinary received amounts',async({page})=>{
 fixture('billing-paperwork-waiver');await login(page,'admin');await visit(page,'/billing/workflow?month=2026-07','請求ボード');await boardCloseAndCalculate(page);await page.getByRole('button',{name:/^待ち/}).click();
 const child=page.getByRole('article',{name:'架空配布児童 01の請求',exact:true});await child.getByRole('button',{name:'必要な書類を確認',exact:true}).click();
 const card=child.getByRole('region',{name:'架空配布児童 01 ／ 架空書類連携先の確認記録',exact:true});
 await card.getByText('一覧表の提出が不要になった場合',{exact:true}).click();await expect(card).toContainText('連絡は自動送信されません。');
 await card.getByRole('checkbox',{name:'一覧表の提出不要を相手へ連絡済み',exact:true}).check();
 await card.getByLabel('連絡先・日付・不要となった理由',{exact:true}).fill('架空：上限到達を相手へ連絡済み');
 page.once('dialog',d=>d.accept());await card.getByRole('button',{name:'提出不要の通知を記録',exact:true}).click();
 await expect(child.locator('.billing-editor')).toHaveCount(0)
 await child.getByRole('button',{name:'必要な書類を確認',exact:true}).click()
 await expect(child.getByRole('button',{name:'管理結果票の送付を記録',exact:true})).toBeVisible();
});

test('external management default is saved and the board receives an actual allocation result',async({page})=>{
 fixture('billing-paperwork-other');await login(page,'admin');await visit(page,'/billing/workflow?month=2026-07','請求ボード');await boardCloseAndCalculate(page);await page.getByRole('button',{name:/^待ち/}).click();
 const child=page.getByRole('article',{name:'架空配布児童 01の請求',exact:true});await child.getByRole('button',{name:'必要な書類を確認',exact:true}).click();
 await child.getByLabel('上限管理をする事業所',{exact:true}).selectOption({label:'架空書類連携先'});await child.getByRole('button',{name:'受給者証に保存',exact:true}).click();
 await expect(child.locator('.billing-editor')).toHaveCount(0)
 await child.getByRole('button',{name:'必要な書類を確認',exact:true}).click()
 await expect(child.getByRole('button',{name:'一覧表の送付を記録',exact:true})).toBeVisible();
 page.once('dialog',d=>d.accept());await child.getByRole('button',{name:'一覧表の送付を記録',exact:true}).click();
 await expect(child.locator('.billing-editor')).toHaveCount(0)
 await child.getByRole('button',{name:'必要な書類を確認',exact:true}).click()
 await child.getByLabel('結果票の自事業所負担額（円）',{exact:true}).fill('20');await child.getByLabel('管理結果区分',{exact:true}).selectOption('3');
 page.once('dialog',d=>d.accept());await child.getByRole('button',{name:'管理結果を請求へ反映',exact:true}).click();
 await expect(child.locator('.billing-editor')).toHaveCount(0)
 await page.getByTestId('billing-flow-map').locator('[data-stage="submission"]').click()
 await page.getByRole('button',{name:/^要対応/}).click();await expect(child).toHaveAttribute('data-progression','ready');await expect(child.getByText('照合事項あり',{exact:true})).toBeVisible();await expect(child.getByText('提出可',{exact:true})).toHaveCount(0);
});


test('novice board journey holds one child, prepares exactly two, downloads, records sending and batches delivery',async({page},testInfo)=>{
 fixture('billing-board');await login(page,'admin');await visit(page,'/billing/workflow?month=2026-11','請求ボード');
 await enableBatch(page)
 await page.getByLabel('架空配布児童 03を選択',{exact:true}).check();
 await page.getByRole('button',{name:'月遅れにして保留する',exact:true}).click();
 let modal=page.getByRole('dialog');await modal.getByLabel('月遅れにする理由（必須）',{exact:true}).fill('架空：相手事業所からの結果待ち');await modal.getByRole('button',{name:'月遅れにして保留する',exact:true}).click();await expect(modal).not.toBeVisible();
 await boardCloseAndCalculate(page);await expect(page.locator('article[data-progression="ready"]')).toHaveCount(2);await expect(page.getByText('照合事項あり',{exact:true})).toHaveCount(2);await expect(page.getByText('提出可',{exact:true})).toHaveCount(0);
 await showAction(page,'確定して提出データを作る');await expect(page.getByRole('button',{name:'確定して提出データを作る',exact:true})).toBeVisible();
 await expect(page.getByTestId('hold-menu')).toHaveCount(0)
 mkdirSync('previews',{recursive:true});await page.evaluate(()=>window.scrollTo(0,0));await page.screenshot({path:`previews/board-ready-${testInfo.project.name}.png`,fullPage:true});
 await page.getByRole('button',{name:'確定して提出データを作る',exact:true}).first().click();
 modal=page.getByRole('dialog');
 const csvGuide=modal.getByTestId('cap-csv-guide');
 await expect(csvGuide).toBeVisible();
 await expect(csvGuide).toContainText('「新規」の区分で出力されます');
 await expect(csvGuide).toContainText('対象の児童と利用月の審査結果を確認');
 // 照合事項あり（提出は止めない未確認）の2名を確定するときは、件数を確認したチェックが必須
 const ack=modal.getByRole('checkbox',{name:/^未確認 \d+件を残して確定することを了承します$/});
 await expect(ack).toBeVisible();
 const summary=modal.getByTestId('prepare-check')
 const counts=(await summary.locator('li').allTextContents()).map(line=>Number(line.match(/(\d+)件/)[1]))
 expect(counts.length).toBeGreaterThan(0)
 await expect(ack).toHaveAccessibleName(new RegExp('^未確認 '+counts.reduce((a,b)=>a+b,0)+'件を残して確定することを了承します'))
 await modal.getByRole('button',{name:'確定してZIPを作る',exact:true}).click();
 await expect(modal).toBeVisible();await expect(page.getByText('提出データ作成済',{exact:true})).toHaveCount(0);
 await ack.check();
 await modal.getByRole('button',{name:'確定してZIPを作る',exact:true}).click();
 await expect(modal).not.toBeVisible();
 await expect(page.getByText('提出データ作成済',{exact:true})).toHaveCount(2);await expect(page.getByTestId('billing-flow-map').locator('[data-stage="actual"]')).toContainText('保留 1')
 await expect(page.getByRole('button',{name:/^保留/})).toHaveCount(0)
 await page.evaluate(()=>window.scrollTo(0,0));await page.screenshot({path:`previews/board-prepared-${testInfo.project.name}.png`,fullPage:true});
 const downloadPromise=page.waitForEvent('download');await page.getByRole('link',{name:'2名の提出用ZIPをダウンロード',exact:true}).click();const download=await downloadPromise;const path=await download.path();expect(statSync(path).size).toBeLessThan(2*1024*1024);expect(readFileSync(path).subarray(0,2).toString()).toBe('PK');
 await boardAction(page,'送信したことを記録する')
 await expect(page.getByTestId('billing-flow-map').locator('[data-stage="acceptance"]')).toHaveAttribute('aria-pressed','true')
 await expect(page.getByRole('button',{name:'請求書の配布を記録する',exact:true})).toHaveCount(0)
 for(const number of ['01','02']){
  const row=page.getByRole('article',{name:'架空配布児童 '+number+'の請求'})
  await row.locator('[data-task="receipt"]').click()
  await expect(modal.getByRole('combobox',{name:'受付結果'})).toHaveValue('')
  await modal.getByRole('combobox',{name:'受付結果'}).selectOption({label:'受付完了・エラーなし'})
  await modal.getByRole('button',{name:'受付結果を記録する'}).click()
  await expect(modal).toBeHidden()
 }
 await page.getByTestId('billing-flow-map').locator('[data-stage="guardian_invoice"]').click()
 await expect(page.getByText('保護者へ配布待ち',{exact:true})).toHaveCount(2);
 await boardAction(page,'請求書の配布を記録する');await page.getByRole('button',{name:/^待ち/}).click();await expect(page.getByText('保護者の入金待ち',{exact:true})).toHaveCount(2);
 await page.getByTestId('billing-flow-map').locator('[data-stage="actual"]').click()
 const heldFilter=page.getByRole('navigation',{name:'請求状況で絞り込み',exact:true}).getByRole('button',{name:'保留 1',exact:true})
 await expect(heldFilter).toHaveText('保留 1')
 await heldFilter.click()
 const child=page.getByRole('article',{name:'架空配布児童 03の請求',exact:true});await child.getByRole('button',{name:'詳細',exact:true}).click();await expect(child).toContainText('架空：相手事業所からの結果待ち');
 await expect(child.getByRole('button',{name:'詳細を閉じる',exact:true})).toHaveAttribute('aria-expanded','true')
 await expect(child.getByText('一覧へ戻る',{exact:true})).toHaveCount(0)
 await expect(child).not.toContainText('この児童の必要な作業を確認')
 const note=child.getByRole('button',{name:/操作の根拠・注意点/})
 await note.scrollIntoViewIfNeeded()
 await note.focus()
 await expect(note).toBeInViewport()
 const noteTop=await note.evaluate(el=>el.getBoundingClientRect().top)
 await note.press('Enter')
 await expect(child.getByTestId('advice')).toBeVisible()
 expect(await note.evaluate(el=>el.getBoundingClientRect().top)).toBeCloseTo(noteTop,0)
 await note.press('Enter')
 await expect(child.getByTestId('advice')).toBeHidden()
 await child.getByRole('button',{name:'保留を解除して請求を再開',exact:true}).click();modal=page.getByRole('dialog');await modal.getByRole('button',{name:'保留を解除する',exact:true}).click();await expect(modal).not.toBeVisible();
 await page.getByRole('button',{name:/^未締め/}).click()
 await boardAction(page,'実績を締める')
 await page.getByTestId('billing-flow-map').locator('[data-stage="calculation"]').click()
 await boardAction(page,'請求を計算する')
 await page.getByTestId('billing-flow-map').locator('[data-stage="submission"]').click()
 await boardAction(page,'確定して提出データを作る');await expect(page.getByRole('link',{name:'1名の提出用ZIPをダウンロード',exact:true})).toBeVisible();
 await expect(page.locator('[role=alert]')).toHaveCount(0);
});


test('phase 1 cap waiting counts and visible rows are disjoint and match their tabs',async({page})=>{
 fixture('billing-paperwork');await login(page,'admin');await visit(page,'/billing/workflow?month=2026-07','請求ボード');await boardCloseAndCalculate(page);
 const tabs=page.getByRole('navigation',{name:'請求状況で絞り込み',exact:true});
 // One child requires cap management. The other is already ready for submission.
 await expect(tabs.getByRole('button',{name:/^要対応/})).toHaveCount(0)
 await expect(tabs.getByRole('button',{name:/^待ち/})).toHaveText('待ち 1')
 await expect(page.getByRole('article')).toHaveCount(1)
 await tabs.getByRole('button',{name:/^待ち/}).click();await expect(page.getByRole('article')).toHaveCount(1);await expect(page.getByRole('article')).toContainText('架空配布児童 01');
 await tabs.getByRole('button',{name:/^すべて/}).click()
 await expect(page.getByRole('article')).toHaveCount(1)
 const map=page.getByTestId('billing-flow-map')
 await map.locator('[data-stage="submission"]').click()
 await expect(page.getByRole('article')).toHaveCount(2)
 await expect(tabs.getByRole('button',{name:/^要対応/})).toHaveText('要対応 1')
 await tabs.getByRole('button',{name:/^要対応/}).click()
 await expect(page.getByRole('article')).toHaveCount(1)
 await expect(page.getByRole('article')).toContainText('架空配布児童 02')
 await map.locator('[data-stage="cap"]').click()
 const child=page.getByRole('article',{name:'架空配布児童 01の請求',exact:true});await child.getByRole('button',{name:'必要な書類を確認',exact:true}).click();await expect(child.getByRole('button',{name:'確認を取り消す',exact:true})).toHaveCount(0);
});
test('phase 1 overpayment has a visible warning and a review link while hold actions are hidden',async({page})=>{
 fixture('billing-workflow');fixture('billing-ux-overpay');await login(page,'admin');await visit(page,'/billing/workflow?month=2026-07','請求ボード');
 await page.getByTestId('billing-flow-map').locator('[data-stage="guardian_payment"]').click()
 const child=page.getByRole('article',{name:'架空配布児童 01の請求',exact:true});await expect(child).toContainText('入金記録が請求額を600円超えています。');await child.getByRole('button',{name:'入金記録の超過を確認',exact:true}).click();
 await expect(child.getByRole('button',{name:'今月は請求しない（月遅れにする）',exact:true})).toHaveCount(0);await expect(child.getByRole('link',{name:'請求書・入金記録を確認',exact:true})).toHaveAttribute('href',/billing\/workflow\/invoices\/\d+\/payment-review/);
 await expect(page.getByTestId('batch-toggle')).toHaveCount(0)
 await expect(child.getByRole('checkbox')).toHaveCount(0);await expect(page.getByRole('button',{name:'月遅れにして保留する',exact:true})).toHaveCount(0);await child.getByRole('link',{name:'請求書・入金記録を確認',exact:true}).click();await expect(page.getByRole('heading',{name:'請求書・入金記録の確認',exact:true})).toBeVisible();await expect(page.getByTestId('review-paid')).toHaveText('800円');await expect(page.locator('input[type=number]')).toHaveCount(0);await expect(page.getByRole('link',{name:'請求ボードへ戻る',exact:true})).toHaveAttribute('href',/2026-07/);
});
test('phase 1 duplicate names show only the selected certificate suffix when kana also matches',async({page})=>{
 fixture('billing-workflow');fixture('billing-ux-duplicate');await login(page,'admin');await visit(page,'/billing/workflow?month=2026-07','請求ボード');
 await expect(page.getByRole('article').filter({hasText:'受給者証 …0001'})).toHaveCount(1);await expect(page.getByRole('article').filter({hasText:'受給者証 …0002'})).toHaveCount(1);
 await expect(page.getByRole('article').getByText('児童ID',{exact:false})).toHaveCount(0);
});

test('phase 2 board explains problems and actions without exposing machine diagnostics',async({page})=>{
 fixture('billing-workflow-issues');await login(page,'admin');await visit(page,'/billing/workflow?month=2026-07','請求ボード');
 const child=page.getByRole('article').first();await child.getByRole('button',{name:/^詳細$|計算条件を確認|必要な書類を確認/}).first().click();
 const diagnosis=child.locator('button[aria-controls^="diagnosis-"]')
 if(await diagnosis.getAttribute('aria-expanded')==='false')await diagnosis.click()
 await expect(child.getByTestId('diagnosis')).toBeVisible()
 const issue=child.getByTestId('billing-issue');await expect(issue).toBeVisible();
 for(const text of ['なぜ確認が必要か','直す・確認する方法','確認した後','次から防ぐには'])await expect(issue.getByText(text,{exact:true})).toBeVisible();
 // Detail mode is the default for new users, so prevention advice is already open (L4).
 await expect(issue.locator('details').last()).toHaveAttribute('open','');await expect(issue).toContainText('確認');
 expect(await page.locator('main').innerText()).not.toMatch(/児童ID|billing_detail_missing|planned_time_missing|SQLSTATE|pii:v1:/);
 const advice=child.locator('button[aria-controls^="advice-"]')
 const before=await advice.evaluate(el=>el.offsetTop)
 await advice.click()
 await expect(child.getByTestId('advice')).toBeVisible()
 expect(await advice.evaluate(el=>el.offsetTop)).toBe(before)
 const guide=child.getByTestId('billing-action-guide').first();await expect(guide).toBeVisible();
 for(const text of ['変わること','取り消し・訂正','外で次にすること','なぜ今行うか'])await expect(guide.getByText(text,{exact:true})).toBeVisible();
 await openPanel(page.getByTestId('supplements'))
 const reference=page.getByTestId('billing-reference');await reference.getByText('作業・書類の意味を確認',{exact:true}).click();
 const doc=reference.locator('details').filter({has:page.getByText('利用者負担額一覧表',{exact:true})});await doc.locator('summary').click();await expect(doc).toContainText('上限管理をする事業所');
});

test('phase 5 legacy billing pages are read-only and lead to the board for every state change',async({page})=>{
 fixture('billing-board');await login(page,'admin');
 for(const [path,heading] of [['/billing?month=2026-11','月次請求'],['/billing/invoices?month=2026-11','利用者請求'],['/billing/cap-management?month=2026-11','上限管理']]){
  await visit(page,path,heading);await expect(page.getByTestId('billing-board-redirect')).toBeVisible();
  for(const label of ['計算実行','請求書一括生成','上限管理を計算','入金記録','送信済マーク'])await expect(page.getByRole('button',{name:label,exact:true})).toHaveCount(0);
 }
 const csv = page.getByRole('link',{name:'上限管理結果票CSVを出力',exact:true});
 await expect(csv).toBeVisible();
 await expect(csv).toHaveAccessibleDescription(/「新規」の区分.*審査結果を確認/);
 await page.getByTestId('billing-board-redirect').getByRole('link',{name:'請求ボードを開く',exact:true}).click();
 await expect(page.getByRole('heading',{name:'請求ボード',exact:true})).toBeVisible();await expect(page).toHaveURL(/month=2026-11/);
});

test('reduction review records the reviewer, source and reason for unresolved conditions', async ({page}) => {
 fixture('billing-board');
 await login(page,'admin');
 await visit(page,'/billing/workflow?month=2026-11','請求ボード');
 await openPanel(page.getByTestId('reference-checks'))
 await page.getByRole('link',{name:'減算の判定と確認履歴を開く',exact:true}).click();
 await expect(page.getByRole('heading',{name:'減算の確認',exact:true})).toBeVisible();
 await page.getByRole('combobox',{name:'児童',exact:true}).selectOption({label:'架空配布児童 01'});
 await page.getByRole('button',{name:'表示する',exact:true}).click();
 await expect(page.getByRole('heading',{name:'架空配布児童 01の請求前確認',exact:true})).toBeVisible();
 await expect(page.getByRole('link',{name:'指定類型・提供単位数・指定定員・開所日数の登録がありません。',exact:true})).toHaveAttribute('href','#reduction-scope');
 await page.getByRole('combobox',{name:'確認結果',exact:true}).selectOption('no_additional_reduction');
 await page.getByRole('textbox',{name:'判断根拠',exact:true}).fill('架空の届出書と指定権者の照会回答を確認しました。');
 await page.getByRole('textbox',{name:'参照資料（資料名・年月・照会記録など）',exact:true}).fill('架空の照会記録2026年11月');
 await page.getByRole('button',{name:'確認根拠を記録',exact:true}).click();
 await expect(page.getByText('担当者確認済み',{exact:true})).toBeVisible();
 await page.getByText('確認履歴（1件）',{exact:true}).click();
 await expect(page.getByText('参照資料　架空の照会記録2026年11月',{exact:true})).toBeVisible();
});

test('professional support opens from the board and saves the selected child’s planned days', async ({page}) => {
 fixture('billing-board');
 await login(page,'admin');
 await visit(page,'/billing/workflow?month=2026-11','請求ボード');
 await openPanel(page.getByTestId('reference-checks'))
 await page.getByRole('link',{name:'専門的支援実施加算を確認する',exact:true}).click();
 await expect(page.getByRole('heading',{name:'専門的支援実施加算',exact:true})).toBeVisible();
 await page.getByRole('combobox',{name:'児童',exact:true}).selectOption({label:'架空配布児童 01'});
 await page.getByRole('button',{name:'表示する',exact:true}).click();
 const planned=page.getByRole('spinbutton',{name:'当月の計画に位置付けた日数',exact:true});
 await planned.fill('3');
 await page.getByRole('button',{name:'計画日数を保存',exact:true}).click();
 await expect(page.getByText('専門的支援の確認資料を保存しました。',{exact:true})).toBeVisible();
 await page.reload();
 await expect(planned).toHaveValue('3');
 await expect(page.getByRole('heading',{name:'請求前の照合',exact:true})).toBeVisible();
});

test('a guardian acknowledgement records the actual method and clears only its visit from the monthly review', async ({page}) => {
 fixture('billing-board');
 await login(page,'admin');
 await visit(page,'/billing/workflow?month=2026-11','請求ボード');
 await openPanel(page.getByTestId('reference-checks'))
 await page.getByRole('link',{name:'実績記録票の保護者確認を確認する',exact:true}).click();
 const review=page.getByRole('region',{name:'実績記録票の保護者確認',exact:true});
 await expect(review).toBeVisible();
 await review.getByRole('link',{name:'確認済みも表示',exact:true}).click();
 await expect(review.getByRole('link',{name:'未確認・再確認が必要な日だけ表示',exact:true})).toBeVisible();
 const first=review.getByRole('listitem').filter({hasText:'架空配布児童 01'}).first();
 await first.getByRole('button',{name:'確認を記録',exact:true}).click();
 await first.getByRole('combobox',{name:'記録する状態',exact:true}).selectOption('confirmed');
 await first.getByLabel('確認・連絡の日時（日本時間）',{exact:true}).fill('2026-11-30T18:30');
 await first.getByLabel('実際の確認・連絡方法',{exact:true}).fill('架空の確認済み控え');
 await first.getByLabel('確認・連絡した保護者（氏名・続柄など）',{exact:true}).fill('架空保護者');
 await first.getByRole('button',{name:'記録を保存',exact:true}).click();
 await expect(first.getByText('確認済み',{exact:true}).first()).toBeVisible();
 await first.getByText('確認履歴（1件）',{exact:true}).click();
 await expect(first.getByText('架空の確認済み控え ／ 確認者 架空保護者',{exact:true})).toBeVisible();
 await review.getByRole('link',{name:'未確認・再確認が必要な日だけ表示',exact:true}).click();
 await expect(review.getByText('架空配布児童 01',{exact:true})).toHaveCount(0);
 const confirmedRow=page.locator('.month-group').filter({hasText:'架空配布児童 01'})
 await expect(confirmedRow.getByRole('link',{name:'確認済み',exact:true}).first()).toBeVisible()
 await expect(review.getByText('架空配布児童 02',{exact:true})).toBeVisible();
});

test('a linked child opens its row and a linked lesson opens the related steps', async ({page}) => {
 fixture('billing-board');
 await login(page,'admin');
 await visit(page,'/billing/workflow?month=2026-11','請求ボード');
 await enableBatch(page)
 const target = page.getByLabel('架空配布児童 03を選択',{exact:true});
 const child = await target.getAttribute('value');
 expect(child).toMatch(/^\d+$/);
 await visit(page,`/billing/workflow?month=2026-11&child_id=${child}`,'請求ボード');
 await expect(page.getByText('架空配布児童 03の請求を表示しています。',{exact:true})).toBeVisible();
  await expect(page.locator('article[data-progression] > .sheet-row:visible')).toHaveCount(3)
  await expect(page.getByTestId('ledger-count')).toContainText('全3名')
 await expect(page.getByLabel('架空配布児童 01を選択',{exact:true})).toHaveCount(0);
 await page.getByRole('link',{name:'児童の絞り込みを解除',exact:true}).click();
 await enableBatch(page)
 await expect(page.getByLabel('架空配布児童 01を選択',{exact:true})).toBeVisible();

 await visit(page,'/billing/my-experience?scenario=rejected','請求の実技練習');
 const course=page.locator('[data-course=rejected] button')
 await expect(course).toBeFocused()
 await expect(page.getByTestId('practice-board')).toHaveCount(0)
 await course.press('Enter')
 const lab=page.getByTestId('practice-board')
  await inspectPractice(page,'reject')
 await expect(lab.getByTestId('practice-rule')).toContainText('通知の児童・利用月・理由から元の請求を特定')
 await expect(lab.getByTestId('practice-paper')).toContainText('受給者証番号の相違')
 await lab.locator('[data-task=exercise-reject]').click()
 await lab.locator('form input[type=date]').fill('2026-08-06')
 const decision=lab.locator('form select')
 await decision.selectOption('受付完了・エラーなし')
 await lab.locator('form [type=submit]').click()
 await expect(lab.getByRole('alert')).toContainText('受付結果')
 await expect(lab.getByTestId('practice-saved')).toHaveCount(0)
 await decision.selectOption('受付エラーあり')
 await lab.locator('form [type=submit]').click()
 await expect(lab.getByTestId('practice-saved')).toContainText('受付エラー・証番号相違')
 await lab.getByTestId('practice-continue').click()
  await inspectPractice(page,'repair')
 await expect(lab.locator('[data-task=exercise-repair]')).toBeVisible()
 await lab.getByText('練習一覧に戻る').click()
 await page.locator('[data-course=basics] button').click()
  await inspectPractice(page,'close')
 await expect(lab.getByTestId('practice-rule')).toContainText('出欠・来所・退所')
});

test('phase 4 flow map, calendar, glossary and before/after explanations guide a novice through closing',async({page},testInfo)=>{
 fixture('billing-board');await login(page,'admin');await visit(page,'/billing/workflow?month=2026-11','請求ボード');
 const map=page.getByTestId('billing-flow-map');await expect(map).toBeVisible();
 await expect(map.locator('[data-stage]')).toHaveCount(9);
 await expect(map.locator('[data-stage="actual"]')).toContainText('閲覧中');
 await expect(map.locator('[data-stage="cap"]')).toBeVisible();
 await expect(page.getByTestId('billing-calendar')).toContainText('国保連への提出期限');
 await expect(page.getByTestId('billing-calendar')).toContainText('自治体・国保連の案内を確認してください');
 // Pressing a stage filters to its children and opens its explanation.
 await map.locator('[data-stage="actual"]').click();await expect(page.getByTestId('billing-stage-filter')).toBeVisible();
 await openPanel(page.getByTestId('supplements'));const stage=page.getByTestId('billing-flow-stage');await expect(stage.getByText('よくある間違い',{exact:true})).toBeVisible();
 await map.locator('[data-stage="submission"]').click();
 await stage.getByTestId('glossary-term').filter({hasText:'電子請求受付システム'}).first().click();
 await expect(stage.getByRole('note')).toContainText('国保連へ送る');
 await page.getByRole('button',{name:'段階の絞り込みを解除',exact:true}).click();await expect(page.getByTestId('billing-stage-filter')).toHaveCount(0);
 // L1: keep the explanation available without pushing the controls below the fold.
 await page.getByRole('button',{name:'実績を締める',exact:true}).first().click();
 const modal=page.getByRole('dialog');await expect(modal).toBeVisible();
 const explanation=modal.getByTestId('billing-action-guide')
 await expect(explanation).not.toHaveAttribute('open','')
 await openPanel(explanation)
 for(const text of ['変わること','取り消し・訂正','外で次にすること','なぜ今行うか'])await expect(modal.getByText(text,{exact:true})).toBeVisible();
 await modal.getByRole('button',{name:'実績を締める',exact:true}).click();await expect(modal).not.toBeVisible();
 // L2: what was done, where it sits in the flow, and what comes next stays until closed.
 const done=page.getByTestId('billing-done');await expect(done).toContainText('名の利用実績を締めました。');
 await expect(done.locator('[data-stage="actual"]')).toBeVisible();await expect(done).toContainText('請求を計算する');
 mkdirSync('previews',{recursive:true});await page.evaluate(()=>window.scrollTo(0,0));await page.screenshot({path:`previews/board-flow-${testInfo.project.name}.png`,fullPage:true});
 await done.getByRole('button',{name:'この案内を閉じる',exact:true}).click();await expect(done).toHaveCount(0);
 // L4: brief mode collapses explanations; the setting is saved on the server for this user only.
 await page.getByRole('button',{name:'簡潔',exact:true}).click();await expect(page.getByRole('button',{name:'簡潔',exact:true})).toHaveAttribute('aria-pressed','true');
 await page.reload();await openPanel(page.getByTestId('supplements'));await expect(page.getByRole('button',{name:'簡潔',exact:true})).toHaveAttribute('aria-pressed','true');
 await expect(page.getByTestId('billing-calendar')).not.toHaveAttribute('open','');
 await page.getByRole('button',{name:'詳しく',exact:true}).click();await expect(page.getByRole('button',{name:'詳しく',exact:true})).toHaveAttribute('aria-pressed','true');
});

test('billing board keeps controls reachable at tablet and zoom widths with keyboard focus', async ({page}) => {
  fixture('billing-board');
  await login(page);
  await visit(page, '/billing/workflow?month=2026-11', '請求ボード');
  const primary = page.getByRole('region', {name: '次に行うこと'});
  const close = primary.getByRole('button', {name: '実績を締める', exact: true});
  const map = page.getByTestId('billing-flow-map');
  const actual = map.locator('[data-stage="actual"]');
 await enableBatch(page)
  const selectAll = page.getByRole('checkbox', {name: '表示中の児童をすべて選択'});
  // 410 and 320 CSS pixels simulate the layout space at 200% of 820 and 400% of 1280.
  for (const [width, height] of [[820,1180], [1180,820], [410,590], [320,256]]) {
    await page.setViewportSize({width, height});
    await expect(map.locator('[data-stage]')).toHaveCount(9);
    const overflow = await page.evaluate(() => {
      const elements = document.querySelectorAll('[data-testid="billing-flow-map"] button, main article, main section[aria-label="次に行うこと"]');
      return [document.documentElement, ...elements].filter(element => element.scrollWidth > element.clientWidth + 1)
        .map(element => element.tagName);
    });
    expect(overflow, 'horizontal overflow at ' + width).toEqual([]);
    const target = await selectAll.evaluate(input => input.labels[0].getBoundingClientRect().toJSON());
    expect(target.height).toBeGreaterThanOrEqual(44);
    expect(target.width).toBeGreaterThanOrEqual(44);
  }

  await page.setViewportSize({width: 820, height: 1180});
  // Selection mode never runs the whole group with no selection.
  await expect(close).toHaveCount(0)
  await page.getByTestId('batch-toggle').click()
  const shortcut=page.getByTestId('skip-to-action')
  await shortcut.focus()
  await page.keyboard.press('Enter')
  await expect(close).toBeFocused()
  const dock=page.getByTestId('stage-actions')
  expect(await dock.evaluate(el=>getComputedStyle(el).position)).toBe('sticky')
  expect(await dock.evaluate(el=>el.getBoundingClientRect().bottom<=innerHeight+1)).toBe(true)
  expect(await dock.evaluate(el=>!!(document.querySelector('#stage-findings').compareDocumentPosition(el)&Node.DOCUMENT_POSITION_FOLLOWING))).toBe(true)
  await page.keyboard.press('Enter');
  const dialog = page.getByRole('dialog', {name: '実績を締める', exact: true});
  await expect(dialog).toBeVisible();
  await page.keyboard.press('Tab');
  expect(await dialog.evaluate(el => el.contains(document.activeElement))).toBe(true);
  await page.keyboard.press('Escape');
  await expect(dialog).toBeHidden();
  await expect(close).toBeFocused();
  // The nine stages precede the skip button. Its destination follows the findings.
  await shortcut.focus()
  await expect(shortcut).toBeFocused()
  for(let i=8;i>=0;i--){
    await page.keyboard.press('Shift+Tab')
    await expect(map.locator('[data-stage]').nth(i)).toBeFocused()
  }
  await expect(actual).toBeFocused();
  await expect(actual).toHaveCSS('outline-style', 'solid');
  await page.emulateMedia({forcedColors: 'active'});
  await page.keyboard.press('Space');
  await expect(actual).toHaveAttribute('aria-pressed', 'true');
  await expect(actual.getByText('実績締め',{exact:true})).toHaveCSS('text-decoration-line', 'underline');
  await expect(actual).toContainText('作業中');
  await expect(actual).toContainText('閲覧中');
  await expect(page.getByTestId('billing-stage-filter')).toBeVisible();
  await page.keyboard.press('Enter');
  await expect(page.getByTestId('billing-stage-filter')).toBeVisible()
  await expect(actual).toHaveAttribute('aria-pressed','true')
  for(let i=1;i<=9;i++)await page.keyboard.press('Tab')
  await expect(shortcut).toBeFocused()
  await page.keyboard.press('Enter')
  await expect(close).toBeFocused();
  await expect(selectAll).toHaveCount(0)
  await enableBatch(page)
  await selectAll.focus();
  await page.keyboard.press('Space');
  await expect(page.getByRole('article').getByRole('checkbox', {checked: true})).toHaveCount(3);
  await page.keyboard.press('Space');
  await expect(page.getByRole('article').getByRole('checkbox', {checked: true})).toHaveCount(0);
});

test('submission blockers precede calculation feedback and the next action', async ({page}) => {
  fixture('billing-board');
  await login(page);
  await visit(page, '/billing/workflow?month=2026-11', '請求ボード');
  await boardAction(page, '実績を締める');
  fixture('billing-ux-bad-facility');
  await boardAction(page, '請求を計算する');
  const warning = page.getByRole('alert', {name: '提出を止めている問題'});
  const done = page.getByTestId('billing-done');
  const primary = page.getByRole('region', {name: '次に行うこと'});
  await expect(warning).toBeVisible();
  await expect(done).toBeVisible();
  await expect(primary.getByRole('button', {name: '事業所の請求設定を確認する'})).toBeVisible();
  for (const [width, height] of [[820,1180], [320,256]]) {
    await page.setViewportSize({width, height});
    const box = await warning.boundingBox();
    expect(box.y + box.height).toBeLessThanOrEqual((await done.boundingBox()).y);
    expect(box.y + box.height).toBeLessThanOrEqual((await primary.boundingBox()).y);
    expect(await warning.evaluate(el => el.scrollWidth)).toBeLessThanOrEqual(box.width);
  }
});

test('phase 3 office issues explain why ready children are waiting for settings',async({page})=>{
 fixture('billing-board');await login(page,'admin');await visit(page,'/billing/workflow?month=2026-11','請求ボード');await boardCloseAndCalculate(page);
 fixture('billing-ux-bad-facility');await page.reload();await expect(page.getByRole('heading',{name:'提出を止めている問題',exact:true})).toBeVisible();
 const blocker = page.getByRole('heading', {name: '提出を止めている問題', exact: true});
 const blockerPosition = await blocker.boundingBox();
 const flowPosition = await page.getByTestId('billing-flow-map').boundingBox();
 expect(blockerPosition.y).toBeLessThan(flowPosition.y);
 // 仕様変更: 事業所の問題は児童ごとに繰り返さず、作業リストの1件として示す（3名とも提出可にはならない）
 await expect(page.locator('article[data-progression="ready"]')).toHaveCount(3);await expect(page.locator('article[data-progression="ready"]').getByText('事業所設定待ち',{exact:true})).toHaveCount(0);await expect(page.getByText('提出可',{exact:true})).toHaveCount(0);await expect(page.getByTestId('billing-worklist')).toContainText('提出を止めている事業所の問題');await expect(page.getByRole('button',{name:'事業所の請求設定を確認する',exact:true})).toBeVisible();
});
test('phase 3 staffing decision records a reason and is invalidated by a relevant source edit',async({page})=>{
 fixture('billing-board');await login(page,'admin');await visit(page,'/billing/workflow?month=2026-11','請求ボード');await boardCloseAndCalculate(page);
 fixture('billing-ux-staffing');await page.reload();
 const notices = page.locator('#billing-notices');
 const action = page.getByRole('button',{name:'配置の注意と判断を確認する',exact:true});
 await expect(page.getByRole('heading', {name:'提出を止めている問題'})).toBeVisible();
 // Reload may restore the previous scroll offset between protocol calls.
 // Both rectangles must be measured in one frame, with the entire notice above the action.
 await expect(notices).toBeVisible()
 await expect(action).toBeVisible()
 const positions=await action.evaluate(button=>{
   const notice=document.getElementById('billing-notices')
   return {noticeBottom:notice.getBoundingClientRect().bottom,actionTop:button.getBoundingClientRect().top,
     noticeFirst:!!(notice.compareDocumentPosition(button)&Node.DOCUMENT_POSITION_FOLLOWING)}
 })
 expect(positions.noticeFirst).toBe(true)
 expect(positions.noticeBottom).toBeLessThan(positions.actionTop)
 await action.focus();
 await page.keyboard.press('Enter');
 await expect(notices.locator(':scope > summary')).toBeFocused();
 await page.keyboard.press('Enter');
 await expect(notices).not.toHaveAttribute('open', '');
 await action.click();
 let notice=page.getByTestId('billing-notice').first();await expect(notice).toBeVisible();await expect(notice.getByRole('button',{name:'判断を記録する',exact:true})).toBeDisabled();
 await notice.getByLabel('判断の内容',{exact:true}).selectOption('checked');await notice.getByLabel('判断の理由（必須）',{exact:true}).fill('【架空】実際の勤務と取扱いを確認');await notice.getByRole('button',{name:'判断を記録する',exact:true}).click();
 await expect(notice.getByText('確認済み',{exact:true})).toBeVisible();await showAction(page,'確定して提出データを作る');await expect(page.getByRole('button',{name:'確定して提出データを作る',exact:true})).toBeVisible();
 fixture('billing-ux-shift-change');await page.reload();await page.getByText(/^判断が必要な注意/).click();notice=page.getByTestId('billing-notice').first();await expect(notice).toContainText('元のデータが変わりました。もう一度判断してください。');
});
test('phase 3 missing certificate compares dates and provides exact registration and editing destinations',async({page})=>{
 fixture('billing-board');await login(page,'admin');await visit(page,'/billing/workflow?month=2026-11','請求ボード');await boardCloseAndCalculate(page);
 fixture('billing-ux-missing-certificate');await page.reload();await boardAction(page,'請求を計算する');const child=page.getByRole('article',{name:'架空配布児童 01の請求',exact:true});await child.getByRole('button',{name:'計算条件を確認',exact:true}).click();
 const context=child.getByTestId('certificate-comparison');await expect(context).toContainText('2026-11-30');await expect(context).toContainText('2026-12-01');await expect(context).toContainText('登録状態：申請中');await expect(child.getByRole('link',{name:'新しい受給者証を登録',exact:true})).toHaveAttribute('href',/certificates\/create.*billing_month=2026-11/);
 await context.getByRole('link',{name:'この受給者証を確認・修正',exact:true}).first().click();await expect(page.getByRole('link',{name:'請求ボードへ戻る',exact:true})).toHaveAttribute('href',/month=2026-11/);
 const inspectionURL=new URL(page.url())
 inspectionURL.searchParams.set('inspection','1')
 inspectionURL.hash='certificate-decision_service_code'
 await page.goto(inspectionURL.href)
 await expect(page.getByTestId('certificate-claim-context')).toContainText('架空配布児童 01 ／ 2026-11')
 await expect(page.locator('#certificate-decision_service_code')).toBeVisible()
 await expect(page.locator('#certificate-contracts')).toBeHidden()
 await expect(page.getByRole('button',{name:'削除',exact:true})).toHaveCount(0)
 await page.getByRole('button',{name:'受給者証の全項目と契約を表示'}).click()
 await expect(page.locator('#certificate-contracts')).toBeVisible()
 await expect(page.locator('#certificate-decision_service_code')).toBeVisible()
 const returnUrl=await page.getByRole('link',{name:'請求ボードへ戻る',exact:true}).getAttribute('href')
 const cancel=page.getByRole('link',{name:'キャンセル',exact:true})
 await expect(cancel).toHaveAttribute('href',returnUrl)
 await cancel.click()
 await expect(page.getByTestId('billing-agenda')).toBeVisible()
 const back=new URL(page.url()).searchParams
 expect(back.get('month')).toBe('2026-11')
 expect(back.get('child_id')).toBe(inspectionURL.pathname.split('/')[2])
 expect(back.get('resume_stage')).toBe('submission')
});
async function correctionOperation(page,label,{reason,amount}={}){
 const form=page.locator('form').last(),button=form.getByRole('button',{name:label,exact:true});
 await expect(button).toBeVisible();
 const history=page.getByTestId('correction-history-entry'),before=await history.count();
 if(reason)await form.locator('textarea').fill(reason);
 if(amount!=null)await form.getByLabel('今回実際に入金・返金した額（円）',{exact:true}).fill(String(amount));
 await form.getByRole('checkbox',{name:'対象月・児童・金額と、実際に行ったことを確認しました',exact:true}).check();
 await button.click();await expect(history).toHaveCount(before+1);
}

for(const scenario of [{fixture:'billing-ux-charge-change',action:'追加の入金を記録',amount:100},{fixture:'billing-ux-refund-change',action:'実際の返金を記録',amount:50}])test(`phase 3 ${scenario.fixture} preserves original cash and completes only explicit correction facts`,async({page})=>{
 fixture('billing-board');await login(page,'admin');await visit(page,'/billing/workflow?month=2026-11','請求ボード');await boardCloseAndCalculate(page);fixture(scenario.fixture);await page.reload();await boardAction(page,'請求を計算する');
 const child=page.getByRole('article',{name:'架空配布児童 01の請求',exact:true});await child.getByRole('button',{name:'計算条件を確認',exact:true}).click();await expect(child).toContainText('受給者証の登録内容');await child.getByRole('link',{name:'変更が正しい：保護者への訂正を記録',exact:true}).click();
 await correctionOperation(page,'訂正内容を記録して始める',{reason:'【架空】原本と照合して訂正'});await expect(page.getByText('元の累計入金',{exact:true}).locator('..')).toContainText('100円');
 await correctionOperation(page,'訂正を保護者へ案内したことを記録');await correctionOperation(page,scenario.action,{amount:scenario.amount});await expect(page.getByText('金額の差なし',{exact:true})).toBeVisible();await correctionOperation(page,'照合して訂正完了を記録');await expect(page.getByText('保護者への訂正は記録済みです。国保連への請求の扱いは別に確認してください。',{exact:true})).toBeVisible();
 await expect(page.getByText('元の累計入金',{exact:true}).locator('..')).toContainText('100円');expect(await page.locator('main').innerText()).not.toMatch(/児童ID|paid_copayment_change|SQLSTATE|pii:v1:/);
});

test('phase 6 billing courses replace the checklist and preserve personal checks without changing practice',async({page},testInfo)=>{
 const practice=fixture('billing-practice').billing_practice
 await visit(page,'/login');await page.locator('#email').fill(practice.email);await page.locator('#password').fill(password)
 await page.getByRole('button',{name:'ログイン',exact:true}).click();await expect(page.getByRole('heading',{name:'今日の業務',exact:true})).toBeVisible()
 await visit(page,'/billing/workflow?month=2026-11','請求ボード')
 await expect(page.getByRole('article',{name:'【練習】普段の月 01の請求',exact:true})).toBeVisible()
 await openPanel(page.getByTestId('supplements'))
 await page.getByTestId('billing-experience-link').click()
 await expect(page.getByRole('heading',{name:'請求の実技練習',exact:true})).toBeVisible()
 await expect(page.getByTestId('experience-private-note')).toContainText('あなただけが見られます')
 await expect(page.getByText('まだ経験していない場面')).toHaveCount(0)
 await expect(page.getByTestId('experience-done')).toHaveCount(0)
 const list=page.getByTestId('course-list')
 await expect(list.getByRole('listitem')).toHaveCount(15)
 await expect(list.locator('section h3')).toHaveText(['基本操作','通常の月次請求','上限管理・他事業所連携','現場で起こる請求ミス','返戻・過誤・再請求','総合実習'])
 await expect(list.getByRole('progressbar')).toHaveCount(0)
 await expect(list.locator('input[type=checkbox],[data-testid=practice-order],[data-scenario],[data-checklist],[data-testid=practice-decision]')).toHaveCount(0)
 await expect(list).not.toContainText('次の練習を開く')
 await expect(list).not.toContainText('この操作を覚えた')
 await expect(list).not.toContainText('参考資料')
 await expect(list.getByRole('listitem').first()).toContainText('請求ボードの基本操作')
 const basics=list.locator('[data-course=basics]')
 await expect(basics).toContainText('おすすめ')
 // Keep testing the old authenticated setting and its persistence without shipping the old controls.
 const legacy=await page.evaluate(async()=>{
   const version=JSON.parse(document.querySelector('[data-page]').dataset.page).version
   const headers={'X-Inertia':'true','X-Inertia-Version':version}
   await window.axios.patch('/billing/my-experience/checks',{scenario:'basics',checked:true},{headers})
   const {data}=await window.axios.get('/billing/my-experience',{headers})
   return data.props.experience
 })
 expect(legacy.practice).toHaveLength(9)
 expect(legacy.practice.filter(row=>row.checked).map(row=>row.key)).toEqual(['basics'])
 expect(legacy.all_checked).toBe(false)
 await page.reload()
 await expect(basics).toContainText('未練習')
 await expect(basics).toContainText('おすすめ')
 await expect(page.getByTestId('practice-all-checked')).toHaveCount(0)
 expect(await page.locator('main').innerText()).not.toMatch(/%|順位|達成率|ランキング|児童ID|SQLSTATE/)
 await basics.locator('button').click()
  await inspectPractice(page,'close')
 await page.locator('[data-task=exercise-close]').click()
 await expect(page.locator('form [type=submit]')).toHaveText('実績を締める')
 await page.getByText('練習一覧に戻る').click()
 await page.locator('[data-course=certificate_renewal] button').click()
  await inspectPractice(page,'renew')
 await expect(page.getByTestId('practice-paper')).toContainText('通所受給者証')
 mkdirSync('previews',{recursive:true});await page.evaluate(()=>window.scrollTo(0,0));await page.screenshot({path:`previews/experience-${testInfo.project.name}.png`,fullPage:true})
});

test('future-month closing explains its opening date and disables main, row and batch actions',async({page})=>{
 fixture('billing-board');const future=fixture('billing-close-future');await login(page,'admin');await visit(page,'/billing/workflow?month='+future.month,'請求ボード');
 const notice=page.getByTestId('close-availability');await expect(notice).toContainText(future.close_label);await expect(notice).toContainText('対象月が終わるまでは');
 await expect(page.getByTestId('other-actions')).toHaveCount(0)
 await expect(page.getByRole('button',{name:'実績を締める',exact:true})).toBeVisible()
 await expect(page.getByRole('button',{name:'実績を締める',exact:true})).toBeDisabled();
 const child=page.getByRole('article',{name:'架空配布児童 01の請求',exact:true});await child.getByRole('button',{name:'詳細',exact:true}).click();
 await expect(child.getByRole('button',{name:'実績を締める',exact:true})).toBeDisabled();
 const exception=child.getByTestId('hold-menu')
 await expect(exception).toHaveAttribute('aria-expanded','false')
 const close=child.getByRole('button',{name:'実績を締める',exact:true})
 const [actionBox,exceptionBox]=await Promise.all([close.boundingBox(),exception.boundingBox()])
 expect(exceptionBox.y).toBeGreaterThanOrEqual(actionBox.y+actionBox.height)
 await enableBatch(page)
 await child.getByRole('checkbox',{name:'架空配布児童 01を選択',exact:true}).check();
 await expect(child.getByTestId('actual-review')).toHaveCount(0)
 const buttons=page.getByRole('button',{name:'実績を締める',exact:true});await expect(buttons).toHaveCount(1);
 await expect(page.getByTestId('stage-actions').getByRole('button',{name:'実績を締める',exact:true})).toBeDisabled()
 for(const button of await buttons.all())await expect(button).toBeDisabled();
 await child.getByRole('button',{name:'詳細',exact:true}).click()
 await expect(buttons).toHaveCount(1)
 await expect(child.getByRole('button',{name:'実績を締める',exact:true})).toHaveCount(0)
 await expect(page.getByTestId('stage-actions').getByRole('button',{name:'実績を締める',exact:true})).toBeDisabled()
 for(const button of await buttons.all())await expect(button).toBeDisabled()
 await expect(page.getByRole('dialog')).not.toBeVisible();
});

test('records the actual dates for resubmission and the confirmed outcome of a returned claim', async ({page}) => {
 await login(page,'admin');
 const response = await csrfRequest(page,'POST','/billing/returns',{
  year_month:'2026-07',child_id:ownChild().id,return_reason:'架空の返戻',original_amount:100,received_at:'2026-08-01'
 });
 expect(response.status()).toBe(302);
 await visit(page,'/billing/returns?month=2026-07','返戻管理');
 const row = page.getByRole('row').filter({hasText:'架空の返戻'});
 page.once('dialog', dialog => dialog.accept());
 await row.getByRole('button',{name:'準備',exact:true}).click();
 await row.getByRole('button',{name:'再請求した日を記録',exact:true}).click();
 const modal = page.getByRole('dialog');
 await expect(modal).toContainText('送信控え');
 await modal.getByLabel('実際の再請求日').fill('2026-08-02');
 await modal.getByRole('button',{name:'この1件を記録',exact:true}).click();
 await expect(row).toContainText('再請求日 2026-08-02');
 await row.getByRole('button',{name:'結果を確認した日を記録',exact:true}).click();
 await expect(modal).toContainText('審査結果');
 await modal.getByLabel('結果を確認した日').fill('2026-08-04');
 await modal.getByRole('button',{name:'この1件を記録',exact:true}).click();
 await expect(row).toContainText('結果確認日 2026-08-04');
 await expect(row).toContainText('解決済');
 await page.getByRole('banner').getByRole('link', {name: '請求ボードへ戻る', exact: true}).click();
 await expect(page).toHaveURL(/\/billing\/workflow\?month=2026-07$/);
 await visit(page, '/billing/error-claims?month=2026-07', '過誤申立');
 await page.getByRole('banner').getByRole('link', {name: '請求ボードへ戻る', exact: true}).click();
 await expect(page).toHaveURL(/\/billing\/workflow\?month=2026-07$/);
});

test('guided December review stays on the right child and does not change valid records', async ({page})=>{
  fixture('billing-board')
  fixture('billing-december-review')
  await page.setExtraHTTPHeaders({'X-Fixture-Billing-Day':'review'})
  await login(page)
  await visit(page,'/billing/workflow?month=2026-12','請求ボード')
  const writes=[]
  page.on('request',r=>{ if(r.method()!=='GET') writes.push(r.method()) })
  const row=page.getByRole('article',{name:'【練習】普段の月 01の請求'})
  await row.getByRole('button',{name:'詳細',exact:true}).click()

  await expect(row.getByTestId('actual-review')).toBeFocused()
  await expect(row).not.toContainText('出欠の未入力や変更がある')
  await expect(row.getByTestId('actual-review')).toContainText('登録4日分')
  await expect(row.getByTestId('actual-review')).toContainText('2027-01-01')
  await expect(row.getByTestId('actual-review').getByText('17:00',{exact:true})).toHaveCount(4)
  await expect(row.getByTestId('guardian-day')).toHaveCount(4)
  await expect(row.locator('form')).toHaveCount(0)
  expect(writes).toEqual([])
})


test('guided repair targets the missing checkout, rechecks and proceeds only on confirmation',async({page})=>{
  fixture('billing-workflow-issues')
  await login(page)
  await visit(page,'/billing/workflow?month=2026-07','請求ボード')
  const row=page.getByRole('article',{name:'架空配布児童 01の請求'})
  await row.getByRole('button',{name:'詳細',exact:true}).click()
  await expect(row).toContainText('2026-07-01 退所時刻が未入力')
  await row.getByRole('button',{name:'退所時刻を照合して修正'}).click()
  const field=row.getByLabel('実際の退所',{exact:true})
  await expect(field).toBeFocused()
  await expect(row.getByLabel('実際の来所',{exact:true})).toHaveValue('15:05')
  await field.fill('17:05')
  await row.getByRole('button',{name:'この実績を保存'}).click()
  const result=page.locator('#review-result')
  await expect(result).toContainText('解消した課題')
  await expect(result).toContainText('退所時刻が未入力')
  await expect(row).not.toContainText('退所時刻が未入力')
  await expect(row.getByTestId('actual-review')).toHaveCount(0)
  await expect(row.locator('[data-column="2"]')).toBeFocused()
  await row.getByRole('button',{name:'詳細',exact:true}).click()
  await expect(row.getByTestId('actual-review')).toContainText('17:05')
  await expect(page.getByRole('article',{name:'架空配布児童 02の請求'})).toContainText('実績の修正が必要')
  await row.getByRole('button',{name:'実績を締める',exact:true}).click()
  const modal=page.getByRole('dialog')
  await expect(modal).not.toContainText('架空配布児童 02')
  await modal.getByRole('button',{name:'実績を締める',exact:true}).click()
  await expect(modal).not.toBeVisible()
  await expect(row.locator('[data-column="5"]')).toContainText('○ 締め済')
  await expect(row.getByRole('button',{name:'請求を計算する',exact:true})).toHaveCount(0)
  await page.getByTestId('billing-flow-map').locator('[data-stage="calculation"]').click()
  await row.getByRole('button',{name:'計算条件を確認',exact:true}).click()
  await expect(row.getByRole('button',{name:'請求を計算する',exact:true})).toBeVisible()
})

test('guided guardian check returns from the selected day with search and stage after recording',async({page})=>{
  fixture('billing-board')
  await login(page)
  await visit(page,'/billing/workflow?month=2026-11','請求ボード')
  await page.getByTestId('billing-flow-map').locator('[data-stage="actual"]').first().click()
  const search=page.getByRole('searchbox')
  await search.fill('児童 02')
  const row=page.getByRole('article',{name:'架空配布児童 02の請求'})
  await row.getByRole('button',{name:'詳細',exact:true}).click()


  await expect(row.getByTestId('guardian-day')).toHaveAttribute('href',/guardian-confirmations-.*2026-11-30/)
  await row.getByTestId('guardian-day').click()
  const day=page.locator('li[id^="guardian-"][id$="2026-11-30"]')
  await expect(page.getByTestId('guardian-focus')).toBeVisible()
  await expect(page.getByTestId('resume-board')).toBeVisible()
  await expect(page.getByRole('navigation',{name:'パンくず'}).getByRole('link',{name:/2026-11.*利用実績の確認・締め/})).toBeVisible()
  await expect(page.locator('li[id^="guardian-confirmations-"]')).toHaveCount(1)
  await expect(day).toHaveCount(1)
  await expect(day).toContainText('架空配布児童 02')
  await expect(page.locator('.month-group')).toHaveCount(3)
  await expect(page.locator('tr[data-review-row]')).toHaveCount(1)
  await expect(page.locator('.month-group').filter({has:day})).toContainText('架空配布児童 02')
  // One shared column header now governs all three children's result columns.
  const ledger=page.getByRole('table',{name:'全児童の月別利用実績'})
  await expect(ledger).toHaveCount(1)
  await expect(ledger.getByRole('columnheader')).toHaveCount(11)
  await expect(page.getByRole('columnheader',{name:'計算結果'})).toHaveCount(1)
  await expect(ledger.locator('tbody:has(td[headers="calculation-result"])')).toHaveCount(3)
  for(const group of await ledger.locator('tbody.month-group').all()){
   const records=group.locator('tr[data-record]')
   expect(await records.count()).toBeGreaterThan(0)
   await expect(group.locator('td[headers="calculation-result"]')).toHaveCount(await records.count())
   for(const record of await records.all()){
    await expect(record.locator(':scope > :is(th,td)')).toHaveCount(11)
    await expect(record.locator('td[headers="calculation-result"]')).not.toHaveText('')
   }
  }
  await expect(day).toBeFocused()
  await day.getByRole('button',{name:'確認を記録',exact:true}).click()
  await day.getByLabel('記録する状態').selectOption('confirmed')
  let prompt
  page.once('dialog',async d=>{prompt=d.message();await d.dismiss()})
  await page.getByTestId('resume-board').click()
  await expect.poll(()=>prompt).toContain('未保存')
  await expect(day.getByLabel('記録する状態')).toHaveValue('confirmed')
  await day.getByLabel('確認・連絡の日時（日本時間）').fill('2026-11-30T18:30')
  await day.getByLabel('実際の確認・連絡方法').fill('架空確認票')
  await day.getByLabel('確認・連絡した保護者（氏名・続柄など）').fill('架空の保護者')
  await day.getByRole('button',{name:'記録を保存'}).click()
  await expect(day).toHaveCount(0)
  await expect(page.getByTestId('billing-agenda')).toBeVisible()
  await expect(row.locator('[data-column="4"] .value[data-tone=ok]')).toHaveText('○ 保護者確認済み')
  await expect(row.locator('[data-task="guardian:2026-11-30"]')).toHaveCount(0)
  await expect(page.locator('#review-result')).toContainText('解消した課題')
  await expect(page.locator('#review-result')).toContainText('2026-11-30 保護者')
  await expect(page.locator('#review-result')).toContainText('月別の利用実績・保護者確認')
  await expect(page.getByTestId('review-next')).not.toBeEmpty()
  await expect(search).toHaveValue('児童 02')
  await expect(page.getByTestId('billing-stage-filter')).toBeVisible()
  await expect(row.getByTestId('actual-review')).toHaveCount(0)
  await expect(row.locator('[data-column="4"]')).toBeFocused()
  await row.getByRole('button',{name:'詳細',exact:true}).click()
  await expect(row.getByTestId('guardian-day')).toHaveCount(0)
  await expect(row.getByTestId('actual-review')).toBeVisible()
  await expect(row.getByRole('button',{name:'実績を締める',exact:true})).toBeEnabled()
})

test('guided ordinary month completes all nine stages with independent payments and notifications',async({page})=>{
  test.setTimeout(90000)
  fixture('billing-workflow-no-bill')
  await login(page)
  await visit(page,'/billing/workflow?month=2026-07','請求ボード')
  await page.setViewportSize({width:820,height:1180})
  const modal=page.getByRole('dialog')
  const map=page.getByTestId('billing-flow-map')
  const row=i=>page.getByRole('article',{name:'架空配布児童 0'+i+'の請求',exact:true})
  async function expand(i){
    const toggle=row(i).locator('button[aria-expanded]').first()
    if(await toggle.getAttribute('aria-expanded')==='false')await toggle.click()
  }
  async function readPDF(i,label) {
    await expand(i)
    const link=row(i).getByRole('link',{name:label,exact:true})
    await expect(link).toBeVisible()
    const response=await page.request.get(await link.getAttribute('href'))
    expect(response.status()).toBe(200)
    expect((await response.body()).subarray(0,4).toString()).toBe('%PDF')
  }
  await expect(map.locator('[data-stage]')).toHaveCount(9)
  await expand(1)
  await expect(row(1).getByTestId('actual-review')).toBeFocused()
  await expect(row(1).getByTestId('actual-review')).toContainText('17:05')
  await row(1).getByRole('button',{name:'詳細を閉じる',exact:true}).click()
  await expect(row(1).locator('.billing-editor')).toHaveCount(0)
  await boardCloseAndCalculate(page)
  await expect(page.locator('article[data-progression="ready"]')).toHaveCount(2);await expect(page.getByText('照合事項あり',{exact:true})).toHaveCount(2);await expect(page.getByText('提出可',{exact:true})).toHaveCount(0)
  // 仕様変更: 児童ごとに総合チェックを開いて記録しなくても、止める問題がなければ確定が次の操作になる。
  // 総合チェックは工程の見出しから開ける。止めない未確認は確定ダイアログで件数を確認する（boardAction）
  await expect(page.getByTestId('start-current')).toHaveText('確定して提出データを作る')
  await expect(page.locator('[data-task=preflight]')).toHaveCount(0)
  await expect(page.getByTestId('billing-worklist')).toContainText('未確認')
  await expect(page.getByRole('link',{name:'総合チェック',exact:true})).toHaveAttribute('href',/\/billing\/workflow\/preflight\?month=2026-07/)
  await boardAction(page,'確定して提出データを作る')
  await map.locator('[data-stage="submission"]').click()
  const download=page.waitForEvent('download')
  await page.getByRole('link',{name:'2名の提出用ZIPをダウンロード'}).click()
  expect(readFileSync(await (await download).path()).subarray(0,2).toString()).toBe('PK')
  await boardAction(page,'送信したことを記録する')
  await map.locator('[data-stage="acceptance"]').click()
  await expect(page.getByTestId('coach')).toContainText('架空配布児童 01')
  await expect(page.getByTestId('coach').getByRole('button')).toContainText('1名')
  for(const i of [1,2]){
    await expand(i)
    await row(i).getByRole('button',{name:'受付結果を記録',exact:true}).click()
    await expect(modal.getByRole('combobox',{name:'受付結果',exact:true})).toHaveValue('')
    await modal.getByRole('combobox',{name:'受付結果',exact:true}).selectOption({label:'受付完了・エラーなし'})
    await modal.getByRole('button',{name:'受付結果を記録する'}).click()
    await expect(modal).toBeHidden()
    await expect(row(i).locator('.saved-cell')).toContainText('受付済')
    await expect(page.locator('#review-result')).toHaveCount(0)
    if(i===1)await expect(page.getByTestId('coach')).toContainText('架空配布児童 02')
  }
  await map.locator('[data-stage="guardian_invoice"]').click()
  await boardAction(page,'請求書を作る')
  for(const i of [1,2])await readPDF(i,'保護者の請求書PDF')
  await page.getByTestId('start-current').click()
  await expect(modal.getByTestId('delivery-papers').getByRole('link')).toHaveCount(2)
  await modal.getByRole('button',{name:'請求書の配布を記録する',exact:true}).click()
  await expect(modal).toBeHidden()
  await map.locator('[data-stage="guardian_payment"]').click()
  await expect(page.getByTestId('billing-worklist').getByText('保護者からの入金待ち',{exact:true})).toHaveCount(1)
  await expect(page.getByTestId('billing-agenda').getByRole('button',{name:'保護者の入金を照合'})).toHaveCount(2)
  for(const i of [1,2]){
    await page.getByRole('button',{name:/^待ち/}).click()
    await row(i).locator('[data-task="payment"]').click()
    const child=row(i)
    await expect(child).toContainText(/保護者の請求額\s*100円/)
    await child.getByLabel('入金額（累計・円）').fill('100')
    await child.getByLabel('入金日',{exact:true}).fill('2026-08-02')
    await child.locator('form').getByRole('button',{name:'入金を記録',exact:true}).click()
    await expect(child.locator('[data-column="1"] .value[data-tone="ok"]')).toHaveText('100円')
  }
  await map.locator('[data-stage="grant"]').click()
  for(const i of [1,2]){
    const child=row(i)
    await expect(child).toContainText('国保連の入金待ち')
    await child.locator('[data-task="grant"]').click()
    await expect(child.getByRole('link',{name:'代理受領通知書PDF'})).toHaveCount(0)
    await child.getByRole('button',{name:'児童分の入金を確認して記録'}).click()
    await expect(modal.getByRole('spinbutton')).toHaveValue('900')
    await expect(modal.locator('textarea')).toHaveCount(0)
    await modal.getByRole('spinbutton').fill('899')
    await expect(modal.locator('textarea')).toHaveAttribute('required','')
    await modal.getByRole('spinbutton').fill('900')
    await expect(modal.locator('textarea')).toHaveCount(0)
    await modal.getByRole('button',{name:'国保連の入金を記録する'}).click()
    await expect(modal).toBeHidden()
  }
  await page.getByRole('button',{name:/^すべて/}).click()
  await map.locator('[data-stage="proxy"]').click()
  for(const i of [1,2])await readPDF(i,'代理受領通知書PDF')
  await page.getByTestId('start-current').click()
  await expect(modal.getByTestId('delivery-papers').getByRole('link')).toHaveCount(2)
  await expect(modal.getByTestId('billing-action-guide')).not.toHaveAttribute('open','')
  await expect(modal.getByLabel('配布日',{exact:true})).toBeVisible()
  await expect(modal.getByTestId('delivery-papers').getByText('900円',{exact:true})).toHaveCount(2)
  await modal.getByRole('button',{name:'代理受領通知の配布を記録する',exact:true}).click()
  await expect(modal).toBeHidden()
  await expect(page.getByTestId('billing-flow-map').locator('[data-stage="proxy"]')).toHaveAttribute('aria-pressed','true')
  await expect(page.locator('[data-ledger-child][data-saved]')).toHaveCount(2)
  await page.reload()
  await page.getByRole('button',{name:/^すべて/}).click()
  await expect(page.getByText('入金・通知完了',{exact:true})).toHaveCount(2)
  await expect(page.getByTestId('billing-agenda')).toContainText('この月の作業は完了')
})

test('guided exception review preserves sibling cases through resubmission and claim submission',async({page})=>{
  fixture('billing-board')
  fixture('billing-concurrent-review')
  await login(page)
  await visit(page,'/billing/workflow?month=2026-11','請求ボード')
  const row=page.getByRole('article',{name:'架空配布児童 01の請求'})
  const map=page.getByTestId('billing-flow-map')
  await expect(map.locator('[data-stage="actual"]')).toContainText('0/3名 締め済')
  await expect(map.locator('[data-stage="calculation"]')).toContainText('計算済')
  await expect(map.locator('[data-stage="calculation"]')).not.toContainText('完了')
  await expect(page.locator('#plan')).not.toContainText('操作へ移動')
  await expect(map.locator('[data-stage="actual"]')).toContainText('閲覧中')
  await expect(map.locator('[data-stage="acceptance"]')).not.toContainText('閲覧中')
  await expect(map.locator('[data-stage="acceptance"]')).toContainText('要確認')
  await expect(row).not.toContainText('架空の返戻Ａ')
  await map.locator('[data-stage="acceptance"]').click()
  await expect(map.locator('[aria-pressed="true"]')).toHaveCount(1)
  await expect(map.locator('[data-stage="acceptance"]')).toContainText('閲覧中')

  const first=row.locator('[data-work]').filter({hasText:'架空の返戻Ａ'})
  const second=row.locator('[data-work]').filter({hasText:'架空の返戻Ｂ'})
  const claim=row.locator('[data-work]').filter({hasText:'架空の申立Ｃ'})
  await expect(first).toHaveCount(1)
  await expect(second).toHaveCount(1)
  await expect(claim).toHaveCount(1)

  await second.click()
  const target=page.locator('tr[id^="return-"]')
  await expect(target).toHaveCount(1)
  await expect(target).toContainText('架空の返戻Ｂ')
  await expect(page.locator('tr[data-case]').filter({hasText:'架空の返戻Ａ'})).toBeVisible()
  await expect(target).toHaveAttribute('aria-current','true')
  await expect(target).toBeFocused()
  page.once('dialog',dialog=>dialog.accept())
  await target.getByRole('button',{name:'準備',exact:true}).click()
  await target.getByRole('button',{name:'再請求した日を記録'}).click()
  await page.getByRole('dialog').getByLabel('実際の再請求日').fill('2026-12-02')
  await page.getByRole('button',{name:'この1件を記録',exact:true}).click()
  await expect(target).toContainText('再請求日 2026-12-02')
  await page.getByTestId('resume-board').click()
  await expect(second).toContainText('外部回答待ち')
  await expect(first).toContainText('修正が必要')

  await claim.click()
  const selected=page.locator('tr[id^="claim-"]')
  await expect(selected).toContainText('架空の申立Ｃ')
  await selected.getByRole('button',{name:'控えを見て提出を記録'}).click()
  const modal=page.getByRole('dialog')
  await modal.getByLabel('実際に提出した日').fill('2026-12-03')
  await modal.getByLabel('控えの番号・保管場所など').fill('架空の控えＣ')
  await modal.getByRole('button',{name:'この1件の提出を記録'}).click()
  await expect(selected).toContainText('2026-12-03')
  await page.getByTestId('resume-board').click()
  await expect(claim).toContainText('外部回答待ち')
  await expect(first).toContainText('修正が必要')
  await expect(second).toContainText('外部回答待ち')
  await expect(page.locator('#review-result')).not.toContainText('解消した課題')
})

test('guided browser back restores the pending day without recording a confirmation',async({page})=>{
  fixture('billing-board')
  await login(page)
  await visit(page,'/billing/workflow?month=2026-11','請求ボード')
  await page.getByRole('button',{name:/^すべて/}).click()
  await page.getByRole('searchbox').fill('児童 03')
  const row=page.getByRole('article',{name:'架空配布児童 03の請求'})



  const day=row.locator('[data-task="guardian:2026-11-30"]')
  await day.evaluate(a=>a.scrollIntoView({block:'center'}))
  const position=(await day.boundingBox()).y
  await day.focus()
  await page.keyboard.press('Enter')
  await expect(page.locator('li[id^="guardian-confirmations-"]')).toBeFocused()
  await page.goBack()
  await expect(page.locator('#review-result')).toContainText('再判定')
  await expect(page.locator('#review-result')).not.toContainText('解消した課題')
  await expect(page.getByRole('searchbox')).toHaveValue('児童 03')
  await expect(page.getByRole('button',{name:/^すべて/})).toHaveAttribute('aria-pressed','true')
  await expect(day).toBeVisible()
  await expect.poll(async()=>Math.abs((await day.boundingBox()).y-position)).toBeLessThan(12)
})

test('guided missing day requires an explicit decision and registers only the selected day',async({page})=>{
  fixture('billing-board')
  fixture('billing-unrecorded-day')
  await login(page)
  await visit(page,'/billing/workflow?month=2026-11','請求ボード')
  const row=page.getByRole('article',{name:'架空配布児童 01の請求'})
  await row.getByRole('button',{name:'詳細',exact:true}).click()
  await expect(row).toContainText('2026-11-28 送迎予定あり・出欠の登録なし')
  await row.getByRole('button',{name:'原簿と照合し出欠を登録'}).click()
  const field=row.getByLabel('原簿で確認した出欠')
  const save=row.getByRole('button',{name:'この日の出欠を登録'})
  await expect(field).toBeFocused()
  await expect(field).toHaveValue('')
  await expect(save).toBeDisabled()
  await field.selectOption('cancel')
  await save.click()
  await expect(page.locator('#review-result')).toContainText('解消した課題')
  await expect(row).not.toContainText('送迎予定あり・出欠の登録なし')
  await expect(row.getByTestId('actual-review')).toHaveCount(0)
  await expect(row.locator('[data-column="0"]')).toBeFocused()
  await row.getByRole('button',{name:'詳細',exact:true}).click()
  const actual=row.getByTestId('actual-review')
  await expect(actual.locator('tbody tr')).toHaveCount(2)
  await expect(actual.locator('tbody tr').filter({hasText:'11-30'})).toContainText('17:05')
  await expect(actual.locator('tbody tr').filter({hasText:'11-28'})).toContainText('取消')
})

test('guided December closing opens at Tokyo midnight without posting the close',async({page})=>{
  fixture('billing-board')
  fixture('billing-december-review')
  await page.setExtraHTTPHeaders({'X-Fixture-Billing-Day':'before'})
  await page.clock.setFixedTime(new Date('2026-12-31T23:59:59+09:00'))
  await login(page)
  await visit(page,'/billing/workflow?month=2026-12','請求ボード')
  const row=page.getByRole('article',{name:'【練習】普段の月 01の請求'})
  await row.getByRole('button',{name:'詳細',exact:true}).click()
  const close=row.getByRole('button',{name:'実績を締める',exact:true})
  await expect(close).toBeDisabled()
  const writes=[]
  page.on('request',r=>{if(r.method()!=='GET')writes.push(r.method())})
  await page.setExtraHTTPHeaders({'X-Fixture-Billing-Day':'after'})
  await page.clock.setFixedTime(new Date('2027-01-01T00:00:00+09:00'))
  await page.evaluate(()=>document.dispatchEvent(new Event('visibilitychange')))
  await expect(close).toBeEnabled()
  await expect(row.getByTestId('guardian-day')).toHaveCount(4)
  await expect(page.getByRole('dialog')).not.toBeVisible()
  expect(writes).toEqual([])
})

test('agenda opens one exact field before closing day and rechecks without another write',async({page})=>{
  fixture('billing-board')
  fixture('billing-december-review')
  fixture('billing-december-gap')
  await page.setExtraHTTPHeaders({'X-Fixture-Billing-Day':'review'})
  await login(page)
  await visit(page,'/billing/workflow?month=2026-12','請求ボード')
  const writes=[]
  page.on('request',r=>{if(r.method()!=='GET')writes.push(r.method())})
  const plan=page.getByTestId('billing-agenda')
  await expect(page.getByText('今、あなたがすること',{exact:true})).toHaveCount(0)
  await expect(plan.getByRole('heading').first()).toContainText('利用実績の確認・締め')
  await expect(plan.getByTestId('start-current')).toHaveAccessibleName(/【練習】普段の月 01.*2026-12-03 退所時刻が未入力/)
  const checkoutCell=plan.getByRole('article',{name:'【練習】普段の月 01の請求'}).locator('[data-column="2"]')
  await expect(checkoutCell).toContainText('×')
  await expect(page.locator('[data-testid=supplements]')).not.toHaveAttribute('open','')
  await expect(page.getByTestId('billing-glossary')).not.toBeVisible()
  await expect(plan.getByRole('article').first().locator('[data-column="1"]')).toContainText('○')
  await expect(plan.getByRole('article').first().locator('[data-column="1"] button')).toHaveCount(0)
  await expect(plan.getByRole('article').first().locator('[data-task^="record:"]')).toHaveCount(1)
  await expect(page.getByRole('article').getByRole('checkbox')).toHaveCount(0)
  await page.setViewportSize({width:320,height:256})
  await page.getByTestId('start-current').focus()
  await page.keyboard.press('Enter')
  const form=page.getByTestId('actual-review').locator('form')
  await expect(form).toContainText('【練習】普段の月 01')
  await expect(form.getByLabel('実際の来所',{exact:true})).toBeDisabled()
  await expect(page.getByTestId('ledger-count')).toBeInViewport({ratio:1})
  await expect(page.getByTestId('ledger-count')).toContainText('残り')
  const checkout=form.getByLabel('実際の退所',{exact:true})
  await expect(checkout).toBeFocused()
  await expect.poll(()=>checkout.evaluate(input=>{
    const rect=input.getBoundingClientRect()
    return rect.top>=0 && rect.bottom<=innerHeight && document.elementFromPoint(rect.left+8,rect.top+10)===input
  })).toBe(true)
  await expect.poll(()=>page.evaluate(()=>document.documentElement.scrollWidth-innerWidth)).toBe(0)
  await expect(form.getByRole('checkbox')).toHaveCount(0)
  expect(writes).toEqual([])
  await form.getByLabel('実際の退所',{exact:true}).fill('17:00')
  await form.getByRole('button',{name:'この実績を保存'}).click()
  const result=page.locator('#review-result')
  await expect(result).toContainText('解消した課題')
  await expect(plan.getByRole('article').filter({hasText:'退所時刻が未入力'})).toHaveCount(0)
  await expect(checkoutCell.locator('[data-mark]')).toHaveAttribute('data-mark','○')
  await expect(checkoutCell.getByRole('button')).toHaveCount(0)
  await expect(result).toContainText('次の作業')
  await expect(result).toContainText('2027-01-01')
  expect(writes).toEqual(['PATCH'])
})

test('guided December 3 repair leaves correct days unchanged and still waits for January',async({page})=>{
  fixture('billing-board')
  fixture('billing-december-review')
  fixture('billing-december-gap')
  await page.setExtraHTTPHeaders({'X-Fixture-Billing-Day':'review'})
  await login(page)
  await visit(page,'/billing/workflow?month=2026-12','請求ボード')
  const row=page.getByRole('article',{name:'【練習】普段の月 01の請求'})
  await row.getByRole('button',{name:'詳細',exact:true}).click()
  await expect(row).toContainText('2026-12-03 退所時刻が未入力')
  const days=row.getByTestId('actual-review').locator('tbody tr')
  const original=await days.allTextContents()
  await row.getByRole('button',{name:'退所時刻を照合して修正'}).click()
  const field=row.getByLabel('実際の退所',{exact:true})
  await expect(field).toBeFocused()
  await expect(row.locator('form')).toContainText('2026-12-03')
  await field.fill('17:00')
  const request=page.waitForRequest(r=>r.method()==='PATCH')
  await row.getByRole('button',{name:'この実績を保存'}).click()
  expect((await request).postDataJSON()).not.toHaveProperty('school_day')
  expect((await request).postDataJSON().repair_time).toBe('check_out_time')
  await expect(page.locator('#review-result')).toContainText('解消した課題')
  await expect(row.getByTestId('actual-review')).toHaveCount(0)
  await expect(row.locator('[data-column="2"]')).toBeFocused()
  await row.getByRole('button',{name:'詳細',exact:true}).click()
  await expect(days.nth(2)).toContainText('17:00')
  for(const i of [0,1,3])expect(await days.nth(i).textContent()).toEqual(original[i])
  await expect(row.getByTestId('guardian-day')).toHaveCount(4)
  await expect(row.getByRole('button',{name:'実績を締める',exact:true})).toBeDisabled()
})

test('guided December 03 unregistered fifth day returns to one cell, guards drafts and keeps failed values',async({page})=>{
  fixture('billing-board')
  fixture('billing-december-third')
  await page.setExtraHTTPHeaders({'X-Fixture-Billing-Day':'review'})
  await login(page)
  await visit(page,'/billing/workflow?month=2026-12','請求ボード')
  await page.getByRole('searchbox').fill('普段の月 03')
  const row=page.getByRole('article',{name:'【練習】普段の月 03の請求'})
  const cell=row.locator('[data-column="0"]')
  const table=row.getByRole('table',{name:'出欠と利用実績を確認'})
  const day=table.locator('[data-day="2026-12-05"]')
  const writes=[]
  page.on('request',r=>{if(r.method()!=='GET')writes.push(r.method())})
  const exception=row.getByTestId('hold-menu')
  const detail=row.getByRole('button',{name:'詳細',exact:true})
  await expect(detail).toBeVisible()
  await expect(exception).toHaveCount(0)
  await detail.click()
  await expect(row.getByTestId('actual-review')).toBeVisible()
  await expect(exception).toHaveAttribute('aria-expanded','false')
  await exception.click()
  await expect(exception).toHaveAttribute('aria-expanded','true')
  await row.getByRole('button',{name:'今月は請求しない（月遅れにする）',exact:true}).click()
  const hold=page.getByRole('dialog')
  await expect(hold).toContainText('普段の月 03')
  await expect(hold).toContainText('保留を解除')
  await expect(hold.getByRole('textbox')).toHaveAttribute('required','')
  await page.keyboard.press('Escape')
  await expect(hold).toBeHidden()
  await expect(exception).toHaveAttribute('aria-expanded','false')
  await expect(exception).toBeFocused()
  const dialogs=[]
  page.on('dialog',async d=>{dialogs.push(d.message());if(dialogs.length===1)await d.dismiss();else await d.accept()})
  await expect(row.getByRole('button',{name:'詳細を閉じる',exact:true})).toBeVisible()
  await expect(row.getByText('一覧へ戻る',{exact:true})).toHaveCount(0)
  await expect(table.locator('tbody tr')).toHaveCount(5)
  await expect(day).toContainText('未登録')
  await expect(day.getByText('出欠登録後',{exact:true})).toHaveCount(2)
  await expect(row.getByTestId('other-work')).toHaveCount(0)
  await expect(row.getByTestId('child-current')).toHaveCount(0)
  await expect(row.getByText('今月は請求しない（月遅れにする）')).not.toBeVisible()
  await day.getByRole('button',{name:/出欠を登録/}).press('Enter')
  const status=row.getByLabel('原簿で確認した出欠')
  await expect(status).toBeFocused()
  const cancel=row.getByRole('button',{name:'保存せずに閉じる'})
  await cancel.click()
  await expect(row.getByTestId('actual-review')).toHaveCount(0)
  await expect(cell).toBeFocused()
  expect(dialogs).toEqual([])
  await cell.getByRole('button',{name:/12-05/}).click()
  await status.selectOption('cancel')
  const back=page.getByRole('navigation',{name:'パンくず'}).getByRole('button',{name:/2026-12.*利用実績/})
  await back.click()
  await expect(status).toHaveValue('cancel')
  await back.click()
  await expect(cell).toBeFocused()
  await expect(page.getByRole('searchbox')).toHaveValue('普段の月 03')
  expect(dialogs).toHaveLength(2)
  expect(writes).toEqual([])
  await cell.getByRole('button',{name:/12-05/}).click()
  await expect(status).toHaveValue('')
  await status.selectOption('attended')
  const arrival=row.getByLabel('実際の来所',{exact:true})
  const leave=row.getByLabel('実際の退所',{exact:true})
  await arrival.fill('15:00')
  await leave.fill('14:30')
  const save=row.getByRole('button',{name:'この日の出欠を登録'})
  await save.click()
  await expect(row.locator('#edit-error')).toContainText('保存できません')
  await expect(row.locator('#edit-error')).toContainText('退所時刻が来所時刻より後になっていません')
  await expect(row.locator('#edit-error')).not.toContainText('The check out time')
  await expect(arrival).toHaveValue('15:00')
  await expect(leave).toHaveValue('14:30')
  await leave.fill('17:05')
  await save.click()
  await expect(cell).toBeFocused()
  await expect(cell.locator('.value')).toHaveText('5日')
  await expect(row.locator('.billing-editor')).toHaveCount(0)
  await expect(row.locator('[data-column="4"]')).toContainText(/未確認[1-9]\d*日/)
  await expect(row.locator('[data-column="5"]')).toContainText('開始日待ち')
  await expect(page.getByRole('searchbox')).toHaveValue('普段の月 03')
  expect(writes).toEqual(['POST','POST'])
  await row.getByRole('button',{name:'詳細',exact:true}).click()
  await expect(day).toContainText('17:05')
  await expect(table.locator('tbody tr')).toHaveCount(5)
})

test('visual billing practice is accessible before help, isolates progress and restores the selected sheet',async({page})=>{
  fixture('billing-board')
  await login(page)
  await visit(page,'/billing/workflow?month=2026-11','請求ボード')
  const writes=[]
  page.on('request',req=>{
    if(!['GET','HEAD'].includes(req.method()))writes.push([req.method(),new URL(req.url()).pathname])
  })
  const stage=page.locator('[data-stage="calculation"]')
  await stage.press('Enter')
  const entry=page.locator('header').getByTestId('billing-experience-link')
  await expect(page.getByTestId('supplements')).not.toHaveAttribute('open','')
  await expect(entry).toHaveAccessibleName('練習モード')
  await expect(entry).toBeInViewport()
  await entry.press('Enter')
  await expect(page.getByTestId('practice-mode')).toHaveText('練習中')
  await expect(page.getByTestId('task-context')).toHaveCount(0)
  await expect(page.getByTestId('practice-back')).toHaveAccessibleName('練習を終了して請求ボードに戻る')
  const list=page.getByTestId('course-list')
  const lessons=list.locator('[data-course]')
  await expect(lessons).toHaveCount(15)
  for(const steps of await lessons.allTextContents())expect(steps).not.toMatch(/次に必要なこと|次に行うこと|行の右側/)
  await expect(list.getByRole('checkbox')).toHaveCount(0)
  expect(writes).toEqual([])
  const basics=list.locator('[data-course=basics]')
  await basics.locator('button').press('Enter')
  const lab=page.getByTestId('practice-board')
  await expect(lab.getByRole('heading',{name:'請求ボードの基本操作'})).toBeFocused()
  await expect(lab.getByRole('heading',{name:/利用実績の確認・締め/})).toBeVisible()
  for (const id of ['close','calculate']){
    await inspectPractice(page,id)
    await lab.locator('[data-task=exercise-'+id+']').press('Enter')
    await lab.locator('form [type=submit]').press('Enter')
    await lab.getByTestId('practice-continue').press('Enter')
  }
  await expect(lab.getByRole('heading',{name:/練習完了/})).toBeVisible()
  await lab.getByText('練習一覧に戻る').press('Enter')
  await page.reload()
  await expect(basics).toContainText('✓ 完了')
  await expect(list.locator('[data-course=attendance]')).toContainText('おすすめ')
  await page.getByTestId('practice-back').press('Enter')
  await expect(page).toHaveURL(/billing\/workflow\?month=2026-11/)
  await expect(stage).toHaveAttribute('aria-pressed','true')
  expect(writes).toEqual(Array.from({length:5},()=>['POST','/billing/practice/lab']))
})

test('visual billing exceptions and review screens keep one explicit board return for the month',async({page})=>{
  fixture('billing-board')
  await login(page)
  for(const [path,title] of [['returns','返戻管理'],['error-claims','過誤申立'],['professional-support','専門的支援実施加算'],['reductions','減算の確認'],['workflow/preflight','請求前の総合チェック']]){
    await visit(page,'/billing/'+path+'?month=2026-11',title)
    const back=page.getByRole('link',{name:'請求ボードへ戻る',exact:true})
    await expect(back).toHaveCount(1)
    await expect(back).toHaveAttribute('href',/month=2026-11/)
  }
})

const practiceCases = {
  basics:'close calculate', attendance:'attendance arrival departure close', certificate_renewal:'renew calculate',
  quantity:'limit calculate', cap_other:'send_list allocation', cap_self:'receive cap_result',
  submission:'review prepare sent', guardian:'invoice deliver paid', grant:'grant', proxy:'proxy',
  late:'release close calculate review prepare sent', rejected:'reject repair resend receipt', claim:'claim claim_result',
  guardian_correction:'correct notify refund balance',
  ordinary:'close calculate review prepare sent receipt invoice deliver paid grant proxy',
}
const practiceValues = {
  close:[], calculate:[], attendance:['出席','14:30','17:00'], arrival:['14:15'], departure:['17:15'],
  renew:['2026-07-01','2027-06-30'], limit:['8'],
  send_list:['2026-08-02'], allocation:['600','3：調整あり','2026-08-05'], receive:['30000','0','2026-08-02'],
  cap_result:['2026-08-04'], review:[], prepare:[], sent:['2026-08-06','L-01.zip'],
  receipt:['2026-08-08','受付完了・エラーなし'], invoice:[], deliver:['2026-08-10','手渡し'], paid:['1000','2026-08-20'],
  grant:['2026-09-15','9000'], proxy:['2026-09-16','手渡し'], release:[],
  reject:['2026-08-06','受付エラーあり'], repair:['0000000123'], resend:['2026-08-07'],
  claim:['2026-09-20','K-57'], claim_result:[],
  correct:['利用実績の訂正','yes'], notify:['2026-09-02','yes'], refund:['2026-09-05','300','yes'], balance:['yes'],
}
async function enterLab(page) {
  fixture('billing-board')
  await login(page)
  await visit(page,'/billing/workflow?month=2026-11','請求ボード')
  await page.locator('[data-stage="calculation"]').press('Enter')
  await page.getByTestId('billing-experience-link').press('Enter')
  await expect(page.locator('[data-course]')).toHaveCount(15)
  await expect(page.locator('[data-course=basics] button')).toHaveText('練習を始める')
  await expect(page.locator('[data-course=proxy] button')).toHaveText('練習を始める')
}
async function inspectPractice(page,id){
 const lab=page.getByTestId('practice-board')
 const cell=lab.locator('[data-task=inspect-'+id+']')
 await expect(cell).toHaveAttribute('aria-expanded','false')
 await expect(cell).toContainText('照合へ')
 await expect(lab.getByTestId('practice-paper')).toHaveCount(0)
 await cell.press('Enter')
 await expect(cell).toHaveAttribute('aria-expanded','true')
 await expect(lab.getByTestId('practice-paper')).toBeVisible()
 await expect(lab.locator('[data-match]')).toHaveCount(0)
 await expect(lab.getByText('確認箇所を見る')).toHaveAttribute('aria-expanded','false')
}

test('practice lab completes every exercise via the shared grid and checks results without business writes',async({page})=>{
  test.setTimeout(180000)
  await enterLab(page)
  const initial=snapshot(), writes=new Set()
  page.on('request',r=>{if(!['GET','HEAD'].includes(r.method()))writes.add(new URL(r.url()).pathname)})
  const lab=page.getByTestId('practice-board'), form=lab.locator('form')
  for(const [course,sequence] of Object.entries(practiceCases)){
    const item=page.locator('[data-course="'+course+'"]')
    await item.locator('button').press('Enter')
    if(course==='late'){
      await expect(lab).toContainText('この月に対象の記録はありません')
      await expect(lab.locator('[data-task]')).toHaveCount(0)
      await lab.locator('#practice-month').selectOption('2026-06')
    }
    await expect(lab.getByTestId('resolution').locator('li')).toHaveCount(sequence.split(' ').length)
    await expect(lab.getByTestId('resolution').getByRole('button')).toHaveCount(0)
    for(const id of sequence.split(' ')){
      await inspectPractice(page,id)
      const task=lab.locator('[data-task="exercise-'+id+'"]')
      await expect(task).toBeVisible()
      await expect(lab.locator('[data-task=other]')).toHaveText('練習対象外')
      await expect(lab.locator('[data-stage]')).toHaveCount(9)
      await expect(lab.getByTestId('practice-rule')).toBeVisible()
      await expect(lab.getByTestId('practice-task')).toContainText('青木 そら')
      await expect(lab.locator('.hint')).toHaveCount(0)
      expect(await task.evaluate(button=>button.getBoundingClientRect().top>=document.querySelector('[data-testid=practice-register]').getBoundingClientRect().bottom)).toBe(true)
      const opening=await task.innerText()
      {
        await expect(lab.locator('[data-match]')).toHaveCount(0)
        await lab.getByText('確認箇所を見る').press('Enter')
      }
      await expect(lab.getByTestId('practice-paper').locator('[data-match]').first()).toBeVisible()
      await expect(lab.getByTestId('practice-register').locator('[data-match]')).toHaveCount(1)
      await task.press('Enter')
      await expect(form).toBeVisible()
      await expect(lab.getByTestId('practice-paper').locator('table')).toBeVisible()
      expect(opening.trim()).not.toBe((await form.locator('[type=submit]').innerText()).trim())
      const fields=form.locator('input,select,textarea')
      const values=course==='late'&&id==='sent'?['2026-07-06','L-01.zip']:practiceValues[id]
      await expect(fields).toHaveCount(values.length)
      for(const [i,value] of values.entries()){
        const field=fields.nth(i)
        if(await field.evaluate(e=>e.tagName==='SELECT'))await field.selectOption(value)
        else if(value==='yes')await field.check()
        else {await field.fill(value);await field.press('Tab')}
      }
      const received=page.waitForResponse(r=>r.url().endsWith('/billing/practice/lab')&&r.request().method()==='POST')
      await form.locator('[type=submit]').click()
      const committed=(await (await received).json()).lesson
      expect(committed.review).toBe(true)
      expect(committed.id).toBe(id)
      const result=lab.getByTestId('practice-saved').getByRole('status')
      await expect(result.locator('h4')).toHaveText(id==='calculate'?/^自動処理完了（模擬）\s+計算済み [0-9,]+円$/:id==='close'?'実績締め完了':committed.current)
      await expect(lab.locator('.help')).toHaveCount(0)
      await expect(lab.locator('[data-match]')).toHaveCount(0)
      await expect(lab.getByText('確認箇所を見る')).toHaveCount(id==='calculate'?1:0)
      await expect(result).not.toContainText('照合できました')
      await expect(form).toHaveCount(0)
      await expect(lab.getByTestId('practice-sheet').locator('[data-tone=ok]').first()).toBeVisible()
      await expect(lab.getByLabel('今回の保存結果')).toHaveCount(0)
      if(id==='calculate'){
        await expect(lab.getByTestId('practice-paper')).toContainText('10,000円')
        await expect(lab.getByTestId('practice-paper')).toContainText('9,000円')
        await expect(lab.getByTestId('practice-paper')).toContainText('1,000円')
      }
      if(id==='attendance'){
        await expect(lab.getByTestId('practice-register')).toContainText('14:30')
        const sheet=lab.getByTestId('practice-sheet')
        for(const text of ['3日分登録済み','7/6 未登録','7/7 未登録','未締め','開始前に照合済み','開始前に確認済み'])await expect(sheet).toContainText(text)
        await expect(sheet).not.toContainText('14:30')
      }
      if(id==='proxy'){
        const delivered=lab.getByTestId('practice-sheet').getByRole('article').filter({has:page.locator('[data-column="2"] [data-tone=ok]')})
        await expect(delivered).toHaveCount(1)
        await expect(delivered.locator('[data-column="1"]')).toContainText('交付済')
        await expect(delivered.locator('[data-column="2"] button')).toHaveText('配布済・閉じる')
        await expect(lab.getByTestId('practice-saved').getByRole('status').locator('h4')).toHaveText('代理受領通知配布済み')
      }
      await lab.getByTestId('practice-continue').click()
      await expect(result).toHaveCount(0)
    }
    await expect(lab.getByRole('heading',{name:/練習完了/})).toBeVisible()
    await lab.getByText('練習一覧に戻る').click()
    await expect(item).toContainText('✓ 完了')
  }
  expect([...writes]).toEqual(['/billing/practice/lab'])
  expect(snapshot()).toEqual(initial)
  await page.getByTestId('practice-back').press('Enter')
  await expect(page.locator('[data-stage="calculation"]')).toHaveAttribute('aria-pressed','true')
  await expect(page).toHaveURL(/month=2026-11/)
})


test('practice lab protects drafts, rejects stale tabs and stops on expired login',async({page,context})=>{
  await enterLab(page)
  const item=page.locator('[data-course=proxy] button')
  const lab=page.getByTestId('practice-board')
  const second=await context.newPage()
  const external=[]
  second.on('request',r=>{if(new URL(r.url()).origin!=='http://127.0.0.1:8765')external.push(r.url())})
  await second.goto(page.url())
  await expect(second.locator('[data-course=proxy] button')).toBeEnabled()
  expect(external).toEqual([])
  await item.click()
  await expect(lab).toBeVisible()
  await second.locator('[data-course=proxy] button').click()
  await expect(second.getByRole('alert')).toContainText('別の画面')
  await expect(second.getByTestId('practice-board')).toHaveCount(0)
  await second.close()
  const toggle=lab.getByRole('button',{name:'全9工程を見る'})
  if(await toggle.isVisible()){
    await toggle.press('Enter')
    await expect(lab.locator('[data-stage=proxy]')).toBeVisible()
    await lab.getByRole('button',{name:'全工程を閉じる'}).press('Enter')
    await expect(lab.locator('[data-stage=proxy]')).not.toBeVisible()
  }
  await lab.locator('[data-task=other]').click()
  await expect(lab.getByRole('alert')).toContainText('変更はありません')
  await inspectPractice(page,'proxy')
  await lab.getByText('ヒントを見る').click()
  await expect(lab).toContainText('「配布記録」と資料')
  await lab.getByText('判断方法を見る').click()
  await expect(lab).toContainText('入金日と配布日を区別')
  await lab.getByText('操作方法を見る').click()
  await expect(lab.locator('.hint')).toContainText('代理受領通知の配布を記録する')
  await expect(lab.getByTestId('practice-paper')).toContainText('2026-09-16')
  await lab.locator('[data-task=exercise-proxy]').press('Enter')
  await expect(lab.locator('[type=number]')).toHaveCount(0)
  const date=lab.locator('[type=date]')
  await expect(date).toBeFocused()
  await date.fill('2026-09-15')
  await lab.locator('form input[type=text]').fill('手渡し')
  await lab.locator('[type=submit]').click()
  await expect(lab.getByRole('alert')).toContainText('実際に行った日')
  await expect(lab.getByTestId('practice-saved')).toHaveCount(0)
  page.once('dialog',d=>d.dismiss())
  await page.getByTestId('practice-back').click()
  await expect(date).toHaveValue('2026-09-15')
  await expect(lab.locator('form input[type=text]')).toHaveValue('手渡し')
  await date.fill('2026-09-16')
  await lab.locator('[type=submit]').click()
  await expect(lab.getByTestId('practice-saved').getByRole('status').locator('h4')).toHaveText('代理受領通知配布済み')
  await lab.getByText('練習一覧に戻る').click()
  await page.reload()
  await expect(item).toHaveText('続きから再開')
  await item.click()
  await expect(lab.getByTestId('practice-saved').getByRole('status').locator('h4')).toHaveText('代理受領通知配布済み')
  const restart=lab.getByText('この練習を最初からやり直す')
  page.once('dialog',d=>d.dismiss())
  await restart.click()
  await expect(lab.getByTestId('practice-saved').getByRole('status').locator('h4')).toHaveText('代理受領通知配布済み')
  page.once('dialog',d=>d.accept())
  await restart.click()
  await inspectPractice(page,'proxy')
  await expect(lab.locator('[data-task=exercise-proxy]')).toBeVisible()
  await lab.getByText('練習一覧に戻る').click()
  await context.clearCookies()
  await item.click()
  await expect(page.getByRole('alert')).toContainText('操作を中止')
  await expect(lab).toHaveCount(0)
  await expect(page.getByTestId('practice-mode')).toBeVisible()
})

test('practice lab keeps the focused control in view at high zoom and restores the originating cell',async({page})=>{
  await enterLab(page)
  await page.setViewportSize({width:320,height:256})
  await page.locator('[data-course=attendance] button').press('Enter')
  const task=page.locator('[data-task=exercise-attendance]')
  await inspectPractice(page,'attendance')
  await task.press('Enter')
  const first=page.getByRole('combobox',{name:'原簿で確認した出欠'})
  await expect(first).toBeFocused()
  await expect(first).toBeInViewport({ratio:1})
  const paper=page.getByRole('button',{name:'資料を見直す'})
  await paper.press('Enter')
  await expect(page.getByRole('dialog',{name:'照合資料'})).toContainText('14:30')
  await page.keyboard.press('Escape')
  await expect(paper).toBeFocused()
  await expect(first).toHaveValue('')
  await page.getByRole('button',{name:'戻る',exact:true}).press('Enter')
  await expect(task).toBeFocused()
  await expect(task).toBeInViewport()
  expect(await page.evaluate(()=>document.documentElement.scrollWidth)).toBeLessThanOrEqual(320)
})

test('practice hint retains keyboard focus and clears the text after tablet rotation',async({page})=>{
  await enterLab(page)
  await page.setViewportSize({width:820,height:1180})
  await page.locator('[data-course=basics] button').press('Enter')
  const lab=page.getByTestId('practice-board')
  await inspectPractice(page,'close')
  await lab.getByText('確認箇所を見る').press('Enter')
  await lab.getByRole('button',{name:'2026-07-04'}).press('Enter')
  await expect(lab.getByText('確認箇所は見ない')).toBeVisible()
  await lab.locator('[data-task=exercise-close]').focus()
  await page.keyboard.press('Tab')
  const hint=lab.locator('.help button')
  await expect(hint).toBeFocused()
  await page.keyboard.press('Enter')
  await expect(lab.locator('.hint')).toContainText('2026-07-04')
  for(const size of [{width:1180,height:820},{width:320,height:256}]){
    await page.setViewportSize(size)
    await expect(hint).toBeFocused()
    await expect(hint).toBeInViewport({ratio:1})
    await expect.poll(()=>hint.evaluate(el=>{
      const box=el.getBoundingClientRect(), note=el.nextElementSibling.getBoundingClientRect()
      const css=getComputedStyle(el)
      const focus=parseFloat(css.outlineWidth)+parseFloat(css.outlineOffset)
      return focus>0&&Math.max(note.left-box.right,note.top-box.bottom)>focus
        && el.contains(document.elementFromPoint(box.left+box.width/2,box.top+box.height/2))
    })).toBe(true)
  }
  await page.keyboard.press('Enter')
  await expect(hint).toHaveText('ヒントを見る')
  await expect(lab.locator('.hint')).toHaveCount(0)
  await expect(lab.getByTestId('practice-saved')).toHaveCount(0)
})

test('practice lab changes the evidence and learner target for a second case without real billing inputs',async({page})=>{
  await enterLab(page)
  for(const group of ['基本操作','通常の月次請求','上限管理・他事業所連携','現場で起こる請求ミス','返戻・過誤・再請求','総合実習'])await expect(page.getByRole('heading',{name:group,exact:true})).toBeVisible()
  await page.locator('[data-course=basics] button').click()
  const lab=page.getByTestId('practice-board')
  for(const [name,amount] of [['青木 そら','10,000円'],['白井 ひなた','12,000円']]){
    for(const id of ['close','calculate']){
      const inspect=lab.getByRole('article',{name}).locator('[data-task=inspect-'+id+']')
      await inspectPractice(page,id)
      await expect(inspect).toHaveAttribute('aria-expanded','true')
      await inspect.press('Enter')
      await expect(inspect).toHaveAttribute('aria-expanded','false')
      await expect(inspect).toBeFocused()
      await expect(lab.getByTestId('practice-paper')).toHaveCount(0)
      await inspect.press('Enter')
      await expect(lab.getByTestId('practice-task')).toBeFocused()
      await expect(lab.getByTestId('practice-task')).toContainText(name)
      const action=lab.locator('[data-task=exercise-'+id+']')
      await expect(action).toHaveAccessibleName(new RegExp(name))
      await action.press('Enter')
      await expect(lab.getByTestId('practice-paper')).toContainText(name)
      const form=lab.locator('form')
      await expect(form.locator('input,select,textarea')).toHaveCount(0)
      await form.locator('[type=submit]').press('Enter')
      await expect(lab.getByTestId('practice-saved')).toBeVisible()
      await expect(lab.getByRole('article',{name})).toContainText(id==='close'?'実績締め済み':amount)
      if(id==='calculate')await expect(lab.getByTestId('practice-paper')).toContainText(amount)
      await lab.getByTestId('practice-continue').press('Enter')
    }
    await expect(lab.getByRole('heading',{name:/練習完了/})).toBeVisible()
    if(name==='青木 そら')await lab.getByText('別の事例で練習').click()
  }
})

test('practice lab pairs the same day and amount without treating guidance as a write',async({page})=>{
  await enterLab(page)
  await page.locator('[data-course=basics] button').press('Enter')
  const lab=page.getByTestId('practice-board')
  const task=lab.locator('[data-task=exercise-close]')
  await inspectPractice(page,'close')
  await expect(task).toHaveText('実績締めの確認へ')
  await expect(lab.getByTestId('course-goal')).toHaveText('月が替わり、2日分の実績が未締めです。')
  await expect(lab.locator('.journey')).toContainText('総費用と給付・負担の内訳が締めた実績に合う')
  await expect(lab.getByTestId('count')).toHaveText('進捗　0 / 2 完了')
  await expect(lab.getByTestId('resolution').locator('li').filter({hasText:/未完了|いまここ/})).toHaveCount(2)
  await expect(lab.locator('[data-task=inspect-close]')).toContainText('未締め・閉じる')
  await expect(lab.getByTestId('practice-rule')).toContainText('違えば締めず')
  await expect(lab.getByTestId('practice-rule')).toContainText('片方だけ')
  for(const key of ['practice-paper','practice-register']){
    await expect(lab.getByTestId(key)).not.toContainText('架空資料')
    await expect(lab.getByTestId(key)).not.toContainText('練習中')
  }
  const writes=[]
  page.on('request',r=>{if(r.method()==='POST')writes.push(r.url())})
  async function pair(name){
    for(const id of ['practice-paper','practice-register']){
      await expect(lab.getByTestId(id).locator('[data-match]')).toContainText(name)
    }
  }
  await lab.getByText('確認箇所を見る').press('Enter')
  await pair('2026-07-03')
  await lab.getByRole('button',{name:'2026-07-04'}).press('Enter')
  await pair('2026-07-04')
  await lab.getByText('ヒントを見る').press('Enter')
  await expect(lab.locator('.hint')).toContainText('2026-07-04')
  await expect(lab.locator('.hint')).not.toContainText('探')
  const gap=await lab.locator('.help').evaluate(el=>{
    const b=el.querySelector('button').getBoundingClientRect(), p=el.querySelector('p').getBoundingClientRect()
    return Math.max(p.left-b.right,p.top-b.bottom)
  })
  expect(gap).toBeGreaterThanOrEqual(8)
  await lab.getByText('確認箇所は見ない').click()
  await expect(lab.locator('[data-match]')).toHaveCount(0)
  await task.press('Enter')
  await expect(lab.locator('.guide')).toHaveCount(0)
  await expect(lab.locator('[type=submit]')).toHaveText('実績を締める')
  expect(writes).toEqual([])
  await lab.locator('[type=submit]').press('Enter')
  await expect(lab.getByTestId('count')).toHaveText('進捗　1 / 2 完了')
  await expect(lab.getByTestId('resolution').locator('li').filter({hasText:/未完了|いまここ/})).toHaveCount(1)
  await expect(lab.getByTestId('practice-saved')).toContainText('実績が計算の基準')
  await lab.getByTestId('practice-continue').press('Enter')
  await inspectPractice(page,'calculate')
  await lab.locator('[data-task=exercise-calculate]').press('Enter')
  await lab.locator('[type=submit]').press('Enter')
  await expect(lab.getByTestId('resolution')).toContainText('明細の照合待ち')
  await expect(lab.getByTestId('practice-saved')).toContainText('職員の照合・確定・提出はまだ')
  await lab.getByText('確認箇所を見る').press('Enter')
  for(const name of ['利用日数','単位数','加算・減算','単位単価','総費用額','保護者負担','国保連請求']){
    await lab.getByRole('button',{name,exact:true}).press('Enter')
    await pair(name)
  }
  expect(writes).toHaveLength(3)
})

test('manual explains each operation inline and searches all permitted steps', async ({page}) => {
  await login(page)
  await visit(page, '/manual?month=2026-11', '操作マニュアル')
  const manual = page.locator('.manual')
  const body = manual.locator('section.active')
  const pick = async (key, title) => {
    const mobile = manual.getByRole('combobox', {name:'操作を選ぶ'})
    if (await mobile.isVisible()) await mobile.selectOption(key)
    else await manual.locator('.topics').getByRole('button', {name:title}).press('Enter')
    await expect(body.getByRole('heading', {level:2})).toContainText(title)
  }
  await expect(body).toContainText('朝の確認から記録まで')
  await pick('attendance', '出欠・来所・退所を記録する')
  await expect(body).toContainText('この日の利用予定を保存')
  await expect(body).toContainText('15:30')
  await expect(body).toContainText('保存完了')
  const search = manual.getByRole('searchbox')
  await search.fill('受付結果 1/2')
  await expect(body).toContainText('結果を照合')
  await expect(body).toContainText('2/2名 受付済')
  await expect(body.getByRole('link')).toHaveAttribute('href', /month=2026-11.*resume_stage=acceptance/)
  await manual.getByRole('button', {name:'解除',exact:true}).click()
  await expect(search).toBeFocused()
  await expect(body).toContainText('受付結果の確認')
  await pick('guardian_payment', '保護者の入金')
  await expect(body).toContainText('入力は1000')
  await search.fill('対象のない用語')
  await expect(manual).toContainText('該当する手順がありません')
  await expect(body).toHaveCount(0)
  for (const group of ['日々の業務','児童・支援計画','月ごとの請求','練習・保留・訂正','運営・設定']) {
    await manual.getByRole('button', {name:group, exact:true}).click()
    const keys = await manual.locator('.picker option').evaluateAll(nodes => nodes.map(n => n.value))
    if (group === '月ごとの請求') expect(keys).toHaveLength(9)
    for (const [index,key] of keys.entries()) {
      if (await manual.locator('.picker').isVisible()) await manual.locator('.picker').selectOption(key)
      else await manual.locator('.topics button').nth(index).click()
      await expect(manual.locator('.picker')).toHaveValue(key)
      expect(await body.locator('ol > li').count()).toBeGreaterThanOrEqual(3)
      await expect(body.getByRole('heading', {name:'完了の確認'})).toBeVisible()
      await expect(body.getByRole('link')).toHaveAttribute('href', /.+/)
      expect(await manual.evaluate(el => el.scrollWidth - el.clientWidth), key).toBeLessThanOrEqual(1)
    }
  }
})

test('manual keeps privileged topics out of staff search and stage shortcuts', async ({page}) => {
  await login(page, 'staff')
  await visit(page, '/manual?stage=acceptance&from=practice', '操作マニュアル')
  const manual = page.locator('.manual')
  await expect(manual.locator('section')).toContainText('朝の確認から記録まで')
  await expect(manual).not.toContainText('月ごとの請求')
  for (const term of ['請求ボード', '受付結果', '職員追加', '受給者証を登録']) {
    await manual.getByRole('searchbox').fill(term)
    await expect(manual).toContainText('該当する手順がありません')
    await expect(manual.getByRole('link')).toHaveCount(0)
  }
})

test('manual opens the selected stage and the month exercise retains pending receipts separately',async({page})=>{
  test.setTimeout(120000)
  await enterLab(page)
  await page.goto('/manual?month=2026-11&stage=acceptance')
  await expect(page.locator('nav[aria-label="業務メニュー"] details[aria-label="設定"]').first().locator('a').last()).toHaveText('マニュアル')
  await expect(page.locator('.manual section.active')).toContainText('受付結果の確認')
  await page.locator('.manual .active a').click()
  await expect(page.locator('[data-stage=acceptance]')).toHaveAttribute('aria-pressed','true')
  await page.getByTestId('billing-experience-link').click()
  const before=snapshot(), writes=new Set()
  page.on('request',r=>{if(!['GET','HEAD'].includes(r.method()))writes.add(new URL(r.url()).pathname)})
  const entry=page.getByTestId('month-entry').locator('button')
  const board=page.getByTestId('practice-month-board'), form=board.locator('form')
  await entry.click()
  await expect(board.locator('[data-stage]')).toHaveCount(9)
  await expect(board.locator('[data-stage=cap]')).toContainText('0/2')
  const save=async(key,date,amount)=>{
    await board.locator('[data-stage='+key+']').click()
    await board.locator('.bottom .primary').first().click()
    if(key==='cap')await form.locator('select').selectOption('wait')
    if(key==='submission'&&!date){
      await form.locator('textarea').fill('上限管理の確認待ち')
      await form.getByRole('checkbox').check()
    }
    if(date)await form.locator('[type=date]').fill(date)
    if(key==='acceptance')await form.locator('select').selectOption('accepted')
    if(amount)await form.getByRole('spinbutton').fill(amount)
    await form.locator('[type=submit]').click()
    await expect(form).toHaveCount(0)
  }
  await save('actual')
  await save('calculation')
  await save('cap')
  await save('submission')
  await expect(board.locator('[data-stage=submission]')).toContainText('0/2')
  await save('submission','2026-12-07')
  await save('acceptance','2026-12-08')
  await page.reload()
  await entry.click()
  await expect(board.locator('[data-stage=acceptance]')).toContainText('1/2')
  await expect(board.locator('.bottom')).toContainText('架空児童Ｂ')
  await save('acceptance','2026-12-08')
  await save('guardian_invoice')
  await save('guardian_invoice','2026-12-11')
  await save('guardian_payment','2026-12-18','1464')
  await save('guardian_payment','2026-12-18','604')
  await save('grant','2027-01-15')
  await save('grant','2027-01-15')
  await save('proxy','2027-01-18')
  await expect(board.locator('.summary')).toContainText('交付済 2名・保留 2名')
  expect([...writes]).toEqual(['/billing/practice/lab'])
  expect(snapshot()).toEqual(before)
})

async function runOffice(page,mixed,snap=async()=>{}){
 const team=mixed?'mixed_team':'month_team'
 const lab=page.getByTestId('office')
 const entry=page.locator('[data-team='+team+'] button')
 await entry.press('Enter')
 await lab.waitFor()
 const row=id=>lab.locator('#team-'+id)
 const ensure=async id=>{
   if(await row(id).getAttribute('aria-expanded')!=='true')await row(id).press('Enter')
 }
 const action=async(id,key,value,wrong=false)=>{
   await ensure(id)
   await lab.locator('[data-operation='+key+']').press('Enter')
   const form=lab.locator('form')
   if(value)await form.locator('input').fill(value)
   const pending=page.waitForResponse(r=>r.url().endsWith('/billing/practice/lab')&&r.request().method()==='POST')
   await form.locator('[type=submit]').press('Enter')
   if((await pending).status()!==(wrong?422:200))throw Error(id+' '+key)
   if(wrong){
     await lab.getByRole('alert').waitFor()
     if(value && await form.locator('input').inputValue()!==value)throw Error('lost draft')
     if(value)page.once('dialog',d=>d.accept())
     await form.getByRole('button',{name:'戻る',exact:true}).click()
   }
   await form.waitFor({state:'detached'})
 }
 const advance=async()=>{
   const button=lab.getByRole('button',{name:/の資料を受け取る/})
   await button.press('Enter')
   await button.waitFor({state:'detached'})
 }
 if(await lab.locator('article').count()!==(mixed?8:2))throw Error('office count')
 await snap(team+'-open')
 if(mixed){
   await action('p4','calc',null,true)
   await action('p4','hold')
   await action('p3','track')
   const advice=(await lab.innerText()).match(/ほかの児童を(?:先に)?進められます/g)??[]
   if(advice.length!==1)throw Error('expected one handoff while awaiting the result')
   await snap('waiting')
   await action('p2','renew','2026-07-01')
   await action('p2','calc')
   await action('p1','time','17:00')
   await action('p1','close')
   await action('p1','calc')
 }else{
   for(const id of ['p2','p1']){
    await action(id,'close')
    await action(id,'calc')
   }
   await ensure('p2')
   await snap('mismatch')
   await action('p2','days','2026-07-03',true)
   await action('p2','days','2026-07-04')
   await action('p2','recalc')
 }
 const ids=mixed?['p1','p8','p7','p2','p5','p6']:['p1','p2']
 const prepare=async id=>{
   await action(id,'inspect','2')
   await action(id,'finalize')
   await expect(row(id)).toContainText('ZIP作成済み')
 }
 for(const id of ids)await prepare(id)
 await lab.getByText('練習一覧に戻る').click()
 await page.reload()
 await entry.press('Enter')
 await advance()
 if(mixed){
   await action('p3','cap','600')
   await prepare('p3')
   ids.push('p3')
 }
 for(const id of ids)await action(id,'send','J-'+id+'.zip')
 await advance()
 for(const id of ids)await action(id,'accept','2026-08-08')
 if(mixed){
   await advance()
   await ensure('p5')
   await snap('returned')
   await action('p5','back','R-05')
   await action('p5','fix','0000000156')
   await action('p5','recalc')
   await action('p5','recheck','2')
   await action('p5','refinal')
   await expect(row('p5')).toContainText('ZIP作成済み')
   await advance()
   await action('p5','resend','R-p5.zip')
   await action('p5','again','2026-09-15')
   if(!(await row('p4').innerText()).includes('保留'))throw Error('hold lost')
 }else{
   for(const id of ids)await action(id,'invoice')
   await advance()
   for(const id of ids)await action(id,'deliver','2026-08-10')
   await action('p2','paid','1200')
   await advance()
   await action('p1','grant','9000')
   await action('p2','grant','10800')
   await advance()
   for(const id of ids)await action(id,'notify','2026-09-16')
   if(await lab.getByText('担当演習完了').count())throw Error('unpaid')
   await snap('parallel')
   await action('p1','paid','1000')
 }
 await lab.getByText('担当演習完了').waitFor()
 await snap(team+'-finished')
 await lab.getByText('練習一覧に戻る').click()
 await entry.waitFor()
 if((await entry.innerText()).trim()!=='復習する')throw Error('completion not retained')
}
for(const mixed of [false,true])test(mixed?'mixed office holds, waits, resubmits and preserves normal records':'team month includes a discrepancy and independent deposits',async({page})=>{
  test.setTimeout(120000)
  await enterLab(page)
  await page.emulateMedia({reducedMotion:'reduce'})
  const before=snapshot()
  const writes=new Set()
  page.on('request',r=>{if(!['GET','HEAD'].includes(r.method()))writes.add(new URL(r.url()).pathname)})
  await runOffice(page,mixed,async()=>{
    expect(await page.evaluate(()=>document.documentElement.scrollWidth-innerWidth)).toBeLessThanOrEqual(0)
    expect(await page.getByTestId('office').evaluate(el=>el.getAnimations({subtree:true}).filter(a=>a.animationName==='billing-appear').length)).toBe(0)
  })
  expect(snapshot()).toEqual(before)
  expect([...writes]).toEqual(['/billing/practice/lab'])
  await expect(page.locator('[data-course=ordinary]')).toContainText('未練習')
})

test('practice lab returns to the same cell, keeps a declined draft and honours reduced motion',async({page})=>{
  await enterLab(page)
  await page.emulateMedia({reducedMotion:'reduce'})
  await page.locator('[data-course=attendance] button').press('Enter')
  const lab=page.getByTestId('practice-board')
  const cell=lab.locator('[data-task=inspect-attendance]')
  const inspect=lab.getByTestId('practice-paper')
  await inspectPractice(page,'attendance')
  await expect(cell).toHaveAttribute('aria-expanded','true')
  await cell.press('Enter')
  await expect(cell).toBeFocused()
  await expect(inspect).toHaveCount(0)
  await cell.press('Enter')
  await expect(lab.getByTestId('practice-task')).toBeFocused()
  await page.keyboard.press('Escape')
  await expect(cell).toBeFocused()
  await cell.press('Enter')
  await expect(inspect).toBeVisible()
  await expect(lab.locator('#compare-panel')).toHaveCSS('animation-name','none')
  await lab.locator('[data-task=exercise-attendance]').press('Enter')
  const choice=lab.locator('form select')
  await choice.selectOption('出席')
  page.once('dialog',d=>d.dismiss())
  await lab.getByRole('button',{name:'戻る',exact:true}).click()
  await expect(choice).toHaveValue('出席')
  await expect(lab.getByTestId('practice-saved')).toHaveCount(0)
})

test('practice lab preserves the original documents and recovers a lost commit without replay',async({page})=>{
  await enterLab(page)
  await page.locator('[data-course=attendance] button').click()
  const lab=page.getByTestId('practice-board')
  await inspectPractice(page,'attendance')
  const paper=await lab.getByTestId('practice-paper').elementHandle()
  await lab.locator('[data-task=exercise-attendance]').click()
  const form=lab.locator('form')
  const fields=form.locator('input,select')
  await fields.first().selectOption('出席')
  for(const [i,value] of ['14:30','17:00'].entries()){
    await fields.nth(i+1).fill(value)
    await fields.nth(i+1).press('Tab')
  }
  let posts=0,reads=0
  await page.route('**/billing/practice/lab',async route=>{
    if(route.request().method()==='GET'){
      reads++
      if(reads===1)return route.abort('timedout')
      return route.continue()
    }
    posts++
    if(posts===1)return route.abort('failed')
    const response=await route.fetch()
    expect(response.status()).toBe(200)
    return route.abort('timedout')
  })
  const submit=form.locator('[type=submit]')
  await submit.click()
  await expect(page.locator('#check-save')).toBeVisible()
  await expect(lab.getByTestId('practice-saved')).toHaveCount(0)
  await page.locator('#check-save').click()
  await expect(lab.getByRole('alert')).toContainText('入力を残して')
  await expect(fields.nth(1)).toHaveValue('14:30')
  await expect(fields.nth(2)).toHaveValue('17:00')
  expect(posts).toBe(1)
  await form.evaluate(f=>{f.requestSubmit();f.requestSubmit()})
  await expect(lab.getByTestId('practice-saved')).toBeVisible()
  await expect(lab.getByTestId('practice-sheet')).toContainText('7/6 未登録')
  expect(await paper.evaluate(n=>n.isConnected)).toBe(true)
  expect([posts,reads]).toEqual([2,3])
  await lab.getByTestId('practice-continue').click()
  await inspectPractice(page,'arrival')
  await lab.locator('[data-task=exercise-arrival]').click()
  await expect(lab.locator('.help')).toHaveCount(0)
  await expect(lab).not.toContainText('終了時刻と区別')
})

test('practice desk keeps blank amounts distinct, resumes and rejects duplicate submissions',async({page})=>{
  await enterLab(page)
  const desk=page.getByTestId('practice-desk')
  const entry=page.locator('[data-workshop=cap_missing] button')
  await expect(page.locator('[data-workshop]')).toHaveCount(22)
  await entry.press('Enter')
  const cell=desk.locator('#assignment-a')
  await expect(cell).toHaveAttribute('aria-expanded','false')
  await expect(desk.getByTestId('resolution').locator('li')).toHaveCount(11)
  await cell.press('Enter')
  await expect(desk.locator('[aria-pressed]')).toHaveText('確認箇所を見る')
  await desk.getByText('利用先を追加',{exact:true}).press('Enter')
  const form=desk.locator('form')
  await form.locator('input').fill('星')
  await form.locator('[type=submit]').press('Enter')
  await expect(desk.getByRole('alert')).toContainText('資料と一致しません')
  await expect(form.locator('input')).toHaveValue('星')
  await form.locator('input').fill('海')
  const posts=[]
  page.on('request',r=>{if(r.method()==='POST'&&r.url().endsWith('/billing/practice/lab'))posts.push(r.url())})
  await form.evaluate(f=>{f.requestSubmit();f.requestSubmit()})
  await expect(desk.getByRole('status')).toContainText('海を追加')
  expect(posts).toHaveLength(1)
  await desk.getByText('練習一覧に戻る').press('Enter')
  await entry.press('Enter')
  await expect(cell).toHaveAttribute('aria-expanded','false')
  await cell.press('Enter')
  await desk.getByText('確定を差し戻し一覧表を依頼',{exact:true}).press('Enter')
  await form.locator('input').fill('海')
  await form.locator('[type=submit]').press('Enter')
  await expect(desk.getByRole('status')).toContainText('確認待ち')
  await desk.getByText('受領額を登録',{exact:true}).press('Enter')
  await form.locator('input').nth(0).fill('星')
  await form.locator('input').nth(1).fill('1000')
  await form.locator('[type=submit]').press('Enter')
  await expect(desk.getByRole('alert')).toContainText('未入力')
  await form.locator('input').nth(2).fill('0')
  await form.locator('[type=submit]').press('Enter')
  await expect(desk.getByRole('status')).toContainText('確認済み0円')
  await expect(cell).toHaveAttribute('aria-expanded','false')
  await expect(cell).toContainText('回答待ち')
  await cell.press('Enter')
  await cell.press('Enter')
  await expect(cell).toBeFocused()
})

test('billing dock does not repeat an action after a lost response',async({page})=>{
 fixture('billing-board')
 await login(page)
 await visit(page,'/billing/workflow?month=2026-11','請求ボード')
 let posts=0
 await page.route('**/billing/workflow/action',async request=>{
  posts++
  await request.abort('timedout')
 })
 const dock=page.getByTestId('stage-actions')
 await dock.getByRole('button',{name:'実績を締める',exact:true}).click()
 const modal=page.getByRole('dialog')
 const submit=modal.locator('button[type=submit]')
 await submit.evaluate(button=>{button.click();button.click()})
 await expect(modal.getByRole('alert')).toContainText('処理結果を取得できません')
 await expect(submit).toBeDisabled()
 await page.keyboard.press('Enter')
 await expect(modal).toBeVisible()
 expect(posts).toBe(1)
 await page.keyboard.press('Escape')
 await expect(dock).toHaveCount(0)
 await page.reload()
 await expect(dock.getByRole('button',{name:'実績を締める',exact:true})).toBeEnabled()
 expect(posts).toBe(1)
})

test('coach leads from one child and day to an explicit choice, cancelling keeps evidence pending',async({page})=>{
 fixture('billing-board')
 await login(page)
 await visit(page,'/billing/workflow?month=2026-11','請求ボード')
 const guide=page.getByTestId('coach')
 const help=page.getByTestId('supplements')
 await help.locator(':scope > summary').click()
 await expect(help.locator(':scope > p').filter({hasText:'原簿'}).first()).toBeVisible()
 await help.locator(':scope > summary').click()
 await expect(page.getByTestId('finding-total')).toContainText('工程全体')
 await expect(guide).toContainText('保護者')
 await expect(guide.getByRole('button')).toHaveCount(1)
 await guide.getByRole('button').click()
 const focus=page.getByTestId('guardian-focus')
 await expect(focus).toContainText('2026-11-30')
 await expect(page.getByRole('heading',{name:'月別の利用実績・請求確認',exact:true})).toBeVisible()
 await expect(page.getByRole('link',{name:'全児童の月別実績'})).toBeVisible()
 await expect(page.getByText('確認する日',{exact:true}).first()).toBeVisible()
 const monthTable=page.getByRole('table').filter({hasText:'確認する日'})
 await expect(monthTable.getByRole('columnheader',{name:'退所'})).toBeVisible()
 await page.getByRole('button',{name:'学校日・種別・計算結果も表示'}).click()
 await expect(monthTable.getByRole('columnheader',{name:'計算結果'})).toBeVisible()
 await page.getByRole('button',{name:'出欠と送迎に戻す'}).click()
 await expect(monthTable.getByRole('columnheader',{name:'退所'})).toBeVisible()
 await expect(focus.locator('li[id^=guardian-confirmations]')).toHaveCount(1)
 await focus.getByRole('button',{name:'確認を記録',exact:true}).click()
 await expect(focus.getByLabel('記録する状態')).toHaveValue('')
 await focus.getByRole('button',{name:'取り消す'}).click()
 await expect(guide).toContainText('保護者')
 await expect(page.getByTestId('billing-flow-map').locator('[data-stage=actual]')).toContainText('0/3名')
 await enableBatch(page)
 const boxes=page.getByRole('article').getByRole('checkbox')
 await boxes.first().check()
 await expect(page.getByTestId('stage-actions')).toContainText('1名を選択中')
 await boxes.nth(1).check()
 await expect(page.getByTestId('stage-actions')).toContainText('2名を選択中')
 await expect(guide.getByRole('button')).toHaveCount(0)
 await page.getByTestId('skip-to-action').focus()
 await page.keyboard.press('Enter')
 await expect(page.getByTestId('stage-actions').getByRole('button',{name:'実績を締める',exact:true})).toBeFocused()
 await expect(page.getByRole('dialog')).toHaveCount(0)
 await page.getByTestId('stage-actions').getByRole('button',{name:'実績を締める',exact:true}).click()
 await expect(page.getByRole('dialog')).toContainText('対象 2名')
 await expect(page.getByRole('dialog')).toContainText('今回の締め対象外 1名')
 const exclusions=page.getByRole('dialog').locator('details').filter({hasText:'今回の締め対象外'})
 await expect(exclusions.locator('li')).toHaveCount(0)
 await exclusions.locator('summary').click()
 await expect(exclusions.locator('li')).toHaveCount(1)
 await exclusions.locator('summary').click()
 await expect(exclusions.locator('li')).toHaveCount(0)
 await page.keyboard.press('Escape')
 await expect(boxes.nth(1)).toBeChecked()
})

test('stage summary keeps both affected children and drives one keyboard repair without changing the other',async({page})=>{
  fixture('billing-workflow-issues')
  await login(page)
  await visit(page,'/billing/workflow?month=2026-07','請求ボード')
  const list=page.getByTestId('billing-worklist')
  const affected=list.getByRole('button',{name:/退所時刻が未入力.*2名・2件/})
  await expect(affected).toHaveCount(1)
  await affected.press('Enter')
  await expect(affected).toHaveAttribute('aria-expanded','true')
  const first=page.getByRole('article',{name:'架空配布児童 01の請求'})
  const second=page.getByRole('article',{name:'架空配布児童 02の請求'})
  const arrival=first.locator('[data-column="1"] [data-sign=entered]')
  await expect(arrival).toBeVisible()
  await expect(arrival).toHaveAttribute('data-mark','○')
  await expect(arrival).toHaveAttribute('title',/来所.*出席日すべて記録済み/)
  await expect(first.locator('[data-column="2"] [data-sign=fix]')).toBeVisible()
  await expect(first.locator('[data-column="1"] [data-sign=checked]')).toHaveCount(0)
  await list.getByRole('button',{name:/架空配布児童 02/}).press('Enter')
  const sheet=page.locator('article[data-progression] > .sheet-row:visible')
  await expect(sheet).toHaveCount(2)
  await expect(second.locator('[data-column="2"]')).toBeVisible()
  await expect(second.locator('tr[data-day="2026-07-01"] + tr.day-editor')).toBeVisible()
  const order=await sheet.evaluateAll(rows=>rows.map(r=>r.id))
  const checkout=second.getByLabel('実際の退所',{exact:true})
  await expect(checkout).toBeFocused()
  await expect(second.getByLabel('実際の来所',{exact:true})).toHaveValue('15:05')
  await checkout.fill('17:10')
  await second.getByRole('button',{name:'この実績を保存'}).click()
  await expect(second.locator('[data-column="2"] [data-sign=entered]')).toBeVisible()
  await expect(second.getByRole('status')).toContainText('保存済み')
  await expect(sheet).toHaveCount(2)
  expect(await sheet.evaluateAll(rows=>rows.map(r=>r.id))).toEqual(order)
  await expect(affected).toHaveCount(0)
  await expect(first.locator('[data-column="2"] [data-sign=fix]')).toBeVisible()
  await expect(list).toContainText('退所時刻が未入力')
})

test('nine stages share the roster and a monthly single-field repair keeps both children in place',async({page})=>{
 fixture('billing-workflow-issues')
 await login(page,'admin')
 await visit(page,'/billing/workflow?month=2026-07','請求ボード')
 const rows=page.locator('[data-ledger-child]')
 await expect(rows).toHaveCount(2)
 if(page.viewportSize().width===390){
  const firstDetail=rows.first().getByRole('button',{name:'詳細',exact:true})
  await expect(firstDetail).toBeInViewport({ratio:1})
  const bottom=await firstDetail.evaluate(el=>el.getBoundingClientRect().bottom)
  expect(bottom).toBeLessThanOrEqual(await page.evaluate(()=>document.querySelector('.action-dock')?.getBoundingClientRect().top??innerHeight))
 }
 const roster=()=>rows.evaluateAll(nodes=>nodes.map(node=>node.dataset.ledgerChild))
 const ids=await roster()
 const tabs=page.getByTestId('billing-flow-map').locator('button[data-stage]')
 await expect(tabs).toHaveCount(9)
 for(const tab of await tabs.all()){
  await tab.press('Enter')
  await expect(tab).toHaveAttribute('aria-pressed','true')
  expect(await roster()).toEqual(ids)
 }
 await visit(page,'/billing/daily-records?month=2026-07','月別の利用実績・請求確認')
 const groups=page.locator('.month-group')
 const keys=()=>groups.evaluateAll(nodes=>nodes.map(node=>node.id.replace('month-records-','')))
 await expect(groups).toHaveCount(2)
 expect(await keys()).toEqual(ids)
 const second=groups.filter({hasText:'架空配布児童 02'})
 const time=second.locator('[id$="check_out_time"]')
 await time.getByRole('button',{name:/退所時刻を入力/}).press('Enter')
 const input=time.locator('input[type=time]')
 await expect(input).toBeFocused()
 await expect(input).toHaveAccessibleName(/架空配布児童 02 2026-07-01 原簿の退所時刻/)
 if(page.viewportSize().width<600){
  await expect(time.locator('.clock-subject')).toBeInViewport()
  await expect(time.locator('.clock-subject')).toHaveText('架空配布児童 02 · 07/01')
 }
 await input.fill('17:15')
 expect(await keys()).toEqual(ids)
 await time.getByRole('button',{name:'保存',exact:true}).click()
 await expect(time).toHaveText('17:15')
 await expect(time).toBeFocused()
 expect(await keys()).toEqual(ids)
 await expect(groups.first().locator('[id$="check_out_time"]')).toContainText('未入力')
 await page.reload()
 await expect(time).toHaveText('17:15')
})

test('the register keeps its spacing, motion preferences, and household decisions after save',async({page})=>{
  fixture('billing-workflow-issues')
  fixture('billing-household-candidates')
  await login(page)
  await visit(page,'/billing/workflow?month=2026-07','請求ボード')
  const rows=page.locator('[data-ledger-child]')
  await expect(rows).toHaveCount(2)
  const ids=await rows.evaluateAll(els=>els.map(e=>e.id))
  const tools=page.locator('.ledger-tools')
  expect(await tools.evaluate(e=>e.nextElementSibling.getBoundingClientRect().top-
    Math.max(...[...e.children].map(child=>child.getBoundingClientRect().bottom)))).toBeGreaterThanOrEqual(15)
  const heights=await tools.locator('input[type=search],button').evaluateAll(els=>els.map(e=>e.offsetHeight))
  expect(new Set(heights)).toEqual(new Set([44]))
  const toggle=rows.first().locator('.row-inspect')
  await page.emulateMedia({reducedMotion:'no-preference'})
  await expect(toggle).toBeVisible()
  const duration=()=>toggle.evaluate(b=>getComputedStyle(b,'::after').transitionDuration)
  expect(await duration()).toBe('0.2s')
  await toggle.press('Enter')
  await expect(toggle).toHaveAttribute('aria-expanded','true')
  await toggle.press('Enter')
  await expect(toggle).toHaveAttribute('aria-expanded','false')
  await page.emulateMedia({reducedMotion:'reduce'})
  expect(await duration()).toBe('0s')
  await page.locator('[data-stage=cap]').press('Enter')
  await page.getByTestId('coach').getByRole('button').press('Enter')
  const panel=page.locator('#households')
  await expect(panel.locator('legend')).toBeFocused()
  const form=panel.locator('form')
  await expect(form.locator('input:checked')).toHaveCount(0)
  await form.locator('input[type=checkbox]').first().check()
  await form.locator('select').first().selectOption('excluded')
  const dates=form.locator('input[type=date]')
  await expect(dates).toHaveCount(3)
  for(const date of await dates.all())await expect(date).toHaveValue('')
  for(const button of await form.getByRole('button',{name:/今日/}).all())await button.click()
  await form.getByRole('button',{name:'確認結果を記録'}).click()
  await expect(page.getByTestId('household-receipt')).toContainText('未確認 1名')
  await expect(rows.first()).toContainText('世帯管理の対象外')
  await expect(rows.first()).toBeFocused()
  expect(await rows.evaluateAll(els=>els.map(e=>e.id))).toEqual(ids)
  await page.reload()
  await page.locator('[data-stage=cap]').press('Enter')
  await expect(rows.first()).toContainText('世帯管理の対象外')
})

test('attendance autosave sends only changed fields and preserves another child’s seconds under conflict',async({page,context})=>{
 fixture('attendance-seconds')
 await login(page,'staff')
 const path='/usage-records?date=2026-12-02'
 const other=await context.newPage()
 for(const tab of [page,other])await visit(tab,path,'日別の出欠・利用実績')
 const before=snapshot()
 const child=before.children.find(c=>c.name==='第二児童')
 const untouched=before.usage.filter(r=>r.child_id!==child.id)
 expect(untouched).toEqual(expect.arrayContaining([expect.objectContaining({check_in_time:'15:30:45',check_out_time:'17:30:20'})]))
 async function edit(tab,name,value){
  const input=tab.getByLabel(name+'のメモ',{exact:true})
  const saved=tab.waitForResponse(r=>r.url().endsWith('/usage-records/bulk-store'))
  await input.fill(value)
  await input.press('Tab')
  return saved
 }
 const saved=await edit(page,'第二児童','メモのみ')
 expect(saved.status()).toBe(200)
 expect(saved.request().postDataJSON().records).toEqual([{child_id:child.id,status:'attended',memo:'メモのみ'}])
 const stale=await edit(other,'架空児童a-active','未保存のメモ')
 expect(stale.status()).toBe(409)
 await expect(other.getByLabel('架空児童a-activeのメモ',{exact:true})).toHaveValue('未保存のメモ')
 expect(snapshot().usage.filter(r=>r.child_id!==child.id)).toEqual(untouched)
 await other.close()
})

test('declining a month change preserves the expense month, amount and note', async ({page}) => {
  await login(page);
  await visit(page,'/billing/expenses?month=2026-07');
  const amount = page.locator('input[type=number]').first();
  const note = page.getByLabel(/の備考/).first();
  await amount.fill('100.75');
  await note.fill('メモ');
  const month = page.locator('#expense-month');
  const dialog = page.waitForEvent('dialog').then(async d => {
    await d.dismiss();
    expect(d.type()).toBe('confirm');
  });
  await month.evaluate(el => {
    el.value = '2026-06';
    el.dispatchEvent(new Event('change',{bubbles:true}));
  });
  await dialog;
  await expect(month).toHaveValue('2026-07');
  await expect(amount).toHaveValue('100.75');
  await expect(note).toHaveValue('メモ');
});

test('inquiry controls and service code file have accessible names', async ({page}) => {
  await login(page);
  await visit(page,'/inquiries/create');
  for (const label of ['対象児童','連絡手段','カテゴリ','対応者','件名','問い合わせ内容','回答・対応内容','ステータス']) {
    await expect(page.getByLabel(label).first()).toBeVisible();
  }
  await visit(page,'/billing/settings/service-codes');
  await expect(page.getByLabel('サービスコードの取込ファイル')).toBeAttached();
});
