#!/usr/bin/env node
/**
 * tools/tests/pump_average_sanity.js
 *
 * Stage 3 regression for the CCP/CHWP Main Dashboard average and the
 * CCP/CHWP tab data-quality markers.
 *
 * Mocks are the real audit snapshot (2026-12-03), with "TEST " in the test
 * description only: no database write, no API call. Runs Chromium at 1600 px
 * (desktop) and 390 px (mobile), captures screenshots to C:\Temp\hvac_shots,
 * and fails on any pageerror/console.error or horizontal page scroll.
 */

const fs = require('fs');
const path = require('path');

let pw;
const candidatePaths = [
    'playwright',
    'playwright-core',
    'C:/Users/ADMIN/node_modules/playwright-core',
    'C:/Users/ADMIN/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright-core'
];
for (const p of candidatePaths) {
    try {
        pw = require(p);
        break;
    } catch (_) {}
}

if (!pw) {
    console.error('[ERROR] Playwright or playwright-core could not be resolved from pre-installed modules.');
    process.exit(1);
}

const chromePaths = [
    'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe',
    'C:\\Program Files (x86)\\Google\\Chrome\\Application\\chrome.exe',
    process.env.CHROME_BIN,
    process.env.CHROME_PATH
].filter(Boolean);

let executablePath;
for (const cp of chromePaths) {
    if (fs.existsSync(cp)) {
        executablePath = cp;
        break;
    }
}

const shotDir = 'C:\\Temp\\hvac_shots';
if (!fs.existsSync(shotDir)) {
    fs.mkdirSync(shotDir, { recursive: true });
}

const sessionFilePath = 'C:\\xampp\\tmp\\sess_pumpaveragesanity';
const sessionData = 'user_id|i:1;username|s:5:"admin";is_admin|i:1;';

/*
 * Real audit values. Names are bare numbers because api_hvac_sc.php sorts and
 * labels them as "CCP 1" / "CHWP 1" in the UI.
 */
const ccpUnits = [
    { name: "1", run: 1, alarm: 0, frequency: 49, current: 34.3, drive_temperature: 50.1, current_max: 56 },
    { name: "2", run: 1, alarm: 0, frequency: 45, current: 50.7, drive_temperature: 58.2, current_max: 56 },
    { name: "3", run: 1, alarm: 0, frequency: 45, current: 46.8, drive_temperature: 55.7, current_max: 56 },
    { name: "4", run: 1, alarm: 0, frequency: 450, current: 3.4, drive_temperature: 49.0, current_max: 56 },
    { name: "5", run: 1, alarm: 0, frequency: 44, current: 29.9, drive_temperature: 45.0, current_max: 56 },
    { name: "6", run: 1, alarm: 0, frequency: 45, current: 35.4, drive_temperature: 52.2, current_max: 56 },
    { name: "7", run: 1, alarm: 0, frequency: 45, current: 35.3, drive_temperature: 53.6, current_max: 56 },
    { name: "8", run: 0, alarm: 0, frequency: 0, current: 0, drive_temperature: 33.5, current_max: 56 },
    { name: "9", run: 1, alarm: 0, frequency: 42.3, current: 34.0, drive_temperature: 51.5, current_max: 56 }
];

const chwpUnits = [
    { name: "1", run: 1, alarm: 0, frequency: 0, current: 0, drive_temperature: 0, current_max: 73 },
    { name: "2", run: 1, alarm: 0, frequency: 0, current: 0, drive_temperature: 0, current_max: 73 },
    { name: "3", run: 1, alarm: 0, frequency: 0, current: 0, drive_temperature: 0, current_max: 73 },
    { name: "4", run: 0, alarm: 0, frequency: 0, current: 0, drive_temperature: 0, current_max: 73 },
    { name: "5", run: 1, alarm: 0, frequency: 0, current: 0, drive_temperature: 0, current_max: 73 },
    { name: "6", run: 1, alarm: 0, frequency: 36.5, current: 30.5, drive_temperature: 48.2, current_max: 73 },
    { name: "7", run: 0, alarm: 0, frequency: 0, current: 0, drive_temperature: 34.2, current_max: 73 },
    { name: "8", run: 1, alarm: 0, frequency: 39.7, current: 42.8, drive_temperature: 65.7, current_max: 73 },
    { name: "9", run: 1, alarm: 0, frequency: 39.5, current: 42.2, drive_temperature: 57.1, current_max: 73 }
];

