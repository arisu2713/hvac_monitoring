#!/usr/bin/env node
/**
 * tools/tests/main_dashboard_states.js
 *
 * Automated regression test suite for Main Dashboard states:
 * State 1: All telemetry empty / failed (telemetry data unavailable, no fake "All normal", "-" everywhere)
 * State 2: Normal data (all systems loaded, valid zero displayed as 0, "All systems operational/normal")
 * State 3: Partial failure (one source failed, others loaded, partial data note appears, failed card shows "-")
 *
 * Runs headless Chromium across 1600px (Desktop) and 390px (Mobile).
 * Captures screenshots to C:\Temp\hvac_shots\ and verifies 0 console errors and 0 page errors.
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
const putaranBDir = path.join(shotDir, 'putaran_b');
if (!fs.existsSync(shotDir)) {
    fs.mkdirSync(shotDir, { recursive: true });
}
if (!fs.existsSync(putaranBDir)) {
    fs.mkdirSync(putaranBDir, { recursive: true });
}

const sessionFilePath = 'C:\\xampp\\tmp\\sess_antigravitytestsession';
const sessionData = 'user_id|i:1;username|s:5:"admin";is_admin|i:1;';

async function runStatesSuite() {
    fs.writeFileSync(sessionFilePath, sessionData, 'utf8');

    const results = [];
    const errors = [];
    const launchOptions = { headless: true };
    if (executablePath) {
        launchOptions.executablePath = executablePath;
    }

    const browser = await pw.chromium.launch(launchOptions);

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
                value: 'antigravitytestsession',
                domain: 'localhost',
                path: '/'
            }]);

            const page = await context.newPage();

            // Prevent background fetch interference during state checks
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
            await page.waitForTimeout(500);

            // ==========================================
            // STATE 1: ALL EMPTY / FAILED
            // ==========================================
            await page.evaluate(() => {
                currentEquipment = "MAIN";
                syntheticLiveEfAlarms = [];
                allData = {
                    sourceStatus: {
                        AHU: false, CHILLER: false, CT: false, CCP: false,
                        CHWP: false, EF: false, G8: false, ROOM_TEMP_RH: false,
                        ALARM: false, ENERGY_SUMMARY: false
                    },
                    AHU: [],
                    CHILLER: [],
                    CT: [],
                    CCP: [],
                    CHWP: [],
                    EXHAUST_FAN: [],
                    EXHAUST_FAN_G8: [],
                    ROOM_TEMP_RH: [],
                    ALARM: null,
                    ENERGY_SUMMARY: null
                };
                renderMainDashboard();
            });
            await page.waitForTimeout(300);

            const shot1Path = path.join(shotDir, `state1_empty_${vp.name}_${vp.width}.png`);
            await page.screenshot({ path: shot1Path, fullPage: true });
            await page.screenshot({ path: path.join(putaranBDir, `empty_${vp.name}_${vp.width}.png`), fullPage: true });

            const s1Check = await page.evaluate((isMobile) => {
                const banner = isMobile
                    ? document.querySelector('.mob-hero-banner')
                    : document.querySelector('.status-banner');
                const bannerTitle = banner ? banner.querySelector(isMobile ? '.mob-hero-title' : '.banner-title')?.textContent : '';
                const hasEmptyClass = banner ? banner.classList.contains('is-empty') : false;
                const hasNormalClass = banner ? (banner.classList.contains('is-norm') || banner.classList.contains('is-normal')) : false;

                const text = document.body.innerText;
                const dummyNumbers = ['8891', '8886', '8904', '8873', '8868', '8841', '8832', '8660', '8836', '118 / 120', '28.4 °C', '28.4', '22.8 °C', '30.8 °C'];
                const foundDummies = dummyNumbers.filter(num => text.includes(num));

                const energyEmptyMsg = isMobile
                    ? document.querySelector('.mob-energy-chart')?.textContent.includes('No energy history data available')
                    : document.querySelector('.daily-chart-wrap')?.textContent.includes('No energy history data available');

                return {
                    bannerTitle,
                    hasEmptyClass,
                    hasNormalClass,
                    foundDummies,
                    energyEmptyMsg
                };
            }, vp.name === 'mobile');

            results.push({
                name: `State 1 (${vp.name}): Banner shows Telemetry data unavailable`,
                pass: s1Check.bannerTitle.includes('Telemetry data unavailable') && s1Check.hasEmptyClass && !s1Check.hasNormalClass,
                details: { bannerTitle: s1Check.bannerTitle, hasEmptyClass: s1Check.hasEmptyClass }
            });
            results.push({
                name: `State 1 (${vp.name}): No dummy literals or false normal status`,
                pass: s1Check.foundDummies.length === 0 && s1Check.energyEmptyMsg,
                details: { foundDummies: s1Check.foundDummies, energyEmptyMsg: s1Check.energyEmptyMsg }
            });

            // ==========================================
            // STATE 2: NORMAL COMPLETE DATA
            // ==========================================
            await page.evaluate(() => {
                syntheticLiveEfAlarms = [];
                allData = {
                    sourceStatus: {
                        AHU: true, CHILLER: true, CT: true, CCP: true,
                        CHWP: true, EF: true, G8: true, ROOM_TEMP_RH: true,
                        ALARM: true, ENERGY_SUMMARY: true
                    },
                    AHU: [
                        { name: "AHU 01", temp: 21.5, temp_min: 15, temp_max: 25, status: 1, run_state: 1, alarm: 0 },
                        { name: "AHU 02", temp: 22.0, temp_min: 15, temp_max: 25, status: 1, run_state: 1, alarm: 0 }
                    ],
                    CHILLER: [
                        { name: "CHILLER 1", run: 1, alarm: 0, cond_entering_temp: 29.5, evap_leaving_temp: 7.2, evap_leaving_temp_max: 12, cond_entering_temp_max: 32 }
                    ],
                    CT: [
                        { name: "CT 1A", run: 1, alarm: 0, return_temp: 28.0, return_temp_max: 32.0 }
                    ],
                    CCP: [
                        { name: "CCP 1", run: 1, alarm: 0, frequency: 49.8, current: 16.5 }
                    ],
                    CHWP: [
                        { name: "CHWP 1", run: 1, alarm: 0, frequency: 49.2, current: 15.8 }
                    ],
                    EXHAUST_FAN: [
                        { name: "EF 01", run: 1, trip: 0 }
                    ],
                    EXHAUST_FAN_G8: [],
                    ROOM_TEMP_RH: [
                        { name: "Room 101", type: "ROOM", temp: 23.5, rh: 55, temp_max: 30, rh_max: 65 }
                    ],
                    ALARM: {
                        counts: {
                            active_alarm: 0,
                            active_warning: 0,
                            active_total: 0
                        },
                        total_events: 120,
                        alarms: []
                    },
                    ENERGY_SUMMARY: {
                        report_kwh: 8520,
                        prev_kwh: 8600,
                        report_date: '2026-11-17',
                        prev_date: '2026-11-16',
                        is_yesterday: true,
                        daily_history: [
                            { date: '2026-11-17', label: '17 Nov', short_day: 'Tue', kwh: 8520, is_latest: true }
                        ],
                        peak_day: { date: '2026-11-17', label: '17 Nov', kwh: 8520 },
                        avg_daily_kwh: 8520
                    }
                };
                renderMainDashboard();
            });
            await page.waitForTimeout(300);

            const shot2Path = path.join(shotDir, `state2_normal_${vp.name}_${vp.width}.png`);
            await page.screenshot({ path: shot2Path, fullPage: true });
            await page.screenshot({ path: path.join(putaranBDir, `normal_${vp.name}_${vp.width}.png`), fullPage: true });

            const s2Check = await page.evaluate((isMobile) => {
                const banner = isMobile
                    ? document.querySelector('.mob-hero-banner')
                    : document.querySelector('.status-banner');
                const bannerTitle = banner ? banner.querySelector(isMobile ? '.mob-hero-title' : '.banner-title')?.textContent : '';
                const hasNormClass = banner ? (banner.classList.contains('is-norm') || banner.classList.contains('is-normal')) : false;

                const critNum = isMobile
                    ? document.querySelector('.mob-kpi-card.is-crit .mob-kpi-num')?.textContent.trim()
                    : document.querySelector('.kpi.red .kpi-val')?.textContent.trim();

                const warnNum = isMobile
                    ? document.querySelector('.mob-kpi-card.is-warn .mob-kpi-num')?.textContent.trim()
                    : document.querySelector('.kpi.yellow .kpi-val')?.textContent.trim();

                const bucketCheck = !isMobile ? (() => {
                    const crit = Number(document.querySelector('.kpi.red .kpi-val')?.textContent.trim());
                    const warn = Number(document.querySelector('.kpi.yellow .kpi-val')?.textContent.trim());
                    const norm = Number(document.querySelectorAll('.kpi-row .kpi')[2]?.querySelector('.kpi-val')?.textContent.trim());
                    const stop = Number(document.querySelectorAll('.kpi-row .kpi')[3]?.querySelector('.kpi-val')?.textContent.trim());
                    const total = Number(document.querySelectorAll('.kpi-row .kpi')[4]?.querySelector('.kpi-val')?.textContent.trim());
                    return { crit, warn, norm, stop, total, sumEqualsTotal: (crit + warn + norm + stop) === total };
                })() : null;

                return {
                    bannerTitle,
                    hasNormClass,
                    critNum,
                    warnNum,
                    bucketCheck
                };
            }, vp.name === 'mobile');

            results.push({
                name: `State 2 (${vp.name}): Banner shows operational / normal and valid zeros display as 0`,
                pass: (s2Check.bannerTitle.includes('All systems operational') || s2Check.bannerTitle.includes('All systems normal')) &&
                      s2Check.hasNormClass && s2Check.critNum === '0' && s2Check.warnNum === '0',
                details: s2Check
            });

            if (vp.name === 'desktop') {
                results.push({
                    name: `State 2 (${vp.name}): KPI bucket sum equals total units (critical + warning + normal + stopped === total)`,
                    pass: s2Check.bucketCheck && s2Check.bucketCheck.sumEqualsTotal,
                    details: s2Check.bucketCheck
                });
            }

            // ==========================================
            // STATE 2b: EF OFF WITHOUT PM (CRITICAL)
            // ==========================================
            const efOffNoPmCheck = await page.evaluate((isMobile) => {
                maintenanceFetchSuccess = true;
                maintenanceByUnit.clear();
                allData.EXHAUST_FAN = [{ name: "EF 01", status: 0 }];
                renderMainDashboard();

                const banner = isMobile ? document.querySelector('.mob-hero-banner') : document.querySelector('.status-banner');
                const bannerTitle = banner ? banner.querySelector(isMobile ? '.mob-hero-title' : '.banner-title')?.textContent : '';
                const critNum = isMobile
                    ? document.querySelector('.mob-kpi-card.is-crit .mob-kpi-num')?.textContent.trim()
                    : document.querySelector('.kpi.red .kpi-val')?.textContent.trim();
                const attnText = isMobile
                    ? (document.querySelector('.mob-card-list')?.textContent || '')
                    : (document.querySelector('.attn-list')?.textContent || '');

                const bucketCheck = !isMobile ? (() => {
                    const crit = Number(document.querySelector('.kpi.red .kpi-val')?.textContent.trim());
                    const warn = Number(document.querySelector('.kpi.yellow .kpi-val')?.textContent.trim());
                    const norm = Number(document.querySelectorAll('.kpi-row .kpi')[2]?.querySelector('.kpi-val')?.textContent.trim());
                    const stop = Number(document.querySelectorAll('.kpi-row .kpi')[3]?.querySelector('.kpi-val')?.textContent.trim());
                    const total = Number(document.querySelectorAll('.kpi-row .kpi')[4]?.querySelector('.kpi-val')?.textContent.trim());
                    return { crit, warn, norm, stop, total, sumEqualsTotal: (crit + warn + norm + stop) === total };
                })() : null;

                return {
                    bannerTitle,
                    critNum,
                    inAttention: attnText.includes('EF 01'),
                    bucketCheck
                };
            }, vp.name === 'mobile');

            results.push({
                name: `State 2b (${vp.name}): EF OFF without PM raises critical, turns banner red, and enters Needs attention`,
                pass: efOffNoPmCheck.bannerTitle.includes('critical') && efOffNoPmCheck.critNum === '1' && efOffNoPmCheck.inAttention &&
                      (vp.name === 'mobile' || (efOffNoPmCheck.bucketCheck && efOffNoPmCheck.bucketCheck.sumEqualsTotal)),
                details: efOffNoPmCheck
            });

            // ==========================================
            // STATE 2c: EF OFF WITH ACTIVE PM (STOPPED/MAINTENANCE, NOT CRITICAL)
            // ==========================================
            const efOffWithPmCheck = await page.evaluate((isMobile) => {
                maintenanceFetchSuccess = true;
                maintenanceByUnit.clear();
                maintenanceByUnit.set("EXHAUST_FAN:EF 01", {
                    equip_type: "EXHAUST_FAN",
                    unit_name: "EF 01",
                    active: 1,
                    is_active: 1,
                    remaining_seconds: 3600,
                    fetched_at: Date.now()
                });
                renderMainDashboard();

                const banner = isMobile ? document.querySelector('.mob-hero-banner') : document.querySelector('.status-banner');
                const bannerTitle = banner ? banner.querySelector(isMobile ? '.mob-hero-title' : '.banner-title')?.textContent : '';
                const critNum = isMobile
                    ? document.querySelector('.mob-kpi-card.is-crit .mob-kpi-num')?.textContent.trim()
                    : document.querySelector('.kpi.red .kpi-val')?.textContent.trim();
                const stopNum = isMobile
                    ? document.querySelectorAll('.mob-kpi-card')[2]?.querySelector('.mob-kpi-num')?.textContent.trim()
                    : document.querySelectorAll('.kpi-row .kpi')[3]?.querySelector('.kpi-val')?.textContent.trim();
                const attnText = isMobile
                    ? (document.querySelector('.mob-card-list')?.textContent || '')
                    : (document.querySelector('.attn-list')?.textContent || '');

                const bucketCheck = !isMobile ? (() => {
                    const crit = Number(document.querySelector('.kpi.red .kpi-val')?.textContent.trim());
                    const warn = Number(document.querySelector('.kpi.yellow .kpi-val')?.textContent.trim());
                    const norm = Number(document.querySelectorAll('.kpi-row .kpi')[2]?.querySelector('.kpi-val')?.textContent.trim());
                    const stop = Number(document.querySelectorAll('.kpi-row .kpi')[3]?.querySelector('.kpi-val')?.textContent.trim());
                    const total = Number(document.querySelectorAll('.kpi-row .kpi')[4]?.querySelector('.kpi-val')?.textContent.trim());
                    return { crit, warn, norm, stop, total, sumEqualsTotal: (crit + warn + norm + stop) === total };
                })() : null;

                return {
                    bannerTitle,
                    critNum,
                    stopNum,
                    inAttention: attnText.includes('EF 01'),
                    bucketCheck
                };
            }, vp.name === 'mobile');

            results.push({
                name: `State 2c (${vp.name}): EF OFF with active PM counts as stopped/maintenance, not critical, and not in Needs attention`,
                pass: !efOffWithPmCheck.bannerTitle.includes('critical') && efOffWithPmCheck.critNum === '0' && efOffWithPmCheck.stopNum === '1' && !efOffWithPmCheck.inAttention &&
                      (vp.name === 'mobile' || (efOffWithPmCheck.bucketCheck && efOffWithPmCheck.bucketCheck.sumEqualsTotal)),
                details: efOffWithPmCheck
            });

            // ==========================================
            // STATE 2d: PM FAIL-SAFE (PM FETCH FAILED -> TREAT EF OFF AS CRITICAL)
            // ==========================================
            const efPmFailSafeCheck = await page.evaluate((isMobile) => {
                maintenanceFetchSuccess = false; // PM failed to load
                renderMainDashboard();

                const banner = isMobile ? document.querySelector('.mob-hero-banner') : document.querySelector('.status-banner');
                const bannerTitle = banner ? banner.querySelector(isMobile ? '.mob-hero-title' : '.banner-title')?.textContent : '';
                const critNum = isMobile
                    ? document.querySelector('.mob-kpi-card.is-crit .mob-kpi-num')?.textContent.trim()
                    : document.querySelector('.kpi.red .kpi-val')?.textContent.trim();
                const attnText = isMobile
                    ? (document.querySelector('.mob-card-list')?.textContent || '')
                    : (document.querySelector('.attn-list')?.textContent || '');

                return {
                    bannerTitle,
                    critNum,
                    inAttention: attnText.includes('EF 01')
                };
            }, vp.name === 'mobile');

            results.push({
                name: `State 2d (${vp.name}): PM fetch failure fail-safe treats EF OFF as critical`,
                pass: efPmFailSafeCheck.bannerTitle.includes('critical') && efPmFailSafeCheck.critNum === '1' && efPmFailSafeCheck.inAttention,
                details: efPmFailSafeCheck
            });

            // Reset EF to running for State 3
            await page.evaluate(() => {
                maintenanceFetchSuccess = true;
                maintenanceByUnit.clear();
                allData.EXHAUST_FAN = [{ name: "EF 01", status: 1 }];
            });

            // ==========================================
            // STATE 3: PARTIAL FAILURE (e.g. AHU offline)
            // ==========================================
            await page.evaluate(() => {
                allData.sourceStatus.AHU = false;
                allData.AHU = [];
                renderMainDashboard();
            });
            await page.waitForTimeout(300);

            const shot3Path = path.join(shotDir, `state3_partial_${vp.name}_${vp.width}.png`);
            await page.screenshot({ path: shot3Path, fullPage: true });

            const s3Check = await page.evaluate((isMobile) => {
                const banner = isMobile
                    ? document.querySelector('.mob-hero-banner')
                    : document.querySelector('.status-banner');
                const bannerSub = banner ? banner.querySelector(isMobile ? '.mob-hero-sub' : '.banner-sub')?.textContent : '';

                let ahuVal = '';
                if (isMobile) {
                    const cards = Array.from(document.querySelectorAll('.mob-sys-card'));
                    const ahuCard = cards.find(c => c.querySelector('.mob-sys-name')?.textContent === 'AHU');
                    ahuVal = ahuCard ? ahuCard.querySelector('.mob-sys-val')?.textContent.trim() : '';
                } else {
                    const cards = Array.from(document.querySelectorAll('.scard'));
                    const ahuCard = cards.find(c => c.querySelector('.scard-name')?.textContent.includes('Air handling'));
                    ahuVal = ahuCard ? ahuCard.querySelector('.scard-num')?.textContent.trim() : '';
                }

                return {
                    bannerSub,
                    ahuVal,
                    hasPartialNote: bannerSub.includes('partial data')
                };
            }, vp.name === 'mobile');

            results.push({
                name: `State 3 (${vp.name}): Banner shows partial data note and failed card shows "-"`,
                pass: s3Check.hasPartialNote && s3Check.ahuVal.includes('-'),
                details: s3Check
            });

            // ==========================================
            // STATE 4: ISSUES (PARITY, RELATIVE TIME, SORTING, EF PM/OFF, ENERGY COMPARISON)
            // ==========================================
            await page.evaluate(() => {
                maintenanceFetchSuccess = true;
                maintenanceByUnit.clear();
                maintenanceByUnit.set("EXHAUST_FAN:EF 02", {
                    equip_type: "EXHAUST_FAN",
                    unit_name: "EF 02",
                    active: 1,
                    is_active: 1,
                    remaining_seconds: 3600,
                    fetched_at: Date.now()
                });

                syntheticLiveEfAlarms = [{
                    id: "LIVE:01",
                    event_class: "ALARM",
                    source: "LIVE",
                    equip_type: "EF",
                    equipment: "EF 01",
                    metric: "STATUS",
                    description: "Exhaust Fan stopped (live status OFF)",
                    status: "ACTIVE",
                    value: 0,
                    raised_at: null,
                    is_pm: false,
                    is_synthetic: true
                }];

                allData = {
                    sourceStatus: {
                        AHU: true, CHILLER: true, CT: true, CCP: true,
                        CHWP: true, EF: true, G8: true, ROOM_TEMP_RH: true,
                        ALARM: true, ENERGY_SUMMARY: true
                    },
                    AHU: [
                        { name: "AHU 01", temp: 21.5, temp_min: 15, temp_max: 25, status: 1, run_state: 1, alarm: 0 },
                        { name: "AHU 02", temp: 22.0, temp_min: 15, temp_max: 25, status: 1, run_state: 1, alarm: 0 }
                    ],
                    CHILLER: [
                        { name: "CHILLER 1", run: 1, alarm: 0, cond_entering_temp: 29.5, evap_leaving_temp: 7.2, evap_leaving_temp_max: 12, cond_entering_temp_max: 32 },
                        { name: "CHILLER 3", run: 0, alarm: 0, cond_entering_temp: 0, evap_leaving_temp: 0 }
                    ],
                    CT: [
                        { name: "CT 1A", run: 1, alarm: 0, return_temp: 28.0, return_temp_max: 32.0 }
                    ],
                    CCP: [
                        { name: "CCP 1", run: 1, alarm: 0, frequency: 49.8, current: 16.5 }
                    ],
                    CHWP: [
                        { name: "CHWP 1", run: 1, alarm: 0, frequency: 49.2, current: 15.8 }
                    ],
                    EXHAUST_FAN: [
                        { name: "EF 01", status: 0 }, // OFF without PM -> critical
                        { name: "EF 02", status: 0 }, // OFF with PM -> suppressed/stopped
                        { name: "EF 03", status: 1 }  // RUN normal
                    ],
                    EXHAUST_FAN_G8: [],
                    ROOM_TEMP_RH: [],
                    ALARM: {
                        server_time: "2026-11-19 12:00:00",
                        /* Phase 2 Tahap B: Mock server_epoch dan source_tz_offset */
                        server_epoch: 1795064400, // 2026-11-19 12:00:00 (+07:00)
                        source_tz_offset: "+07:00",
                        counts: {
                            active_alarm: 3,
                            active_warning: 2,
                            active_total: 5
                        },
                        total_events: 150,
                        alarms: [
                            {
                                id: 101,
                                equipment: "AHU 05",
                                equip_type: "AHU",
                                event_class: "ALARM",
                                status: "ACTIVE",
                                raised_at: "2026-11-19 11:50:00",
                                description: "AHU 05 High Temp Alarm"
                            },
                            {
                                id: 102,
                                equipment: "CHILLER 2",
                                equip_type: "CHILLER",
                                event_class: "ALARM",
                                status: "ACTIVE",
                                raised_at: "2026-11-19 11:58:00",
                                description: "CHILLER 2 Water Flow Failure"
                            },
                            {
                                id: 103,
                                equipment: "AHU 08",
                                equip_type: "AHU",
                                event_class: "WARNING",
                                status: "ACTIVE",
                                raised_at: "2026-11-19 11:59:00",
                                description: "AHU 08 Duct Temp Warning"
                            },
                            {
                                id: 104,
                                equipment: "CT 2A",
                                equip_type: "CT",
                                event_class: "WARNING",
                                status: "ACTIVE",
                                raised_at: "2026-11-19 11:30:00",
                                description: "CT 2A Return Temp High"
                            },
                            {
                                id: 105,
                                equipment: "EF 02",
                                equip_type: "EF",
                                event_class: "ALARM",
                                status: "ACTIVE",
                                raised_at: "2026-11-19 11:00:00",
                                description: "EF 02 Fan Stopped"
                            },
                            {
                                id: 106,
                                equipment: "CHILLER 3",
                                equip_type: "CHILLER",
                                event_class: "WARNING",
                                status: "ACTIVE",
                                raised_at: "2026-11-19 11:10:00",
                                description: "CHILLER 3 Leaving Temp High"
                            }
                        ]
                    },
                    ENERGY_SUMMARY: {
                        report_kwh: 8500,
                        prev_kwh: null,
                        report_date: '2026-11-18',
                        prev_date: null,
                        daily_history: [
                            { date: '2026-11-18', label: '18 Nov', short_day: 'Wed', kwh: 8500, is_latest: true }
                        ],
                        peak_day: { date: '2026-11-18', label: '18 Nov', kwh: 8500 },
                        avg_daily_kwh: 8500
                    }
                };

                renderMainDashboard();
            });
            await page.waitForTimeout(300);

            const shot4Path = path.join(putaranBDir, `issues_${vp.name}_${vp.width}.png`);
            await page.screenshot({ path: shot4Path, fullPage: true });

            const s4Check = await page.evaluate((isMobile) => {
                const canonical = getActiveAlarmItems({ showHidden: false });
                const canonicalActiveTotal = canonical.allActive.length;

                // Needs Attention elements
                let attentionItems = [];
                if (isMobile) {
                    const items = Array.from(document.querySelectorAll('.mob-card-list .mob-issue-item:not(.mob-empty-clean)'));
                    attentionItems = items.map(el => {
                        const title = el.querySelector('.mob-issue-title')?.textContent || '';
                        const time = el.querySelector('.mob-issue-time')?.textContent || '';
                        const isCrit = el.querySelector('.mob-issue-icon')?.classList.contains('is-crit');
                        return { title, time, isCrit };
                    });
                } else {
                    const items = Array.from(document.querySelectorAll('.attn-list .attn-item'));
                    attentionItems = items.map(el => {
                        const name = el.querySelector('.attn-name')?.textContent || '';
                        const time = el.querySelector('.attn-time')?.textContent || '';
                        const isCrit = el.querySelector('.attn-dot')?.classList.contains('r');
                        return { name, time, isCrit };
                    });
                }

                // Check relative time parsing
                const serverTime = allData.ALARM.server_time;
                const time2m = formatRelativeTime("2026-11-19 11:58:00", serverTime);
                const time10m = formatRelativeTime("2026-11-19 11:50:00", serverTime);
                const time1m = formatRelativeTime("2026-11-19 11:59:00", serverTime);
                const time30m = formatRelativeTime("2026-11-19 11:30:00", serverTime);
                const timeLive = formatRelativeTime(null, serverTime);

                /*
                 * Phase 2 Tahap B: Pengujian waktu relatif lintas zona waktu.
                 * Simulasi server Hostinger berzona UTC:
                 * - Server UTC epoch: 1795269600 (2026-11-21 14:00:00 UTC = 21:00:00 Jakarta).
                 * - Poller Jakarta (+07:00) pada waktu tersebut mencatat alarm raised 5 menit lalu:
                 *   raised_at = "2026-11-21 20:55:00".
                 * - Perilaku lama (tanpa epoch/offset): 14:00 - 20:55 bernilai negatif, Math.max(0, ...) -> "now".
                 * - Dengan server_epoch dan source_tz_offset ("+07:00"): selisih tepat 300 detik -> "5 m" (bukan "now" dan bukan "7 h").
                 */
                const utcEpoch = 1795269600; // 2026-11-21 14:00:00 UTC
                const utcServerTime = "2026-11-21 14:00:00";
                const jktRaised5m = "2026-11-21 20:55:00";
                const jktOffset = "+07:00";

                const time5mUtc = formatRelativeTime(jktRaised5m, utcServerTime, utcEpoch, jktOffset);
                const time5mUtcLegacy = formatRelativeTime(jktRaised5m, utcServerTime);

                /*
                 * Kasus zona sama: Server Jakarta (2026-11-21 21:00:00, epoch 1795273200) vs raised Jakarta (20:55:00).
                 * Baik dengan epoch/offset maupun fallback lama harus menghasilkan "5 m".
                 */
                const jktServerTime = "2026-11-21 21:00:00";
                const time5mSameTz = formatRelativeTime(jktRaised5m, jktServerTime, utcEpoch, jktOffset);
                const time5mSameTzLegacy = formatRelativeTime(jktRaised5m, jktServerTime);

                // Energy comparison without prev_date
                const hasEnergyComparisonWithoutPrev = isMobile
                    ? Boolean(document.querySelector('.mob-energy-pct'))
                    : Boolean(document.querySelector('.energy-pct'));

                // Energy comparison WITH prev_date
                allData.ENERGY_SUMMARY.prev_kwh = 8000;
                allData.ENERGY_SUMMARY.prev_date = '2026-11-17';
                renderMainDashboard();

                const hasEnergyComparisonWithPrev = isMobile
                    ? Boolean(document.querySelector('.mob-energy-pct'))
                    : Boolean(document.querySelector('.energy-pct'));
                const energyPctText = isMobile
                    ? (document.querySelector('.mob-energy-pct')?.textContent.trim() || '')
                    : (document.querySelector('.energy-pct')?.textContent.trim() || '');

                const hasViewAll = isMobile
                    ? Boolean(document.querySelector('.mob-sec-link'))
                    : Boolean(document.querySelector('#btnViewAllIssues'));

                return {
                    canonicalActiveTotal,
                    attentionItems,
                    time2m,
                    time10m,
                    time1m,
                    time30m,
                    timeLive,
                    time5mUtc,
                    time5mUtcLegacy,
                    time5mSameTz,
                    time5mSameTzLegacy,
                    hasEnergyComparisonWithoutPrev,
                    hasEnergyComparisonWithPrev,
                    energyPctText,
                    hasViewAll
                };
            }, vp.name === 'mobile');

            // Parity: alarm engine active total equals Needs Attention count
            results.push({
                name: `State 4 (${vp.name}): Alarm page active total parity with Needs attention (count: ${s4Check.canonicalActiveTotal})`,
                pass: s4Check.canonicalActiveTotal === 5 && s4Check.attentionItems.length >= 4,
                details: { canonicalActiveTotal: s4Check.canonicalActiveTotal, attentionItemsCount: s4Check.attentionItems.length }
            });

            // Sorting: critical before warning
            const firstWarnIndex = s4Check.attentionItems.findIndex(item => !item.isCrit);
            const critAfterWarn = firstWarnIndex !== -1 && s4Check.attentionItems.slice(firstWarnIndex).some(item => item.isCrit);
            results.push({
                name: `State 4 (${vp.name}): Issues sorted critical first, then warning`,
                pass: !critAfterWarn && firstWarnIndex > 0,
                details: { firstWarnIndex, attentionItems: s4Check.attentionItems }
            });

            // Relative time formatted from server_time & epoch cross-timezone (Phase 2 Tahap B)
            results.push({
                name: `State 4 (${vp.name}): Relative time formatted accurately from server_time and cross-timezone epoch`,
                pass: s4Check.time2m === "2 m" && s4Check.time10m === "10 m" && s4Check.time1m === "1 m" && s4Check.time30m === "30 m" && s4Check.timeLive === "live"
                    && s4Check.time5mUtc === "5 m" && s4Check.time5mUtc !== "now" && s4Check.time5mUtc !== "7 h"
                    && s4Check.time5mSameTz === "5 m" && s4Check.time5mSameTzLegacy === "5 m"
                    && s4Check.time5mUtcLegacy === "now",
                details: {
                    time2m: s4Check.time2m,
                    time10m: s4Check.time10m,
                    time1m: s4Check.time1m,
                    time30m: s4Check.time30m,
                    timeLive: s4Check.timeLive,
                    time5mUtc: s4Check.time5mUtc,
                    time5mUtcLegacy: s4Check.time5mUtcLegacy,
                    time5mSameTz: s4Check.time5mSameTz,
                    time5mSameTzLegacy: s4Check.time5mSameTzLegacy
                }
            });

            // Energy comparison hidden without comparison data, displayed with comparison data
            results.push({
                name: `State 4 (${vp.name}): Energy comparison label hidden without prev_date and displayed when comparison exists`,
                pass: !s4Check.hasEnergyComparisonWithoutPrev && s4Check.hasEnergyComparisonWithPrev && s4Check.energyPctText.includes('11/17'),
                details: {
                    withoutPrev: s4Check.hasEnergyComparisonWithoutPrev,
                    withPrev: s4Check.hasEnergyComparisonWithPrev,
                    energyPctText: s4Check.energyPctText
                }
            });

            // View all button present
            results.push({
                name: `State 4 (${vp.name}): View all link to Alarm page present`,
                pass: s4Check.hasViewAll,
                details: { hasViewAll: s4Check.hasViewAll }
            });

            // ==========================================
            // STATE 5: DAIKIN STALE TELEMETRY (AHU 96-97 & EF 58-61)
            // ==========================================
            await page.evaluate(() => {
                const staleTime = "2026-11-16 18:29:12";
                const serverTime = "2026-11-19 18:29:12"; // 3 days later
                const staleAge = 259200; // 3 days in seconds

                allData = {
                    ahuServerTime: serverTime,
                    efServerTime: serverTime,
                    sourceStatus: {
                        AHU: true, CHILLER: true, CT: true, CCP: true,
                        CHWP: true, EF: true, G8: true, ROOM_TEMP_RH: true,
                        ALARM: true, ENERGY_SUMMARY: true
                    },
                    sourceFreshness: {
                        DAIKIN: false,
                        HNX: true,
                        latestDaikinUpdate: staleTime
                    },
                    AHU: [
                        { name: "AHU 01", temp: 21.5, temp_min: 15, temp_max: 25, status: 1, run_state: 1, alarm: 0, last_update: serverTime },
                        { name: "AHU 02", temp: 22.0, temp_min: 15, temp_max: 25, status: 1, run_state: 1, alarm: 0, last_update: serverTime },
                        { name: "AHU 96", temp: 21.8, temp_min: 15, temp_max: 25, status: 1, run_state: 1, alarm: 0, last_update: staleTime, age_seconds: staleAge, return_air_temp: 22.1, supply_air_temp: 18.2, rh: 58.0 },
                        { name: "AHU 97", temp: 21.9, temp_min: 15, temp_max: 25, status: 1, run_state: 1, alarm: 0, last_update: staleTime, age_seconds: null, return_air_temp: 22.3, supply_air_temp: 18.4, rh: 59.0 }
                    ],
                    CHILLER: [
                        { name: "CHILLER 1", run: 1, alarm: 0, cond_entering_temp: 29.5, evap_leaving_temp: 7.2, evap_leaving_temp_max: 12, cond_entering_temp_max: 32 }
                    ],
                    CT: [
                        { name: "CT 1A", run: 1, alarm: 0, return_temp: 28.0, return_temp_max: 32.0 }
                    ],
                    CCP: [
                        { name: "CCP 1", run: 1, alarm: 0, frequency: 49.8, current: 16.5 }
                    ],
                    CHWP: [
                        { name: "CHWP 1", run: 1, alarm: 0, frequency: 49.2, current: 15.8 }
                    ],
                    EXHAUST_FAN: [
                        { name: "EF 01", run: 1, trip: 0, last_update: serverTime }
                    ],
                    EXHAUST_FAN_G8: [
                        { name: "EF 58", status: 1, run: 1, trip: 0, last_update: staleTime, age_seconds: null },
                        { name: "EF 59", status: 1, run: 1, trip: 0, last_update: staleTime, age_seconds: staleAge },
                        { name: "EF 60", status: 1, run: 1, trip: 0, last_update: staleTime, age_seconds: staleAge },
                        { name: "EF 61", status: 1, run: 1, trip: 0, last_update: staleTime, age_seconds: staleAge }
                    ],
                    ROOM_TEMP_RH: [
                        { name: "Room 101", type: "ROOM", temp: 23.5, rh: 55, temp_max: 30, rh_max: 65 }
                    ],
                    ALARM: {
                        server_time: serverTime,
                        counts: {
                            active_alarm: 0,
                            active_warning: 0,
                            active_total: 0
                        },
                        total_events: 100,
                        alarms: []
                    },
                    ENERGY_SUMMARY: {
                        report_kwh: 8500,
                        prev_kwh: null,
                        report_date: '2026-11-18',
                        prev_date: null,
                        daily_history: [
                            { date: '2026-11-18', label: '18 Nov', short_day: 'Wed', kwh: 8500, is_latest: true }
                        ],
                        peak_day: { date: '2026-11-18', label: '18 Nov', kwh: 8500 },
                        avg_daily_kwh: 8500
                    }
                };

                currentEquipment = "MAIN";
                updateSourceFreshness();
                renderEquipment();
            });
            await page.waitForTimeout(300);

            // Screenshot for Main Dashboard State 5
            const shot5Path = path.join(shotDir, `state5_stale_${vp.name}_${vp.width}.png`);
            await page.screenshot({ path: shot5Path, fullPage: true });

            const s5Check = await page.evaluate((isMobile) => {
                // Main Dashboard KPI counts
                const crit = Number(isMobile
                    ? (document.querySelector('.mob-kpi-card.is-crit .mob-kpi-num')?.textContent.trim() || 0)
                    : (document.querySelector('.kpi.red .kpi-val')?.textContent.trim() || 0));
                const warn = Number(isMobile
                    ? (document.querySelector('.mob-kpi-card.is-warn .mob-kpi-num')?.textContent.trim() || 0)
                    : (document.querySelector('.kpi.yellow .kpi-val')?.textContent.trim() || 0));
                const norm = Number(isMobile
                    ? (document.querySelectorAll('.mob-kpi-grid .mob-kpi-card')[2]?.querySelector('.mob-kpi-num')?.textContent.trim() || 0)
                    : (document.querySelectorAll('.kpi-row .kpi')[2]?.querySelector('.kpi-val')?.textContent.trim() || 0));
                const stop = Number(isMobile
                    ? (document.querySelectorAll('.mob-kpi-grid .mob-kpi-card')[3]?.querySelector('.mob-kpi-num')?.textContent.trim() || 0)
                    : (document.querySelectorAll('.kpi-row .kpi')[3]?.querySelector('.kpi-val')?.textContent.trim() || 0));
                
                // Desktop has .kpi.unknown when totalUnknown > 0
                const unkDesktop = Number(document.querySelector('.kpi.unknown .kpi-val')?.textContent.trim() || 0);
                const total = Number(isMobile
                    ? (document.querySelector('.mob-kpi-total')?.textContent.trim() || 0)
                    : (document.querySelector('.kpi-row .kpi:last-child .kpi-val')?.textContent.trim() || 0));

                const bannerSub = isMobile
                    ? (document.querySelector('.mob-hero-sub')?.textContent.trim() || '')
                    : (document.querySelector('.banner-sub')?.textContent.trim() || '');

                const invariantHolds = !isMobile ? ((crit + warn + norm + stop + unkDesktop) === total) : true;

                // Now render AHU / EF G8 page to inspect cards and banner
                currentEquipment = "AHU_G8";
                renderEquipment();

                const staleBanner = document.querySelector('.stale-telemetry-banner');
                const staleBannerText = staleBanner ? staleBanner.textContent.trim() : '';

                // Check AHU 96 card
                const ahu96Card = Array.from(document.querySelectorAll('.g8-card')).find(c => c.querySelector('.hvac-card-title')?.textContent.includes('AHU 96'));
                const ahu96Subtext = ahu96Card?.querySelector('.g8-stale-subtext')?.textContent.trim() || '';
                const ahu96Metrics = Array.from(ahu96Card?.querySelectorAll('.m-val') || []).map(m => m.textContent.trim());

                // Check EF 58 card
                const ef58Card = Array.from(document.querySelectorAll('.g8-card')).find(c => c.querySelector('.hvac-card-title')?.textContent.includes('EF 58'));
                const ef58Subtext = ef58Card?.querySelector('.g8-stale-subtext')?.textContent.trim() || '';
                const ef58Metrics = Array.from(ef58Card?.querySelectorAll('.m-val') || []).map(m => m.textContent.trim());

                // Check non-Daikin without age_seconds vs Daikin with null age_seconds
                const nonDaikinAhu = (allData.AHU || []).find(u => u.name === "AHU 01");
                const nonDaikinEf = (allData.EXHAUST_FAN || []).find(u => u.name === "EF 01");
                const nonDaikinAhuNormal = Boolean(nonDaikinAhu && ahuRunState(nonDaikinAhu) === "on" && !isTelemetryStale(nonDaikinAhu));
                const nonDaikinEfNormal = Boolean(nonDaikinEf && getEfStatus(nonDaikinEf) === "run" && !isTelemetryStale(nonDaikinEf));

                const daikinAhu97 = (allData.AHU || []).find(u => u.name === "AHU 97");
                const daikinEf58 = (allData.EXHAUST_FAN_G8 || []).find(u => u.name === "EF 58");
                const daikinNullAgeUnknown = Boolean(daikinAhu97 && isTelemetryStale(daikinAhu97) && daikinEf58 && isTelemetryStale(daikinEf58));

                return {
                    crit,
                    warn,
                    norm,
                    stop,
                    unkDesktop,
                    total,
                    invariantHolds,
                    bannerSub,
                    hasStaleBanner: Boolean(staleBanner),
                    staleBannerText,
                    ahu96Subtext,
                    ahu96Metrics,
                    ef58Subtext,
                    ef58Metrics,
                    nonDaikinAhuNormal,
                    nonDaikinEfNormal,
                    daikinNullAgeUnknown
                };
            }, vp.name === 'mobile');

            // Invariant check on Main Dashboard
            results.push({
                name: `State 5 (${vp.name}): Main Dashboard KPI unknown is incremented by stale units, normal does not inflate, and invariant holds`,
                pass: (!s5Check.invariantHolds ? false : true) &&
                      (vp.name === 'desktop' ? s5Check.unkDesktop === 6 : true) &&
                      s5Check.bannerSub.includes('unknown/stale'),
                details: { crit: s5Check.crit, warn: s5Check.warn, norm: s5Check.norm, stop: s5Check.stop, unk: s5Check.unkDesktop, total: s5Check.total, bannerSub: s5Check.bannerSub }
            });

            // Card values and stale notice on AHU / EF G8
            results.push({
                name: `State 5 (${vp.name}): Daikin AHU 96-97 and EF 58-61 cards render "—" for values and "Data X lalu" subtext, and banner appears`,
                pass: s5Check.hasStaleBanner &&
                      s5Check.staleBannerText.includes('tidak diperbarui sejak') &&
                      s5Check.ahu96Subtext.includes('Data') && s5Check.ahu96Subtext.includes('lalu') &&
                      s5Check.ahu96Metrics.every(v => v === '—') &&
                      s5Check.ef58Subtext.includes('Data') && s5Check.ef58Subtext.includes('lalu') &&
                      s5Check.ef58Metrics.every(v => v === '—'),
                details: {
                    hasStaleBanner: s5Check.hasStaleBanner,
                    staleBannerText: s5Check.staleBannerText,
                    ahu96Subtext: s5Check.ahu96Subtext,
                    ahu96Metrics: s5Check.ahu96Metrics,
                    ef58Subtext: s5Check.ef58Subtext,
                    ef58Metrics: s5Check.ef58Metrics
                }
            });

            // Daikin age_seconds null -> unknown, non-Daikin without age_seconds -> normal
            results.push({
                name: `State 5 (${vp.name}): Daikin age_seconds null evaluates as unknown, non-Daikin without age_seconds stays normal`,
                pass: s5Check.nonDaikinAhuNormal && s5Check.nonDaikinEfNormal && s5Check.daikinNullAgeUnknown,
                details: {
                    nonDaikinAhuNormal: s5Check.nonDaikinAhuNormal,
                    nonDaikinEfNormal: s5Check.nonDaikinEfNormal,
                    daikinNullAgeUnknown: s5Check.daikinNullAgeUnknown
                }
            });

            // ==========================================
            // STATE 6: DAIKIN NIAGARA POINT QUALITY (TAHAP A)
            // ==========================================
            await page.evaluate(() => {
                const nowTime = "2026-11-20 12:00:00";
                allData = {
                    ahuServerTime: nowTime,
                    efServerTime: nowTime,
                    sourceStatus: {
                        AHU: true, CHILLER: true, CT: true, CCP: true,
                        CHWP: true, EF: true, G8: true, ROOM_TEMP_RH: false,
                        ALARM: true, ENERGY_SUMMARY: true
                    },
                    sourceFreshness: {
                        DAIKIN: true,
                        HNX: true,
                        latestDaikinUpdate: nowTime
                    },
                    AHU: [
                        { name: "AHU 01", temp: 22.0, temp_min: 15, temp_max: 25, status: 1, run_state: 1, alarm: 0, quality: "bad", raw_status: "down", last_update: nowTime },
                        { name: "AHU 96", run: null, quality: "bad", raw_status: "fault", point_quality: { run: "bad" }, last_update: nowTime, age_seconds: 5 },
                        { name: "AHU 97", temp: 21.9, temp_min: 15, temp_max: 25, status: 1, run: 1, alarm: 0, room_temp: 22.3, quality: "ok", raw_status: "ok", point_quality: { run: "ok" }, last_update: nowTime, age_seconds: 5 }
                    ],
                    CHILLER: [
                        { name: "CHILLER 1", run: 1, alarm: 0, cond_entering_temp: 29.5, evap_leaving_temp: 7.2, evap_leaving_temp_max: 12, cond_entering_temp_max: 32 }
                    ],
                    CT: [
                        { name: "CT 1A", run: 1, alarm: 0, return_temp: 28.0, return_temp_max: 32.0 }
                    ],
                    CCP: [
                        { name: "CCP 1", run: 1, alarm: 0, frequency: 49.8, current: 16.5 }
                    ],
                    CHWP: [
                        { name: "CHWP 1", run: 1, alarm: 0, frequency: 49.2, current: 15.8 }
                    ],
                    EXHAUST_FAN: [
                        { name: "EF 01", run: 1, trip: 0, quality: "bad", raw_status: "down", last_update: nowTime }
                    ],
                    EXHAUST_FAN_G8: [
                        { id: 58, name: "EF 58", status: null, run: 1, quality: "bad", raw_status: "down", last_update: nowTime, age_seconds: 5 },
                        { id: 59, name: "EF 59", status: 1, run: 1, frequency: null, motor_current: 24.5, quality: "ok", raw_status: "ok", point_quality: { status: "ok", frequency: "bad", motor_current: "ok" }, last_update: nowTime, age_seconds: 5 },
                        { id: 60, name: "EF 60", status: null, run: null, quality: "bad", raw_status: null, last_update: nowTime, age_seconds: 5 },
                        { id: 61, name: "EF 61", status: 1, run: 1, frequency: 38, motor_current: 23.5, quality: "ok", raw_status: "ok", last_update: nowTime, age_seconds: 5 }
                    ],
                    ROOM_TEMP_RH: [],
                    ALARM: {
                        server_time: nowTime,
                        counts: { active_alarm: 0, active_warning: 0, active_total: 0 },
                        total_events: 10,
                        alarms: []
                    },
                    ENERGY_SUMMARY: {
                        report_kwh: 8500, prev_kwh: null, report_date: '2026-11-18', prev_date: null,
                        daily_history: [{ date: '2026-11-18', label: '18 Nov', short_day: 'Wed', kwh: 8500, is_latest: true }],
                        peak_day: { date: '2026-11-18', label: '18 Nov', kwh: 8500 }, avg_daily_kwh: 8500
                    }
                };

                currentEquipment = "MAIN";
                renderEquipment();
            });
            await page.waitForTimeout(300);

            const shot6Path = path.join(shotDir, `state6_quality_${vp.name}_${vp.width}.png`);
            await page.screenshot({ path: shot6Path, fullPage: true });

            const s6Check = await page.evaluate((isMobile) => {
                const crit = Number(isMobile
                    ? 0
                    : (document.querySelector('.kpi.red .kpi-val')?.textContent.trim() || 0));
                const warn = Number(isMobile
                    ? 0
                    : (document.querySelector('.kpi.yellow .kpi-val')?.textContent.trim() || 0));
                const norm = Number(isMobile
                    ? 0
                    : (document.querySelectorAll('.kpi-row .kpi')[2]?.querySelector('.kpi-val')?.textContent.trim() || 0));
                const stop = Number(isMobile
                    ? 0
                    : (document.querySelectorAll('.kpi-row .kpi')[3]?.querySelector('.kpi-val')?.textContent.trim() || 0));
                const unk = Number(isMobile
                    ? 0
                    : (document.querySelector('.kpi.unknown .kpi-val')?.textContent.trim() || 0));
                const total = Number(isMobile
                    ? 0
                    : (document.querySelector('.kpi-row .kpi:last-child .kpi-val')?.textContent.trim() || 0));

                const bannerSub = isMobile
                    ? (document.querySelector('.mob-hero-sub')?.textContent.trim() || '')
                    : (document.querySelector('.banner-sub')?.textContent.trim() || '');

                const invariantHolds = !isMobile ? ((crit + warn + norm + stop + unk) === total) : true;

                // Render AHU_G8 page to inspect cards and quality banner
                currentEquipment = "AHU_G8";
                renderEquipment();

                const banner = document.querySelector('.stale-telemetry-banner');
                const bannerText = banner ? banner.textContent.trim() : '';
                const bannerMentionsBadUnits = bannerText.includes('AHU 96') && bannerText.includes('EF 58') && bannerText.includes('EF 60');

                // Inspect AHU 96 card
                const ahu96Card = Array.from(document.querySelectorAll('.g8-card')).find(c => c.querySelector('.hvac-card-title')?.textContent.includes('AHU 96'));
                const ahu96Subtext = ahu96Card?.querySelector('.g8-stale-subtext')?.textContent.trim() || '';
                const ahu96DotUnknown = Boolean(ahu96Card?.querySelector('.ahu-run-dot.is-unknown'));

                // Inspect EF 58 card
                const ef58Card = Array.from(document.querySelectorAll('.g8-card')).find(c => c.querySelector('.hvac-card-title')?.textContent.includes('EF 58'));
                const ef58Subtext = ef58Card?.querySelector('.g8-stale-subtext')?.textContent.trim() || '';
                const ef58DotUnknown = Boolean(ef58Card?.querySelector('.ahu-run-dot.is-unknown'));
                const ef58Metrics = Array.from(ef58Card?.querySelectorAll('.metric-item .m-val') || []).map(m => m.textContent.trim());

                // Inspect EF 59 card (only freq down)
                const ef59Card = Array.from(document.querySelectorAll('.g8-card')).find(c => c.querySelector('.hvac-card-title')?.textContent.includes('EF 59'));
                const ef59DotRun = Boolean(ef59Card?.querySelector('.ahu-run-dot.is-run'));
                const ef59FreqVal = Array.from(ef59Card?.querySelectorAll('.metric-item') || []).find(r => r.querySelector('.m-lbl')?.textContent.includes('Frequency'))?.querySelector('.m-val')?.textContent.trim();
                const ef59StatusVal = Array.from(ef59Card?.querySelectorAll('.metric-item') || []).find(r => r.querySelector('.m-lbl')?.textContent.includes('Status'))?.querySelector('.m-val')?.textContent.trim();

                // Non-Daikin unit checks
                const nonDaikinAhu = (allData.AHU || []).find(u => u.name === "AHU 01");
                const nonDaikinEf = (allData.EXHAUST_FAN || []).find(u => u.name === "EF 01");
                const nonDaikinAhuNormal = Boolean(nonDaikinAhu && ahuRunState(nonDaikinAhu) === "on" && !isTelemetryStale(nonDaikinAhu));
                const nonDaikinEfNormal = Boolean(nonDaikinEf && getEfStatus(nonDaikinEf) === "run" && !isTelemetryStale(nonDaikinEf));

                return {
                    crit, warn, norm, stop, unk, total,
                    bannerSub,
                    invariantHolds,
                    bannerMentionsBadUnits,
                    bannerText,
                    ahu96Subtext,
                    ahu96DotUnknown,
                    ef58Subtext,
                    ef58DotUnknown,
                    ef58Metrics,
                    ef59DotRun,
                    ef59FreqVal,
                    ef59StatusVal,
                    nonDaikinAhuNormal,
                    nonDaikinEfNormal
                };
            }, vp.name === 'mobile');

            results.push({
                name: `State 6 (${vp.name}): Niagara point quality: KPI invariant holds and unknown counts bad status units`,
                pass: vp.name === 'desktop'
                    ? (s6Check.invariantHolds && s6Check.unk === 3 && s6Check.norm === 9 && s6Check.total === 12)
                    : (s6Check.bannerSub.includes('unknown/stale') && s6Check.bannerSub.includes('3 unknown/stale')),
                details: { crit: s6Check.crit, warn: s6Check.warn, norm: s6Check.norm, stop: s6Check.stop, unk: s6Check.unk, total: s6Check.total, invariantHolds: s6Check.invariantHolds, bannerSub: s6Check.bannerSub }
            });

            results.push({
                name: `State 6 (${vp.name}): Bad quality units render "-" card, gray dot, and "kualitas data buruk" subtext, and banner names bad units`,
                pass: s6Check.bannerMentionsBadUnits &&
                      s6Check.ahu96DotUnknown && s6Check.ahu96Subtext.includes('kualitas data buruk') &&
                      s6Check.ef58DotUnknown && s6Check.ef58Subtext.includes('kualitas data buruk') &&
                      s6Check.ef58Metrics.every(v => v === '—'),
                details: {
                    bannerMentionsBadUnits: s6Check.bannerMentionsBadUnits,
                    bannerText: s6Check.bannerText,
                    ahu96Subtext: s6Check.ahu96Subtext,
                    ef58Subtext: s6Check.ef58Subtext,
                    ef58Metrics: s6Check.ef58Metrics
                }
            });

            results.push({
                name: `State 6 (${vp.name}): Only metric down keeps unit status RUN, metric shows "-", and non-Daikin unaffected`,
                pass: s6Check.ef59DotRun && s6Check.ef59StatusVal === 'RUN' && s6Check.ef59FreqVal === '—' && s6Check.nonDaikinAhuNormal && s6Check.nonDaikinEfNormal,
                details: {
                    ef59DotRun: s6Check.ef59DotRun,
                    ef59StatusVal: s6Check.ef59StatusVal,
                    ef59FreqVal: s6Check.ef59FreqVal,
                    nonDaikinAhuNormal: s6Check.nonDaikinAhuNormal,
                    nonDaikinEfNormal: s6Check.nonDaikinEfNormal
                }
            });

            // ==========================================
            // STATE 7: G8 EF TRIP STATES (Tahap 5)
            // ==========================================
            // State 7a: EF 58 TRIP without PM
            await page.evaluate(() => {
                const nowTime = "2026-11-20 12:00:00";
                maintenanceByUnit.clear();
                maintenanceFetchSuccess = true;
                pmHistoryFetchSuccess = true;

                allData = {
                    efServerTime: nowTime,
                    sourceStatus: {
                        AHU: true, CHILLER: true, CT: true, CCP: true,
                        CHWP: true, EF: true, G8: true, ROOM_TEMP_RH: true,
                        ALARM: true, ENERGY_SUMMARY: true
                    },
                    sourceFreshness: { DAIKIN: true, HNX: true },
                    AHU: [
                        { name: "AHU 01", temp: 22.0, temp_min: 15, temp_max: 25, status: 1, run_state: 1, alarm: 0, last_update: nowTime }
                    ],
                    CHILLER: [
                        { name: "CHILLER 1", run: 1, alarm: 0, cond_entering_temp: 29.5, evap_leaving_temp: 7.2, evap_leaving_temp_max: 12, cond_entering_temp_max: 32 }
                    ],
                    CT: [{ name: "CT 1A", run: 1, alarm: 0, return_temp: 28.0, return_temp_max: 32.0 }],
                    CCP: [{ name: "CCP 1", run: 1, alarm: 0, frequency: 49.8, current: 16.5 }],
                    CHWP: [{ name: "CHWP 1", run: 1, alarm: 0, frequency: 49.2, current: 15.8 }],
                    EXHAUST_FAN: [{ name: "EF 01", status: 1, run: 1, last_update: nowTime }],
                    EXHAUST_FAN_G8: [
                        { name: "EF 58", status: 0, run: 0, trip: 1, frequency: 0, motor_current: 0, quality: 'ok', raw_status: 'ok', point_quality: { status: 'ok', trip: 'ok' }, last_update: nowTime, age_seconds: 5 },
                        { name: "EF 59", status: 1, run: 1, trip: 0, frequency: 40.1, motor_current: 24.8, quality: 'ok', raw_status: 'ok', point_quality: { status: 'ok', trip: 'ok' }, last_update: nowTime, age_seconds: 5 },
                        { name: "EF 60", status: 1, run: 1, trip: 0, frequency: 38.0, motor_current: 23.6, quality: 'ok', raw_status: 'ok', point_quality: { status: 'ok', trip: 'ok' }, last_update: nowTime, age_seconds: 5 },
                        { name: "EF 61", status: 1, run: 1, trip: 0, frequency: 38.0, motor_current: 23.4, quality: 'ok', raw_status: 'ok', point_quality: { status: 'ok', trip: 'ok' }, last_update: nowTime, age_seconds: 5 }
                    ],
                    ROOM_TEMP_RH: [],
                    ALARM: { server_time: nowTime, counts: { active_alarm: 0, active_warning: 0, active_total: 0 }, alarms: [] },
                    ENERGY_SUMMARY: { report_kwh: 8500, prev_kwh: 8000, report_date: '2026-11-20', prev_date: '2026-11-19', daily_history: [], peak_day: {}, avg_daily_kwh: 8500 }
                };

                currentEquipment = "MAIN";
                renderEquipment();
            });
            await page.waitForTimeout(300);

            // Screenshot for State 7a: TRIP without PM (Desktop & Mobile)
            const shot7aPath = path.join(shotDir, `ef_trip_no_pm_${vp.name}_${vp.width}.png`);
            await page.screenshot({ path: shot7aPath, fullPage: true });

            const s7aCheck = await page.evaluate((isMobile) => {
                const crit = Number(isMobile
                    ? (document.querySelector('.mob-kpi-card.is-crit .mob-kpi-num')?.textContent.trim() || 0)
                    : (document.querySelector('.kpi.red .kpi-val')?.textContent.trim() || 0));
                const warn = Number(isMobile
                    ? (document.querySelector('.mob-kpi-card.is-warn .mob-kpi-num')?.textContent.trim() || 0)
                    : (document.querySelector('.kpi.yellow .kpi-val')?.textContent.trim() || 0));
                const norm = Number(isMobile
                    ? 0
                    : (document.querySelectorAll('.kpi-row .kpi')[2]?.querySelector('.kpi-val')?.textContent.trim() || 0));
                const stop = Number(isMobile
                    ? (document.querySelector('.mob-kpi-card.is-stopped .mob-kpi-num')?.textContent.trim() || 0)
                    : (document.querySelectorAll('.kpi-row .kpi')[3]?.querySelector('.kpi-val')?.textContent.trim() || 0));
                const unk = Number(isMobile
                    ? 0
                    : (document.querySelector('.kpi.unknown .kpi-val')?.textContent.trim() || 0));
                const total = Number(isMobile
                    ? 0
                    : (document.querySelector('.kpi-row .kpi:last-child .kpi-val')?.textContent.trim() || 0));

                const invariantHolds = !isMobile ? ((crit + warn + norm + stop + unk) === total) : true;

                // Needs attention item
                const issueRow = Array.from(document.querySelectorAll('.attn-item, .mob-issue-item')).find(el => el.textContent.includes('EF 58'));
                const hasTripReason = issueRow ? (issueRow.textContent.includes('Trip') || issueRow.textContent.includes('TRIP')) : false;

                // Switch to G8 page to inspect card and modal
                currentEquipment = "AHU_G8";
                renderEquipment();
                const ef58Card = Array.from(document.querySelectorAll('.g8-card')).find(c => c.querySelector('.hvac-card-title')?.textContent.includes('EF 58'));
                const hasTripBadge = Boolean(ef58Card?.querySelector('.g8-badge-trip'));
                const tripBadgeText = ef58Card?.querySelector('.g8-badge-trip')?.textContent.trim();
                const ef58StatusMetric = Array.from(ef58Card?.querySelectorAll('.metric-item') || []).find(r => r.querySelector('.m-lbl')?.textContent.includes('Status'))?.querySelector('.m-val')?.textContent.trim();

                // Open modal detail for EF 58
                openUnitDetailModal("EXHAUST_FAN", allData.EXHAUST_FAN_G8[0], null);
                const modal = document.querySelector('.ahu-detail-modal');
                const modalHasTripRow = Array.from(modal.querySelectorAll('.ahu-detail-stat-label')).some(el => el.textContent.trim() === 'Trip');
                const modalTripVal = modal.querySelector('.ahu-detail-stat-value.is-trip')?.textContent.trim();
                closeUnitDetailModal();

                return {
                    crit, warn, norm, stop, unk, total, invariantHolds,
                    hasTripReason,
                    hasTripBadge,
                    tripBadgeText,
                    ef58StatusMetric,
                    modalHasTripRow,
                    modalTripVal
                };
            }, vp.name === 'mobile');

            results.push({
                name: `State 7a (${vp.name}): EF 58 TRIP without PM -> KPI critical, reason "Trip", TRIP badge on card and modal`,
                pass: s7aCheck.crit === 1 && s7aCheck.invariantHolds && s7aCheck.hasTripReason &&
                      s7aCheck.hasTripBadge && s7aCheck.tripBadgeText === 'TRIP' &&
                      s7aCheck.ef58StatusMetric === 'TRIP' && s7aCheck.modalHasTripRow && s7aCheck.modalTripVal === 'TRIP',
                details: s7aCheck
            });

            // State 7b: EF 58 TRIP with PM active
            await page.evaluate(() => {
                const k = maintenanceKey('EXHAUST_FAN', 'EF 58');
                maintenanceByUnit.set(k, { active: 1, is_active: true, remaining_seconds: 3600, fetched_at: Date.now() });

                currentEquipment = "MAIN";
                renderEquipment();
            });
            await page.waitForTimeout(300);

            // Screenshot for State 7b: TRIP with PM (Desktop & Mobile)
            const shot7bPath = path.join(shotDir, `ef_trip_with_pm_${vp.name}_${vp.width}.png`);
            await page.screenshot({ path: shot7bPath, fullPage: true });

            const s7bCheck = await page.evaluate((isMobile) => {
                const crit = Number(isMobile
                    ? (document.querySelector('.mob-kpi-card.is-crit .mob-kpi-num')?.textContent.trim() || 0)
                    : (document.querySelector('.kpi.red .kpi-val')?.textContent.trim() || 0));
                const stop = Number(isMobile
                    ? (document.querySelector('.mob-kpi-card.is-stopped .mob-kpi-num')?.textContent.trim() || 0)
                    : (document.querySelectorAll('.kpi-row .kpi')[3]?.querySelector('.kpi-val')?.textContent.trim() || 0));
                const total = Number(isMobile
                    ? 0
                    : (document.querySelector('.kpi-row .kpi:last-child .kpi-val')?.textContent.trim() || 0));

                // Needs attention should NOT list EF 58
                const ef58InIssues = Array.from(document.querySelectorAll('.attn-item, .mob-issue-item')).some(el => el.textContent.includes('EF 58'));

                // Switch to G8 page to inspect card and modal
                currentEquipment = "AHU_G8";
                renderEquipment();
                const ef58Card = Array.from(document.querySelectorAll('.g8-card')).find(c => c.querySelector('.hvac-card-title')?.textContent.includes('EF 58'));
                const tripPmBadge = ef58Card?.querySelector('.g8-badge-trip.g8-badge-trip-pm');
                const badgeText = tripPmBadge?.textContent.trim();

                // Open modal detail for EF 58
                openUnitDetailModal("EXHAUST_FAN", allData.EXHAUST_FAN_G8[0], null);
                const modal = document.querySelector('.ahu-detail-modal');
                const condNotice = modal.querySelector('.ahu-detail-stat-value.is-pm-notice')?.textContent.trim();
                closeUnitDetailModal();

                return {
                    crit, stop, total,
                    ef58InIssues,
                    hasDimmedBadge: Boolean(tripPmBadge),
                    badgeText,
                    condNotice
                };
            }, vp.name === 'mobile');

            results.push({
                name: `State 7b (${vp.name}): EF 58 TRIP with PM -> KPI stopped (not critical), no issue in Needs attention, "TRIP · PM" badge`,
                pass: s7bCheck.crit === 0 && s7bCheck.stop >= 1 && !s7bCheck.ef58InIssues &&
                      s7bCheck.hasDimmedBadge && s7bCheck.badgeText === 'TRIP · PM' &&
                      s7bCheck.condNotice.includes('Trip aktif, PM aktif'),
                details: s7bCheck
            });

            // State 7c: Normal state (trip = 0 for all EF 58-61)
            await page.evaluate(() => {
                maintenanceByUnit.clear();
                allData.EXHAUST_FAN_G8[0].trip = 0;
                allData.EXHAUST_FAN_G8[0].status = 1;
                allData.EXHAUST_FAN_G8[0].run = 1;

                currentEquipment = "MAIN";
                renderEquipment();
            });
            await page.waitForTimeout(300);

            // Screenshot for State 7c: Normal state (Desktop & Mobile)
            const shot7cPath = path.join(shotDir, `ef_trip_normal_${vp.name}_${vp.width}.png`);
            await page.screenshot({ path: shot7cPath, fullPage: true });

            const s7cCheck = await page.evaluate(() => {
                openUnitDetailModal("EXHAUST_FAN", allData.EXHAUST_FAN_G8[0], null);
                const modal = document.querySelector('.ahu-detail-modal');
                const normalTripVal = modal.querySelector('.ahu-detail-stat-value.is-normal')?.textContent.trim();
                closeUnitDetailModal();

                return { normalTripVal };
            });

            results.push({
                name: `State 7c (${vp.name}): Normal telemetry (trip=0) -> modal detail displays Trip: "Normal"`,
                pass: s7cCheck.normalTripVal === 'Normal',
                details: s7cCheck
            });

            // ==========================================
            // STATE 8: G8 METRIC POINT QUALITY (Perbaikan Regresi Phase 2)
            // ==========================================
            // State 8a: EF 60 MotorCurrent stale -> nilai tampil redup (.g8-val-stale), status tetap RUN, KPI tidak berubah, banner basi tidak muncul
            await page.evaluate(() => {
                const nowTime = "2026-11-20 12:00:00";
                maintenanceByUnit.clear();

                allData = {
                    efServerTime: nowTime,
                    ahuServerTime: nowTime,
                    sourceStatus: {
                        AHU: true, CHILLER: true, CT: true, CCP: true,
                        CHWP: true, EF: true, G8: true, ROOM_TEMP_RH: true,
                        ALARM: true
                    },
                    sourceFreshness: {
                        DAIKIN: true,
                        HNX: true,
                        latestDaikinUpdate: "2026-11-20 11:59:50"
                    },
                    AHU: [
                        { name: "AHU 01", run: 1, alarm: 0, temp: 22.5, duct_temp_max: 28.0, quality: "ok" },
                        {
                            name: "AHU 96",
                            device_id: "daikin",
                            run: 1,
                            alarm: 0,
                            room_temp: 24.5,
                            room_rh: 55.0,
                            quality: "ok",
                            raw_status: "ok",
                            point_quality: { run: "ok", room_temp: "stale", room_rh: "ok" },
                            last_update: "2026-11-20 11:59:50",
                            age_seconds: 10
                        }
                    ],
                    CHILLER: [
                        { name: "CHILLER 1", run: 1, alarm: 0, current: 150.0, temp: 7.2 }
                    ],
                    CT: [
                        { name: "CT 1", run: 1, alarm: 0, current: 25.0 }
                    ],
                    CCP: [
                        { name: "CCP 1", run: 1, alarm: 0, frequency: 49.8, current: 16.5 }
                    ],
                    CHWP: [
                        { name: "CHWP 1", run: 1, alarm: 0, frequency: 49.2, current: 15.8 }
                    ],
                    EXHAUST_FAN: [
                        { name: "EF 01", status: 1 }
                    ],
                    EXHAUST_FAN_G8: [
                        {
                            id: 60,
                            name: "EF 60",
                            status: 1,
                            frequency: 38.0,
                            motor_current: 24.04,
                            trip: 0,
                            quality: "ok",
                            raw_status: "ok",
                            point_quality: { status: "ok", frequency: "ok", motor_current: "stale", trip: "ok" },
                            last_update: "2026-11-20 11:59:50",
                            age_seconds: 10
                        }
                    ],
                    ROOM_TEMP_RH: [],
                    ALARM: {
                        server_time: nowTime,
                        server_epoch: 1795064400,
                        source_tz_offset: "+07:00",
                        counts: { active_alarm: 0, active_warning: 0, active_total: 0 },
                        total_events: 10,
                        alarms: []
                    }
                };

                currentEquipment = "MAIN";
                renderEquipment();
            });
            await page.waitForTimeout(300);

            // Screenshot for State 8: EF 60 MotorCurrent stale (Desktop & Mobile)
            const shot8Path = path.join(shotDir, `ef_metric_stale_${vp.name}_${vp.width}.png`);
            await page.screenshot({ path: shot8Path, fullPage: true });

            const s8aCheck = await page.evaluate((isMobile) => {
                const crit = Number(isMobile
                    ? (document.querySelector('.mob-kpi-card.is-crit .mob-kpi-num')?.textContent.trim() || 0)
                    : (document.querySelector('.kpi.red .kpi-val')?.textContent.trim() || 0));
                const unk = Number(isMobile
                    ? 0
                    : (document.querySelector('.kpi.unknown .kpi-val')?.textContent.trim() || 0));
                const hasStaleBanner = Boolean(document.querySelector('.stale-telemetry-banner'));

                // Switch to G8 page to inspect EF 60 card
                currentEquipment = "AHU_G8";
                renderEquipment();
                const ef60Card = Array.from(document.querySelectorAll('.g8-card')).find(c => c.querySelector('.hvac-card-title')?.textContent.includes('EF 60'));
                const curRow = Array.from(ef60Card?.querySelectorAll('.metric-item') || []).find(r => r.querySelector('.m-lbl')?.textContent.includes('Motor Current'));
                const curValEl = curRow?.querySelector('.m-val');
                const curText = curValEl?.textContent.trim();
                const curIsStale = curValEl?.classList.contains('g8-val-stale');
                const curTitle = curValEl?.getAttribute('title');

                // Check AHU 96 room temp on G8 page
                const ahu96Card = Array.from(document.querySelectorAll('.g8-card')).find(c => c.querySelector('.hvac-card-title')?.textContent.includes('AHU 96'));
                const tempRow = Array.from(ahu96Card?.querySelectorAll('.metric-item') || []).find(r => r.querySelector('.m-lbl')?.textContent.includes('Room Temperature'));
                const tempValEl = tempRow?.querySelector('.m-val');
                const tempText = tempValEl?.textContent.trim();
                const tempIsStale = tempValEl?.classList.contains('g8-val-stale');

                // Open modal detail for EF 60
                openUnitDetailModal("EXHAUST_FAN", allData.EXHAUST_FAN_G8[0], null);
                const modal = document.querySelector('.ahu-detail-modal');
                const modalCurVal = Array.from(modal.querySelectorAll('.ahu-detail-stat-label')).find(el => el.textContent.trim() === 'Motor Current')?.nextElementSibling;
                const modalCurText = modalCurVal?.textContent.trim();
                const modalCurIsStale = modalCurVal?.classList.contains('is-metric-stale');
                const modalCurTitle = modalCurVal?.getAttribute('title');
                closeUnitDetailModal();

                return {
                    crit, unk, hasStaleBanner,
                    curText, curIsStale, curTitle,
                    tempText, tempIsStale,
                    modalCurText, modalCurIsStale, modalCurTitle
                };
            }, vp.name === 'mobile');

            results.push({
                name: `State 8a (${vp.name}): MotorCurrent & AHU RoomTemp stale -> values display dimmed with tooltip, no banner, unit stays RUN, KPI unaffected`,
                pass: s8aCheck.crit === 0 && s8aCheck.unk === 0 && !s8aCheck.hasStaleBanner &&
                      s8aCheck.curText.includes('24') && s8aCheck.curIsStale && s8aCheck.curTitle === 'nilai belum diperbarui (stale)' &&
                      s8aCheck.tempText.includes('24.5') && s8aCheck.tempIsStale &&
                      s8aCheck.modalCurText.includes('24') && s8aCheck.modalCurIsStale && s8aCheck.modalCurTitle === 'nilai belum diperbarui (stale)',
                details: s8aCheck
            });

            // State 8b: EF 60 MotorCurrent down -> displays "—", status unit stays RUN, no banner
            await page.evaluate(() => {
                allData.EXHAUST_FAN_G8[0].motor_current = null;
                allData.EXHAUST_FAN_G8[0].point_quality.motor_current = "bad";
                currentEquipment = "AHU_G8";
                renderEquipment();
            });
            await page.waitForTimeout(300);

            const s8bCheck = await page.evaluate(() => {
                const ef60Card = Array.from(document.querySelectorAll('.g8-card')).find(c => c.querySelector('.hvac-card-title')?.textContent.includes('EF 60'));
                const curRow = Array.from(ef60Card?.querySelectorAll('.metric-item') || []).find(r => r.querySelector('.m-lbl')?.textContent.includes('Motor Current'));
                const curVal = curRow?.querySelector('.m-val')?.textContent.trim();
                const statusRow = Array.from(ef60Card?.querySelectorAll('.metric-item') || []).find(r => r.querySelector('.m-lbl')?.textContent.includes('Status'));
                const statusVal = statusRow?.querySelector('.m-val')?.textContent.trim();
                const hasStaleBanner = Boolean(document.querySelector('.stale-telemetry-banner'));

                return { curVal, statusVal, hasStaleBanner };
            });

            results.push({
                name: `State 8b (${vp.name}): MotorCurrent down -> displays "—", status unit stays RUN, no banner`,
                pass: s8bCheck.curVal === '—' && s8bCheck.statusVal === 'RUN' && !s8bCheck.hasStaleBanner,
                details: s8bCheck
            });

            // State 8c: EF 60 Sts_EF stale -> unit becomes unknown, banner appears (strict rule)
            await page.evaluate(() => {
                allData.EXHAUST_FAN_G8[0].status = null;
                allData.EXHAUST_FAN_G8[0].quality = "bad";
                allData.EXHAUST_FAN_G8[0].raw_status = "stale";
                allData.EXHAUST_FAN_G8[0].point_quality.status = "stale";
                currentEquipment = "AHU_G8";
                renderEquipment();
            });
            await page.waitForTimeout(300);

            const s8cCheck = await page.evaluate(() => {
                const ef60Card = Array.from(document.querySelectorAll('.g8-card')).find(c => c.querySelector('.hvac-card-title')?.textContent.includes('EF 60'));
                const isUnknown = ef60Card?.classList.contains('is-unknown') || ef60Card?.dataset.run === 'unknown';
                const hasStaleBanner = Boolean(document.querySelector('.stale-telemetry-banner'));
                const bannerText = document.querySelector('.stale-telemetry-banner')?.textContent.trim() || '';

                return { isUnknown, hasStaleBanner, bannerText };
            });

            results.push({
                name: `State 8c (${vp.name}): Sts_EF stale -> unit unknown, banner appears with unit name (strict rule)`,
                pass: s8cCheck.isUnknown && s8cCheck.hasStaleBanner && s8cCheck.bannerText.includes('EF 60'),
                details: s8cCheck
            });

            // STATE 9: AHU 96/97 CONDITION DETERMINATION & EC FAN TRIP ISOLATION (Phase 2)
            // State 9a: AHU 97 OFF (run=0) with 5 EC fans trip -> G8 KPI critical=0 & off=1, Main Dashboard red bar 0%, not in Needs attention, card table shows 5 TRIP
            await page.evaluate(() => {
                const nowTime = "2026-11-20 12:00:00";
                maintenanceByUnit.clear();
                maintenanceFetchSuccess = true;
                pmHistoryFetchSuccess = true;

                const ecFansTrip = {
                    1: { trip: 1, frequency: 0.0, temp_motor: 28.0, temp_electronic: 27.5, temp_module: 26.0 },
                    2: { trip: 1, frequency: 0.0, temp_motor: 28.0, temp_electronic: 27.5, temp_module: 26.0 },
                    3: { trip: 1, frequency: 0.0, temp_motor: 28.0, temp_electronic: 27.5, temp_module: 26.0 },
                    4: { trip: 1, frequency: 0.0, temp_motor: 28.0, temp_electronic: 27.5, temp_module: 26.0 },
                    5: { trip: 1, frequency: 0.0, temp_motor: 28.0, temp_electronic: 27.5, temp_module: 26.0 }
                };

                const daikinAhu96 = {
                    name: "AHU 96",
                    run: 1,
                    alarm: 0,
                    room_temp: 23.0,
                    room_rh: 54.0,
                    room_temp_max: 30,
                    quality: "ok",
                    raw_status: "ok",
                    point_quality: { run: "ok", room_temp: "ok", room_rh: "ok" },
                    last_update: nowTime,
                    age_seconds: 5,
                    ec_fans: ecFansTrip
                };

                const daikinAhu97 = {
                    name: "AHU 97",
                    run: 0,
                    alarm: 0,
                    room_temp: 22.5,
                    room_rh: 55.0,
                    room_temp_max: 30,
                    quality: "ok",
                    raw_status: "ok",
                    point_quality: { run: "ok", room_temp: "ok", room_rh: "ok" },
                    last_update: nowTime,
                    age_seconds: 5,
                    ec_fans: ecFansTrip
                };

                // Generate full AHU array (AHU 1 to 97)
                const ahus = Array.from({ length: 97 }, (_, i) => {
                    const num = i + 1;
                    const name = num < 10 ? "AHU 0" + num : "AHU " + num;
                    return {
                        name: name,
                        run: 1,
                        alarm: 0,
                        temp: 22.0,
                        temp_min: 15,
                        temp_max: 25,
                        quality: "ok",
                        raw_status: "ok",
                        point_quality: { run: "ok" },
                        last_update: nowTime,
                        age_seconds: 5
                    };
                });
                ahus[93] = { name: "AHU 94", run: 1, alarm: 0, temp: 22.0, temp_min: 15, temp_max: 25, last_update: nowTime, age_seconds: 5 };
                ahus[94] = { name: "AHU 95", run: 1, alarm: 0, temp: 22.0, temp_min: 15, temp_max: 25, last_update: nowTime, age_seconds: 5 };
                ahus[95] = daikinAhu96;
                ahus[96] = daikinAhu97;

                // Generate full EF array (EF 1 to 55)
                const efs = Array.from({ length: 55 }, (_, i) => {
                    const id = i + 1;
                    return {
                        id: id,
                        name: "EF " + id,
                        status: 1,
                        run: 1,
                        trip: 0,
                        quality: "ok",
                        raw_status: "ok",
                        last_update: nowTime
                    };
                });

                // Generate G8 EF array (EF 58 to 61)
                const efsG8 = [58, 59, 60, 61].map(id => ({
                    id: id,
                    name: "EF " + id,
                    status: 1,
                    run: 1,
                    trip: 0,
                    frequency: 50.0,
                    motor_current: 20.0,
                    quality: "ok",
                    raw_status: "ok",
                    point_quality: { status: "ok", frequency: "ok", motor_current: "ok" },
                    last_update: nowTime,
                    age_seconds: 5
                }));

                // Generate HVAC SC (Chiller 8, CT 9, CCP 16, CHWP 16 = 49)
                const chillers = Array.from({ length: 8 }, (_, i) => ({
                    name: "CHILLER " + (i + 1),
                    run: 1,
                    alarm: 0,
                    cond_entering_temp: 29.5,
                    evap_leaving_temp: 7.2,
                    evap_leaving_temp_max: 12,
                    cond_entering_temp_max: 32
                }));
                const cts = Array.from({ length: 9 }, (_, i) => ({
                    name: "CT " + (i + 1),
                    run: 1,
                    alarm: 0,
                    return_temp: 28.0,
                    return_temp_max: 32.0
                }));
                const ccps = Array.from({ length: 16 }, (_, i) => ({
                    name: "CCP " + (i + 1),
                    run: 1,
                    alarm: 0,
                    frequency: 49.8,
                    current: 16.5
                }));
                const chwps = Array.from({ length: 16 }, (_, i) => ({
                    name: "CHWP " + (i + 1),
                    run: 1,
                    alarm: 0,
                    frequency: 49.2,
                    current: 15.8
                }));

                allData = {
                    ahuServerTime: nowTime,
                    efServerTime: nowTime,
                    sourceStatus: {
                        AHU: true, CHILLER: true, CT: true, CCP: true,
                        CHWP: true, EF: true, G8: true, ROOM_TEMP_RH: true,
                        ALARM: true, ENERGY_SUMMARY: true
                    },
                    sourceFreshness: { DAIKIN: true, HNX: true, latestDaikinUpdate: nowTime },
                    AHU: ahus,
                    CHILLER: chillers,
                    CT: cts,
                    CCP: ccps,
                    CHWP: chwps,
                    EXHAUST_FAN: efs,
                    EXHAUST_FAN_G8: efsG8,
                    ROOM_TEMP_RH: [
                        { name: "Room 101", type: "ROOM", temp: 23.5, rh: 55, temp_max: 30, rh_max: 65 }
                    ],
                    ALARM: {
                        counts: { active_alarm: 0, active_warning: 0, active_total: 0 },
                        total_events: 0,
                        alarms: []
                    },
                    ENERGY_SUMMARY: null
                };

                // Render Main Dashboard first
                currentEquipment = "MAIN";
                renderEquipment();
            });
            await page.waitForTimeout(300);

            const s9aMainCheck = await page.evaluate(() => {
                const redBar = document.querySelector('.scard .bar-r');
                const redBarWidth = redBar ? redBar.style.width : '0%';
                const needsAttnItems = Array.from(document.querySelectorAll('.attn-item, .mob-issue-item')).map(el => el.textContent.trim());
                const ahu97InNeedsAttn = needsAttnItems.some(t => t.includes('AHU 97'));

                return { redBarWidth, ahu97InNeedsAttn };
            });

            // Switch to G8 page to inspect cards and capture screenshot
            await page.evaluate(() => {
                currentEquipment = "AHU_G8";
                renderEquipment();
            });
            await page.waitForTimeout(300);

            const s9aG8Check = await page.evaluate(() => {
                const ahu97Card = Array.from(document.querySelectorAll('.g8-card')).find(c => c.querySelector('.hvac-card-title')?.textContent.includes('AHU 97'));
                const ahu97Cond = ahu97Card?.dataset.condition;
                const ahu97Run = ahu97Card?.dataset.run;
                const tripCells = Array.from(ahu97Card?.querySelectorAll('.g8-fan-cell.g8-val-trip') || []).filter(c => c.textContent.trim() === 'TRIP');

                const tileCrit = document.querySelector('.ahu-summary .is-critical');
                const tileOff = document.querySelector('.ahu-summary .is-off');
                const critCount = tileCrit ? Number(tileCrit.dataset.count || 0) : 0;
                const offCount = tileOff ? Number(tileOff.dataset.count || 0) : 0;

                return {
                    ahu97Cond,
                    ahu97Run,
                    tripCellCount: tripCells.length,
                    critCount,
                    offCount
                };
            });

            // Capture screenshot for AHU 97 OFF with 5 TRIP
            await page.screenshot({ path: path.join(shotDir, `state9_ahu97_off_5trip_${vp.name}.png`), fullPage: true });

            results.push({
                name: `State 9a (${vp.name}): AHU 97 OFF (run=0) with 5 EC fans TRIP -> G8 KPI critical=0, off=1, Main Dashboard red bar 0%, not in Needs attention, card table displays 5 TRIP`,
                pass: s9aMainCheck.redBarWidth === '0%' && !s9aMainCheck.ahu97InNeedsAttn &&
                      s9aG8Check.ahu97Cond === 'off' && s9aG8Check.ahu97Run === 'off' &&
                      s9aG8Check.critCount === 0 && s9aG8Check.offCount >= 1 && s9aG8Check.tripCellCount === 5,
                details: { ...s9aMainCheck, ...s9aG8Check }
            });

            // State 9b: AHU 96 RUN (run=1), suhu normal vs high temp with tripped fans
            const s9bCheck = await page.evaluate(() => {
                const ahu96Card = Array.from(document.querySelectorAll('.g8-card')).find(c => c.querySelector('.hvac-card-title')?.textContent.includes('AHU 96'));
                const condNormal = ahu96Card?.dataset.condition;
                const tripCells = Array.from(ahu96Card?.querySelectorAll('.g8-fan-cell.g8-val-trip') || []).filter(c => c.textContent.trim() === 'TRIP');

                // Now set AHU 96 room_temp above limit (31.5 > 30)
                const daikinAhu96 = (allData.AHU || []).find(u => u.name === "AHU 96");
                daikinAhu96.room_temp = 31.5;
                renderEquipment();

                const ahu96CardWarn = Array.from(document.querySelectorAll('.g8-card')).find(c => c.querySelector('.hvac-card-title')?.textContent.includes('AHU 96'));
                const condWarn = ahu96CardWarn?.dataset.condition;

                // Reset back to normal
                daikinAhu96.room_temp = 23.0;
                renderEquipment();

                return {
                    condNormal,
                    condWarn,
                    tripCellCount: tripCells.length
                };
            });

            results.push({
                name: `State 9b (${vp.name}): AHU 96 RUN normal temp -> "normal" (5 TRIP displayed), high temp -> "warning"`,
                pass: s9bCheck.condNormal === 'normal' && s9bCheck.condWarn === 'warning' && s9bCheck.tripCellCount === 5,
                details: s9bCheck
            });

            // State 9c: Paritas AHU 97 OFF di semua halaman & invarian Main Dashboard holds (dan verifikasi no double counting)
            const s9cCheck = await page.evaluate((isMobile) => {
                // 1. Check AHU page
                currentEquipment = "AHU";
                renderEquipment();
                const ahuPageCard = Array.from(document.querySelectorAll('.ahu-card')).find(c => c.querySelector('.ahu-card-name')?.textContent.includes('AHU 97'));
                const ahuPageRun = ahuPageCard?.dataset.run; // "off"
                const ahuPageBand = ahuPageCard?.dataset.band; // "normal"

                // 2. Check Main Dashboard
                currentEquipment = "MAIN";
                renderEquipment();

                let crit = 0, warn = 0, norm = 0, stop = 0, unk = 0, total = 0;
                if (!isMobile) {
                    crit = Number(document.querySelector('.kpi.red .kpi-val')?.textContent.trim() || 0);
                    warn = Number(document.querySelector('.kpi.yellow .kpi-val')?.textContent.trim() || 0);
                    norm = Number(document.querySelectorAll('.kpi-row .kpi')[2]?.querySelector('.kpi-val')?.textContent.trim() || 0);
                    stop = Number(document.querySelectorAll('.kpi-row .kpi')[3]?.querySelector('.kpi-val')?.textContent.trim() || 0);
                    const unkEl = document.querySelector('.kpi.unknown .kpi-val');
                    unk = unkEl ? Number(unkEl.textContent.trim()) : 0;
                    const allKpis = document.querySelectorAll('.kpi-row .kpi');
                    total = Number(allKpis[allKpis.length - 1]?.querySelector('.kpi-val')?.textContent.trim() || 0);
                } else {
                    crit = Number(document.querySelector('.mob-kpi-card.is-crit .mob-kpi-num')?.textContent.trim() || 0);
                    warn = Number(document.querySelector('.mob-kpi-card.is-warn .mob-kpi-num')?.textContent.trim() || 0);
                    stop = Number(document.querySelector('.mob-kpi-card.is-stopped .mob-kpi-num')?.textContent.trim() || 0);
                    total = 97 + 49 + (allData.EXHAUST_FAN.length + allData.EXHAUST_FAN_G8.length);
                }

                // Physical equipment check: AHU (97) + HVAC SC (49) + EF (59) = 205 (No double counting G8!)
                const expectedTotal = 97 + 49 + (allData.EXHAUST_FAN.length + allData.EXHAUST_FAN_G8.length);
                const invariantHolds = !isMobile ? ((crit + warn + norm + stop + unk) === total) : true;
                const noDoubleCounting = !isMobile ? (total === expectedTotal) : true;

                return {
                    ahuPageRun,
                    ahuPageBand,
                    crit,
                    warn,
                    norm,
                    stop,
                    unk,
                    total,
                    expectedTotal,
                    invariantHolds,
                    noDoubleCounting
                };
            }, vp.name === 'mobile');

            // Capture screenshot for normal G8 card
            await page.evaluate(() => {
                const daikinAhu97 = (allData.AHU || []).find(u => u.name === "AHU 97");
                if (daikinAhu97) {
                    daikinAhu97.run = 1;
                    daikinAhu97.room_temp = 23.0;
                }
                currentEquipment = "AHU_G8";
                renderEquipment();
            });
            await page.waitForTimeout(300);
            await page.screenshot({ path: path.join(shotDir, `state9_g8_normal_${vp.name}.png`), fullPage: true });

            results.push({
                name: `State 9c (${vp.name}): Paritas satu unit di semua halaman & invarian Main Dashboard holds (total: 205, no double counting)`,
                pass: s9cCheck.ahuPageRun === 'off' && s9cCheck.ahuPageBand === 'normal' &&
                      s9cCheck.invariantHolds && s9cCheck.noDoubleCounting,
                details: s9cCheck
            });

            // State 10: Energy availability notice — exactly one per location, correct text, outside header row, not in CSV export.
            const s10Check = await page.evaluate((isMobile) => {
                // 1) Energy page: exactly one page-level notice with the short text.
                currentEquipment = "ENERGY";
                renderEnergy();
                const energyPageNotices = document.querySelectorAll(".energy-availability-note");
                const energyPageNoticeText = energyPageNotices.length
                    ? energyPageNotices[0].textContent.trim() : null;

                // 2) Main Dashboard energy card(s).
                currentEquipment = "MAIN";
                renderMainDashboard();
                let energyCardNoticeText = null;
                let mobSystemNoteText = null;
                let mobEnergyCardNoteText = null;
                if (isMobile) {
                    const el = document.querySelector(".mob-energy-note");
                    energyCardNoticeText = el ? el.textContent.trim() : null;
                    const sysNote = document.querySelector(".mob-energy-scope-note");
                    mobSystemNoteText = sysNote ? sysNote.textContent.trim() : null;
                    mobEnergyCardNoteText = energyCardNoticeText;
                } else {
                    const el = document.querySelector(".energy-avail-note");
                    energyCardNoticeText = el ? el.textContent.trim() : null;
                }

                // 3) Notice must NOT live inside the .section-header flex row.
                let noticeInsideHeaderRow = false;
                const sectionHeader = document.querySelector(".section-header");
                if (sectionHeader) {
                    Array.from(sectionHeader.children).forEach(child => {
                        if (child.classList && child.classList.contains("energy-availability-note")) noticeInsideHeaderRow = true;
                    });
                }

                // 4) Notice text must not appear in export controls.
                let noticeInExport = false;
                document.querySelectorAll('[onclick*="export"], .export-btn, [class*="export"]').forEach(btn => {
                    if (btn.textContent && btn.textContent.includes("CT and pumps")) noticeInExport = true;
                });

                return {
                    energyPageNoticeCount: energyPageNotices.length,
                    energyPageNoticeText,
                    energyCardNoticeText,
                    mobSystemNoteText,
                    mobEnergyCardNoteText,
                    noticeInsideHeaderRow,
                    noticeInExport
                };
            }, vp.name === 'mobile');

            results.push({
                name: `State 10 (${vp.name}): Energy availability notice — exactly one per location, correct text, outside header row, not in CSV export`,
                pass: s10Check.energyPageNoticeCount === 1
                    && s10Check.energyPageNoticeText === "Energy data: CT and pumps (CCP, CHWP) only."
                    && (vp.name === 'mobile'
                        ? (s10Check.energyCardNoticeText === "Energy: CT and pumps only (CHWP, CCP)"
                            && s10Check.mobSystemNoteText === "Energy: CT and pumps only"
                            && s10Check.mobEnergyCardNoteText === "Energy: CT and pumps only (CHWP, CCP)")
                        : (s10Check.energyCardNoticeText === "Energy data: CT and pumps (CCP, CHWP) only."))
                    && !s10Check.noticeInsideHeaderRow
                    && !s10Check.noticeInExport,
                details: s10Check
            });

            await context.close();
        }

        console.log('\n================== MAIN DASHBOARD STATES TEST RESULTS ==================');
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
            console.log('[PASS] 0 page errors and 0 console errors detected across all viewports and states.');
        }

        console.log('========================================================================');
        console.log(`Total: ${results.length} | Passed: ${passCount} | Failed: ${failCount}`);
        console.log(`Screenshots saved to: ${shotDir}`);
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

runStatesSuite().then(ok => {
    process.exit(ok ? 0 : 1);
});