/* One unit that can never qualify: RUN at an out-of-sanity frequency. */
const noValidCcpUnits = [
    { name: "1", run: 1, alarm: 0, frequency: 450, current: 3.4, drive_temperature: 49.0, current_max: 56 },
    { name: "2", run: 0, alarm: 0, frequency: 0, current: 0, drive_temperature: 33.5, current_max: 56 }
];


async function runSuite() {
    fs.writeFileSync(sessionFilePath, sessionData, 'utf8');

    const results = [];
    const errors = [];
    const measurements = {};
    const launchOptions = { headless: true };
    if (executablePath) {
        launchOptions.executablePath = executablePath;
    }

    const browser = await pw.chromium.launch(launchOptions);

    const addResult = (name, pass, details) => {
        results.push({ name, pass, details });
    };

    try {
        const viewports = [
            { name: 'desktop', width: 1600, height: 900 },
            { name: 'mobile', width: 390, height: 844 }
        ];

        for (const vp of viewports) {
            const context = await browser.newContext({
                viewport: { width: vp.width, height: vp.height },
                userAgent: vp.name === 'mobile'
                    ? 'Mozilla/5.0 (iPhone; CPU iPhone OS 16_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/16.5 Mobile/15E148 Safari/604.1'
                    : undefined
            });

            await context.addCookies([{
                name: 'PHPSESSID',
                value: 'pumpaveragesanity',
                domain: 'localhost',
                path: '/'
            }]);

            const page = await context.newPage();

            // No live API calls: the mock is injected before each render.
            await page.route('**/api_*.php*', route => {
                route.fulfill({
                    status: 200,
                    contentType: 'application/json',
                    body: JSON.stringify({ success: true, equipment: {} })
                });
            });

            page.on('console', msg => {
                if (msg.type() === 'error') {
                    errors.push(`[Console Error - ${vp.name}]: ${msg.text()}`);
                }
            });
            page.on('pageerror', err => {
                errors.push(`[Page Error - ${vp.name}]: ${err.message}`);
            });

            await page.goto('http://localhost:8080/hvac_monitoring/index.php', { waitUntil: 'domcontentloaded' });
            await page.waitForTimeout(300);

            // ------------------------------------------------------------
            // (a) + (b): Main Dashboard averages with both audit mocks.
            // ------------------------------------------------------------
            const main = await page.evaluate(({ ccp, chwp }) => {
                allData = {
                    sourceStatus: {
                        AHU: false, CHILLER: false, CT: false, CCP: true, CHWP: true,
                        EF: false, G8: false, ROOM_TEMP_RH: false, ALARM: false, ENERGY_SUMMARY: false
                    },
                    AHU: [], CHILLER: [], CT: [], CCP: ccp, CHWP: chwp,
                    EXHAUST_FAN: [], EXHAUST_FAN_G8: [], ROOM_TEMP_RH: [],
                    ALARM: null, ENERGY_SUMMARY: null
                };
                currentEquipment = "MAIN";
                renderEquipment();

                const cards = Array.from(document.querySelectorAll('.scard'));
                const mobCards = Array.from(document.querySelectorAll('.mob-sys-card'));
                const ccpCard = cards.find(c => c.querySelector('.scard-name')?.textContent.includes('Condenser pump'));
                const chwpCard = cards.find(c => c.querySelector('.scard-name')?.textContent.includes('Chilled water pump'));
                const mobCcp = mobCards.find(c => c.querySelector('.mob-sys-name')?.textContent === 'Condenser pump');
                const mobChwp = mobCards.find(c => c.querySelector('.mob-sys-name')?.textContent === 'Chilled water pump');

                const kpi = Array.from(document.querySelectorAll('.kpi-row .kpi')).map(el => ({
                    value: Number(el.querySelector('.kpi-val')?.textContent.trim() || 0),
                    label: el.querySelector('.kpi-label')?.textContent.trim() || ''
                }));

                return {
                    ccpSub: ccpCard?.querySelector('.scard-sub')?.textContent.trim() || '',
                    ccpNum: ccpCard?.querySelector('.scard-num')?.textContent.trim() || '',
                    chwpSub: chwpCard?.querySelector('.scard-sub')?.textContent.trim() || '',
                    chwpNum: chwpCard?.querySelector('.scard-num')?.textContent.trim() || '',
                    mobCcpText: mobCcp?.textContent.trim() || '',
                    mobChwpText: mobChwp?.textContent.trim() || '',
                    mobCcpVal: mobCcp?.querySelector('.mob-sys-val')?.textContent.trim() || '',
                    mobChwpVal: mobChwp?.querySelector('.mob-sys-val')?.textContent.trim() || '',
                    kpi,
                    scrollWidth: Math.max(document.documentElement.scrollWidth, document.body.scrollWidth),
                    clientWidth: Math.max(document.documentElement.clientWidth, document.body.clientWidth)
                };
            }, { ccp: ccpUnits, chwp: chwpUnits });

            measurements[`main_${vp.name}`] = {
                scrollWidth: main.scrollWidth,
                clientWidth: main.clientWidth,
                ...(vp.name === 'desktop'
                    ? {
                        ccpSub: main.ccpSub,
                        ccpNum: main.ccpNum,
                        chwpSub: main.chwpSub,
                        chwpNum: main.chwpNum
                    }
                    : {
                        /* The mobile card intentionally has no Avg line. */
                        mobileCcpText: main.mobCcpText,
                        mobileChwpText: main.mobChwpText
                    })
            };

            addResult(
                `(a) ${vp.name}: CCP average is 45.0 Hz / 38.1 A with 7 of 8 reporting`,
                main.ccpSub.includes('Avg 45.0 Hz · current 38.1 A') &&
                main.ccpSub.includes('(7 of 8 running pumps reporting)') &&
                main.ccpNum === '8 / 9',
                { ccpSub: main.ccpSub, ccpNum: main.ccpNum }
            );
            addResult(
                `(b) ${vp.name}: CHWP average is 38.6 Hz / 38.5 A with 3 of 7 reporting`,
                main.chwpSub.includes('Avg 38.6 Hz · current 38.5 A') &&
                main.chwpSub.includes('(3 of 7 running pumps reporting)') &&
                main.chwpNum === '7 / 9',
                { chwpSub: main.chwpSub, chwpNum: main.chwpNum }
            );
            addResult(
                `(e) ${vp.name}: Main Dashboard has no horizontal page scroll`,
                main.scrollWidth <= main.clientWidth + 1,
                { scrollWidth: main.scrollWidth, clientWidth: main.clientWidth }
            );

            if (vp.name === 'mobile') {
                addResult(
                    'Mobile: CCP/CHWP cards still do not render the Avg line',
                    !main.mobCcpText.includes('Avg') && !main.mobChwpText.includes('Avg') &&
                    main.mobCcpText.includes('8 running') && main.mobChwpText.includes('7 running'),
                    { ccp: main.mobCcpText, chwp: main.mobChwpText }
                );
            } else {
                /*
                 * The desktop KPI row may omit the Unknown card when it is 0,
                 * so index by label rather than by a fixed position. The
                 * invariant covers all five health buckets, unknown included.
                 */
                const kpiByLabel = {};
                main.kpi.forEach(k => { kpiByLabel[k.label] = k.value; });
                const kpiSum = (kpiByLabel.Critical || 0) + (kpiByLabel.Warning || 0) +
                    (kpiByLabel.Normal || 0) + (kpiByLabel.Stopped || 0) +
                    (kpiByLabel.Unknown || 0);
                const kpiTotal = kpiByLabel['Total units'];
                addResult(
                    '(d) desktop: KPI critical+warning+normal+stopped+unknown equals total units',
                    kpiSum === kpiTotal,
                    { kpi: main.kpi, sum: kpiSum, total: kpiTotal }
                );
            }

            // Main Dashboard screenshots: both cards at this viewport.
            await page.screenshot({
                path: path.join(shotDir, `stage3_main_${vp.name}_${vp.width}.png`),
                fullPage: true
            });
            const cardSelector = vp.name === 'mobile' ? '.mob-sys-card' : '.scard';
            await page.locator(cardSelector).filter({ hasText: 'Condenser pump' }).first().screenshot({
                path: path.join(shotDir, `stage3_ccp_card_${vp.name}_${vp.width}.png`)
            });
            await page.locator(cardSelector).filter({ hasText: 'Chilled water pump' }).first().screenshot({
                path: path.join(shotDir, `stage3_chwp_card_${vp.name}_${vp.width}.png`)
            });

            // ------------------------------------------------------------
            // (a) tab: CCP 4 shows 450.0 and OUT OF RANGE, band unchanged.
            // (b) tab: CHWP 1/2/3/5 show em dash + tooltip.
            // ------------------------------------------------------------
            const ccpTab = await page.evaluate((ccp) => {
                allData.sourceStatus.CCP = true;
                allData.CCP = ccp;
                currentEquipment = "CCP";
                renderEquipment();

                const row = Array.from(document.querySelectorAll('.hsc-o')).find(
                    r => (r.querySelector('.hsc-o-head b')?.textContent || '').trim().startsWith('CCP 4')
                );
                const freqChip = Array.from(row?.querySelectorAll('.hsc-v') || []).find(
                    ch => ch.textContent.includes('OUT OF RANGE')
                );
                const unit = allData.CCP.find(u => u.name === '4');
                const tile = sel => document.querySelector(sel)?.querySelector('b')?.textContent.trim() || '';
                const op = sel => document.querySelector(sel)?.textContent.trim() || '';

                return {
                    rowText: row?.textContent.trim() || '',
                    chipText: freqChip?.textContent.trim() || '',
                    chipClass: freqChip?.className || '',
                    chipTitle: freqChip?.title || '',
                    band: hvacScBandOf('compact', unit),
                    violations: hvacScViolations('compact', unit).length,
                    badge: hvacScBadge('compact', unit, hvacScBandOf('compact', unit)),
                    critical: tile('.hsc-tile.is-critical'),
                    warning: tile('.hsc-tile.is-warning'),
                    total: tile('.hsc-tile.is-total'),
                    on: op('.hsc-op.is-on'),
                    off: op('.hsc-op.is-off'),
                    scrollWidth: Math.max(document.documentElement.scrollWidth, document.body.scrollWidth),
                    clientWidth: Math.max(document.documentElement.clientWidth, document.body.clientWidth)
                };
            }, ccpUnits);

            measurements[`ccp_tab_${vp.name}`] = {
                rowText: ccpTab.rowText,
                chipText: ccpTab.chipText,
                chipTitle: ccpTab.chipTitle,
                band: ccpTab.band,
                scrollWidth: ccpTab.scrollWidth,
                clientWidth: ccpTab.clientWidth
            };

            addResult(
                `(a) ${vp.name}: CCP 4 shows 450.0 with OUT OF RANGE marker`,
                ccpTab.rowText.includes('450.0') &&
                ccpTab.chipText.includes('OUT OF RANGE') &&
                ccpTab.chipClass.includes('is-bad') &&
                ccpTab.chipTitle === 'Frequency above 60 Hz',
                ccpTab
            );
            addResult(
                `(d) ${vp.name}: CCP marker does not change band or KPI (warning=0, total=9, running=8)`,
                ccpTab.band === 'normal' && ccpTab.violations === 0 && ccpTab.badge === '' &&
                ccpTab.critical === '0' && ccpTab.warning === '0' && ccpTab.total === '9' &&
                ccpTab.on.includes('RUNNING 8') && ccpTab.off.includes('STOPPED 1'),
                ccpTab
            );
            addResult(
                `(e) ${vp.name}: CCP tab has no horizontal page scroll`,
                ccpTab.scrollWidth <= ccpTab.clientWidth + 1,
                { scrollWidth: ccpTab.scrollWidth, clientWidth: ccpTab.clientWidth }
            );

            await page.screenshot({
                path: path.join(shotDir, `stage3_ccp_tab_${vp.name}_${vp.width}.png`),
                fullPage: true
            });
            await page.locator('.hvac-sc-dashboard').first().screenshot({
                path: path.join(shotDir, `stage3_ccp_tab_panel_${vp.name}_${vp.width}.png`)
            });

            const chwpTab = await page.evaluate((chwp) => {
                allData.sourceStatus.CHWP = true;
                allData.CHWP = chwp;
                currentEquipment = "CHWP";
                renderEquipment();

                const rows = Array.from(document.querySelectorAll('.hsc-o'));
                const findRow = n => rows.find(
                    r => (r.querySelector('.hsc-o-head b')?.textContent || '').trim().startsWith('CHWP ' + n)
                );
                const summarize = row => Array.from(row?.querySelectorAll('.hsc-v') || []).map(ch => ({
                    text: ch.textContent.trim(),
                    title: ch.title,
                    className: ch.className
                }));
                const tile = sel => document.querySelector(sel)?.querySelector('b')?.textContent.trim() || '';
                const op = sel => document.querySelector(sel)?.textContent.trim() || '';

                return {
                    one: summarize(findRow(1)),
                    two: summarize(findRow(2)),
                    three: summarize(findRow(3)),
                    five: summarize(findRow(5)),
                    four: summarize(findRow(4)),
                    seven: summarize(findRow(7)),
                    six: summarize(findRow(6)),
                    critical: tile('.hsc-tile.is-critical'),
                    warning: tile('.hsc-tile.is-warning'),
                    total: tile('.hsc-tile.is-total'),
                    on: op('.hsc-op.is-on'),
                    off: op('.hsc-op.is-off'),
                    scrollWidth: Math.max(document.documentElement.scrollWidth, document.body.scrollWidth),
                    clientWidth: Math.max(document.documentElement.clientWidth, document.body.clientWidth)
                };
            }, chwpUnits);

            measurements[`chwp_tab_${vp.name}`] = {
                one: chwpTab.one,
                four: chwpTab.four,
                six: chwpTab.six,
                scrollWidth: chwpTab.scrollWidth,
                clientWidth: chwpTab.clientWidth
            };

            const allMissing = rows => rows.length >= 3 && rows.every(ch =>
                ch.text.includes('—') && ch.title === 'RUN but no VSD data' && ch.className.includes('hsc-v n')
            );
            /*
             * An OFF pump is not "RUN without VSD data": its genuine 0.0 Hz
             * and 0.0 A must stay visible. CHWP 7's drive temperature is a
             * real 34.2 °C, so only Freq/Curr are checked for the zero.
             */
            const offRowsStayZero = rows => {
                const freq = rows.find(ch => ch.text.startsWith('Freq'));
                const curr = rows.find(ch => ch.text.startsWith('Curr'));

                return !!freq && !!curr &&
                    freq.text.includes('0.0') && curr.text.includes('0.0') &&
                    !rows.some(ch => ch.title === 'RUN but no VSD data');
            };

            addResult(
                `(b) ${vp.name}: CHWP 1/2/3/5 show em dash + RUN but no VSD data`,
                allMissing(chwpTab.one) && allMissing(chwpTab.two) &&
                allMissing(chwpTab.three) && allMissing(chwpTab.five),
                chwpTab
            );
            addResult(
                `(b) ${vp.name}: CHWP 4/7 (OFF) still show their 0.0 readings`,
                offRowsStayZero(chwpTab.four) && offRowsStayZero(chwpTab.seven),
                { four: chwpTab.four, seven: chwpTab.seven }
            );
            addResult(
                `(b) ${vp.name}: CHWP RUN count stays 7 / 9 and KPI warning stays 0`,
                chwpTab.total === '9' && chwpTab.critical === '0' && chwpTab.warning === '0' &&
                chwpTab.on.includes('RUNNING 7') && chwpTab.off.includes('STOPPED 2'),
                chwpTab
            );
            addResult(
                `(e) ${vp.name}: CHWP tab has no horizontal page scroll`,
                chwpTab.scrollWidth <= chwpTab.clientWidth + 1,
                { scrollWidth: chwpTab.scrollWidth, clientWidth: chwpTab.clientWidth }
            );

            await page.screenshot({
                path: path.join(shotDir, `stage3_chwp_tab_${vp.name}_${vp.width}.png`),
                fullPage: true
            });
            await page.locator('.hvac-sc-dashboard').first().screenshot({
                path: path.join(shotDir, `stage3_chwp_tab_panel_${vp.name}_${vp.width}.png`)
            });

            // ------------------------------------------------------------
            // (c) no qualifying pump: em dash, never 0.0 or NaN.
            // ------------------------------------------------------------
            const noValid = await page.evaluate((units) => {
                allData.sourceStatus.CCP = true;
                allData.CCP = units;
                currentEquipment = "MAIN";
                renderEquipment();

                const card = Array.from(document.querySelectorAll('.scard')).find(
                    c => c.querySelector('.scard-name')?.textContent.includes('Condenser pump')
                );
                return {
                    sub: card?.querySelector('.scard-sub')?.textContent.trim() || '',
                    note: card?.querySelector('.scard-sub-note')?.textContent.trim() || '',
                    num: card?.querySelector('.scard-num')?.textContent.trim() || ''
                };
            }, noValidCcpUnits);

            measurements[`no_valid_${vp.name}`] = noValid;

            addResult(
                `(c) ${vp.name}: no valid CCP shows em dash, not 0.0/NaN`,
                noValid.sub.includes('Avg — Hz · current — A') &&
                !noValid.sub.includes('0.0') && !noValid.sub.includes('NaN') &&
                noValid.num === '1 / 2',
                noValid
            );

            await page.screenshot({
                path: path.join(shotDir, `stage3_no_valid_${vp.name}_${vp.width}.png`),
                fullPage: true
            });

            await context.close();
        }

        fs.writeFileSync(
            path.join(shotDir, 'stage3_measurements.json'),
            JSON.stringify(measurements, null, 2),
            'utf8'
        );

        console.log('\n================== PUMP AVERAGE / SANITY TEST RESULTS ==================');
        let passCount = 0;
        let failCount = 0;
        for (const r of results) {
            if (r.pass) {
                passCount++;
                console.log(`[PASS] ${r.name}`);
            } else {
                failCount++;
                console.error(`[FAIL] ${r.name}`);
                console.error('       Details:', JSON.stringify(r.details));
            }
        }
        if (errors.length > 0) {
            console.error('\nConsole / Page Errors detected during test:');
            errors.forEach(e => console.error('  ' + e));
        } else {
            console.log('[PASS] 0 page errors and 0 console errors detected across both viewports.');
        }

        console.log('========================================================================');
        console.log(`Total: ${results.length} | Passed: ${passCount} | Failed: ${failCount}`);
        console.log(`Screenshots and measurements saved to: ${shotDir}`);
        console.log('========================================================================\n');

        await browser.close();
        return failCount === 0 && errors.length === 0;
    } catch (err) {
        if (browser) await browser.close();
        console.error('Test run failed with error:', err);
        return false;
    } finally {
        try { fs.unlinkSync(sessionFilePath); } catch (_) {}
    }
}

runSuite().then(ok => {
    process.exit(ok ? 0 : 1);
});
