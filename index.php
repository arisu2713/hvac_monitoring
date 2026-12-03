<?php

require_once __DIR__ . '/auth.php';
require_login();

/**
 * Version shown in the header.
 *
 * The deployed checkout's own Git metadata is the only honest source: there is
 * no build step, so a hardcoded SHA would drift from the files actually being
 * served. Reads are filesystem-only and nothing is written; when the metadata
 * cannot be read the header says "unknown" instead of guessing.
 *
 * Git deploy keeps `.git` beside the files, so HEAD is usually a loose ref. A
 * fresh clone packs its objects, which this reader cannot inflate without a
 * pack parser; in that case only the SHA and branch are shown, and the commit
 * time is left out rather than approximated.
 */
function app_version_info(): ?array
{
    $dir = __DIR__ . '/.git';

    if (is_file($dir)) {
        $pointer = @file_get_contents($dir);

        if ($pointer !== false && preg_match('/^gitdir:\s*(.+)$/m', $pointer, $m)) {
            $dir = trim($m[1]);
            if (!preg_match('#^([A-Za-z]:)?[\\\\/]#', $dir)) {
                $dir = __DIR__ . '/' . $dir;
            }
        }
    }

    if (!is_dir($dir)) {
        return null;
    }

    $head = @file_get_contents($dir . '/HEAD');
    if ($head === false) {
        return null;
    }

    $head = trim($head);
    $sha = null;
    $branch = null;

    if (preg_match('/^ref:\s*(.+)$/', $head, $m)) {
        $ref = trim($m[1]);
        $branch = preg_replace('#^refs/heads/#', '', $ref);

        $refFile = $dir . '/' . $ref;
        if (is_file($refFile)) {
            $sha = trim((string)@file_get_contents($refFile));
        } else {
            $packed = @file_get_contents($dir . '/packed-refs');
            if ($packed !== false
                && preg_match('/^([0-9a-f]{40})\s+' . preg_quote($ref, '/') . '$/m', $packed, $pm)) {
                $sha = $pm[1];
            }
        }
    } elseif (preg_match('/^[0-9a-f]{40}$/i', $head)) {
        $sha = $head;
    }

    if ($sha === null || !preg_match('/^[0-9a-f]{40}$/i', $sha)) {
        return null;
    }

    $info = [
        'sha' => strtolower($sha),
        'short' => substr(strtolower($sha), 0, 7),
        'branch' => $branch,
        'time' => null,
    ];

    /* Commit time and subject, only from a loose object. */
    $raw = @file_get_contents($dir . '/objects/' . substr($info['sha'], 0, 2) . '/' . substr($info['sha'], 2));
    if ($raw !== false) {
        $body = @gzuncompress($raw);
        if ($body === false) {
            $body = @zlib_decode($raw);
        }

        if ($body !== false && strncmp($body, 'commit ', 7) === 0) {
            $split = strpos($body, "\n\n");
            $header = $split === false ? $body : substr($body, 0, $split);

            if (preg_match('/^committer\s+.*?>\s*(\d+)\s+([+-]\d{4})$/m', $header, $cm)) {
                $stamp = (int)$cm[1];
                $offset = $cm[2];

                $tz = new DateTimeZone(
                    ($offset[0] === '-' ? '-' : '+')
                    . substr($offset, 1, 2) . ':' . substr($offset, 3, 2)
                );

                $info['time'] = (new DateTimeImmutable('@' . $stamp))
                    ->setTimezone($tz)
                    ->format('Y-m-d H:i');
            }
        }
    }

    return $info;
}

$appVersion = app_version_info();

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>HVAC Monitoring</title>
    <link rel="stylesheet" href="style.css?v=<?= filemtime(__DIR__ . '/style.css') ?>">
    <link rel="stylesheet" href="ef.css?v=<?= filemtime(__DIR__ . '/ef.css') ?>">
    <style>
        @keyframes tabBlinkDanger {
            0%, 100% { 
                background: #dc3545; 
                color: #ffffff; 
                border-color: #dc3545;
                box-shadow: 0 0 10px rgba(220, 53, 69, 0.8);
            }
            50% { 
                background: #2c2c2c; /* Warna gelap tab bawaan */
                color: #e0e0e0; 
                border-color: #444;
                box-shadow: none;
            }
        }
        .tab-blinking, .tab-blinking:hover, button.tab-blinking {
            animation: tabBlinkDanger 1s infinite !important;
            background-image: none !important;
        }
    </style>
</head>

<body class="is-main-view">

<header class="topbar">
    <div class="brand">
        <div class="title">HVAC Monitoring</div>
        <div class="subtitle">Building HVAC Status</div>
    </div>

    <div id="globalAlarmWidget" class="global-alarm-widget">
        <button id="globalAlarmMuteBtn" type="button" class="global-mute-btn is-hidden" aria-label="Alarm acknowledge control"></button>
        <span id="globalAudioNotice" class="global-audio-notice is-hidden"></span>
    </div>

    <div class="connection">
        <span id="connectionDot" class="connection-dot offline"></span>
        <span id="connectionText">OFFLINE</span>
        <span class="connection-meta">
            <span id="lastUpdate" class="last-update">DB update: --</span>
            <span class="app-version"
                  title="<?= $appVersion
                      ? 'Deployed from Git commit ' . htmlspecialchars($appVersion['sha'], ENT_QUOTES, 'UTF-8')
                      : 'Git metadata unavailable on this deployment' ?>"
            ><span class="av-sha">Version: <?= $appVersion
                    ? htmlspecialchars($appVersion['short'], ENT_QUOTES, 'UTF-8')
                    : 'unknown' ?></span><?php
                if ($appVersion && $appVersion['branch'] !== null && $appVersion['branch'] !== '') {
                    echo '<span class="av-branch"> &middot; '
                        . htmlspecialchars($appVersion['branch'], ENT_QUOTES, 'UTF-8') . '</span>';
                }
                if ($appVersion && $appVersion['time'] !== null) {
                    echo '<span class="av-time"> &middot; '
                        . htmlspecialchars($appVersion['time'], ENT_QUOTES, 'UTF-8') . '</span>';
                }
            ?></span>
        </span>
    </div>
</header>

<nav id="equipmentNav" class="equipment-nav">
    <button class="nav-button active" data-equipment="MAIN">Main Dashboard</button>
    <button class="nav-button" data-equipment="CHILLER">Chiller</button>
    <button class="nav-button" data-equipment="AHU">AHU</button>
    <button class="nav-button" data-equipment="CT">CT</button>
    <button class="nav-button" data-equipment="CCP">CCP</button>
    <button class="nav-button" data-equipment="CHWP">CHWP</button>
    <button class="nav-button" data-equipment="ROOM_TEMP_RH">Room Temp &amp; RH</button>
    <button class="nav-button" data-equipment="EXHAUST_FAN">Exhaust Fan</button>
    <button class="nav-button" data-equipment="AHU_G8">AHU / EF G8</button>
    <button id="tab-alarm" class="nav-button" data-equipment="ALARM">Alarm</button>
    <button class="nav-button" data-equipment="ENERGY">Energy</button>
    <button class="nav-button" data-equipment="ACTIVITY_LOG">Activity Log</button>
</nav>

<main>
    <div class="section-header">
        <div id="sectionTitle">MAIN DASHBOARD</div>
        <div id="unitCount">System Overview</div>
    </div>

    <div id="pageSwitch" class="page-switch"></div>

    <div id="pageFilters" class="page-filters"></div>

    <div id="equipmentGrid" class="equipment-grid"></div>
</main>

<footer>
    <span>HVAC Monitoring</span>
    
</footer>

<script>
/*
 * The deployed commit, rendered once server-side so the mobile footer can
 * print the same thing the header does. The footer is rebuilt on every poll,
 * so re-reading the header's DOM for it would just be a slower way to get the
 * value that is already here.
 */
const APP_VERSION = <?= json_encode([
    'short' => $appVersion['short'] ?? null,
    'branch' => $appVersion['branch'] ?? null,
    'time' => $appVersion['time'] ?? null,
], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

const API_URL = "api.php";

/*
 * Auto-refresh intervals for history and log pages:
 * - ACTIVITY_LOG: 30 s timer (active log events update frequently).
 * - ENERGY: 300 s timer (daily usage snapshots update periodically).
 * - ROOM_TEMP_RH hourly view and future STATISTICS: NO periodic timer (data written only once per hour;
 *   refreshed on open, on return after > 10 min, or via manual Refresh button).
 */
const ACTLOG_REFRESH_INTERVAL_MS = 30000;    // 30 s
const ENERGY_REFRESH_INTERVAL_MS = 300000;   // 300 s (5 min)
const STATISTICS_REFRESH_INTERVAL_MS = "manual"; // Manual / on-event only
const STATS_STALE_THRESHOLD_MS = 70 * 60 * 1000; // 70 min for manual views
const STATS_VISIBILITY_REFRESH_MIN_MS = 10 * 60 * 1000; // 10 min threshold for visibility refresh

const BACKOFF_STEPS = [30000, 60000, 120000];

/*
 * Sanity ceiling for a pump VSD frequency, in Hz.
 *
 * One constant, used by both the Main Dashboard average and the CCP/CHWP tab
 * markers. The user may lower this (e.g. 50) without touching either place.
 * Values above it are displayed as-is in the tab but are excluded from the
 * Main Dashboard averages.
 */
const FREQ_SANITY_MAX_HZ = 60;

/*
 * Mean frequency/current for one pump category (CCP or CHWP).
 *
 * Only RUN pumps with BOTH readings present and a sane, positive frequency
 * participate. A pump whose frequency is above FREQ_SANITY_MAX_HZ is excluded
 * from BOTH means, as is a RUN pump whose frequency and current are both 0
 * (RUN but no VSD data). When nothing qualifies, avgHz/avgA stay null so the
 * caller can render "—" instead of a fabricated 0.0.
 */
function pumpAverageStats(units) {
    let sumHz = 0;
    let sumA = 0;
    let validCount = 0;
    let runningCount = 0;

    (Array.isArray(units) ? units : []).forEach(unit => {
        if (hvacScNum(unit.run) !== 1) {
            return;
        }

        runningCount++;

        const freq = hvacScNum(unit.frequency);
        const curr = hvacScNum(unit.current);

        // RUN but no VSD data: both readings are exactly zero.
        if (freq === 0 && curr === 0) {
            return;
        }

        // Missing reading, stopped VSD, or an out-of-sanity frequency keeps
        // this unit out of BOTH means (frequency and current).
        if (freq === null || curr === null || freq <= 0 || freq > FREQ_SANITY_MAX_HZ) {
            return;
        }

        sumHz += freq;
        sumA += curr;
        validCount++;
    });

    return {
        avgHz: validCount > 0 ? (sumHz / validCount).toFixed(1) : null,
        avgA: validCount > 0 ? (sumA / validCount).toFixed(1) : null,
        validCount,
        runningCount
    };
}

/*
 * Small explanatory line under the Main Dashboard pump average. Counts are
 * derived from the same stats object that produced the means, never typed in.
 */
function pumpAverageNote(stats) {
    if (!stats || stats.runningCount <= 0) {
        return "";
    }

    return "(" + stats.validCount + " of " + stats.runningCount + " running pumps reporting)";
}

const refreshState = {
    ACTIVITY_LOG: {
        timerId: null,
        isPending: false,
        lastSuccessTime: null,
        lastSignature: null,
        backoffStep: 0,
        pendingDeferred: false,
    },
    ENERGY: {
        timerId: null,
        isPending: false,
        lastSuccessTime: null,
        lastSignature: null,
        backoffStep: 0,
        pendingDeferred: false,
    },
    ROOM_TEMP_RH_HOURLY: {
        timerId: null,
        isPending: false,
        lastSuccessTime: null,
        lastSignature: null,
        backoffStep: 0,
        pendingDeferred: false,
    },
};

let chillerTab = "MODBUS"; // "MODBUS" | "BACNET" | "SETPOINT"

function getInitialEquipment() {
    const hash = (window.location.hash || "").replace(/^#/, "").trim().toUpperCase();
    if (hash === "CHILLER_BACNET" || hash === "CHILLER/BACNET" || hash === "CHILLER-BACNET" || hash === "HVAC_SC") {
        chillerTab = "BACNET";
        return "CHILLER";
    }
    if (hash === "CHILLER_SETPOINT" || hash === "CHILLER/SETPOINT" || hash === "CHILLER-SETPOINT") {
        chillerTab = "SETPOINT";
        return "CHILLER";
    }
    if (hash === "CHILLER" || hash === "CHILLER_MODBUS" || hash === "CHILLER/MODBUS" || hash === "CHILLER-MODBUS") {
        chillerTab = "MODBUS";
        return "CHILLER";
    }
    const valid = ["MAIN", "CHILLER", "AHU", "CT", "CCP", "CHWP", "ROOM_TEMP_RH", "EXHAUST_FAN", "AHU_G8", "ALARM", "ENERGY", "ACTIVITY_LOG"];
    if (hash && valid.includes(hash)) {
        return hash;
    }
    const params = new URLSearchParams(window.location.search);
    const eq = (params.get("page") || params.get("equipment") || "").trim().toUpperCase();
    const tabParam = (params.get("tab") || "").trim().toUpperCase();
    if (tabParam === "BACNET") {
        chillerTab = "BACNET";
    } else if (tabParam === "SETPOINT") {
        chillerTab = "SETPOINT";
    } else if (tabParam === "MODBUS") {
        chillerTab = "MODBUS";
    }
    if (eq === "HVAC_SC") {
        chillerTab = "BACNET";
        return "CHILLER";
    }
    if (eq && valid.includes(eq)) {
        return eq;
    }
    return "MAIN";
}

let allData = {};
let currentEquipment = getInitialEquipment();

document.querySelectorAll(".nav-button").forEach(btn => {
    btn.classList.toggle("active", btn.dataset.equipment === currentEquipment);
});

const grid = document.getElementById("equipmentGrid");
const sectionTitle = document.getElementById("sectionTitle");
const unitCount = document.getElementById("unitCount");
const connectionText = document.getElementById("connectionText");
const connectionDot = document.getElementById("connectionDot");
const lastUpdate = document.getElementById("lastUpdate");
const pageFilters = document.getElementById("pageFilters");
const pageSwitch = document.getElementById("pageSwitch");

function setConnection(online) {
    connectionText.textContent = online ? "ONLINE" : "OFFLINE";

    connectionDot.classList.remove("online", "offline");
    connectionDot.classList.add(online ? "online" : "offline");
}

/*
 * Newest reading timestamp across everything currently loaded.
 *
 * This is what "DB update" means in both the header and the mobile footer: the
 * age of the freshest reading in the database, not the database server's own
 * clock. One function so the two can never disagree - the footer used to keep
 * its own copy, read a key nothing writes (allData.LAST_UPDATE) and fall back
 * to a hardcoded 2026-10-18 timestamp, so it always showed a stale time.
 */
function latestDbUpdate() {
    const stamps = Object.values(allData)
        .flatMap(group => Array.isArray(group) ? group : Object.values(group || {}))
        .map(item => item?.last_update)
        .filter(Boolean);

    return stamps.length ? String(stamps.sort().at(-1)).slice(0, 19) : "--";
}

function getStatus(unit) {
    if (!unit) return "unknown";
    const serverTime = allData.ahuServerTime || allData.efServerTime || null;
    if (isTelemetryStale(unit, serverTime, STALE_THRESHOLD_SECONDS, unit.age_seconds)) {
        return "unknown";
    }

    const alarm = unit.alarm === null || unit.alarm === undefined ? null : Number(unit.alarm);
    const run = unit.run === null || unit.run === undefined ? null : Number(unit.run);

    if (alarm === 1) {
        return "alarm";
    }

    if (run === 1) {
        return "run";
    }

    if (run === 0) {
        return "off";
    }

    return "unknown";
}

/*
 * Alarm bounds come from the API as *_max / *_min fields (null when the
 * unit has no threshold configured). Only flag a value that is actually
 * present and numerically outside its bounds — a missing reading is not
 * an alarm.
 */
function isOutOfRange(value, min, max) {
    if (value === null || value === undefined || value === "") {
        return false;
    }

    const n = Number(value);

    if (!Number.isFinite(n)) {
        return false;
    }

    const hasMin = min !== null && min !== undefined && Number.isFinite(Number(min));
    const hasMax = max !== null && max !== undefined && Number.isFinite(Number(max));

    return (hasMin && n < Number(min)) || (hasMax && n > Number(max));
}

/*
 * Appends the blinking alarm class to a value element when the reading is
 * outside its bounds. Safe to call with missing limits (null) — then it
 * never alarms.
 */
function applyAlarmClass(element, value, min, max) {
    if (isOutOfRange(value, min, max)) {
        element.classList.add("value-alarm");
    }
}

function getEfStatus(unit) {
    if (!unit) return "unknown";
    const serverTime = allData.efServerTime || (allData.ALARM && allData.ALARM.server_time) || null;
    if (isTelemetryStale(unit, serverTime, STALE_THRESHOLD_SECONDS, unit.age_seconds)) {
        return "unknown";
    }

    const raw = unit.status ?? unit.run ?? unit.run_state;
    const status = raw === null || raw === undefined
        ? null
        : Number(raw);

    if (status === 1) {
        return "run";
    }

    if (status === 0) {
        return "off";
    }

    return "unknown";
}

function createEfCard(unit) {
    const card = document.createElement("div");

    /*
     * Telemetry Freshness & Stale Check (Phase 2):
     * If telemetry is stale (> STALE_THRESHOLD_SECONDS), unit status is forced to "unknown"
     * and values/subtext are set to neutral indicators.
     */
    const serverTime = allData.efServerTime || (allData.ALARM && allData.ALARM.server_time) || null;
    const serverEpoch = allData.efServerEpoch || (allData.ALARM && allData.ALARM.server_epoch) || null;
    const sourceTzOffset = allData.efSourceTzOffset || (allData.ALARM && allData.ALARM.source_tz_offset) || null;
    const isStale = isTelemetryStale(unit, serverTime, STALE_THRESHOLD_SECONDS, unit.age_seconds);
    /*
     * Phase 2 Tahap 2: Evaluasi status trip untuk EF 58-61.
     * Bila trip=1 dan data tidak basi, unit berada dalam kondisi TRIP.
     */
    const isTrip = !isStale && unit.trip === 1;
    const status = isStale ? "unknown" : (isTrip ? "trip" : getEfStatus(unit));
    card.className = "unit-card ef-card status-" + (isTrip ? "trip" : status) + (isStale ? " is-stale" : "") + (isTrip ? " is-trip" : "");
    card.dataset.status = isTrip ? "trip" : status;
    card.tabIndex = 0;

    const unitName = unit.name ?? "";
    const isPm = typeof isUnitInMaintenance === "function" && isUnitInMaintenance("EXHAUST_FAN", unitName);

    // Operator Sticky Note badge/button (top-left) if open note exists
    const k = typeof noteKey === "function" ? noteKey("EXHAUST_FAN", unitName) : ("EXHAUST_FAN:" + unitName);
    const note = typeof notesByUnit !== "undefined" ? notesByUnit.get(k) : null;
    if (note && typeof buildNoteIconButton === "function") {
        card.classList.add("has-note");
        card.appendChild(buildNoteIconButton("EXHAUST_FAN", unit, note));
    }

    /*
     * Phase 2 Tahap 2: Badge PM dan TRIP:
     * - Bila trip=1 dan PM aktif: badge "TRIP · PM" redup
     * - Bila trip=1 tanpa PM: badge "TRIP" merah
     * - Bila hanya PM aktif (tanpa trip): badge "PM" kuning (perilaku asli)
     */
    if (isTrip) {
        card.classList.add("has-trip-badge");
        if (isPm) {
            card.classList.add("has-pm");
            const tripPmBadge = document.createElement("span");
            tripPmBadge.className = "ef-badge-trip ef-badge-trip-pm";
            tripPmBadge.textContent = "TRIP · PM";
            tripPmBadge.title = "EF Trip Protection aktif (MCB/kontak proteksi), PM aktif (alarm dibisukan)";
            card.appendChild(tripPmBadge);
        } else {
            const tripBadge = document.createElement("span");
            tripBadge.className = "ef-badge-trip";
            tripBadge.textContent = "TRIP";
            tripBadge.title = "EF Trip Protection aktif (trip kontak proteksi)";
            card.appendChild(tripBadge);
        }
    } else if (isPm) {
        card.classList.add("has-pm");
        const pmBadge = document.createElement("span");
        pmBadge.className = "ef-pm-badge";
        pmBadge.textContent = "PM";
        pmBadge.title = "Preventive Maintenance aktif (alarm OFF dibisukan)";
        card.appendChild(pmBadge);
    }

    const dot = document.createElement("span");
    dot.className = "ef-run-dot is-" + (isTrip ? "trip" : status);
    dot.title = isStale ? "Status tidak diketahui (data basi)" : (isTrip ? "TRIP (trip kontak proteksi)" : (status === "run" ? "RUN" : (status === "off" ? "OFF" : "UNKNOWN")));
    card.appendChild(dot);

    const name = document.createElement("div");
    name.className = "ef-name";
    name.textContent = unitName;
    card.appendChild(name);

    if (isStale) {
        const label = document.createElement("div");
        label.className = "ef-status-label is-unknown";
        label.textContent = "—";
        card.appendChild(label);

        const sub = document.createElement("div");
        sub.className = "ef-stale-subtext";
        /* Phase 2 Tahap A: Teks kualitas data buruk bila status titik unit tidak ok */
        sub.textContent = isUnitQualityBad(unit)
            ? "kualitas data buruk (down/fault/stale)"
            : ("Data " + formatRelativeTime(unit.last_update, serverTime, serverEpoch, sourceTzOffset) + " lalu");
        card.appendChild(sub);
    } else if (isTrip) {
        /* Phase 2 Tahap 2: Teks status jujur TRIP (bukan sekadar OFF) */
        const label = document.createElement("div");
        label.className = "ef-status-label is-trip";
        label.textContent = "TRIP";
        card.appendChild(label);
    } else if (status !== "run") {
        const label = document.createElement("div");
        label.className = "ef-status-label is-" + status;
        label.textContent = status === "off" ? "OFF" : "UNKNOWN";
        card.appendChild(label);
    } else if (isPm) {
        // If EF is RUN while PM is still active: display notice without auto-clearing PM
        const notice = document.createElement("div");
        notice.className = "ef-pm-notice";
        notice.textContent = "EF RUN, PM aktif";
        card.appendChild(notice);
    }

    /* ---- Exhaust Fan Card Interaction & Gestures ---- */
    // Mouse hover: show note popover if note exists or PM is active
    card.addEventListener("pointerenter", (e) => {
        if (e.pointerType === "mouse" && typeof showNotePopover === "function") {
            const currentNote = typeof notesByUnit !== "undefined" ? notesByUnit.get(k) : null;
            const pmActive = typeof isUnitInMaintenance === "function" && isUnitInMaintenance("EXHAUST_FAN", unitName);
            if (currentNote || pmActive) {
                showNotePopover(card, "EXHAUST_FAN", unit, currentNote);
            }
        }
    });

    card.addEventListener("pointerleave", (e) => {
        if (e.pointerType === "mouse") {
            setTimeout(() => {
                if (activePopoverAnchor && activePopoverAnchor.hoveringPopover) return;
                if (activePopoverAnchor && activePopoverAnchor.tileElement === card) {
                    hideNotePopover();
                }
            }, 50);
        }
    });

    // Mouse double-click opens detail modal (single click does nothing)
    card.addEventListener("dblclick", (e) => {
        if (e.target.closest(".ahu-note-btn")) return;
        if (typeof openUnitDetailModal === "function") {
            openUnitDetailModal("EXHAUST_FAN", unit, card);
        }
    });

    // Touch: double-tap or long-press opens detail modal (single tap does nothing)
    let touchStartTime = 0;
    let touchStartX = 0;
    let touchStartY = 0;
    let touchMoved = false;
    let longPressTimer = null;
    let longPressTriggered = false;
    let lastTapTime = 0;
    let lastTapX = 0;
    let lastTapY = 0;

    card.addEventListener("touchstart", (e) => {
        if (e.target.closest(".ahu-note-btn")) return;
        if (e.touches.length !== 1) return;

        const touch = e.touches[0];
        touchStartX = touch.clientX;
        touchStartY = touch.clientY;
        touchStartTime = Date.now();
        touchMoved = false;
        longPressTriggered = false;

        if (longPressTimer) {
            clearTimeout(longPressTimer);
        }

        longPressTimer = setTimeout(() => {
            if (!touchMoved) {
                longPressTriggered = true;
                if (typeof openUnitDetailModal === "function") {
                    openUnitDetailModal("EXHAUST_FAN", unit, card);
                }
            }
        }, 500);
    }, { passive: true });

    card.addEventListener("touchmove", (e) => {
        if (e.touches.length !== 1) return;
        const touch = e.touches[0];
        const dx = Math.abs(touch.clientX - touchStartX);
        const dy = Math.abs(touch.clientY - touchStartY);
        if (dx > 10 || dy > 10) {
            touchMoved = true;
            if (longPressTimer) {
                clearTimeout(longPressTimer);
                longPressTimer = null;
            }
        }
    }, { passive: true });

    card.addEventListener("touchend", (e) => {
        if (longPressTimer) {
            clearTimeout(longPressTimer);
            longPressTimer = null;
        }

        if (e.target.closest(".ahu-note-btn")) return;
        if (longPressTriggered) {
            if (e.cancelable) e.preventDefault();
            return;
        }
        if (touchMoved) return;

        const now = Date.now();
        const tapDuration = now - touchStartTime;
        if (tapDuration > 450) {
            return;
        }

        const timeSinceLastTap = now - lastTapTime;
        const dx = Math.abs(touchStartX - lastTapX);
        const dy = Math.abs(touchStartY - lastTapY);

        if (timeSinceLastTap > 40 && timeSinceLastTap < 400 && dx < 35 && dy < 35) {
            if (e.cancelable) e.preventDefault();
            lastTapTime = 0;
            if (typeof openUnitDetailModal === "function") {
                openUnitDetailModal("EXHAUST_FAN", unit, card);
            }
        } else {
            lastTapTime = now;
            lastTapX = touchStartX;
            lastTapY = touchStartY;
        }
    });

    card.addEventListener("touchcancel", () => {
        if (longPressTimer) {
            clearTimeout(longPressTimer);
            longPressTimer = null;
        }
        touchMoved = false;
        longPressTriggered = false;
    });

    // Keyboard Enter opens detail modal
    card.addEventListener("keydown", (e) => {
        if (e.target === card && e.key === "Enter") {
            e.preventDefault();
            if (typeof openUnitDetailModal === "function") {
                openUnitDetailModal("EXHAUST_FAN", unit, card);
            }
        }
    });

    return card;
}
function createCard(unit) {
    const card = document.createElement("div");

    /*
     * Telemetry Freshness & Stale Check (Phase 2):
     * If telemetry is stale (> STALE_THRESHOLD_SECONDS), unit status is forced to "unknown".
     */
    const serverTime = allData.ahuServerTime || allData.efServerTime || null;
    const serverEpoch = allData.ahuServerEpoch || allData.efServerEpoch || null;
    const sourceTzOffset = allData.ahuSourceTzOffset || allData.efSourceTzOffset || null;
    const isStale = isTelemetryStale(unit, serverTime, STALE_THRESHOLD_SECONDS, unit.age_seconds);
    const status = isStale ? "unknown" : getStatus(unit);

    card.className = "unit-card status-" + status + (isStale ? " is-stale" : "");
    card.dataset.status = status;

    const name = document.createElement("div");
    name.className = "unit-name";
    name.textContent = unit.name ?? "";
    card.appendChild(name);

    /*
     * Status-only units (Daikin AHU 96-97) carry a run status but no value on
     * this page: their RoomTemp1 / SensorHumidityROOM are shown on the
     * ROOM TEMP & RH page instead. The card is therefore just name + colour,
     * with no value line at all.
     */
    if (unit.status_only === true) {
        if (isStale) {
            const sub = document.createElement("div");
            sub.className = "unit-stale-subtext";
            sub.textContent = "Data " + formatRelativeTime(unit.last_update, serverTime, serverEpoch, sourceTzOffset) + " lalu";
            card.appendChild(sub);
        }
        return card;
    }

    const temp = document.createElement("div");
    temp.className = "unit-value";

    if (isStale) {
        temp.textContent = "— °C";
    } else if (unit.temp !== null && unit.temp !== undefined) {
        temp.textContent = Number(unit.temp).toFixed(1) + " °C";
        applyAlarmClass(temp, unit.temp, unit.temp_min, unit.temp_max);
    } else {
        temp.textContent = "-- °C";
    }

    card.appendChild(temp);

    if (isStale) {
        const sub = document.createElement("div");
        sub.className = "unit-stale-subtext";
        sub.textContent = "Data " + formatRelativeTime(unit.last_update, serverTime, serverEpoch, sourceTzOffset) + " lalu";
        card.appendChild(sub);
    }

    return card;
}

function createAhuPlaceholderCard(number) {
    const card = document.createElement("div");
    card.className = "unit-card status-unknown";
    card.dataset.status = "unknown";

    const name = document.createElement("div");
    name.className = "unit-name";
    name.textContent = "AHU " + number;
    card.appendChild(name);

    const temp = document.createElement("div");
    temp.className = "unit-value";
    temp.textContent = "-- °C";
    card.appendChild(temp);

    const rh = document.createElement("div");
    rh.className = "unit-value";
    rh.textContent = "-- % RH";
    card.appendChild(rh);

    return card;
}

/*
 * The operating dot, drawn in every health band.
 *
 * It used to be drawn only on healthy units, on the theory that a green dot
 * beside a red ALARM badge would read as "fine". The result was worse: a
 * stopped unit in alarm showed no operating state at all, so the one fact an
 * operator most needs — is this thing running? — disappeared exactly where it
 * mattered. The dot is now its own axis and carries its own colour, so it
 * cannot be mistaken for a health verdict.
 */
function hvacScRunDot(unit) {
    const state = hvacScRunState(unit);

    const dot = document.createElement("span");
    dot.className = "hsc-run-dot is-" + state;
    dot.title = state === "on" ? "RUN" : (state === "off" ? "OFF" : "Operating status unknown");

    return dot;
}

/*
 * One card per unit in the All Units view.
 *
 * The presentation is the Issues First design language — a dark neutral card
 * with a restrained severity accent — rather than the old solid red/green
 * blocks. The band, badge, reason and readings all come from the shared
 * helpers above, so this view can never classify a unit differently from the
 * issues view.
 *
 * The readings are not capped at three the way a collapsed issue card is:
 * this view is the inventory, so every value the API sends is shown, and a
 * metric with no reading stays "--" rather than becoming a number.
 */
function hvacScUnitCard(entry) {
    const { kind, label, unit } = entry;
    const band = hvacScBandOf(kind, unit);

    const card = document.createElement("div");
    card.className = "hsc-card hsc-u is-" + band;
    card.dataset.band = band;
    card.dataset.run = hvacScRunState(unit);
    if (unit && unit.device_id !== null && unit.device_id !== undefined) {
        card.dataset.deviceId = String(unit.device_id);
    }

    const row = document.createElement("div");
    row.className = "hsc-card-row";

    row.appendChild(hvacScRunDot(unit));

    const name = document.createElement("span");
    name.className = "hsc-card-name";
    name.textContent = label;
    row.appendChild(name);

    const badgeText = hvacScBadge(kind, unit, band);

    if (badgeText) {
        const badge = document.createElement("span");
        badge.className = "hsc-badge";
        badge.textContent = badgeText;
        row.appendChild(badge);
    }

    card.appendChild(row);

    const reason = hvacScReason(kind, unit, band);

    if (reason) {
        const why = document.createElement("p");
        why.className = "hsc-why";
        why.textContent = reason;
        card.appendChild(why);
    }

    const chips = document.createElement("div");
    chips.className = "hsc-chips";

    hvacScMetrics(kind, unit).forEach(m => chips.appendChild(
        hvacScValueChip(m, hvacScMetricState(m))
    ));

    card.appendChild(chips);

    return card;
}


/* =========================================================
   AHU / EF G8 PAGE
   ========================================================= */

/*
 * The AHU / EF G8 page shows four AHU cards (94-97) and four EF cards
 * (58-61).
 *
 * The numbers are listed explicitly rather than derived from "everything on
 * the main AHU page that is not AHU 1-93": the AHU array from api_ahu.php
 * carries all 97 units, and selecting by position would silently start
 * showing the wrong four the moment a unit is added or dropped.
 */
const G8_AHU_NAMES = ["AHU 94", "AHU 95", "AHU 96", "AHU 97"];
const G8_EF_NAMES = ["EF 58", "EF 59", "EF 60", "EF 61"];

const G8_AHU_9495 = ["AHU 94", "AHU 95"];
const G8_AHU_9697 = ["AHU 96", "AHU 97"];

/*
 * An em dash, not "--" and emphatically not "0". A good part of this page is
 * genuinely unmeasured (see g8EcFanNote below), and a zero would read as a
 * measurement: a stopped fan, 0 °C, 0 A.
 */
const G8_EMPTY = "—";

function g8Format(value, suffix) {
    if (value === null || value === undefined || value === "") {
        return G8_EMPTY;
    }

    const n = Number(value);

    if (!Number.isFinite(n)) {
        return G8_EMPTY;
    }

    return n.toFixed(1) + suffix;
}

function g8BoolText(value, onText, offText) {
    if (value === null || value === undefined) {
        return G8_EMPTY;
    }

    const n = Number(value);

    if (n === 1) {
        return onText;
    }

    if (n === 0) {
        return offText;
    }

    return G8_EMPTY;
}

/*
 * Colour for a plain ON/OFF status: 1 = on (green), 0 = off (red).
 *
 * Use this only where 1 genuinely means "running". A fault flag is the
 * opposite polarity and must use g8TripClass instead — see the note there.
 */
function g8BoolClass(value) {
    if (value === null || value === undefined) {
        return "g8-val-unknown";
    }

    const n = Number(value);

    if (n === 1) {
        return "g8-val-run";
    }

    if (n === 0) {
        return "g8-val-off";
    }

    return "g8-val-unknown";
}

/*
 * OPERATING state for a plain ON/OFF field, in the same on/off/unknown
 * vocabulary the AHU page's ahuRunState uses.
 *
 * "" is rejected alongside null/undefined: Number("") is 0, so an empty field
 * would otherwise be reported as a measured "off" — the same null-versus-zero
 * mistake this page avoids everywhere else.
 */
function g8RunState(value) {
    if (value === null || value === undefined || value === "") {
        return "unknown";
    }

    const n = Number(value);

    if (n === 1) {
        return "on";
    }

    if (n === 0) {
        return "off";
    }

    return "unknown";
}

/*
 * The operating-state dot, reusing the AHU page's own .ahu-run-dot.
 *
 * The dot is the OPERATING axis and is drawn on every card, in every health
 * band, exactly as on the AHU page: green running, red stopped, grey when the
 * status point has no value. It is what replaces the old whole-card green
 * wash — "this unit is running" is a dot, not a paint job, so a card can be
 * running and out of range at the same time without either fact hiding the
 * other.
 */
function g8RunDot(state) {
    const dot = document.createElement("span");
    dot.className = "ahu-run-dot is-" + (state === "on" ? "run" : state);
    dot.title = state === "on"
        ? "RUN"
        : (state === "off" ? "OFF" : "Operating status unknown");

    return dot;
}

/*
 * Written operating label, shown only when the unit is not running — the
 * AHU page's rule, for the same reason: a green dot needs no word, a red or
 * grey one does, and "unknown" must not be left to a colour that also means
 * "no data".
 *
 * Callers pass showLabel=false where the card already spells the state out in
 * a metric row: an EF card's "Status: OFF" row is the written word, and
 * repeating "OFF" in the header put the same word on the card twice.
 */
function g8RunLabel(state, showLabel) {
    if (state === "on" || showLabel === false) {
        return null;
    }

    const label = document.createElement("span");
    label.className = "ahu-run-label is-" + state;
    label.textContent = state === "off" ? "OFF" : "UNKNOWN";

    return label;
}

/*
 * Colour for the EC fan TRIP flag, whose polarity is INVERTED relative to a
 * run status: 1 = tripped (fault), 0 = healthy.
 *
 * This is why it cannot share g8BoolClass. Feeding a trip flag through the
 * run-status helper painted a healthy fan's "OK" red and would have painted a
 * real "TRIP" green — the colour would have said the exact opposite of the
 * word. Green is reserved for healthy, red for an actual fault.
 */
function g8TripClass(value) {
    if (value === null || value === undefined) {
        return "g8-val-unknown";
    }

    const n = Number(value);

    if (n === 1) {
        return "g8-val-trip";
    }

    if (n === 0) {
        return "g8-val-ok";
    }

    return "g8-val-unknown";
}

/*
 * One metric row: label on the left, value on the right.
 *
 * valueClass colours the VALUE's meaning (a run status, a trip flag). The
 * separate flag argument marks the value as a PROBLEM, and is deliberately the
 * only thing on this page that paints a reading amber: "warning" fills the
 * value with the dashboard's warning amber, so the row that is out of range
 * carries the colour instead of the whole card.
 *
 * It is a fourth argument rather than a second class string because the two
 * questions are independent — a value can be a healthy-looking number that is
 * out of range — and because callers that have no limit to apply (every RH
 * reading, every frequency, every fan temperature) simply omit it.
 */
/*
 * Perbaikan regresi Phase 2: Mendukung title/tooltip untuk penanda nilai stale ("nilai belum diperbarui (stale)").
 */
function g8Metric(label, value, valueClass, flag, title) {
    const item = document.createElement("div");
    item.className = "metric-item";

    const lbl = document.createElement("span");
    lbl.className = "m-lbl";
    lbl.textContent = label;

    const val = document.createElement("span");
    val.className = "m-val"
        + (valueClass ? " " + valueClass : "")
        + (flag ? " g8-flag-" + flag : "");
    val.textContent = value;

    if (title) {
        val.title = title;
    } else if (valueClass && valueClass.includes("g8-val-stale")) {
        val.title = "nilai belum diperbarui (stale)";
    }

    item.appendChild(lbl);
    item.appendChild(val);

    return item;
}

/*
 * The unit's own alarm flag, as a chip beside the operating dot.
 *
 * An alarm belongs to the unit and to none of its readings, so it cannot be
 * shown by highlighting a value. Without this chip a unit that counted
 * CRITICAL in the summary would have nothing red anywhere on its own card, and
 * the two would disagree about the same unit.
 *
 * api_ahu.php leaves alarm null for every G8 unit today, so this is not
 * reachable from the current data; it is here so that the card keeps faith
 * with the summary if that ever changes, and it invents no threshold — it
 * renders a flag the API already sends.
 */
function g8AlarmTag() {
    const tag = document.createElement("span");
    tag.className = "g8-alarm-tag";
    tag.textContent = "ALARM";
    tag.title = "The unit's alarm point reports an active alarm";

    return tag;
}

/*
 * The card header carries the unit name and the operating dot.
 *
 * The dot used to be a whole-card green wash (.status-run painted the card),
 * which made every healthy unit look identical and drowned out the readings.
 * The AHU page answers the same question with a 13px dot in the corner and a
 * neutral card surface, and that is what this header follows: the name on the
 * left, the operating state on the right, on a card whose background says
 * nothing about whether the unit happens to be running.
 */
function g8CardHeader(titleText, state, showRunLabel, alarm) {
    const header = document.createElement("div");
    header.className = "hvac-card-header";

    const title = document.createElement("span");
    title.className = "hvac-card-title";
    title.textContent = titleText;

    header.appendChild(title);

    if (state) {
        /*
         * Dot plus, when the unit is not running, the written word. Same rule
         * as the AHU page: a green dot needs no label, but a red or grey one
         * does — "UNKNOWN" must never be left to a colour that also means
         * "no data". The two are wrapped so they stay together at the header's
         * right edge instead of being spread apart by space-between.
         */
        const run = document.createElement("span");
        run.className = "g8-run";

        const label = g8RunLabel(state, showRunLabel);

        if (label) {
            run.appendChild(label);
        }

        if (ahuNum(alarm) === 1) {
            run.appendChild(g8AlarmTag());
        }

        run.appendChild(g8RunDot(state));
        header.appendChild(run);
    }

    return header;
}

/*
 * EC Fan 1-5 table for AHU 96-97.
 *
 * Column meanings come from the point master (daikin_points): TRIP is a fault
 * flag (1 = tripped, 0 = healthy), FREQ is the fan frequency in Hz, and the
 * three temperatures are the fan's own motor, electronics and module
 * temperatures in °C. They are labelled with the device part they measure —
 * never "Room" — because they are fan hardware temperatures, not air
 * temperatures.
 *
 * TRIP is rendered as TRIP / OK rather than RUN / OFF: it is a fault flag, so
 * "OFF" would invert its meaning.
 */
function createG8EcFanTable(unit, isStale = false) {
    const table = document.createElement("div");
    table.className = "g8-fan-table";

    ["", "Trip", "Freq", "Motor T", "Elec T", "Module T"].forEach((label, i) => {
        const cell = document.createElement("div");
        cell.className = i === 0 ? "g8-fan-name" : "g8-fan-head";
        cell.textContent = label;
        table.appendChild(cell);
    });

    const fans = unit.ec_fans || {};

    for (let n = 1; n <= 5; n++) {
        const fan = fans[n] || {};

        const name = document.createElement("div");
        name.className = "g8-fan-name";
        name.textContent = "Fan " + n;
        table.appendChild(name);

        const cells = isStale ? [
            { text: "—", cls: "g8-val-unknown" },
            { text: "—", cls: "" },
            { text: "—", cls: "" },
            { text: "—", cls: "" },
            { text: "—", cls: "" }
        ] : [
            { text: g8BoolText(fan.trip, "TRIP", "OK"), cls: g8TripClass(fan.trip) },
            { text: g8Format(fan.frequency, " Hz"), cls: "" },
            { text: g8Format(fan.temp_motor, " °C"), cls: "" },
            { text: g8Format(fan.temp_electronic, " °C"), cls: "" },
            { text: g8Format(fan.temp_module, " °C"), cls: "" }
        ];

        cells.forEach(c => {
            const cell = document.createElement("div");
            cell.className = "g8-fan-cell" + (c.cls ? " " + c.cls : "");
            cell.textContent = c.text;
            table.appendChild(cell);
        });
    }

    return table;
}

/*
 * AHU 94-95 — HNX G8 (Modbus TCP).
 *
 * run is the OR of the three fan statuses, folded in api_ahu.php. The
 * individual fans are listed underneath so that decision stays auditable.
 * The temperature and humidity labels say Duct, not Room: these are duct
 * sensors, and the two are different measurements.
 *
 * Each fan shows its status and its frequency. The frequency comes from the
 * unit's own fan*_frequency field, which api_ahu.php reads from the
 * EC_FAN*_SPEED points — so it is a real reading when one exists and "—" when
 * the point has never been written. It is never defaulted to 0: a fan at 0 Hz
 * and a fan nobody has measured are different facts, and only one of them is
 * a fault.
 *
 * The card is banded on HEALTH (alarm > out of range > unknown), not on run,
 * exactly like the AHU page's cards. Operating state is the dot in the header.
 */
function createG8Ahu9495Card(unit) {
    const band = g8BandOf(unit);
    const state = g8RunState(unit.run);

    const card = document.createElement("div");
    card.className = g8CardClass(band);
    card.dataset.band = band;
    card.dataset.run = state;
    card.dataset.condition = g8AhuCondition(unit);

    card.appendChild(g8CardHeader(unit.name ?? "", state, true, unit.alarm));

    const metrics = document.createElement("div");
    metrics.className = "compact-metrics";

    [1, 2, 3].forEach(n => {
        const raw = unit["fan" + n + "_status"];

        metrics.appendChild(g8Metric(
            "EC Fan " + n,
            g8BoolText(raw, "RUN", "OFF"),
            g8BoolClass(raw)
        ));

        metrics.appendChild(g8Metric(
            "EC Fan " + n + " Frequency",
            g8Format(unit["fan" + n + "_frequency"], " Hz")
        ));
    });

    /*
     * Duct temperature is the only reading on this card with a configured
     * limit (temp / temp_min / temp_max, folded by ahuHealth), so it is the
     * only one that can be marked. Duct RH has no limit in the data, and an RH
     * value painted amber would assert a threshold nobody configured.
     */
    const health = ahuHealth(unit);

    metrics.appendChild(g8Metric(
        "Duct Temperature",
        g8Format(unit.temp, " °C"),
        "",
        isOutOfRange(health.value, health.min, health.max) ? "warning" : null
    ));

    metrics.appendChild(g8Metric("Duct RH", g8Format(unit.duct_rh, " % RH")));

    card.appendChild(metrics);

    return card;
}

/*
 * AHU 96-97 — Daikin / Niagara.
 *
 * Room Temperature and Room RH come from RoomTemp1 / SensorHumidityROOM, the
 * same two points the ROOM TEMP & RH page shows for these units.
 *
 * The EC fan table is built from the daikin_points master via a LEFT JOIN, so
 * a point with no current value renders as "—" rather than 0. As of
 * 2026-10-12 daikin_current carries these points with live values, so the
 * table shows real frequency and temperatures.
 */
function createG8Ahu9697Card(unit) {
    /*
     * Telemetry Freshness & Stale Check (Phase 2):
     * If telemetry is stale (> STALE_THRESHOLD_SECONDS), unit status is forced to "unknown",
     * room temp/rh and EC fan values become "—", and subtext displays last known update time.
     */
    const serverTime = allData.ahuServerTime || allData.efServerTime || (allData.ALARM && allData.ALARM.server_time) || null;
    const serverEpoch = allData.ahuServerEpoch || allData.efServerEpoch || (allData.ALARM && allData.ALARM.server_epoch) || null;
    const sourceTzOffset = allData.ahuSourceTzOffset || allData.efSourceTzOffset || (allData.ALARM && allData.ALARM.source_tz_offset) || null;
    const isStale = isTelemetryStale(unit, serverTime, STALE_THRESHOLD_SECONDS, unit.age_seconds);
    const band = isStale ? "unknown" : g8BandOf(unit);
    const state = isStale ? "unknown" : g8RunState(unit.run);

    const card = document.createElement("div");
    card.className = g8CardClass(band) + (isStale ? " is-stale" : "");
    card.dataset.band = band;
    card.dataset.run = state;
    card.dataset.condition = isStale ? "unknown" : g8AhuCondition(unit);

    card.appendChild(g8CardHeader(unit.name ?? "", state, true, isStale ? null : unit.alarm));

    const metrics = document.createElement("div");
    metrics.className = "compact-metrics";

    /*
     * Room temperature is judged against the ROOM limit (room_temp_max, 30 °C),
     * which ahuHealth carries with the value precisely so a room reading is
     * never measured against the AHU duct limit. Room RH has no limit, so it
     * stays uncoloured on every value.
     * When stale, values are rendered as "—", not old cached readings.
     */
    if (isStale) {
        metrics.appendChild(g8Metric("Room Temperature", "—"));
        metrics.appendChild(g8Metric("Room RH", "—"));
    } else {
        /*
         * Perbaikan regresi Phase 2: Kualitas metrik per titik ('ok', 'stale', 'bad').
         * Metrik 'stale' -> tampil nilai tetapi diredupkan (.g8-val-stale) dan diberi tooltip "nilai belum diperbarui (stale)".
         * Metrik 'bad' -> tampil "—".
         */
        const health = ahuHealth(unit);
        const pq = unit.point_quality || {};
        const tempStale = pq.room_temp === "stale";
        const tempBad = pq.room_temp === "bad" || unit.room_temp === null;
        const tempText = tempBad ? "—" : g8Format(unit.room_temp, " °C");
        const tempCls = tempStale ? "g8-val-stale" : "";

        metrics.appendChild(g8Metric(
            "Room Temperature",
            tempText,
            tempCls,
            (!tempBad && isOutOfRange(health.value, health.min, health.max)) ? "warning" : null
        ));

        const rhStale = pq.room_rh === "stale";
        const rhBad = pq.room_rh === "bad" || unit.room_rh === null;
        const rhText = rhBad ? "—" : g8Format(unit.room_rh, " % RH");
        const rhCls = rhStale ? "g8-val-stale" : "";

        metrics.appendChild(g8Metric("Room RH", rhText, rhCls));
    }

    card.appendChild(metrics);
    card.appendChild(createG8EcFanTable(unit, isStale));

    if (isStale) {
        const staleSub = document.createElement("div");
        staleSub.className = "g8-stale-subtext";
        /* Phase 2 Tahap A: Teks kualitas data buruk bila status titik unit tidak ok */
        staleSub.textContent = isUnitQualityBad(unit)
            ? "kualitas data buruk (down/fault/stale)"
            : ("Data " + formatRelativeTime(unit.last_update, serverTime, serverEpoch, sourceTzOffset) + " lalu");
        card.appendChild(staleSub);
    }

    return card;
}

/*
 * HEALTH band for a G8 AHU card.
 *
 * This is the AHU page's own banding rule, reused rather than restated:
 * alarm > reading outside its configured limit > no health reading at all.
 * ahuBandOf already carries the room-versus-duct precedence AHU 96-97 need,
 * and it is a pure read of the unit object, so calling it cannot alter the
 * AHU page. Reusing it is what keeps a G8 unit's colour meaning identical to
 * the same unit's colour on the AHU page.
 *
 * (Declared later in this script; function declarations hoist.)
 */
function g8BandOf(unit) {
    return ahuBandOf(unit);
}

/*
 * HEALTH band for a G8 exhaust fan.
 *
 * EF 58-61 publish no alarm point and no temperature, so the only health
 * evidence they carry is whether the status point reported at all. A fan that
 * reported 0 is stopped and healthy — that is the operating axis, drawn as the
 * red dot — so it stays on the neutral "normal" surface. A fan whose status
 * point has no value has no evidence, and is "unknown" rather than assumed
 * stopped.
 */
function g8EfBandOf(unit) {
    const status = unit.status;

    if (status === null || status === undefined || status === "") {
        return "unknown";
    }

    const n = Number(status);

    return (n === 1 || n === 0) ? "normal" : "unknown";
}

/*
 * The card's own class list.
 *
 * The health band no longer chooses a card FILL. A G8 card holds up to
 * thirteen readings across three fans and a table, so filling the whole card
 * for one of them said "this unit is bad" without naming which reading was
 * bad — the reader still had to hunt for the number. The band colour now
 * travels to the value that caused it (see g8Metric's flag argument), and the
 * card keeps the neutral surface.
 *
 * UNKNOWN is the one band still drawn on the card, because "nothing was read"
 * is a statement about the card as a whole: there is no single value to point
 * at. It keeps the AHU page's own dashed surface, so a unit that never
 * reported looks the same here as there.
 *
 * The band still travels in data-band, and the health-independent condition
 * the summary counts travels in data-condition. They answer different
 * questions on purpose: band is "is there health evidence", condition is
 * "which tile does this unit go in". A unit with a reading outside limits is
 * banded warning and counted WARNING — the amber value is the evidence, and
 * the summary is the tally. EC fan trip is diagnostic hardware information
 * displayed on the card table, not a unit condition trigger.
 */
function g8CardClass(band) {
    return band === "unknown" ? "ahu-card g8-card is-unknown" : "ahu-card g8-card";
}

/*
 * The single condition a G8 unit is counted under on the page summary.
 *
 * One unit occupies exactly one tile, so the tiles always add up to the eight
 * units the page header reports. The ladder is walked in order and the first
 * match wins:
 *
 *   critical  the unit's alarm point (bila ada)
 *   warning   a reading outside the limit configured for it
 *   off       the run point reported 0
 *   unknown   the unit could not be determined (stale / bad quality / no status)
 *   normal    a reading inside its limit and a run point reporting 1
 *
 * Two consequences are deliberate, because both look like bugs otherwise:
 *
 *  - A stopped unit with a bad reading counts as WARNING, not OFF. The AHU
 *    page keeps health and operating state on separate axes for exactly this
 *    reason: a unit that has stopped must not be able to hide a temperature
 *    problem by being stopped. Its card still shows both — the red OFF dot and
 *    the amber value.
 *
 *  - OFF is claimed only from a run point that actually reported 0. A unit
 *    whose run point has no value is UNKNOWN, never OFF, and neither is a unit
 *    with no health reading. "No evidence of a problem" is not "measured
 *    fine": an unread status is not a stop, and an unread temperature is not a
 *    normal one. This is the same null-versus-zero rule the rest of the file
 *    follows.
 */
function g8AhuCondition(unit) {
    /*
     * Telemetry Freshness & Stale Check (Phase 2):
     * If telemetry is stale, condition is forced to "unknown",
     * never reported as "normal" or "off".
     */
    const serverTime = allData.ahuServerTime || allData.efServerTime || (allData.ALARM && allData.ALARM.server_time) || null;
    const serverEpoch = allData.ahuServerEpoch || allData.efServerEpoch || (allData.ALARM && allData.ALARM.server_epoch) || null;
    const sourceTzOffset = allData.ahuSourceTzOffset || allData.efSourceTzOffset || (allData.ALARM && allData.ALARM.source_tz_offset) || null;
    if (isTelemetryStale(unit, serverTime, STALE_THRESHOLD_SECONDS, unit.age_seconds)) {
        return "unknown";
    }

    /*
     * Phase 2: Kondisi AHU 96/97 ditentukan HANYA oleh status unit dan batas suhu/RH.
     * Trip EC fan diabaikan (tidak memicu CRITICAL) agar saat PM tidak tampak gangguan.
     * Urutan: alarm unit -> batas suhu/RH (warning) -> OFF -> unknown -> normal.
     */
    if (ahuNum(unit.alarm) === 1) {
        return "critical";
    }

    const health = ahuHealth(unit);

    if (isOutOfRange(health.value, health.min, health.max)) {
        return "warning";
    }

    const state = g8RunState(unit.run);

    if (state === "off") {
        return "off";
    }

    if (health.value === null || state !== "on") {
        return "unknown";
    }

    return "normal";
}

/*
 * The condition of a G8 exhaust fan.
 *
 * EF 58-61 publish a status, a frequency and a motor current, and no limit for
 * any of them — api_ef.php carries no thresholds for this group at all. So the
 * only ladder these units have is their status: reported 1 is normal, reported
 * 0 is OFF, and a status that did not report is UNKNOWN rather than assumed
 * stopped.
 *
 * They can never be WARNING or CRITICAL, and that is a statement about the
 * data, not an oversight: there is nothing to compare a frequency or a current
 * against.
 */
function g8EfCondition(unit) {
    /*
     * Telemetry Freshness & Stale Check (Phase 2):
     * If telemetry is stale, condition is forced to "unknown",
     * never reported as "normal" or "off".
     */
    const serverTime = allData.efServerTime || (allData.ALARM && allData.ALARM.server_time) || null;
    if (isTelemetryStale(unit, serverTime, STALE_THRESHOLD_SECONDS, unit.age_seconds)) {
        return "unknown";
    }

    /*
     * Phase 2 Tahap 3: Kondisi trip untuk EF G8 (EF 58-61):
     * - trip === null: sesuai aturan kualitas/basi -> "unknown"
     * - trip === 1 tanpa PM: "critical" (alasan "Trip")
     * - trip === 1 dengan PM aktif: "off" (stopped/maintenance pada halaman G8)
     */
    if (unit.trip === null && isDaikinUnit(unit)) {
        return "unknown";
    }

    if (unit.trip === 1) {
        const isPm = typeof isUnitInMaintenance === "function" && isUnitInMaintenance("EXHAUST_FAN", unit.name);
        return isPm ? "off" : "critical";
    }

    const state = g8RunState(unit.status);

    if (state === "on") {
        return "normal";
    }

    return state === "off" ? "off" : "unknown";
}

/*
 * The condition tiles, in the order the ladder is defined. Worst first, so the
 * row reads as a severity scale rather than as a list of unrelated numbers.
 */
const G8_CONDITIONS = ["critical", "warning", "off", "unknown", "normal"];

const G8_CONDITION_LABELS = {
    critical: "CRITICAL",
    warning: "WARNING",
    off: "OFF",
    unknown: "UNKNOWN",
    normal: "NORMAL"
};

/*
 * The page summary: how many of the eight units sit in each condition.
 *
 * Counted from the same per-unit functions the cards use, so a tile and the
 * card it counts cannot disagree. A unit the API did not return counts as
 * UNKNOWN — its card is the NO DATA placeholder, and counting it as normal
 * would report a unit that never answered as a healthy one.
 *
 * The tiles reuse the AHU page's own ahuBuildTile / .ahu-summary vocabulary, so
 * the amber and red here mean what they mean there.
 */
function g8Summary(ahuByName, efByName) {
    const counts = {};

    G8_CONDITIONS.forEach(condition => {
        counts[condition] = 0;
    });

    G8_AHU_NAMES.forEach(name => {
        const unit = ahuByName[name];

        counts[unit ? g8AhuCondition(unit) : "unknown"] += 1;
    });

    G8_EF_NAMES.forEach(name => {
        const unit = efByName[name];

        counts[unit ? g8EfCondition(unit) : "unknown"] += 1;
    });

    const total = G8_AHU_NAMES.length + G8_EF_NAMES.length;

    const wrap = document.createElement("div");
    wrap.className = "g8-summary";
    wrap.dataset.total = String(total);

    const tiles = document.createElement("div");
    tiles.className = "ahu-summary";

    G8_CONDITIONS.forEach(condition => {
        const tile = ahuBuildTile(
            G8_CONDITION_LABELS[condition],
            String(counts[condition]),
            "is-" + condition
        );

        tile.dataset.condition = condition;
        tile.dataset.count = String(counts[condition]);
        tile.title = counts[condition] + " of " + total + " units";

        tiles.appendChild(tile);
    });

    wrap.appendChild(tiles);

    /*
     * The counting rule, stated on the page rather than only in this file:
     * a summary whose arithmetic is invisible is a summary nobody can act on,
     * and the rule is not guessable from the numbers — a stopped unit with a
     * bad reading is counted as WARNING, which is the one case a reader would
     * otherwise get wrong.
     *
     * It also states what is NOT counted, because the absence of colour on RH
     * and on the fan telemetry is otherwise indistinguishable from "checked and
     * fine".
     */
    const note = document.createElement("div");
    note.className = "g8-summary-note";
    /*
     * Phase 2: Frasa "or a tripped EC fan" dihapus karena kondisi AHU 96/97
     * ditentukan hanya oleh status unit dan batas suhu/RH (trip EC fan diabaikan).
     */
    note.textContent = "Each unit is counted once, at its worst condition: "
        + "CRITICAL > WARNING > OFF > UNKNOWN > NORMAL. CRITICAL needs a unit "
        + "alarm, and OFF needs a run point that reported 0. "
        + "The only limits configured for these units are duct temperature "
        + "(AHU 94-95) and room temperature (AHU 96-97), so RH, EC fan "
        + "frequency, EC fan temperature and every EF reading stay uncoloured.";

    wrap.appendChild(note);

    return wrap;
}

function createG8AhuCard(unit) {
    return G8_AHU_9495.includes(unit.name)
        ? createG8Ahu9495Card(unit)
        : createG8Ahu9697Card(unit);
}

/*
 * Placeholder for a G8 unit the API did not return.
 *
 * The card is drawn in its proper slot and names the unit, so a missing unit
 * reads as "this one is not reporting" rather than as a unit that does not
 * exist. It carries no numbers at all — not even a zero — because the whole
 * point is that nothing is known about it. It sits in the UNKNOWN band, the
 * same dashed neutral surface the AHU page gives a unit with no health
 * reading, and its grey dot says the operating state is unknown too.
 */
function createG8MissingCard(name) {
    const card = document.createElement("div");
    card.className = "ahu-card g8-card is-unknown";
    card.dataset.band = "unknown";
    card.dataset.run = "unknown";
    card.dataset.condition = "unknown";

    card.appendChild(g8CardHeader(name, "unknown"));

    const metrics = document.createElement("div");
    metrics.className = "compact-metrics";

    metrics.appendChild(g8Metric("Status", "NO DATA"));

    card.appendChild(metrics);

    return card;
}

/*
 * EF 58-61 — Daikin / Niagara, via api_ef.php's EXHAUST_FAN_G8 key.
 *
 * Status, Frequency (Hz) and Motor Current (A). The status colours reuse the
 * same getEfStatus() rules as Panel 1-9, so a G8 fan and a panel fan read the
 * same way.
 *
 * The card itself follows the AHU page: a neutral health surface plus the
 * operating dot in the header, instead of a green card. The Status row is kept
 * as a written RUN / OFF because it is the one reading a reader can quote, and
 * the value colours still carry the same meaning they always did.
 */
function createG8EfCard(unit) {
    /*
     * Telemetry Freshness & Stale Check (Phase 2):
     * If telemetry is stale (> STALE_THRESHOLD_SECONDS), unit status is forced to "unknown",
     * frequency and current values become "—", and subtext displays last known update time.
     */
    const serverTime = allData.efServerTime || (allData.ALARM && allData.ALARM.server_time) || null;
    const serverEpoch = allData.efServerEpoch || (allData.ALARM && allData.ALARM.server_epoch) || null;
    const sourceTzOffset = allData.efSourceTzOffset || (allData.ALARM && allData.ALARM.source_tz_offset) || null;
    const isStale = isTelemetryStale(unit, serverTime, STALE_THRESHOLD_SECONDS, unit.age_seconds);
    /*
     * Phase 2 Tahap 2: Evaluasi status trip untuk EF 58-61 pada halaman G8.
     * Bila trip=1 dan data tidak basi, unit berstatus TRIP.
     */
    const isTrip = !isStale && unit.trip === 1;
    const band = isStale ? "unknown" : g8EfBandOf(unit);
    const state = isStale ? "unknown" : (isTrip ? "trip" : g8RunState(unit.status));
    const isPm = typeof isUnitInMaintenance === "function" && isUnitInMaintenance("EXHAUST_FAN", unit.name);

    const card = document.createElement("div");
    card.className = g8CardClass(band) + (isStale ? " is-stale" : "") + (isTrip ? " is-trip" : "");
    card.dataset.band = band;
    card.dataset.run = state;
    card.dataset.condition = isStale ? "unknown" : g8EfCondition(unit);

    /*
     * For stale cards, state is "unknown", so show run dot and UNKNOWN label in header.
     * Phase 2 Tahap 2: Sertakan badge TRIP / TRIP · PM pada header bila unit trip.
     */
    const headerEl = g8CardHeader(unit.name ?? "", isTrip ? "off" : state, isStale);
    if (isTrip) {
        const tripBadge = document.createElement("span");
        if (isPm) {
            tripBadge.className = "g8-badge-trip g8-badge-trip-pm";
            tripBadge.textContent = "TRIP · PM";
            tripBadge.title = "EF Trip Protection aktif (MCB/kontak proteksi), PM aktif (alarm dibisukan)";
        } else {
            tripBadge.className = "g8-badge-trip";
            tripBadge.textContent = "TRIP";
            tripBadge.title = "EF Trip Protection aktif (trip kontak proteksi)";
        }
        const runContainer = headerEl.querySelector(".g8-run");
        if (runContainer) {
            runContainer.insertBefore(tripBadge, runContainer.firstChild);
        } else {
            headerEl.appendChild(tripBadge);
        }
    }
    card.appendChild(headerEl);

    const metrics = document.createElement("div");
    metrics.className = "compact-metrics";

    if (isStale) {
        metrics.appendChild(g8Metric("Status", "—", "g8-val-unknown"));
        metrics.appendChild(g8Metric("Frequency", "—"));
        metrics.appendChild(g8Metric("Motor Current", "—"));
        card.appendChild(metrics);

        const staleSub = document.createElement("div");
        staleSub.className = "g8-stale-subtext";
        /* Phase 2 Tahap A: Teks kualitas data buruk bila status titik unit tidak ok */
        staleSub.textContent = isUnitQualityBad(unit)
            ? "kualitas data buruk (down/fault/stale)"
            : ("Data " + formatRelativeTime(unit.last_update, serverTime, serverEpoch, sourceTzOffset) + " lalu");
        card.appendChild(staleSub);
    } else {
        /* Phase 2 Tahap 2: Teks status jujur TRIP (bukan sekadar OFF) pada baris Status */
        if (isTrip) {
            metrics.appendChild(g8Metric(
                "Status",
                "TRIP",
                "g8-val-alarm"
            ));
        } else {
            metrics.appendChild(g8Metric(
                "Status",
                g8BoolText(unit.status, "RUN", "OFF"),
                g8BoolClass(unit.status)
            ));
        }
        /*
         * Perbaikan regresi Phase 2: Kualitas metrik per titik ('ok', 'stale', 'bad').
         * Metrik 'stale' -> tampil nilai tetapi diredupkan (.g8-val-stale) dan diberi tooltip "nilai belum diperbarui (stale)".
         * Metrik 'bad' -> tampil "—".
         */
        const pq = unit.point_quality || {};
        const freqStale = pq.frequency === "stale";
        const freqBad = pq.frequency === "bad" || unit.frequency === null;
        const freqText = freqBad ? "—" : g8Format(unit.frequency, " Hz");
        const freqCls = freqStale ? "g8-val-stale" : "";
        metrics.appendChild(g8Metric("Frequency", freqText, freqCls));

        const curStale = pq.motor_current === "stale";
        const curBad = pq.motor_current === "bad" || unit.motor_current === null;
        const curText = curBad ? "—" : g8Format(unit.motor_current, " A");
        const curCls = curStale ? "g8-val-stale" : "";
        metrics.appendChild(g8Metric("Motor Current", curText, curCls));
        card.appendChild(metrics);
    }

    return card;
}

/*
 * One equipment group: the AHU page's section header, a grid of cards, and an
 * optional footnote.
 *
 * The header reuses the AHU page's own .ahu-section-head / .ahu-section-title /
 * .ahu-section-note triple — title on the left, unit count on the right — so a
 * group title here is typographically the same object as a band title on the
 * AHU page. It deliberately carries no band modifier: the group is a container,
 * not a health state, so its title keeps the inherited colour instead of
 * claiming green, amber or red for four units with four different states.
 */
function g8Group(title, cards, note) {
    const group = document.createElement("section");
    group.className = "ahu-section g8-group";

    const header = document.createElement("div");
    header.className = "ahu-section-head";

    const titleEl = document.createElement("h2");
    titleEl.className = "ahu-section-title";
    titleEl.textContent = title;

    const count = document.createElement("span");
    count.className = "ahu-section-note";
    count.textContent = cards.length + (cards.length === 1 ? " unit" : " units");

    header.appendChild(titleEl);
    header.appendChild(count);
    group.appendChild(header);

    const cardGrid = document.createElement("div");
    cardGrid.className = "g8-group-grid";

    cards.forEach(card => cardGrid.appendChild(card));
    group.appendChild(cardGrid);

    if (note) {
        const noteEl = document.createElement("div");
        noteEl.className = "g8-note";
        noteEl.textContent = note;
        group.appendChild(noteEl);
    }

    return group;
}

/*
 * Explains the dashes on the AHU cards, once, instead of leaving the reader to
 * guess whether they are a fault.
 *
 * Two separate points can be uncollected, and the note reports each from the
 * data rather than assuming a cause:
 *
 *  - AHU 96-97 EC fan telemetry (trip / frequency / motor, electronics and
 *    module temperature). These points are in the daikin_points master and the
 *    query LEFT JOINs them, so a unit with no written values shows "—".
 *
 *  - AHU 94-95 EC fan frequency (the EC_FAN*_SPEED points). The points exist
 *    in the hnx_g8_points master with unit "Hz", but hnx_g8_current holds no
 *    value for them yet.
 *
 * The note names only the units that actually have no value. It deliberately
 * does not claim which unit is "the broken one": it reports what is missing,
 * and disappears on its own the moment the values start arriving. Showing 0
 * instead would claim a measurement nobody took.
 */
function g8EcFanNote(ahuByName) {
    const metrics = ["trip", "frequency", "temp_motor", "temp_electronic", "temp_module"];

    /*
     * Units whose whole source could not be read (api_ahu.php sets
     * source_available=false when the hnx_g8 tables are unreachable). This is
     * reported FIRST and separately from the uncollected-point cases below: a
     * source that cannot be read at all is a different fact from a mapped
     * point nobody has written yet, and conflating them would send someone
     * looking for a poller that is running fine.
     */
    const sourceMissing = G8_AHU_9495.filter(name => {
        const unit = ahuByName[name];

        return unit && unit.source_available === false;
    });

    const ecFanMissing = G8_AHU_9697.filter(name => {
        const unit = ahuByName[name];

        if (!unit || !unit.ec_fans) {
            return false;
        }

        /* Report the unit only when it has no value at all. */
        return !Object.keys(unit.ec_fans).some(k => {
            const fan = unit.ec_fans[k];

            return fan && metrics.some(m => fan[m] !== null && fan[m] !== undefined);
        });
    });

    /*
     * Only units whose source IS readable can be reported as "points mapped
     * but not written" — for an unreachable source every point is unknown for
     * a different reason, already stated above.
     */
    const freqMissing = G8_AHU_9495.filter(name => {
        const unit = ahuByName[name];

        if (!unit || unit.source_available === false) {
            return false;
        }

        return [1, 2, 3].every(n => {
            const v = unit["fan" + n + "_frequency"];

            return v === null || v === undefined;
        });
    });

    const parts = [];

    if (sourceMissing.length) {
        parts.push("The HNX G8 source for " + sourceMissing.join(", ")
            + " is not reachable from this database, so these units are shown "
            + "as unknown " + G8_EMPTY + " rather than as stopped or zero.");
    }

    if (freqMissing.length) {
        parts.push("EC fan frequency (" + freqMissing.join(", ")
            + ") has no reading yet — the points are mapped but not written, so "
            + "they show " + G8_EMPTY + " rather than zero.");
    }

    if (ecFanMissing.length) {
        parts.push("EC fan telemetry (trip, frequency, motor / electronics / "
            + "module temperature) has no reading yet for "
            + ecFanMissing.join(", ") + " — the points are mapped but not "
            + "written, so they show " + G8_EMPTY + " rather than zero.");
    }

    return parts.length ? parts.join(" ") : null;
}

function renderAhuEfG8() {
    /*
     * The AHU page's own page-level class, which is what gives this page the
     * same container padding and the same "display: block" grid override. The
     * old .hvac-view class was the HVAC SC matrix's, and it dragged that
     * page's box vocabulary in with it.
     */
    grid.classList.add("ahu-view");

    sectionTitle.textContent = "AHU / EF G8";

    const ahuData = Array.isArray(allData.AHU) ? allData.AHU : [];
    const efData = Array.isArray(allData.EXHAUST_FAN_G8) ? allData.EXHAUST_FAN_G8 : [];

    /*
     * Indexed by name and then walked in the order the constants declare, so
     * the page always lays the four cards out in the same positions and a unit
     * the API did not send leaves a gap instead of shifting its neighbours.
     */
    const ahuByName = {};
    ahuData.forEach(unit => {
        if (unit && unit.name) {
            ahuByName[unit.name] = unit;
        }
    });

    const efByName = {};
    efData.forEach(unit => {
        if (unit && unit.name) {
            efByName[unit.name] = unit;
        }
    });

    /*
     * Walked in the order the constants declare, and a unit the API did not
     * send becomes an explicit placeholder card rather than being filtered
     * out. The comment above promises the four cards keep their positions and
     * a missing unit "leaves a gap instead of shifting its neighbours", but
     * .filter() did the opposite: it collapsed the row, so AHU 95 slid into
     * AHU 94's place and the page silently showed three cards where the
     * reader expects four. The placeholder holds the slot and names the unit,
     * so the absence is visible instead of disguised.
     */
    const ahuCards = G8_AHU_NAMES.map(name => {
        return ahuByName[name]
            ? createG8AhuCard(ahuByName[name])
            : createG8MissingCard(name);
    });

    const efCards = G8_EF_NAMES.map(name => {
        return efByName[name]
            ? createG8EfCard(efByName[name])
            : createG8MissingCard(name);
    });

    unitCount.textContent = (ahuCards.length + efCards.length) + " units";

    const page = document.createElement("div");
    page.className = "g8-page";

    /*
     * Freshness & quality check for Daikin telemetry (AHU 96-97 & EF 58-61):
     * Phase 2 Tahap A: Bila ada titik status unit dengan kualitas buruk, tampilkan pesan yang menyebut unitnya.
     */
    const serverTime = allData.ahuServerTime || allData.efServerTime || (allData.ALARM && allData.ALARM.server_time) || null;
    const serverEpoch = allData.ahuServerEpoch || allData.efServerEpoch || (allData.ALARM && allData.ALARM.server_epoch) || null;
    const sourceTzOffset = allData.ahuSourceTzOffset || allData.efSourceTzOffset || (allData.ALARM && allData.ALARM.source_tz_offset) || null;
    const daikinUnitsPresent = ahuData.some(u => G8_AHU_9697.includes(u.name)) || efData.length > 0;
    const g8DaikinUnits = [
        ...ahuData.filter(u => G8_AHU_9697.includes(u.name)),
        ...efData.filter(u => isDaikinUnit(u))
    ];
    const badQualityG8 = g8DaikinUnits.filter(u => isUnitQualityBad(u));

    if (badQualityG8.length > 0) {
        const names = badQualityG8.map(u => u.name).join(", ");
        const bannerMsg = "Kualitas data telemetri buruk pada unit: " + names + " (down/fault/stale).";
        page.appendChild(createStaleBanner(bannerMsg));
    } else if (daikinUnitsPresent && allData.sourceFreshness && allData.sourceFreshness.DAIKIN === false) {
        const relTime = formatRelativeTime(allData.sourceFreshness.latestDaikinUpdate, serverTime, serverEpoch, sourceTzOffset);
        const bannerMsg = "Data telemetri Daikin (AHU 96-97 & EF 58-61) tidak diperbarui sejak " + relTime + " lalu (komunikasi terputus).";
        page.appendChild(createStaleBanner(bannerMsg));
    }

    /*
     * The summary comes first, before the two groups, because the question it
     * answers — "is anything wrong right now" — is the one an operator arrives
     * with. It is built from the unit objects rather than by reading the cards,
     * so it cannot lag a card that failed to render.
     */
    page.appendChild(g8Summary(ahuByName, efByName));
    page.appendChild(g8Group("AHU 94 - 97", ahuCards, g8EcFanNote(ahuByName)));
    page.appendChild(g8Group("EXHAUST FAN 58 - 61", efCards, null));

    grid.appendChild(page);
}

function renderExhaustFan() {
    const data = allData.EXHAUST_FAN;

    sectionTitle.textContent = "EXHAUST FAN";
    grid.classList.remove("hvac-view");

    if (!Array.isArray(data)) {
        unitCount.textContent = "0 units";
        clearPageFilters();
        return;
    }

    const g8Data = Array.isArray(allData.EXHAUST_FAN_G8)
        ? allData.EXHAUST_FAN_G8
        : [];
    const g8Count = g8Data.length;
    const totalCount = data.length + g8Count;

    unitCount.textContent = totalCount + " units";

    // Summary counts for operating status
    let runCount = 0;
    let offCount = 0;
    let unknownCount = 0;

    data.forEach(unit => {
        const s = getEfStatus(unit);
        if (s === "run") runCount++;
        else if (s === "off") offCount++;
        else unknownCount++;
    });

    g8Data.forEach(unit => {
        const s = getEfStatus(unit);
        if (s === "run") runCount++;
        else if (s === "off") offCount++;
        else unknownCount++;
    });

    // Compact Dashboard Summary Tiles in pageFilters
    clearPageFilters();
    const summary = document.createElement("div");
    summary.className = "ef-summary";

    const runTile = ahuBuildTile("RUNNING", String(runCount), "is-ef-run");
    summary.appendChild(runTile);

    const offTile = ahuBuildTile("STOPPED", String(offCount), offCount > 0 ? "is-ef-off has-stopped" : "is-ef-off");
    summary.appendChild(offTile);

    const unkTile = ahuBuildTile("UNKNOWN", String(unknownCount), "is-ef-unknown");
    summary.appendChild(unkTile);

    pageFilters.appendChild(summary);

    const panels = {};

    data.forEach(unit => {
        const panelNo = Number(unit.panel_no);

        if (!panels[panelNo]) {
            panels[panelNo] = [];
        }

        panels[panelNo].push(unit);
    });

    Object.keys(panels)
        .sort((a, b) => Number(a) - Number(b))
        .forEach(panelNo => {
            const panel = document.createElement("section");
            panel.className = "ef-panel";

            const header = document.createElement("div");
            header.className = "ef-panel-header";

            const title = document.createElement("span");
            title.className = "ef-panel-title";
            title.textContent = "Panel " + panelNo;
            header.appendChild(title);

            const count = document.createElement("span");
            count.className = "ef-panel-count";
            count.textContent = panels[panelNo].length + " units";
            header.appendChild(count);

            panel.appendChild(header);

            const panelGrid = document.createElement("div");
            panelGrid.className = "ef-grid";

            panels[panelNo].forEach(unit => {
                panelGrid.appendChild(createEfCard(unit));
            });

            panel.appendChild(panelGrid);
            grid.appendChild(panel);
        });

    /*
     * Exhaust Fan G8 — EF 58-61.
     *
     * A separate groupbox AFTER Panel 1-9. These fans come from a different
     * source (the Daikin poller, via the EXHAUST_FAN_G8 key) and must never be
     * merged into the panel grouping above.
     */
    if (g8Data.length > 0) {
        const g8Panel = document.createElement("section");
        g8Panel.className = "ef-panel ef-panel-g8";

        const g8Header = document.createElement("div");
        g8Header.className = "ef-panel-header";

        const g8Title = document.createElement("span");
        g8Title.className = "ef-panel-title";
        g8Title.textContent = "Exhaust Fan G8";
        g8Header.appendChild(g8Title);

        const g8CountEl = document.createElement("span");
        g8CountEl.className = "ef-panel-count";
        g8CountEl.textContent = g8Data.length + " units";
        g8Header.appendChild(g8CountEl);

        g8Panel.appendChild(g8Header);

        /*
         * Freshness & quality banner for Exhaust Fan G8 (Daikin poller):
         * Phase 2 Tahap A: Bila ada titik status unit dengan kualitas buruk, tampilkan pesan yang menyebut unitnya.
         */
        const serverTime = allData.efServerTime || (allData.ALARM && allData.ALARM.server_time) || null;
        const badQualityEf = (Array.isArray(g8Data) ? g8Data : []).filter(u => isUnitQualityBad(u));
        if (badQualityEf.length > 0) {
            const names = badQualityEf.map(u => u.name).join(", ");
            const bannerMsg = "Kualitas data telemetri buruk pada " + names + " (down/fault/stale).";
            g8Panel.appendChild(createStaleBanner(bannerMsg));
        } else if (allData.sourceFreshness && allData.sourceFreshness.DAIKIN === false) {
            const relTime = formatRelativeTime(allData.sourceFreshness.latestDaikinUpdate, serverTime, serverEpoch, sourceTzOffset);
            const bannerMsg = "Data Exhaust Fan G8 tidak diperbarui sejak " + relTime + " lalu (komunikasi terputus).";
            g8Panel.appendChild(createStaleBanner(bannerMsg));
        }

        const g8Grid = document.createElement("div");
        g8Grid.className = "ef-grid";

        g8Data.forEach(unit => {
            g8Grid.appendChild(createEfCard(unit));
        });

        g8Panel.appendChild(g8Grid);
        grid.appendChild(g8Panel);
    }

    fitExhaustFanToViewport();
}

/*
 * Keeps the G8 cards exactly as wide as a Panel 1-9 card.
 *
 * The G8 band spans the full width of the grid, so with `1fr` columns its 4
 * cards would stretch to ~460px — 2.5x the panel cards and visibly oversized.
 * The panel card width is measured from the DOM instead of assumed, because
 * it depends on the viewport, the grid's column count and the gap. --ef-card-w
 * then sizes the G8 tracks (see ef.css).
 *
 * Falls back to leaving the CSS default in place when no panel card exists yet.
 */
function syncG8CardWidth() {
    const panelCard = grid.querySelector(".ef-panel:not(.ef-panel-g8) .unit-card.ef-card");

    if (!panelCard) {
        grid.style.removeProperty("--ef-card-w");
        return;
    }

    const w = panelCard.getBoundingClientRect().width;

    if (w > 0) {
        grid.style.setProperty("--ef-card-w", Math.round(w) + "px");
    }
}

/*
 * Fits the whole EXHAUST FAN page into the real viewport, with no scrolling.
 *
 * Requirement: 9 panels + the G8 band (59 fans) must all be visible on a
 * 1920x1080 desktop page, without shrinking the cards further than necessary.
 * A hard-coded card height cannot guarantee either half of that: the actual
 * CSS viewport is shorter than the physical 1080px once browser chrome is
 * subtracted, and it varies per machine.
 *
 * Rather than model the layout in arithmetic (panel padding + header + gaps +
 * rows per panel), this sets --ef-card-h and MEASURES the resulting grid
 * height, then binary-searches for the largest height that still fits. It
 * therefore cannot be wrong about the layout: whatever the panel padding,
 * gaps, wrapped rows or font metrics turn out to be, the measured height is
 * the real one.
 *
 * The search shrinks the cards only as far as the viewport actually requires,
 * and stops at a readable floor. If even the floor does not fit, the floor
 * wins and the page is allowed to overflow rather than become unreadable.
 *
 * Desktop keeps its overflow-y:hidden from style.css; mobile and tablet are
 * allowed to scroll and are left on the CSS defaults.
 */
function fitExhaustFanToViewport() {
    const MIN_CARD_H = 40;   // readable floor; never go below this
    const MAX_CARD_H = 64;   // compact card design matching AHU
    const MIN_FIT_W = 1101;  // below this the grid drops to 2 columns

    /*
     * Only fit where the EF grid is still multi-column (laptop and up). Below
     * 1101px the responsive rules switch it to 2 columns and the panels stack
     * far too tall for a fit to be sensible, so the page is allowed to scroll
     * there — that covers tablet portrait and phones.
     */
    if (window.innerWidth < MIN_FIT_W) {
        grid.style.removeProperty("--ef-card-h");
        grid.style.removeProperty("gap");
        grid.style.removeProperty("padding-bottom");
        return;
    }

    if (!grid.querySelector(".ef-panel")) {
        grid.style.removeProperty("--ef-card-h");
        grid.style.removeProperty("gap");
        grid.style.removeProperty("padding-bottom");
        return;
    }

    // Start from the stylesheet's own spacing so a previous fit — possibly for
    // a much shorter viewport — cannot leave its tightened values behind.
    grid.style.removeProperty("gap");
    grid.style.removeProperty("padding-bottom");

    const footer = document.querySelector("footer");
    const footerH = footer ? footer.getBoundingClientRect().height : 0;

    // Space the grid may occupy inside the viewport, in document coordinates.
    const limit = window.innerHeight - footerH;

    const apply = h => {
        grid.style.setProperty("--ef-card-h", h + "px");
        syncG8CardWidth();
        // Read the real height back after the browser has laid it out. The
        // bounding rect is the border box, so the grid's own padding is
        // already included in what has to fit.
        return grid.getBoundingClientRect().bottom;
    };

    // Does the grid fit within the viewport at this card height?
    const fits = h => apply(h) <= limit;

    /*
     * Spend the gaps before the cards.
     *
     * The space BETWEEN panels costs nothing in readability, so on a short
     * viewport it is tightened first. Only when the tightest gap still leaves
     * the cards above the readable floor are the cards themselves shrunk.
     * This is what lets a 768px-tall laptop fit without unreadable cards.
     */
    for (const gap of [12, 6, 3]) {
        grid.style.gap = gap + "px";

        if (!fits(MIN_CARD_H)) {
            continue;   // still too tall even at the readable floor
        }

        if (fits(MAX_CARD_H)) {
            // Everything fits at full size — do not shrink at all.
            apply(MAX_CARD_H);
            return;
        }

        // Largest height in [MIN_CARD_H, MAX_CARD_H] whose grid still fits.
        let lo = MIN_CARD_H;
        let hi = MAX_CARD_H;

        while (hi - lo > 1) {
            const mid = Math.floor((lo + hi) / 2);
            if (fits(mid)) {
                lo = mid;
            } else {
                hi = mid;
            }
        }

        apply(lo);
        return;
    }

    /*
     * The floor plus the tightest gap still overflows — the remaining slack is
     * the grid's own bottom padding. Reclaim it before touching the cards
     * again, since trailing whitespace costs nothing either.
     */
    grid.style.gap = "3px";
    grid.style.paddingBottom = "6px";

    if (fits(MIN_CARD_H)) {
        apply(MIN_CARD_H);
        return;
    }

    /*
     * Genuinely out of room. Keep the readable floor rather than shrink the
     * cards further: the requirement is explicit that they must not be made
     * too small just to fit. The viewport is simply too short for 59 fans.
     */
    apply(MIN_CARD_H);
}
/* =========================================================
   ROOM TEMP & RH — CURRENT VIEW (severity dashboard)
   =========================================================

   Same page vocabulary as the AHU dashboard so one colour means one thing:
   summary tiles, "Issues First" / "All N" chips, a search box, and a WARNING
   section drawn before the normal ones. Only what has no AHU equivalent is new:
   the .rt-* tile (temperature + RH + a short reason line).

   Health rule (unchanged from the old cards): a unit is WARNING when its
   temperature or RH is above the *_max limit api_room.php sends with it.
   OUTDOOR units carry no limit, so they are reference readings and can never
   be WARNING. A unit with neither reading is UNKNOWN, never "normal".
   ========================================================= */

const ROOM_FILTER_ISSUES = "issues";
const ROOM_FILTER_ALL = "all";

/*
 * View state lives outside the DOM, like ahuView, so the poll's re-render
 * cannot reset the reader's filter or search text. searchFocused is captured at
 * the top of renderEquipment() for the same reason it is on the AHU page.
 */
const roomFilter = {
    mode: ROOM_FILTER_ISSUES,
    searchRaw: "",
    search: "",
    searchFocused: false
};

let roomSectionsHost = null;
let roomUnits = [];

/*
 * Wide screens (desktop / wall display) draw one panel per building side by
 * side; narrower ones keep the stacked WARNING + building sections. The query
 * is read at render time, and a change (window resized, device rotated) redraws
 * just the sections - the controls and the search caret are left alone.
 */
const ROOM_WIDE_QUERY = window.matchMedia("(min-width: 1100px)");

ROOM_WIDE_QUERY.addEventListener("change", () => {
    if (roomSectionsHost && roomSectionsHost.isConnected) {
        roomRenderSections();
    }
});

/*
 * Building groups. device_id decides the group: 10203 = G1-G2, 10202 = G3,
 * "daikin" = G8 (AHU 96 / 97 read from daikin_current). Anything else lands in
 * "Other" so a new sensor is never silently dropped.
 */
const ROOM_GROUP_DEFS = [
    { key: "G1-G2", label: "G1-G2 Building", subtitle: "Device 10203 · 5 rooms + outdoor", match: u => u.device_id === 10203 },
    { key: "G3",    label: "G3 Building",    subtitle: "Device 10202 · 3 rooms + outdoor", match: u => u.device_id === 10202 },
    { key: "G8",    label: "G8 Building",    subtitle: "Daikin AHU 96 & 97",               match: u => u.device_id === "daikin" }
];

const ROOM_GROUP_OTHER = { key: "Other", label: "Other", subtitle: "Uncategorised units" };

/* null / "" / NaN stay null, so a missing reading is never treated as 0. */
function roomNum(value) {
    if (value === null || value === undefined || value === "") {
        return null;
    }

    const n = Number(value);

    return Number.isFinite(n) ? n : null;
}

function roomFmt(value) {
    const n = roomNum(value);

    return n === null ? "--" : n.toFixed(1);
}

function roomIsOutdoor(unit) {
    return unit.type === "OUTDOOR";
}

function roomGroupOf(unit) {
    return ROOM_GROUP_DEFS.find(g => g.match(unit)) || ROOM_GROUP_OTHER;
}

/*
 * Daikin AHU 96-97 arrive already named "AHU 96" / "AHU 97" and are shown
 * verbatim; prefixing "ROOM " would mislabel them. Every other name is
 * prefixed only when the API did not already do it.
 */
function roomDisplayName(unit) {
    const raw = unit.name ?? "";
    const upper = raw.toUpperCase();

    if (upper.startsWith("ROOM") || upper.startsWith("OUTDOOR") || upper.startsWith("AHU")) {
        return raw;
    }

    return (roomIsOutdoor(unit) ? "OUTDOOR " : "ROOM ") + raw;
}

/* Which of the unit's two readings are above their own limit. */
function roomOver(unit) {
    return {
        temp: isOutOfRange(unit.temp, null, unit.temp_max),
        rh: isOutOfRange(unit.rh, null, unit.rh_max)
    };
}

/* Short reason text, e.g. "Temp 30.2 > 30.0 °C". Empty array when healthy. */
function roomReasons(unit) {
    const over = roomOver(unit);
    const reasons = [];

    if (over.temp) {
        reasons.push("Temp " + roomFmt(unit.temp) + " > " + roomFmt(unit.temp_max) + " °C");
    }

    if (over.rh) {
        reasons.push("RH " + roomFmt(unit.rh) + " > " + roomFmt(unit.rh_max) + " %");
    }

    return reasons;
}

/* HEALTH band: warning > unknown (nothing measured) > normal. */
function roomBandOf(unit) {
    if (roomReasons(unit).length > 0) {
        return "warning";
    }

    if (roomNum(unit.temp) === null && roomNum(unit.rh) === null) {
        return "unknown";
    }

    return "normal";
}

/* How far past its limit the worst reading is, as a fraction of that limit. */
function roomSeverity(unit) {
    let worst = 0;

    [["temp", "temp_max"], ["rh", "rh_max"]].forEach(pair => {
        const value = roomNum(unit[pair[0]]);
        const max = roomNum(unit[pair[1]]);

        if (value !== null && max !== null && max > 0 && value > max) {
            worst = Math.max(worst, (value - max) / max);
        }
    });

    return worst;
}

function roomMatchesSearch(unit) {
    if (!roomFilter.search) {
        return true;
    }

    const haystack = (roomDisplayName(unit) + " " + roomGroupOf(unit).label).toLowerCase();

    return haystack.includes(roomFilter.search);
}

/* Min / max / avg of one field over a list; null when nothing was measured. */
function roomStats(units, field) {
    const values = units.map(u => roomNum(u[field])).filter(v => v !== null);

    if (!values.length) {
        return null;
    }

    return {
        min: Math.min(...values),
        max: Math.max(...values),
        avg: values.reduce((a, b) => a + b, 0) / values.length
    };
}

/*
 * One room tile: name, temperature (the main value), RH with a bar, and a
 * reason line only when the unit is WARNING. The warning band is drawn on the
 * tile and the reason is written out, so it never depends on colour alone.
 */
function roomBuildTile(unit, showGroup) {
    const band = roomBandOf(unit);
    const over = roomOver(unit);

    const tile = document.createElement("div");
    tile.className = "rt-tile is-" + band + (roomIsOutdoor(unit) ? " is-outdoor" : "");

    /* ---- Header: name (+ building when listed outside its building) ---- */
    const head = document.createElement("div");
    head.className = "rt-head";

    const name = document.createElement("span");
    name.className = "rt-name";
    name.textContent = roomDisplayName(unit) + (showGroup ? " · " + roomGroupOf(unit).key : "");
    head.appendChild(name);

    if (roomIsOutdoor(unit)) {
        const tag = document.createElement("span");
        tag.className = "rt-tag";
        tag.textContent = "REF";
        tag.title = "Outdoor reference - not evaluated against a limit";
        head.appendChild(tag);
    }

    tile.appendChild(head);

    /* ---- Temperature ---- */
    const temp = document.createElement("div");
    temp.className = "rt-temp" + (over.temp ? " is-over" : "");

    const tempNum = document.createElement("span");
    tempNum.className = "rt-num";
    tempNum.textContent = roomFmt(unit.temp);
    temp.appendChild(tempNum);

    const tempUnit = document.createElement("span");
    tempUnit.className = "rt-unit";
    tempUnit.textContent = " °C";
    temp.appendChild(tempUnit);

    tile.appendChild(temp);

    /* ---- RH: value plus a thin bar with a tick at the limit ---- */
    const rh = document.createElement("div");
    rh.className = "rt-rh" + (over.rh ? " is-over" : "");

    const rhVal = document.createElement("span");
    rhVal.className = "rt-rh-val";
    rhVal.textContent = roomFmt(unit.rh) + " % RH";
    rh.appendChild(rhVal);

    const rhNum = roomNum(unit.rh);

    if (rhNum !== null) {
        const bar = document.createElement("span");
        bar.className = "rt-bar";

        const fill = document.createElement("i");
        fill.className = "rt-fill";
        fill.style.width = Math.max(0, Math.min(100, rhNum)) + "%";
        bar.appendChild(fill);

        const rhMax = roomNum(unit.rh_max);

        if (rhMax !== null) {
            const limit = document.createElement("u");
            limit.className = "rt-limit";
            limit.style.left = Math.max(0, Math.min(100, rhMax)) + "%";
            bar.appendChild(limit);
        }

        rh.appendChild(bar);
    }

    tile.appendChild(rh);

    /* ---- Reason line (WARNING only) ---- */
    if (band === "warning") {
        const why = document.createElement("div");
        why.className = "rt-why";
        why.textContent = "▲ " + roomReasons(unit).join(" · ");
        tile.appendChild(why);
    }

    return tile;
}

/*
 * A section = header (title, optional subtitle, optional note on the right) and
 * a grid of tiles. The AHU section classes are reused, so is-warning gives the
 * same amber title the AHU page uses.
 */
function roomBuildSection(opts, units, showGroup) {
    const section = document.createElement("section");
    section.className = "ahu-section" + (opts.cls ? " " + opts.cls : "");

    const head = document.createElement("div");
    head.className = "ahu-section-head";

    const title = document.createElement("h2");
    title.className = "ahu-section-title";
    title.textContent = opts.title;

    if (opts.subtitle) {
        const sub = document.createElement("span");
        sub.className = "rt-sub";
        sub.textContent = opts.subtitle;
        title.appendChild(sub);
    }

    head.appendChild(title);

    if (opts.note) {
        const note = document.createElement("span");
        note.className = "ahu-section-note";
        note.textContent = opts.note;
        head.appendChild(note);
    }

    section.appendChild(head);

    const tiles = document.createElement("div");
    tiles.className = "rt-tiles";
    units.forEach(unit => tiles.appendChild(roomBuildTile(unit, showGroup)));
    section.appendChild(tiles);

    return section;
}

/* "Temp 28.9-33.8 °C avg 30.3 · RH 47.4-59.0 % avg 54.3" for a building. */
function roomGroupNote(units) {
    const t = roomStats(units, "temp");
    const h = roomStats(units, "rh");
    const parts = [];

    if (t) {
        parts.push("Temp " + t.min.toFixed(1) + "–" + t.max.toFixed(1) + " °C · avg " + t.avg.toFixed(1));
    }

    if (h) {
        parts.push("RH " + h.min.toFixed(1) + "–" + h.max.toFixed(1) + " % · avg " + h.avg.toFixed(1));
    }

    return parts.join("  |  ");
}

/*
 * One building panel for wide screens: header (name, subtitle, health badge),
 * a two-metric stats strip, then the tiles in two columns. The badge counts the
 * whole building, not just the tiles that pass the search, so it stays true
 * while the reader filters.
 */
function roomBuildPanel(group, members, whole) {
    const panel = document.createElement("section");
    panel.className = "rt-panel";

    /* ---- Header ---- */
    const head = document.createElement("div");
    head.className = "rt-panel-head";

    const titles = document.createElement("div");
    titles.className = "rt-panel-titles";

    const title = document.createElement("h2");
    title.className = "rt-panel-title";
    title.textContent = group.label.toUpperCase();
    titles.appendChild(title);

    const sub = document.createElement("span");
    sub.className = "rt-panel-sub";
    sub.textContent = group.subtitle;
    titles.appendChild(sub);

    head.appendChild(titles);

    const warnCount = whole.filter(u => roomBandOf(u) === "warning").length;
    const badge = document.createElement("span");
    badge.className = "rt-badge " + (warnCount > 0 ? "is-warning" : "is-ok");
    badge.textContent = warnCount > 0 ? "▲ " + warnCount + " WARNING" : "ALL NORMAL";
    head.appendChild(badge);

    panel.appendChild(head);

    /* ---- Stats strip: temperature and RH range over the whole building ---- */
    const stats = document.createElement("div");
    stats.className = "rt-panel-stats";

    [
        { label: "TEMP", data: roomStats(whole, "temp"), unit: "°C" },
        { label: "RH", data: roomStats(whole, "rh"), unit: "%" }
    ].forEach(item => {
        const box = document.createElement("div");
        box.className = "rt-stat";

        const label = document.createElement("span");
        label.className = "rt-stat-label";
        label.textContent = item.label;
        box.appendChild(label);

        const range = document.createElement("span");
        range.className = "rt-stat-range";
        range.textContent = item.data
            ? item.data.min.toFixed(1) + "–" + item.data.max.toFixed(1) + " " + item.unit
            : "--";
        box.appendChild(range);

        const avg = document.createElement("span");
        avg.className = "rt-stat-avg";
        avg.textContent = item.data ? "avg " + item.data.avg.toFixed(1) : "";
        box.appendChild(avg);

        stats.appendChild(box);
    });

    panel.appendChild(stats);

    /* ---- Tiles ---- */
    const tiles = document.createElement("div");
    tiles.className = "rt-tiles";
    members.forEach(unit => tiles.appendChild(roomBuildTile(unit, false)));
    panel.appendChild(tiles);

    return panel;
}

/*
 * Rebuilds only the sections, leaving the controls (and the search box's focus
 * and caret) untouched, exactly like ahuRenderSections().
 */
function roomRenderSections() {
    if (!roomSectionsHost) {
        return;
    }

    roomSectionsHost.innerHTML = "";

    const visible = roomUnits.filter(roomMatchesSearch);

    if (visible.length === 0) {
        const empty = document.createElement("div");
        empty.className = "ahu-empty";
        empty.textContent = roomFilter.search
            ? "No units match your search."
            : "No room units to display.";
        roomSectionsHost.appendChild(empty);
        return;
    }

    /*
     * Wide layout: one panel per building, side by side. Warnings are not lifted
     * into a separate section here (the panels already sit on one screen); under
     * Issues First they are sorted to the top of their own panel instead, worst
     * first. All keeps the API's tile order.
     */
    if (ROOM_WIDE_QUERY.matches) {
        const panels = document.createElement("div");
        panels.className = "rt-panels";

        ROOM_GROUP_DEFS.concat([ROOM_GROUP_OTHER]).forEach(group => {
            let members = visible.filter(u => roomGroupOf(u) === group);

            if (members.length === 0) {
                return;
            }

            if (roomFilter.mode === ROOM_FILTER_ISSUES) {
                /* Array.sort is stable, so equal severities keep the API order. */
                members = members.slice().sort((a, b) => roomSeverity(b) - roomSeverity(a));
            }

            panels.appendChild(roomBuildPanel(
                group,
                members,
                roomUnits.filter(u => roomGroupOf(u) === group)
            ));
        });

        roomSectionsHost.appendChild(panels);
        return;
    }

    let remaining = visible;

    /* Issues First: every WARNING unit, worst first, before any building. */
    if (roomFilter.mode === ROOM_FILTER_ISSUES) {
        const warnings = visible
            .filter(u => roomBandOf(u) === "warning")
            .sort((a, b) => roomSeverity(b) - roomSeverity(a)
                || roomDisplayName(a).localeCompare(roomDisplayName(b), undefined, { numeric: true }));

        if (warnings.length) {
            roomSectionsHost.appendChild(roomBuildSection({
                cls: "is-warning",
                title: "WARNING",
                note: warnings.length + (warnings.length === 1 ? " unit" : " units") + " above limit"
            }, warnings, true));
        }

        remaining = visible.filter(u => roomBandOf(u) !== "warning");
    }

    /* Then one section per building, keeping the API's own tile order. */
    ROOM_GROUP_DEFS.concat([ROOM_GROUP_OTHER]).forEach(group => {
        const members = remaining.filter(u => roomGroupOf(u) === group);

        if (members.length === 0) {
            return;
        }

        /* Stats describe the whole building, not just the tiles shown. */
        const whole = roomUnits.filter(u => roomGroupOf(u) === group);

        roomSectionsHost.appendChild(roomBuildSection({
            title: group.label.toUpperCase(),
            subtitle: group.subtitle,
            note: roomGroupNote(whole)
        }, members, false));
    });
}

/*
 * ROOM TEMP & RH hosts two views under one nav tab: the live room tiles and
 * the hourly history table. The switch is rendered first and the grid is
 * cleared here (rather than only in renderEquipment) because switching views
 * re-renders this page directly, without going through renderEquipment.
 */
function renderRoomTempRh() {
    sectionTitle.textContent = "ROOM TEMP & RH";
    grid.classList.remove("hvac-view");

    buildPageSwitch([
        { value: ROOM_VIEW_CURRENT, label: "CURRENT" },
        { value: ROOM_VIEW_HOURLY, label: "HOURLY HISTORY" }
    ], roomView, selectRoomView);

    grid.innerHTML = "";
    roomSectionsHost = null;

    if (roomView === ROOM_VIEW_HOURLY) {
        renderRoomHourly();
        return;
    }

    /* The Current view's own controls live inside the page, not the filter bar. */
    clearPageFilters();

    const data = allData.ROOM_TEMP_RH;

    if (!Array.isArray(data)) {
        unitCount.textContent = "0 units";
        return;
    }

    roomUnits = data;
    unitCount.textContent = data.length + " units";

    /* ---- Counts ---- */
    const counts = { warning: 0, normal: 0, unknown: 0 };
    data.forEach(unit => { counts[roomBandOf(unit)] += 1; });

    /* Indoor averages exclude OUTDOOR reference sensors. */
    const indoor = data.filter(u => !roomIsOutdoor(u));
    const avgTemp = roomStats(indoor, "temp");
    const avgRh = roomStats(indoor, "rh");

    const page = document.createElement("div");
    page.className = "room-dashboard";

    /* ---- Summary tiles ---- */
    const summary = document.createElement("div");
    summary.className = "ahu-summary rt-summary";
    summary.appendChild(ahuBuildTile("WARNING", counts.warning, "is-warning"));
    summary.appendChild(ahuBuildTile("NORMAL", counts.normal, "is-normal"));
    summary.appendChild(ahuBuildTile("UNKNOWN", counts.unknown, "is-unknown"));
    summary.appendChild(ahuBuildTile("INDOOR AVG TEMP", avgTemp ? avgTemp.avg.toFixed(1) + " °C" : "--", "rt-avg"));
    summary.appendChild(ahuBuildTile("INDOOR AVG RH", avgRh ? avgRh.avg.toFixed(1) + " %" : "--", "rt-avg"));
    page.appendChild(summary);

    /* ---- Chips + search ---- */
    const controls = document.createElement("div");
    controls.className = "ahu-controls";

    [
        { mode: ROOM_FILTER_ISSUES, label: "Issues First" },
        { mode: ROOM_FILTER_ALL, label: "All " + data.length }
    ].forEach(chip => {
        const button = document.createElement("button");
        button.type = "button";
        button.className = "ahu-chip" + (roomFilter.mode === chip.mode ? " is-on" : "");
        button.textContent = chip.label;
        button.addEventListener("click", () => {
            if (roomFilter.mode === chip.mode) {
                return;
            }

            roomFilter.mode = chip.mode;
            controls.querySelectorAll(".ahu-chip").forEach(other => {
                other.classList.toggle("is-on", other === button);
            });
            roomRenderSections();
        });
        controls.appendChild(button);
    });

    const search = document.createElement("input");
    search.type = "search";
    search.className = "ahu-search room-search";
    search.placeholder = "Search…";
    search.value = roomFilter.searchRaw;
    search.setAttribute("aria-label", "Search room units");
    search.addEventListener("input", () => {
        roomFilter.searchRaw = search.value;
        roomFilter.search = search.value.trim().toLowerCase();
        roomRenderSections();
    });
    controls.appendChild(search);

    page.appendChild(controls);

    /* ---- Sections ---- */
    const host = document.createElement("div");
    roomSectionsHost = host;
    page.appendChild(host);

    /* ---- Footnote: the limits in force, read from the data itself ---- */
    const limited = data.find(u => !roomIsOutdoor(u) && roomNum(u.temp_max) !== null);

    if (limited) {
        const note = document.createElement("div");
        note.className = "rt-note";
        note.textContent = "Limits: temp ≤ " + roomFmt(limited.temp_max) + " °C, RH ≤ "
            + roomFmt(limited.rh_max) + " %. Outdoor (REF) sensors are not evaluated.";
        page.appendChild(note);
    }

    grid.appendChild(page);

    roomRenderSections();

    /* The poll rebuilds this subtree; hand the caret back if it was in the box. */
    if (roomFilter.searchFocused) {
        search.focus();
        search.setSelectionRange(search.value.length, search.value.length);
    }
}

/*
 * Switching views is an in-place re-render, not a navigation: the nav tab and
 * the section title stay put. The hourly view needs its own fetch, the current
 * view reuses the live data already in allData, so both go through
 * safeLoadData() — loadData() picks the right API from the current mode.
 */
function selectRoomView(view) {
    if (view === roomView) {
        return;
    }

    roomView = view;

    renderRoomTempRh();
    safeLoadData();

    safeLoadAlarmData();
    handleActivePageChanged();
}

/* =========================================================
   GLOBAL ALARM PAGE
   =========================================================

   This is a separate mechanism from the per-card alarm colouring above.
   getStatus()/applyAlarmClass() read the instantaneous `alarm` flag and
   threshold bounds that each API returns for a card; this page reads the
   alarm_events table the pollers write, where an event has a stable id, a
   lifecycle (ACTIVE -> CLEARED) and its own ALARM/WARNING category.

   Mute is browser-side only. It never hides, clears or acknowledges an
   alarm, and it never writes to the database.
   ========================================================= */

const ALARM_API_URL = "api_alarm.php";
const ALARM_EF_URL = "api_ef.php";
const ALARM_POLL_MS = 10000;
const ALARM_FETCH_TIMEOUT_MS = 8000;
const ALARM_GUARD_EXPIRY_MS = 30000;
const ALARM_ACK_KEY = "hvac_alarm_acknowledged_keys";
const ALARM_WINDOW_KEY = "hvac_alarm_window_hours";

/*
 * Number of distinct poller cycles an Exhaust Fan must remain definitively OFF (status === "off")
 * before triggering an audible alarm and appearing in the active alarm list.
 *
 * Trade-off:
 * - 1 reading: Instant reaction (~2s local), but risks transient false alarms from single-packet
 *   dropouts, temporary bus noise, or momentary sensor read glitches.
 * - 2 readings (chosen): Filters out isolated spurious 0s while adding only one poller cycle of delay
 *   (~2-4s local poller cadence, ~30-60s on remote sync cadence).
 * - >= 3 readings: Extremely resilient against false positives, but delays operator notification
 *   beyond acceptable bounds during genuine ventilation failure.
 */
const EF_OFF_CONFIRM_READINGS = 2;

/*
 * Fallback time-based confirmation threshold when fan.last_update is null or empty.
 * Ensures an exhaust fan stopped in the field is confirmed OFF within 20 seconds
 * even if poller timestamp metadata is absent.
 */
const EF_OFF_CONFIRM_SECONDS = 20;

/* Active rows shown before the list is folded behind a "show all" toggle. */
const ALARM_ACTIVE_PREVIEW = 50;

/*
 * The cleared-history window. api_alarm.php accepts ?hours= clamped to 1-168;
 * the two values the page offers are the ends of that range. 168 is 7 days
 * exactly, which is the API's own ceiling - the page cannot ask for more.
 */
const ALARM_WINDOW_OPTIONS = [
    { value: 24, label: "LAST 24 HOURS" },
    { value: 168, label: "LAST 7 DAYS" }
];
const ALARM_WINDOW_DEFAULT = 24;

let alarmShowAll = false;

/*
 * The selected window, kept out of the DOM so the 10s poll can re-render
 * without losing the user's choice. Persisted in localStorage so it also
 * survives a reload.
 */
let alarmWindowHours = ALARM_WINDOW_DEFAULT;
let consecutiveAlarmPollFailures = 0;

/*
 * Freshness tracking for equipment run states (S1 on-demand fetch):
 * If run-state data is missing or older than RUN_STATE_MAX_AGE_MS (30 s),
 * a targeted fetch is performed to verify whether a unit in alarm is OFF.
 */
let lastAhuFetchTime = 0;
let lastHvacScFetchTime = 0;
const RUN_STATE_MAX_AGE_MS = 30000;

/*
 * Active triggers evaluated on each alarm cycle:
 *   activeAlarmTriggerKeys: Set of string keys ("ALARM:<id>", "EFOFF:<name>")
 *   acknowledgedAlarmKeys: Set of string keys persisted in localStorage
 */
let activeAlarmTriggerKeys = new Set();
let activeAlarmTriggers = [];
let syntheticLiveEfAlarms = [];

/*
 * Pending early ACK tracking:
 * If an ACK_FROM_C# message arrives before the very first alarm poll evaluates,
 * it is held for at most PENDING_EARLY_ACK_MAX_MS (15 s) and applied only to that
 * first evaluation, then discarded. ACKs arriving after the first evaluation with
 * no active triggers are safely ignored.
 */
let initialAlarmEvaluationDone = false;
let pendingEarlyAckUntil = 0;
const PENDING_EARLY_ACK_MAX_MS = 15000;

/*
 * Debounce tracking for Exhaust Fans:
 * Map: fanKey -> { lastUpdate: string|null, distinctCount: number }
 * Requires status 0 on >= EF_OFF_CONFIRM_READINGS distinct poller cycles (distinct last_update).
 * Phase 2 Tahap 4: efTripDebounceMap dan liveEfTripFirstSeenMap untuk alarm proteksi TRIP EF 58-61.
 */
const efDebounceMap = new Map();
const efTripDebounceMap = new Map();

/* First-seen tracking for synthetic LIVE rows ("HH:MM" WIB) */
const liveEfFirstSeenMap = new Map();
const liveEfTripFirstSeenMap = new Map();

function readAcknowledgedAlarmKeys() {
    try {
        /* Purge legacy boolean mute key so an old "1" cannot mute anything */
        window.localStorage.removeItem("hvac_alarm_muted");
        const raw = window.localStorage.getItem(ALARM_ACK_KEY);
        if (!raw) return new Set();
        const parsed = JSON.parse(raw);
        return Array.isArray(parsed) ? new Set(parsed.map(String)) : new Set();
    } catch (_) {
        return new Set();
    }
}

function writeAcknowledgedAlarmKeys(keysSet) {
    try {
        window.localStorage.setItem(ALARM_ACK_KEY, JSON.stringify(Array.from(keysSet)));
    } catch (_) {}
}

let acknowledgedAlarmKeys = readAcknowledgedAlarmKeys();

/*
 * The selected history window, read once at load. Only the two offered values
 * are accepted; anything else in storage (hand-edited, or left by an older
 * build) falls back to the default rather than being sent to the API.
 */
function readAlarmWindowHours() {
    let stored = null;

    try {
        stored = window.localStorage.getItem(ALARM_WINDOW_KEY);
    } catch (error) {
        return ALARM_WINDOW_DEFAULT;
    }

    const value = parseInt(stored, 10);

    return ALARM_WINDOW_OPTIONS.some(opt => opt.value === value)
        ? value
        : ALARM_WINDOW_DEFAULT;
}

function writeAlarmWindowHours(hours) {
    try {
        window.localStorage.setItem(ALARM_WINDOW_KEY, String(hours));
    } catch (error) {
        /* The choice still applies for this session if it cannot persist. */
    }
}

/*
 * Switching the window re-fetches immediately rather than waiting up to 10s
 * for the next poll, so the list and the counts agree with the control the
 * moment it is used. The selection itself lives in alarmWindowHours, so the
 * poll that follows keeps it.
 */
function selectAlarmWindow(hours) {
    if (hours === alarmWindowHours) {
        return;
    }

    alarmWindowHours = hours;
    writeAlarmWindowHours(hours);

    /*
     * A new window is a new row set; the fold state belongs to the old one.
     */
    alarmShowAll = false;

    /*
     * The page is not re-rendered from the old payload here: the group heading
     * is derived from the window, so drawing it before the new rows arrive
     * would label 24h of rows "last 168h" for the length of one request. The
     * switch shows the change immediately, and the fetch below redraws the
     * whole page - heading, rows and counts - in one consistent pass.
     */
    updateAlarmWindowSwitch();

    safeLoadAlarmData();
}

/*
 * Static document title indicator for alarms or offline feed (without blinking).
 */
let alarmTitleTimerId = null;

function updateAlarmDocumentTitle(unackCount) {
    document.title = "HVAC Monitoring";
}

function updateGlobalAlarmWidget() {
    const widget = document.getElementById("globalAlarmWidget");
    const btn = document.getElementById("globalAlarmMuteBtn");
    const notice = document.getElementById("globalAudioNotice");

    if (!widget || !btn || !notice) {
        return;
    }

    if (consecutiveAlarmPollFailures >= 3) {
        notice.textContent = "ALARM FEED OFFLINE";
        notice.classList.remove("is-hidden");
        btn.classList.add("is-hidden");
        btn.onclick = null;
        updateAlarmDocumentTitle(0, true);
        return;
    }

    const unackCount = Array.from(activeAlarmTriggerKeys).filter(k => !acknowledgedAlarmKeys.has(k)).length;
    const totalActiveCount = activeAlarmTriggerKeys.size;
    const navAlarmTab = document.querySelector('button[data-equipment="ALARM"]');

    updateAlarmDocumentTitle(unackCount, false);

    if (unackCount > 0) {
        btn.textContent = "ACK ALARM";
        btn.className = "global-mute-btn is-sounding is-hidden";
        btn.title = "Acknowledge alarms (" + unackCount + " unacknowledged)";
        btn.setAttribute("aria-pressed", "false");
        btn.onclick = acknowledgeCurrentAlarms;

        notice.textContent = "";
        notice.classList.add("is-hidden");
        if (navAlarmTab) navAlarmTab.classList.add("tab-blinking");
        if (window.chrome && window.chrome.webview) { window.chrome.webview.postMessage("PLAY_ALARM"); }
    } else if (totalActiveCount > 0) {
        btn.textContent = "ACKED (" + totalActiveCount + ")";
        btn.className = "global-mute-btn is-muted is-hidden";
        btn.title = "Alarms acknowledged (" + totalActiveCount + " active). Click to re-arm.";
        btn.setAttribute("aria-pressed", "true");
        btn.onclick = unacknowledgeAlarms;

        notice.textContent = "";
        notice.classList.add("is-hidden");
        if (navAlarmTab) navAlarmTab.classList.remove("tab-blinking");
        if (window.chrome && window.chrome.webview) { window.chrome.webview.postMessage("STOP_ALARM"); }
    } else {
        btn.textContent = "";
        btn.className = "global-mute-btn is-hidden";
        btn.setAttribute("aria-pressed", "false");
        btn.onclick = null;

        notice.textContent = "";
        notice.classList.add("is-hidden");
        if (navAlarmTab) navAlarmTab.classList.remove("tab-blinking");
        if (window.chrome && window.chrome.webview) { window.chrome.webview.postMessage("STOP_ALARM"); }
    }
}

function acknowledgeCurrentAlarms() {
    /* Acknowledge all currently active triggers */
    activeAlarmTriggerKeys.forEach(key => {
        acknowledgedAlarmKeys.add(key);
    });

    writeAcknowledgedAlarmKeys(acknowledgedAlarmKeys);
    updateGlobalAlarmWidget();
}

function unacknowledgeAlarms() {
    acknowledgedAlarmKeys.clear();
    writeAcknowledgedAlarmKeys(acknowledgedAlarmKeys);
    updateGlobalAlarmWidget();
}

/*
 * Check if a unit in alarm is definitively OFF.
 * Per S1:
 *   - Only a definite OFF suppresses sound.
 *   - Unit state unknown / not found / no run-state concept (rooms) -> sounds (fail safe).
 * Per C7:
 *   - An EF's own ALARM row (from EF_POLLER) is NEVER suppressed by the OFF check.
 */
function checkUnitIsDefinitivelyOff(alarm) {
    if (!alarm) {
        return false;
    }

    const equipType = String(alarm.equip_type || "").trim().toUpperCase();
    const equipment = String(alarm.equipment || "").trim();

    /* C7: EF OFF is a trigger, never suppressed */
    if (equipType === "EF" || alarm.source === "EF_POLLER" || /^EF\s+\d+$/i.test(equipment)) {
        return false;
    }

    /* ROOM TEMP & RH: passive sensor, no run state -> fail safe sounds */
    if (equipType === "ROOM TEMP & RH" || equipType === "ROOM" || /^ROOM\s+/i.test(equipment)) {
        return false;
    }

    const serverTime = allData.ahuServerTime || allData.efServerTime || (allData.ALARM && allData.ALARM.server_time) || null;
    const serverEpoch = allData.ahuServerEpoch || allData.efServerEpoch || (allData.ALARM && allData.ALARM.server_epoch) || null;
    const sourceTzOffset = allData.ahuSourceTzOffset || allData.efSourceTzOffset || (allData.ALARM && allData.ALARM.source_tz_offset) || null;

    if (equipType === "AHU" || /^AHU\s+\d+$/i.test(equipment)) {
        /* If AHU data is missing or stale (> RUN_STATE_MAX_AGE_MS), fail-safe return false (sounds) */
        if (!allData.AHU || !allData.AHU.length || (Date.now() - lastAhuFetchTime > RUN_STATE_MAX_AGE_MS)) {
            return false;
        }
        const units = Array.isArray(allData.AHU) ? allData.AHU : [];
        const u = units.find(item => item && String(item.name).trim().toUpperCase() === equipment.toUpperCase());
        if (u) {
            /* Koreksi 9: fail-safe bila data unit basi, anggap TIDAK terbukti OFF (tetap bunyikan alarm) */
            if (isTelemetryStale(u, serverTime, STALE_THRESHOLD_SECONDS, u.age_seconds)) {
                return false;
            }
            return ahuRunState(u) === "off";
        }
        /* Unit not found in allData: fail-safe return false (sounds) */
        return false;
    }

    if (["CHILLER", "CT", "CCP", "CHWP"].includes(equipType)) {
        /* If Chiller/G8 data is missing or stale, fail-safe return false (sounds) */
        if (!allData[equipType] || (Date.now() - lastHvacScFetchTime > RUN_STATE_MAX_AGE_MS)) {
            return false;
        }
        const rawUnits = allData[equipType];
        const units = Array.isArray(rawUnits) ? rawUnits : (rawUnits && typeof rawUnits === "object" ? Object.values(rawUnits) : []);
        const cleanName = equipment.replace(/^[A-Z]+\s+/i, "").trim();
        const u = units.find(item => {
            if (!item) return false;
            const iname = String(item.name || "").trim();
            return iname.toUpperCase() === equipment.toUpperCase()
                || iname.toUpperCase() === cleanName.toUpperCase()
                || (equipType + " " + iname).toUpperCase() === equipment.toUpperCase();
        });
        if (u) {
            /* Koreksi 9: fail-safe bila data unit basi, anggap TIDAK terbukti OFF (tetap bunyikan alarm) */
            if (isTelemetryStale(u, serverTime, STALE_THRESHOLD_SECONDS, u.age_seconds)) {
                return false;
            }
            return g8RunState(u.run) === "off";
        }
        return false;
    }

    return false;
}

/* Retain last active trigger keys per source to respect C2 if one endpoint fails */
let lastDbAlarmKeys = new Set();
let lastEfOffKeys = new Set();
let lastDbAlarmEfNames = new Set();

let pmHistoryFetchSuccess = false;
let pmHistoryList = [];
let pmHistoryServerTime = null;
let alarmPmFilterShowHidden = false;

function normalizeSqlDatetime(val) {
    if (!val) return "";
    return String(val).replace("T", " ").slice(0, 19);
}

function isAlarmSuppressedByPm(alarm, pmList) {
    /* Fail-safe (Koreksi E): if active PM or history PM fetch failed, show all alarms */
    if (!maintenanceFetchSuccess || !pmHistoryFetchSuccess) {
        return false;
    }
    if (!alarm) {
        return false;
    }

    const equipName = String(alarm.equipment || "").trim();
    /* Only Exhaust Fans (Koreksi C): AHU, Chiller, Room must NEVER be filtered */
    if (/^(AHU|CHILLER|CT|CCP|CHWP|ROOM)\b/i.test(equipName)) {
        return false;
    }
    const isEf = (alarm.equip_type === "EXHAUST_FAN" || alarm.equip_type === "EF" || alarm.source === "EF_POLLER" || alarm.source === "LIVE" || /^EF\s+\d+$/i.test(equipName));
    if (!isEf) {
        return false;
    }

    const targetKey = typeof maintenanceKey === "function"
        ? maintenanceKey("EXHAUST_FAN", equipName)
        : ("EXHAUST_FAN:" + equipName.toUpperCase());

    /* Koreksi A: ACTIVE alarms hidden ONLY when fan has active PM RIGHT NOW */
    if (alarm.status === "ACTIVE") {
        return (typeof isUnitInMaintenance === "function") && isUnitInMaintenance("EXHAUST_FAN", equipName);
    }

    /* Koreksi B: CLEARED alarms hidden when alarm time overlaps PM window */
    const alarmStart = normalizeSqlDatetime(alarm.raised_at);
    const alarmEnd = normalizeSqlDatetime(alarm.cleared_at);
    if (!alarmStart || !alarmEnd) {
        return false;
    }

    const list = Array.isArray(pmList) ? pmList : pmHistoryList;
    const nowStr = normalizeSqlDatetime(pmHistoryServerTime || (allData.ALARM && allData.ALARM.server_time) || "");

    const relevantPms = list.filter(pm => {
        if (!pm) return false;
        const pKey = typeof maintenanceKey === "function"
            ? maintenanceKey(pm.equip_type || "EXHAUST_FAN", pm.unit_name)
            : ("EXHAUST_FAN:" + String(pm.unit_name || "").trim().toUpperCase());
        return pKey === targetKey;
    });

    for (const pm of relevantPms) {
        const winStart = normalizeSqlDatetime(pm.started_at);
        if (!winStart) continue;

        let winEnd = "";
        if (pm.ended_at) {
            winEnd = normalizeSqlDatetime(pm.ended_at);
        } else {
            const exp = normalizeSqlDatetime(pm.expires_at);
            if (exp && nowStr) {
                winEnd = exp < nowStr ? exp : nowStr;
            } else {
                winEnd = exp || nowStr;
            }
        }
        if (!winEnd) continue;

        /* Overlap: raised in window, cleared in window, or alarm spans window */
        const raisedInWindow = alarmStart >= winStart && alarmStart <= winEnd;
        const clearedInWindow = alarmEnd >= winStart && alarmEnd <= winEnd;
        const spansWindow = alarmStart <= winStart && alarmEnd >= winEnd;

        if (raisedInWindow || clearedInWindow || spansWindow) {
            return true;
        }
    }

    return false;
}

function evaluateAlarmTriggers(alarmsList, liveEfList, liveG8List, dbSuccess, efSuccess) {
    const currentDbKeys = new Set();
    const currentEfKeys = new Set();
    const currentDbEfNames = new Set();
    const newSyntheticLiveRows = [];

    try {
        /* 1. Evaluate DB alarms (S1, S3) */
        if (dbSuccess) {
            (Array.isArray(alarmsList) ? alarmsList : []).forEach(alarm => {
                if (!alarm) return;
                try {
                    if (alarm.status !== "ACTIVE") {
                        return;
                    }
                    /* WARNING (amber) must NEVER make sound */
                    if (alarm.event_class !== "ALARM") {
                        return;
                    }

                    const equipName = String(alarm.equipment || "").trim();
                    const isEf = /^EF\s+\d+$/i.test(equipName) || alarm.equip_type === "EF" || alarm.source === "EF_POLLER";
                    if (isEf) {
                        currentDbEfNames.add(equipName.toUpperCase());
                    }

                    /* S1: check if unit is definitively OFF */
                    if (checkUnitIsDefinitivelyOff(alarm)) {
                        return;
                    }

                    /* PM CHECK: If EF unit has active Preventive Maintenance, suppress sound trigger */
                    const isPmActive = isEf && (typeof isUnitInMaintenance === "function") && isUnitInMaintenance("EXHAUST_FAN", equipName);
                    alarm.is_pm = isPmActive;
                    if (isPmActive) {
                        return; /* Muted from sound triggers */
                    }

                    const triggerKey = "ALARM:" + alarm.id;
                    currentDbKeys.add(triggerKey);
                } catch (rowErr) {
                    /* Fail-safe per row: log error and force alarm sound trigger so failure is never silenced */
                    console.error("Error evaluating DB alarm row:", alarm, rowErr);
                    if (alarm.id !== undefined && alarm.id !== null) {
                        currentDbKeys.add("ALARM:" + alarm.id);
                    } else if (alarm.equipment) {
                        currentDbKeys.add("ALARM:ERR_" + String(alarm.equipment).trim().toUpperCase());
                    }
                }
            });

            /* C2: Prune acknowledged ALARM keys only when api_alarm.php succeeded */
            acknowledgedAlarmKeys.forEach(k => {
                if (k.startsWith("ALARM:") && !currentDbKeys.has(k)) {
                    acknowledgedAlarmKeys.delete(k);
                }
            });

            lastDbAlarmKeys = currentDbKeys;
            lastDbAlarmEfNames = currentDbEfNames;
        }

        /* 2. Evaluate Live Exhaust Fans (S2, E1, E2, C1, S3) */
        if (efSuccess) {
            const allLiveFans = (Array.isArray(liveEfList) ? liveEfList : [])
                .concat(Array.isArray(liveG8List) ? liveG8List : []);

            allLiveFans.forEach(fan => {
                if (!fan) return;
                try {
                    const fanName = (fan.name || ("EF " + fan.id)).trim();
                    const fanKeyUpper = fanName.toUpperCase();
                    const serverTime = allData.efServerTime || (allData.ALARM && allData.ALARM.server_time) || null;
                    const isStale = isTelemetryStale(fan, serverTime, STALE_THRESHOLD_SECONDS, fan.age_seconds);
                    const efTriggerKey = "EFOFF:" + fanKeyUpper;
                    const tripTriggerKey = "EFTRIP:" + fanKeyUpper;
                    const hadActiveOffAlarm = lastEfOffKeys.has(efTriggerKey) || acknowledgedAlarmKeys.has(efTriggerKey);
                    const hadActiveTripAlarm = lastEfOffKeys.has(tripTriggerKey) || acknowledgedAlarmKeys.has(tripTriggerKey);

                    /*
                     * Stale Telemetry Guard (Phase 2 Koreksi 8 & Tahap 4):
                     * Do NOT trigger new alarms when EF data is stale or has bad quality.
                     * If an alarm was ALREADY active before becoming stale, KEEP it active (never auto-clear).
                     */
                    if (isStale) {
                        if (hadActiveTripAlarm) {
                            const isPmActive = (typeof isUnitInMaintenance === "function") && isUnitInMaintenance("EXHAUST_FAN", fanName);
                            if (!isPmActive) {
                                currentEfKeys.add(tripTriggerKey);
                            }
                            const prevRow = syntheticLiveEfAlarms.find(r => r.equipment && r.equipment.toUpperCase() === fanKeyUpper && r.metric === "TRIP");
                            if (prevRow) {
                                newSyntheticLiveRows.push(prevRow);
                            } else {
                                newSyntheticLiveRows.push({
                                    id: "LIVETRIP:" + fanKeyUpper.replace(/^EF\s+/i, ""),
                                    event_class: "ALARM",
                                    source: "LIVE",
                                    equip_type: "EF",
                                    equipment: fanName,
                                    point_id: null,
                                    ef_point_id: fan.id || null,
                                    panel_no: fan.panel_no !== undefined ? fan.panel_no : null,
                                    metric: "TRIP",
                                    description: fanName + " Trip Protection Active (telemetry stale, alarm preserved)",
                                    status: "ACTIVE",
                                    value: 1,
                                    limit_min: null,
                                    limit_max: null,
                                    raised_at: null,
                                    first_seen: liveEfTripFirstSeenMap.get(fanKeyUpper) || "--",
                                    cleared_at: null,
                                    is_pm: isPmActive,
                                    is_synthetic: true
                                });
                            }
                            return;
                        }
                        if (hadActiveOffAlarm) {
                            const isPmActive = (typeof isUnitInMaintenance === "function") && isUnitInMaintenance("EXHAUST_FAN", fanName);
                            if (!isPmActive) {
                                currentEfKeys.add(efTriggerKey);
                            }
                            const prevRow = syntheticLiveEfAlarms.find(r => r.equipment && r.equipment.toUpperCase() === fanKeyUpper && r.metric === "STATUS");
                            if (prevRow) {
                                newSyntheticLiveRows.push(prevRow);
                            } else {
                                newSyntheticLiveRows.push({
                                    id: "LIVE:" + fanKeyUpper.replace(/^EF\s+/i, ""),
                                    event_class: "ALARM",
                                    source: "LIVE",
                                    equip_type: "EF",
                                    equipment: fanName,
                                    point_id: null,
                                    ef_point_id: fan.id || null,
                                    panel_no: fan.panel_no !== undefined ? fan.panel_no : null,
                                    metric: "STATUS",
                                    description: "Exhaust Fan stopped (telemetry stale, alarm preserved)",
                                    status: "ACTIVE",
                                    value: 0,
                                    limit_min: null,
                                    limit_max: null,
                                    raised_at: null,
                                    first_seen: liveEfFirstSeenMap.get(fanKeyUpper) || "--",
                                    cleared_at: null,
                                    is_pm: isPmActive,
                                    is_synthetic: true
                                });
                            }
                            return;
                        }
                        return;
                    }

                    const lastUpdate = fan.last_update || "";

                    /*
                     * Phase 2 Tahap 4: Jalur Alarm Sintetis TRIP (EF 58-61).
                     * - Konfirmasi anti-kedip: EF_OFF_CONFIRM_READINGS (2 pembacaan berbeda) atau EF_OFF_CONFIRM_SECONDS (20 s fallback).
                     * - Muncul di halaman Alarm sebagai ALARM (critical) dengan deskripsi "EF XX Trip Protection Active (trip kontak proteksi)".
                     * - PM membisukan alarm (tidak berbunyi, disembunyikan oleh isAlarmSuppressedByPm, dihitung banner PM).
                     * - Sesuai Keputusan 5: Bila TRIP aktif, JANGAN buat alarm sintetis EF OFF untuk EF yang sama (dedupe).
                     */
                    if (fan.trip === 1) {
                        const nowMs = Date.now();
                        let tripEntry = efTripDebounceMap.get(fanKeyUpper);
                        let isTripConfirmed = false;

                        if (lastUpdate) {
                            if (!tripEntry) {
                                tripEntry = { lastUpdate: lastUpdate, distinctCount: 1, firstSeen: nowMs };
                                efTripDebounceMap.set(fanKeyUpper, tripEntry);
                            } else {
                                if (tripEntry.lastUpdate !== lastUpdate) {
                                    tripEntry.distinctCount = (tripEntry.distinctCount || 1) + 1;
                                    tripEntry.lastUpdate = lastUpdate;
                                }
                            }
                            if (tripEntry.distinctCount >= EF_OFF_CONFIRM_READINGS) {
                                isTripConfirmed = true;
                            }
                        } else {
                            if (!tripEntry) {
                                tripEntry = { lastUpdate: "", distinctCount: 1, firstSeen: nowMs };
                                efTripDebounceMap.set(fanKeyUpper, tripEntry);
                            } else if (!tripEntry.firstSeen) {
                                tripEntry.firstSeen = nowMs;
                            }
                            const elapsedSec = (nowMs - tripEntry.firstSeen) / 1000;
                            if (elapsedSec >= EF_OFF_CONFIRM_SECONDS) {
                                isTripConfirmed = true;
                            }
                        }

                        if (isTripConfirmed) {
                            if (!liveEfTripFirstSeenMap.has(fanKeyUpper)) {
                                const now = new Date();
                                const hh = String(now.getHours()).padStart(2, '0');
                                const mm = String(now.getMinutes()).padStart(2, '0');
                                liveEfTripFirstSeenMap.set(fanKeyUpper, hh + ":" + mm);
                            }

                            const isPmActive = (typeof isUnitInMaintenance === "function") && isUnitInMaintenance("EXHAUST_FAN", fanName);
                            if (!isPmActive) {
                                currentEfKeys.add(tripTriggerKey);
                            }

                            newSyntheticLiveRows.push({
                                id: "LIVETRIP:" + fanKeyUpper.replace(/^EF\s+/i, ""),
                                event_class: "ALARM",
                                source: "LIVE",
                                equip_type: "EF",
                                equipment: fanName,
                                point_id: null,
                                ef_point_id: fan.id || null,
                                panel_no: fan.panel_no !== undefined ? fan.panel_no : null,
                                metric: "TRIP",
                                description: fanName + " Trip Protection Active (trip kontak proteksi)",
                                status: "ACTIVE",
                                value: 1,
                                limit_min: null,
                                limit_max: null,
                                raised_at: null,
                                first_seen: liveEfTripFirstSeenMap.get(fanKeyUpper) || "--",
                                cleared_at: null,
                                is_pm: isPmActive,
                                is_synthetic: true
                            });

                            // Deduplikasi (Keputusan 5): Hapus dan lewati EF OFF saat TRIP aktif
                            efDebounceMap.delete(fanKeyUpper);
                            liveEfFirstSeenMap.delete(fanKeyUpper);
                            return;
                        }
                    } else if (fan.trip === 0) {
                        /* Reset trip debounce dan first seen saat trip kembali 0 */
                        efTripDebounceMap.delete(fanKeyUpper);
                        liveEfTripFirstSeenMap.delete(fanKeyUpper);
                    }

                    const status = getEfStatus(fan);

                    if (status === "off") {
                        const nowMs = Date.now();
                        let entry = efDebounceMap.get(fanKeyUpper);
                        let isConfirmed = false;

                        if (lastUpdate) {
                            /* C1: Distinct poller readings debounce (primary path when last_update is present) */
                            if (!entry) {
                                entry = { lastUpdate: lastUpdate, distinctCount: 1, firstOffSeen: nowMs };
                                efDebounceMap.set(fanKeyUpper, entry);
                            } else {
                                if (entry.lastUpdate !== lastUpdate) {
                                    entry.distinctCount = (entry.distinctCount || 1) + 1;
                                    entry.lastUpdate = lastUpdate;
                                }
                            }
                            if (entry.distinctCount >= EF_OFF_CONFIRM_READINGS) {
                                isConfirmed = true;
                            }
                        } else {
                            /* Fallback path: time-based confirmation (20s) when last_update is null or empty */
                            if (!entry) {
                                entry = { lastUpdate: "", distinctCount: 1, firstOffSeen: nowMs };
                                efDebounceMap.set(fanKeyUpper, entry);
                            } else if (!entry.firstOffSeen) {
                                entry.firstOffSeen = nowMs;
                            }
                            const elapsedSec = (nowMs - entry.firstOffSeen) / 1000;
                            if (elapsedSec >= EF_OFF_CONFIRM_SECONDS) {
                                isConfirmed = true;
                            }
                        }

                        if (isConfirmed) {
                            /* Track first seen for synthetic row display (C3) */
                            if (!liveEfFirstSeenMap.has(fanKeyUpper)) {
                                const now = new Date();
                                const hh = String(now.getHours()).padStart(2, '0');
                                const mm = String(now.getMinutes()).padStart(2, '0');
                                liveEfFirstSeenMap.set(fanKeyUpper, hh + ":" + mm);
                            }

                            /* S3 de-duplication: if EF_POLLER already wrote an ACTIVE ALARM row, don't double trigger */
                            if (!lastDbAlarmEfNames.has(fanKeyUpper)) {
                                const isPmActive = (typeof isUnitInMaintenance === "function") && isUnitInMaintenance("EXHAUST_FAN", fanName);
                                const efTriggerKey = "EFOFF:" + fanKeyUpper;
                                if (!isPmActive) {
                                    currentEfKeys.add(efTriggerKey);
                                }

                                /* Prepare synthetic LIVE row for ALARM tab (E4, C3) */
                                newSyntheticLiveRows.push({
                                    id: "LIVE:" + fanKeyUpper.replace(/^EF\s+/i, ""),
                                    event_class: "ALARM",
                                    source: "LIVE",
                                    equip_type: "EF",
                                    equipment: fanName,
                                    point_id: null,
                                    ef_point_id: fan.id || null,
                                    panel_no: fan.panel_no !== undefined ? fan.panel_no : null,
                                    metric: "STATUS",
                                    description: "Exhaust Fan stopped (live status OFF)",
                                    status: "ACTIVE",
                                    value: 0,
                                    limit_min: null,
                                    limit_max: null,
                                    raised_at: null, /* C3: Show '—' */
                                    first_seen: liveEfFirstSeenMap.get(fanKeyUpper) || "--",
                                    cleared_at: null,
                                    is_pm: isPmActive,
                                    is_synthetic: true
                                });
                            }
                        }
                    } else if (status === "run") {
                        /* Running resets debounce counter and first seen */
                        efDebounceMap.delete(fanKeyUpper);
                        liveEfFirstSeenMap.delete(fanKeyUpper);
                    }
                    /* status === 'unknown' (null/undefined) is never a trigger */
                } catch (fanErr) {
                    /* Fail-safe per fan: log error and force sound trigger so fan fault is not hidden */
                    console.error("Error evaluating live EF item:", fan, fanErr);
                    const fanId = fan.name || fan.id || "UNKNOWN";
                    currentEfKeys.add("EFOFF:" + String(fanId).trim().toUpperCase());
                }
            });

            /* C2: Prune acknowledged EFOFF dan EFTRIP keys only when api_ef.php succeeded */
            acknowledgedAlarmKeys.forEach(k => {
                if ((k.startsWith("EFOFF:") || k.startsWith("EFTRIP:")) && !currentEfKeys.has(k)) {
                    acknowledgedAlarmKeys.delete(k);
                }
            });

            lastEfOffKeys = currentEfKeys;
            syntheticLiveEfAlarms = newSyntheticLiveRows;
        }

        /* Merge active trigger keys, retaining prior keys for whichever source failed */
        const mergedTriggerKeys = new Set();
        lastDbAlarmKeys.forEach(k => mergedTriggerKeys.add(k));
        lastEfOffKeys.forEach(k => mergedTriggerKeys.add(k));

        /* Pending early ACK: applied ONLY on the first evaluation if received within the 15s window */
        if (!initialAlarmEvaluationDone && pendingEarlyAckUntil > 0) {
            if (Date.now() <= pendingEarlyAckUntil) {
                mergedTriggerKeys.forEach(k => acknowledgedAlarmKeys.add(k));
                writeAcknowledgedAlarmKeys(acknowledgedAlarmKeys);
            }
            pendingEarlyAckUntil = 0;
        }
        initialAlarmEvaluationDone = true;

        activeAlarmTriggerKeys = mergedTriggerKeys;
        writeAcknowledgedAlarmKeys(acknowledgedAlarmKeys);
    } catch (outerErr) {
        console.error("Unexpected error in evaluateAlarmTriggers:", outerErr);
    } finally {
        /* Always update widget / send PLAY_ALARM / STOP_ALARM even if errors occurred */
        updateGlobalAlarmWidget();
    }
}

function formatAlarmTime(value) {
    if (!value) {
        return "--";
    }

    /* SQL datetime(6) arrives as "YYYY-MM-DD HH:MM:SS.ffffff". */
    return String(value).replace("T", " ").slice(0, 19);
}

/*
 * The history-window switch, built into #pageSwitch - the same container and
 * the same classes ROOM TEMP & RH uses for its CURRENT / HOURLY switch, so it
 * matches the existing bar styling without introducing new markup.
 *
 * Rebuilt on every render so the active state always reflects
 * alarmWindowHours; the click handler calls selectAlarmWindow, which re-fetches
 * rather than waiting for the next poll.
 */
function updateAlarmWindowSwitch() {
    buildPageSwitch(
        ALARM_WINDOW_OPTIONS.map(opt => ({ value: opt.value, label: opt.label })),
        alarmWindowHours,
        selectAlarmWindow
    );
}

function alarmSourceLabel(alarm) {
    if (alarm.is_synthetic) {
        return "LIVE" + (alarm.panel_no !== null && alarm.panel_no !== undefined ? " · Panel " + alarm.panel_no : " · G8");
    }

    const parts = [];

    if (alarm.point_id) {
        parts.push(alarm.point_id);
    }

    if (alarm.ef_point_id !== null && alarm.ef_point_id !== undefined) {
        parts.push("EF #" + alarm.ef_point_id);
    }

    if (alarm.panel_no !== null && alarm.panel_no !== undefined) {
        parts.push("Panel " + alarm.panel_no);
    }

    if (!parts.length && alarm.metric) {
        parts.push(alarm.metric);
    }

    if (!parts.length) {
        parts.push(alarm.source || "--");
    }

    return parts.join(" · ");
}

function alarmLimitsLabel(alarm) {
    const hasMin = alarm.limit_min !== null && alarm.limit_min !== undefined;
    const hasMax = alarm.limit_max !== null && alarm.limit_max !== undefined;

    if (!hasMin && !hasMax) {
        return "--";
    }

    const min = hasMin ? alarm.limit_min : "-inf";
    const max = hasMax ? alarm.limit_max : "+inf";

    return min + " … " + max;
}

function createAlarmCell(label, value, extraClass) {
    const cell = document.createElement("div");

    cell.className = "alarm-cell" + (extraClass ? " " + extraClass : "");
    cell.dataset.label = label;
    cell.textContent = value;

    return cell;
}

function createAlarmRow(alarm) {
    const row = document.createElement("div");
    const isActive = alarm.status === "ACTIVE";

    row.className = "alarm-row "
        + (isActive ? "alarm-row-active" : "alarm-row-cleared")
        + " alarm-row-class-" + String(alarm.event_class).toLowerCase()
        + (alarm.is_synthetic ? " alarm-row-synthetic" : "")
        + (alarm.is_pm_suppressed ? " alarm-row-pm-suppressed" : "");

    const category = document.createElement("div");
    category.className = "alarm-cell";
    category.dataset.label = "Category";

    const badge = document.createElement("span");
    badge.className = "alarm-badge "
        + (alarm.event_class === "ALARM" ? "alarm-badge-alarm" : "alarm-badge-warning");
    badge.textContent = alarm.event_class;
    category.appendChild(badge);

    if (alarm.is_pm || alarm.is_pm_suppressed) {
        const pmBadge = document.createElement("span");
        pmBadge.className = "alarm-badge alarm-badge-pm";
        pmBadge.textContent = "PM";
        pmBadge.title = alarm.is_pm_suppressed
            ? "Preventive Maintenance (alarm disembunyikan)"
            : "Preventive Maintenance aktif (alarm OFF dibisukan)";
        category.appendChild(pmBadge);
    }

    const status = document.createElement("div");
    status.className = "alarm-cell";
    status.dataset.label = "Status";

    const statusText = document.createElement("span");
    statusText.className = "alarm-status "
        + (isActive ? "alarm-status-active" : "alarm-status-cleared");
    statusText.textContent = alarm.status;
    status.appendChild(statusText);

    row.appendChild(category);
    row.appendChild(status);
    row.appendChild(createAlarmCell("Equipment", alarm.equipment || "--", "alarm-cell-equip"));
    row.appendChild(createAlarmCell("Source", alarmSourceLabel(alarm), "alarm-cell-source"));
    row.appendChild(createAlarmCell("Message", alarm.description || "--", "alarm-cell-desc"));
    row.appendChild(createAlarmCell("Limits", alarmLimitsLabel(alarm), "alarm-cell-limits"));

    const raisedLabel = alarm.is_synthetic
        ? (alarm.first_seen ? "First seen " + alarm.first_seen : "—")
        : formatAlarmTime(alarm.raised_at);
    row.appendChild(createAlarmCell("Raised", raisedLabel, "alarm-cell-time"));

    const cleared = document.createElement("div");
    cleared.className = "alarm-cell alarm-cell-time";
    cleared.dataset.label = "Cleared";
    cleared.textContent = isActive ? "--" : formatAlarmTime(alarm.cleared_at);
    row.appendChild(cleared);

    /* The stable event identifier, shown so an alarm can be referenced. */
    row.appendChild(createAlarmCell("Event ID", alarm.id, "alarm-cell-id"));

    return row;
}

function createAlarmHeaderRow() {
    const row = document.createElement("div");

    row.className = "alarm-row alarm-thead";
    ["Category", "Status", "Equipment", "Source / point", "Message",
        "Limits", "Raised at", "Cleared at", "Event ID"].forEach(label => {
        const cell = document.createElement("div");
        cell.textContent = label;
        row.appendChild(cell);
    });

    return row;
}

function createAlarmGroup(title, alarms, isActive, unavailable, extraClass) {
    const group = document.createElement("div");

    group.className = "alarm-group"
        + (isActive ? " alarm-group-active" : "")
        + (extraClass ? " " + extraClass : "");

    const header = document.createElement("div");
    header.className = "alarm-group-header";

    const titleEl = document.createElement("div");
    titleEl.className = "alarm-group-title";
    titleEl.textContent = title;

    const countEl = document.createElement("div");
    countEl.className = "alarm-group-count";
    countEl.textContent = alarms.length + (alarms.length === 1 ? " event" : " events");

    header.appendChild(titleEl);
    header.appendChild(countEl);
    group.appendChild(header);

    if (!alarms.length) {
        const empty = document.createElement("div");
        empty.className = "alarm-empty";

        /*
         * Empty text claims must be specific to alarm vs warning and source availability.
         */
        const isWarning = title.toUpperCase().includes("WARNING");
        empty.textContent = unavailable
            ? "No data — the alarm source is unavailable"
            : (isActive
                ? (isWarning ? "No active warnings" : "No active alarms")
                : (isWarning ? "No cleared warnings in the window" : "No cleared alarms in the window"));

        group.appendChild(empty);
        return group;
    }

    group.appendChild(createAlarmHeaderRow());
    alarms.forEach(alarm => group.appendChild(createAlarmRow(alarm)));

    return group;
}

/*
 * Phase 2 Tahap B: formatRelativeTime waktu relatif lintas zona waktu.
 * Bila server_epoch dan source_tz_offset tersedia (melalui parameter atau allData),
 * hitung dari epoch:
 *   raisedMs = Date.parse(raisedAt dengan 'T' + source_tz_offset)
 *   nowMs = server_epoch * 1000
 * Bila tidak tersedia, perilaku lama sebagai cadangan. Jangan memakai jam browser.
 */
function formatRelativeTime(raisedAt, serverTimeStr, serverEpoch, sourceTzOffset) {
    if (!raisedAt) {
        return "live";
    }

    // Resolusi parameter opsional dari argumen atau dari allData jika cocok
    let epoch = (serverEpoch !== undefined && serverEpoch !== null && serverEpoch !== false)
        ? Number(serverEpoch)
        : null;

    let tzOffset = (sourceTzOffset !== undefined && sourceTzOffset !== null)
        ? String(sourceTzOffset).trim()
        : null;

    if (epoch === null && serverEpoch === undefined && typeof allData !== "undefined") {
        if (!serverTimeStr || serverTimeStr === allData.alarmServerTime || serverTimeStr === allData.ALARM?.server_time) {
            epoch = (allData.alarmServerEpoch ?? allData.ALARM?.server_epoch) ?? null;
            tzOffset = tzOffset || (allData.alarmSourceTzOffset ?? allData.ALARM?.source_tz_offset) || null;
        } else if (serverTimeStr === allData.efServerTime) {
            epoch = allData.efServerEpoch ?? null;
            tzOffset = tzOffset || allData.efSourceTzOffset || null;
        } else if (serverTimeStr === allData.ahuServerTime) {
            epoch = allData.ahuServerEpoch ?? null;
            tzOffset = tzOffset || allData.ahuSourceTzOffset || null;
        }
    }

    let nowMs = null;
    let raisedMs = NaN;

    if (epoch !== null && !isNaN(epoch) && tzOffset) {
        nowMs = epoch * 1000;
        let raisedStr = String(raisedAt).trim().replace(" ", "T");
        if (!/(?:Z|[+-]\d{2}:?\d{2})$/i.test(raisedStr)) {
            raisedStr += tzOffset;
        }
        raisedMs = Date.parse(raisedStr);
    } else {
        // Perilaku lama sebagai cadangan bila epoch & offset tidak tersedia.
        // Jangan memakai jam browser agar tidak bergantung pada jam klien.
        if (serverTimeStr) {
            const parsedServer = Date.parse(String(serverTimeStr).replace(" ", "T"));
            if (!isNaN(parsedServer)) {
                nowMs = parsedServer;
            }
        }
        raisedMs = Date.parse(String(raisedAt).replace(" ", "T"));
    }

    if (nowMs === null || isNaN(nowMs) || isNaN(raisedMs)) {
        return "live";
    }

    const diffSec = Math.max(0, Math.floor((nowMs - raisedMs) / 1000));
    if (diffSec < 60) {
        return "now";
    }
    const diffMin = Math.floor(diffSec / 60);
    if (diffMin < 60) {
        return diffMin + " m";
    }
    const diffHours = Math.floor(diffMin / 60);
    if (diffHours < 24) {
        return diffHours + " h";
    }
    const diffDays = Math.floor(diffHours / 24);
    return diffDays + " d";
}

/*
 * Telemetry Freshness & Stale Detection (Phase 2):
 * - STALE_THRESHOLD_SECONDS = 120 (Koreksi 4: konstanta di satu tempat).
 * - isTelemetryStale(lastUpdate, serverTime, thresholdSec, ageSeconds):
 *   Memakai age_seconds bila ada, server_time sebagai cadangan (Koreksi 1 & 2).
 * - updateSourceFreshness():
 *   Menghitung sourceFreshness per sub-sumber (DAIKIN vs HNX),
 *   tanpa mengubah arti sourceStatus.G8 (Koreksi 3).
 */
const STALE_THRESHOLD_SECONDS = 120;

/*
 * Helper untuk memeriksa apakah suatu unit adalah unit Daikin (AHU 96-97, EF 58-61).
 * Memakai konstanta G8 yang sudah ada (G8_AHU_9697 dan G8_EF_NAMES).
 */
function isDaikinUnit(unitOrName) {
    if (!unitOrName) return false;
    let name = "";
    if (typeof unitOrName === "string") {
        name = unitOrName;
    } else if (typeof unitOrName === "object") {
        name = unitOrName.name || (unitOrName.id !== undefined && unitOrName.id !== null ? ("EF " + unitOrName.id) : "");
    }
    const norm = String(name).trim().toUpperCase().replace(/\s+/g, " ");
    return G8_AHU_9697.some(n => n.toUpperCase() === norm)
        || G8_EF_NAMES.some(n => n.toUpperCase() === norm);
}

/*
 * Helper Phase 2 Tahap A: Memeriksa apakah kualitas titik status unit Daikin buruk
 * (status NULL atau bukan 'ok', mis. 'down', 'fault', 'stale').
 * Titik status unit: Sts_EF1/Sts_EF2 untuk EF 58-61; BFM1/BFM2-RUN-ST untuk AHU 96-97.
 */
function isUnitQualityBad(unit) {
    if (!unit || !isDaikinUnit(unit)) return false;
    if (unit.quality === "bad") return true;
    if (typeof unit.quality === "string" && unit.quality.toLowerCase() !== "ok") return true;
    if (unit.raw_status !== undefined) {
        if (unit.raw_status === null || String(unit.raw_status).trim().toLowerCase() !== "ok") {
            return true;
        }
    }
    if (typeof unit.status === "string" && ["down", "fault", "stale"].includes(unit.status.toLowerCase())) {
        return true;
    }
    if (typeof unit.run === "string" && ["down", "fault", "stale"].includes(unit.run.toLowerCase())) {
        return true;
    }
    if (unit.point_quality && (unit.point_quality.status === "bad" || unit.point_quality.run === "bad")) {
        return true;
    }
    return false;
}

/*
 * Koreksi Phase 2: Pemeriksaan data basi HANYA berlaku untuk unit Daikin (AHU 96-97, EF 58-61).
 * Unit non-Daikin (AHU 1-93, EF 1-55, Azbil, UnifiedPoller) TIDAK BOLEH terpengaruh (selalu return false).
 * Untuk unit Daikin: age_seconds null atau last_update null/kosong -> basi (unknown/true), bukan segar.
 * Phase 2 Tahap A: Titik status unit dengan kualitas buruk (down/fault/stale/null) dianggap tidak tersedia (unknown).
 */
function isTelemetryStale(lastUpdate, serverTime, thresholdSec, ageSeconds) {
    // 1. Filter ketat: Hanya unit Daikin yang diperiksa status basinya
    if (!isDaikinUnit(lastUpdate)) {
        return false;
    }

    // Phase 2 Tahap A: Kualitas titik status unit buruk -> unknown (sama dengan aturan data basi)
    if (typeof lastUpdate === "object" && lastUpdate !== null) {
        if (isUnitQualityBad(lastUpdate)) {
            return true;
        }
    }

    const limit = typeof thresholdSec === "number" ? thresholdSec : STALE_THRESHOLD_SECONDS;

    // 2. Ekstrak age_seconds (dihitung oleh backend PHP dengan zona waktu Asia/Jakarta)
    const age = (typeof ageSeconds === "number" && !isNaN(ageSeconds))
        ? ageSeconds
        : (typeof lastUpdate === "object" && lastUpdate !== null && typeof lastUpdate.age_seconds === "number" && !isNaN(lastUpdate.age_seconds)
            ? lastUpdate.age_seconds
            : null);

    const rawLu = (typeof lastUpdate === "object" && lastUpdate !== null) ? lastUpdate.last_update : lastUpdate;

    // 3. Untuk unit Daikin: age_seconds null atau last_update null/kosong -> basi (unknown/true)
    if (age === null || rawLu === null || rawLu === undefined || String(rawLu).trim() === "") {
        return true;
    }

    // 4. Bandingkan usia data telemetri dengan ambang batas (120 detik)
    return age > limit;
}

function updateSourceFreshness() {
    allData.sourceFreshness = allData.sourceFreshness || {};

    const serverTime = allData.efServerTime || allData.ahuServerTime || (allData.ALARM && allData.ALARM.server_time) || null;

    // Sub-sumber DAIKIN: AHU 96-97 & EF 58-61 (tabel daikin_current)
    const daikinUnits = [];
    if (Array.isArray(allData.AHU)) {
        allData.AHU.forEach(u => {
            if (u && (u.name === "AHU 96" || u.name === "AHU 97")) {
                daikinUnits.push(u);
            }
        });
    }
    if (Array.isArray(allData.EXHAUST_FAN_G8)) {
        allData.EXHAUST_FAN_G8.forEach(u => {
            if (u) daikinUnits.push(u);
        });
    }

    if (daikinUnits.length > 0) {
        let latestUpdate = null;
        daikinUnits.forEach(u => {
            const lu = normalizeSqlDatetime(u.last_update);
            if (lu && (!latestUpdate || lu > latestUpdate)) {
                latestUpdate = lu;
            }
        });
        allData.sourceFreshness.latestDaikinUpdate = latestUpdate;

        const allStale = daikinUnits.every(u => isTelemetryStale(u, serverTime, STALE_THRESHOLD_SECONDS, u.age_seconds));
        allData.sourceFreshness.DAIKIN = !allStale;
    } else {
        allData.sourceFreshness.latestDaikinUpdate = null;
        allData.sourceFreshness.DAIKIN = false;
    }

    // Sub-sumber HNX: AHU 94-95 (tabel hnx_g8_current)
    const hnxUnits = (Array.isArray(allData.AHU) ? allData.AHU : []).filter(u => u && (u.name === "AHU 94" || u.name === "AHU 95"));
    if (hnxUnits.length > 0) {
        let latestHnxUpdate = null;
        hnxUnits.forEach(u => {
            const lu = normalizeSqlDatetime(u.last_update);
            if (lu && (!latestHnxUpdate || lu > latestHnxUpdate)) {
                latestHnxUpdate = lu;
            }
        });
        allData.sourceFreshness.latestHnxUpdate = latestHnxUpdate;

        allData.sourceFreshness.HNX = hnxUnits.some(u => u && u.source_available !== false);
    } else {
        allData.sourceFreshness.latestHnxUpdate = null;
        allData.sourceFreshness.HNX = false;
    }
}

/*
 * Stale telemetry banner component (Phase 2):
 * Displays a dynamic notice with relative time when a telemetry source has lost communication.
 */
function createStaleBanner(message) {
    const banner = document.createElement("div");
    banner.className = "stale-telemetry-banner";

    const icon = document.createElement("span");
    icon.className = "stale-banner-icon";
    icon.textContent = "⚠️";
    banner.appendChild(icon);

    const text = document.createElement("span");
    text.className = "stale-banner-text";
    text.textContent = message;
    banner.appendChild(text);

    return banner;
}

/**
 * Single source of truth for active alarm and warning items across
 * the Alarm page and Main Dashboard Needs Attention list.
 */
function getActiveAlarmItems(options = {}) {
    const data = allData.ALARM;
    if (!data || !Array.isArray(data.alarms)) {
        return {
            activeAlarms: [],
            activeWarnings: [],
            allActive: [],
            clearedAlarms: [],
            clearedWarnings: [],
            pmSuppressedCount: 0,
            syntheticRows: []
        };
    }

    const rawAlarms = data.alarms;
    const dbActiveAlarms = rawAlarms.filter(a => a.status === "ACTIVE");
    const dbClearedAlarms = rawAlarms.filter(a => a.status !== "ACTIVE");

    /* E4 & S3: Inject synthetic LIVE rows for debounced stopped EFs without duplicating DB rows */
    const dbActiveEfNames = new Set(
        dbActiveAlarms
            .filter(a => a.equip_type === "EF" || a.source === "EF_POLLER" || /^EF\s+\d+$/i.test(a.equipment))
            .map(a => String(a.equipment || "").trim().toUpperCase())
    );

    const syntheticRows = (Array.isArray(syntheticLiveEfAlarms) ? syntheticLiveEfAlarms : []).filter(
        row => row.metric === "TRIP" || !dbActiveEfNames.has(String(row.equipment || "").trim().toUpperCase())
    );

    /* Mark PM suppression on all candidate items */
    let pmSuppressedCount = 0;
    const allCandidateItems = syntheticRows.concat(rawAlarms);
    allCandidateItems.forEach(item => {
        if (isAlarmSuppressedByPm(item, pmHistoryList)) {
            item.is_pm_suppressed = true;
            pmSuppressedCount++;
        } else {
            item.is_pm_suppressed = false;
        }
    });

    let activeAlarmItems = syntheticRows.concat(dbActiveAlarms.filter(a => a.event_class === "ALARM"));
    let activeWarningItems = dbActiveAlarms.filter(a => a.event_class === "WARNING" && !checkUnitIsDefinitivelyOff(a));
    let clearedAlarmItems = dbClearedAlarms.filter(a => a.event_class === "ALARM");
    let clearedWarningItems = dbClearedAlarms.filter(a => a.event_class === "WARNING");

    const showHidden = options.showHidden ?? alarmPmFilterShowHidden;
    if (!showHidden) {
        activeAlarmItems = activeAlarmItems.filter(a => !a.is_pm_suppressed);
        activeWarningItems = activeWarningItems.filter(a => !a.is_pm_suppressed);
        clearedAlarmItems = clearedAlarmItems.filter(a => !a.is_pm_suppressed);
        clearedWarningItems = clearedWarningItems.filter(a => !a.is_pm_suppressed);
    }

    return {
        activeAlarms: activeAlarmItems,
        activeWarnings: activeWarningItems,
        allActive: activeAlarmItems.concat(activeWarningItems),
        clearedAlarms: clearedAlarmItems,
        clearedWarnings: clearedWarningItems,
        pmSuppressedCount,
        syntheticRows
    };
}

function renderAlarm() {
    const data = allData.ALARM;

    /*
     * Cleared here, not only in renderEquipment(): the background poll
     * re-renders this page directly, and without this the list would stack
     * a fresh copy on every cycle.
     */
    grid.innerHTML = "";

    sectionTitle.textContent = "GLOBAL ALARM";
    grid.classList.remove("hvac-view");

    if (!data || !Array.isArray(data.alarms)) {
        unitCount.textContent = "0 active";
        return;
    }

    const {
        activeAlarms: activeAlarmItems,
        activeWarnings: activeWarningItems,
        clearedAlarms: clearedAlarmItems,
        clearedWarnings: clearedWarningItems,
        pmSuppressedCount,
        syntheticRows
    } = getActiveAlarmItems({ showHidden: alarmPmFilterShowHidden });

    /* Recompute counts from displayed data (requirement D) */
    const activeAlarmTotal = activeAlarmItems.length;
    const activeWarningTotal = activeWarningItems.length;
    const activeTotal = activeAlarmTotal + activeWarningTotal;

    if (data) {
        if (!data.counts) data.counts = {};
        data.counts.active_alarm = activeAlarmTotal;
        data.counts.active_warning = activeWarningTotal;
        data.counts.active_total = activeTotal;
    }

    /*
     * The window actually applied by the API, not the one the page asked for:
     * the endpoint clamps ?hours= to 1-168, so echoing its value back keeps the
     * heading honest even if the request were ever out of range.
     */
    const windowHours = Number(data.window_hours || alarmWindowHours);

    unitCount.textContent = activeTotal + " active";

    /* The history-window switch lives in #pageSwitch, above the grid. */
    updateAlarmWindowSwitch();

    const page = document.createElement("div");
    page.className = "alarm-page";

    /* ---- Active summary, recomputed from rendered data ---- */
    const summary = document.createElement("div");
    summary.className = "alarm-summary";

    [
        { label: "ACTIVE ALARM", value: activeAlarmTotal, cls: "alarm-stat-alarm" },
        { label: "ACTIVE WARNING", value: activeWarningTotal, cls: "alarm-stat-warning" },
        { label: "TOTAL ACTIVE", value: activeTotal, cls: "alarm-stat-total" }
    ].forEach(stat => {
        const box = document.createElement("div");
        box.className = "alarm-stat " + stat.cls;

        const value = document.createElement("div");
        value.className = "alarm-stat-value";
        value.textContent = stat.value;

        const label = document.createElement("div");
        label.className = "alarm-stat-label";
        label.textContent = stat.label;

        box.appendChild(value);
        box.appendChild(label);
        summary.appendChild(box);
    });

    page.appendChild(summary);

    /*
     * Source banner.
     */
    const sourceAvailable = data.source_available !== false;
    const totalEvents = Number(data.total_events || 0);

    let sourceMessage = null;

    if (!sourceAvailable) {
        sourceMessage = "ALARM SOURCE UNAVAILABLE — this database has no "
            + "readable alarm_events table, so the counts below are not a "
            + "statement about the building. No alarm data is being reported.";
    } else if (totalEvents === 0 && !syntheticRows.length) {
        sourceMessage = "NO ALARM DATA — the alarm source is reachable but has "
            + "never recorded an event, so nothing has been reported yet. "
            + "This is not the same as a building with no alarms.";
    }

    if (sourceMessage) {
        const banner = document.createElement("div");
        banner.className = "alarm-notice alarm-source-notice";
        banner.textContent = sourceMessage;
        page.appendChild(banner);
    }

    /*
     * PM suppression banner (Koreksi D / Tahap 2).
     */
    if (pmSuppressedCount > 0) {
        const pmBanner = document.createElement("div");
        pmBanner.className = "alarm-pm-banner";

        const pmBannerText = document.createElement("span");
        pmBannerText.className = "alarm-pm-banner-text";
        pmBannerText.textContent = pmSuppressedCount + " alarm EF disembunyikan karena PM";

        const pmToggleBtn = document.createElement("button");
        pmToggleBtn.type = "button";
        pmToggleBtn.className = "alarm-pm-banner-btn";
        pmToggleBtn.textContent = alarmPmFilterShowHidden ? "Sembunyikan" : "Tampilkan";
        pmToggleBtn.setAttribute("aria-expanded", String(alarmPmFilterShowHidden));
        pmToggleBtn.addEventListener("click", () => {
            alarmPmFilterShowHidden = !alarmPmFilterShowHidden;
            renderAlarm();
        });

        pmBanner.appendChild(pmBannerText);
        pmBanner.appendChild(pmToggleBtn);
        page.appendChild(pmBanner);
    }

    /* ---- SECTION 1: CRITICAL ALARMS ---- */
    const criticalSection = document.createElement("section");
    criticalSection.className = "alarm-section alarm-section-critical";

    const criticalHeader = document.createElement("div");
    criticalHeader.className = "alarm-section-header";

    const criticalTitleWrap = document.createElement("div");
    criticalTitleWrap.className = "alarm-section-title-wrap";
    const criticalBadge = document.createElement("span");
    criticalBadge.className = "alarm-badge alarm-badge-alarm";
    criticalBadge.textContent = "CRITICAL ALARMS";
    criticalTitleWrap.appendChild(criticalBadge);

    const criticalCount = document.createElement("div");
    criticalCount.className = "alarm-section-count";
    criticalCount.innerHTML = '<span class="alarm-section-count-active">' + activeAlarmTotal + ' active</span>'
        + '<span class="alarm-section-count-sep">·</span>'
        + '<span class="alarm-section-count-cleared">' + clearedAlarmItems.length + ' cleared</span>';

    criticalHeader.appendChild(criticalTitleWrap);
    criticalHeader.appendChild(criticalCount);
    criticalSection.appendChild(criticalHeader);

    const shownActiveAlarms = alarmShowAll
        ? activeAlarmItems
        : activeAlarmItems.slice(0, ALARM_ACTIVE_PREVIEW);

    criticalSection.appendChild(createAlarmGroup(
        "ACTIVE ALARMS",
        shownActiveAlarms,
        true,
        !sourceAvailable,
        "alarm-group-critical"
    ));

    if (shownActiveAlarms.length < activeAlarmItems.length) {
        const more = document.createElement("button");
        more.type = "button";
        more.className = "mute-button";
        more.textContent = "SHOW ALL " + activeAlarmItems.length + " ACTIVE ALARMS";
        more.addEventListener("click", () => {
            alarmShowAll = true;
            renderAlarm();
        });
        criticalSection.appendChild(more);
    }

    criticalSection.appendChild(createAlarmGroup(
        "CLEARED ALARMS — LAST " + windowHours + "h",
        clearedAlarmItems,
        false,
        !sourceAvailable,
        "alarm-group-critical"
    ));

    page.appendChild(criticalSection);

    /* ---- SECTION 2: WARNINGS ---- */
    const warningSection = document.createElement("section");
    warningSection.className = "alarm-section alarm-section-warning";

    const warningHeader = document.createElement("div");
    warningHeader.className = "alarm-section-header";

    const warningTitleWrap = document.createElement("div");
    warningTitleWrap.className = "alarm-section-title-wrap";
    const warningBadge = document.createElement("span");
    warningBadge.className = "alarm-badge alarm-badge-warning";
    warningBadge.textContent = "WARNINGS";
    warningTitleWrap.appendChild(warningBadge);

    const warningCount = document.createElement("div");
    warningCount.className = "alarm-section-count";
    warningCount.innerHTML = '<span class="alarm-section-count-active">' + activeWarningTotal + ' active</span>'
        + '<span class="alarm-section-count-sep">·</span>'
        + '<span class="alarm-section-count-cleared">' + clearedWarningItems.length + ' cleared</span>';

    warningHeader.appendChild(warningTitleWrap);
    warningHeader.appendChild(warningCount);
    warningSection.appendChild(warningHeader);

    const shownActiveWarnings = alarmShowAll
        ? activeWarningItems
        : activeWarningItems.slice(0, ALARM_ACTIVE_PREVIEW);

    warningSection.appendChild(createAlarmGroup(
        "ACTIVE WARNINGS",
        shownActiveWarnings,
        true,
        !sourceAvailable,
        "alarm-group-warning"
    ));

    if (shownActiveWarnings.length < activeWarningItems.length) {
        const more = document.createElement("button");
        more.type = "button";
        more.className = "mute-button";
        more.textContent = "SHOW ALL " + activeWarningItems.length + " ACTIVE WARNINGS";
        more.addEventListener("click", () => {
            alarmShowAll = true;
            renderAlarm();
        });
        warningSection.appendChild(more);
    }

    warningSection.appendChild(createAlarmGroup(
        "CLEARED WARNINGS — LAST " + windowHours + "h",
        clearedWarningItems,
        false,
        !sourceAvailable,
        "alarm-group-warning"
    ));

    page.appendChild(warningSection);

    /*
     * Truncation notice.
     */
    if (data.truncated) {
        const notice2 = document.createElement("div");
        notice2.className = "alarm-notice";
        notice2.textContent = "SHOWING " + data.returned
            + " OF " + data.matched + " EVENTS IN THE LAST " + windowHours + "h"
            + " — the oldest " + (data.matched - data.returned)
            + " are beyond the " + (data.limit || 1000) + "-row API limit.";
        page.appendChild(notice2);
    }

    grid.appendChild(page);
    syncAlarmStickyOffset();
}

/* Cache last successfully fetched data */
let lastSuccessfulAlarmData = null;
let lastSuccessfulEfData = null;

/*
 * The alarm poll targets api_alarm.php and api_ef.php in parallel, so it keeps
 * running while another equipment page is on screen and can still sound for a
 * new alarm or stopped exhaust fan.
 */
async function loadAlarmData() {
    const controller = new AbortController();
    const timeoutId = setTimeout(() => controller.abort(), ALARM_FETCH_TIMEOUT_MS);

    let alarmResult, efResult, maintResult, maintHistoryResult;
    try {
        [alarmResult, efResult, maintResult, maintHistoryResult] = await Promise.allSettled([
            fetch(
                ALARM_API_URL + "?hours=" + encodeURIComponent(alarmWindowHours)
                    + "&t=" + Date.now(),
                { cache: "no-store", signal: controller.signal }
            ).then(async r => {
                if (!r.ok) throw new Error("HTTP " + r.status);
                const json = await r.json();
                if (!json.success) throw new Error("Alarm API returned success=false");
                return json;
            }),
            fetch(
                ALARM_EF_URL + "?t=" + Date.now(),
                { cache: "no-store", signal: controller.signal }
            ).then(async r => {
                if (!r.ok) throw new Error("HTTP " + r.status);
                const json = await r.json();
                if (!json.success) throw new Error("EF API returned success=false");
                return json;
            }),
            fetch(
                (typeof MAINTENANCE_API_URL !== "undefined" ? MAINTENANCE_API_URL : "api_maintenance.php") + "?active=1&t=" + Date.now(),
                { cache: "no-store", signal: controller.signal }
            ).then(async r => {
                if (!r.ok) throw new Error("HTTP " + r.status);
                const json = await r.json();
                if (!json.success) throw new Error("Maintenance API returned success=false");
                return json;
            }),
            fetch(
                (typeof MAINTENANCE_API_URL !== "undefined" ? MAINTENANCE_API_URL : "api_maintenance.php") + "?history_hours=24&t=" + Date.now(),
                { cache: "no-store", signal: controller.signal }
            ).then(async r => {
                if (!r.ok) throw new Error("HTTP " + r.status);
                const json = await r.json();
                if (!json.success) throw new Error("Maintenance history API returned success=false");
                return json;
            })
        ]);
    } finally {
        clearTimeout(timeoutId);
    }

    const dbSuccess = alarmResult.status === "fulfilled";
    const efSuccess = efResult.status === "fulfilled";

    /* Update Preventive Maintenance (PM) active state (powers sound triggers and isUnitInMaintenance) */
    const maintSuccess = maintResult && maintResult.status === "fulfilled" && maintResult.value;
    if (maintSuccess) {
        maintenanceFetchSuccess = true;
        pmEditEnabled = Boolean(maintResult.value.pm_edit_enabled);
        if (maintResult.value.pm_reset_time) {
            pmResetTime = String(maintResult.value.pm_reset_time);
        }
        const maintList = Array.isArray(maintResult.value.maintenance) ? maintResult.value.maintenance : [];
        if (typeof maintenanceByUnit !== "undefined") {
            maintenanceByUnit.clear();
            const fetchNow = Date.now();
            maintList.forEach(m => {
                const k = typeof maintenanceKey === "function" ? maintenanceKey(m.equip_type, m.unit_name) : (m.equip_type + ":" + m.unit_name);
                maintenanceByUnit.set(k, Object.assign({}, m, { fetched_at: fetchNow }));
            });
        }
    } else {
        /* Fail-safe: if maintenance status failed to load or timed out, alarms sound normally */
        maintenanceFetchSuccess = false;
    }

    /* Update Preventive Maintenance (PM) history state (powers alarm list suppression) */
    const historySuccess = maintHistoryResult && maintHistoryResult.status === "fulfilled" && maintHistoryResult.value;
    if (historySuccess) {
        pmHistoryFetchSuccess = true;
        pmHistoryList = Array.isArray(maintHistoryResult.value.maintenance) ? maintHistoryResult.value.maintenance : [];
        pmHistoryServerTime = maintHistoryResult.value.server_time || null;
    } else {
        pmHistoryFetchSuccess = false;
        pmHistoryList = [];
        pmHistoryServerTime = null;
    }

    if (!dbSuccess && !efSuccess) {
        consecutiveAlarmPollFailures++;
        if (consecutiveAlarmPollFailures >= 3) {
            updateGlobalAlarmWidget();
        }
        throw new Error("Both Alarm API and EF API requests failed");
    }

    consecutiveAlarmPollFailures = 0;

    let dbAlarms = [];
    if (dbSuccess) {
        lastSuccessfulAlarmData = alarmResult.value;
        allData.ALARM = alarmResult.value;
        allData.alarmServerTime = alarmResult.value.server_time || null;
        /* Phase 2 Tahap B: Simpan server_epoch dan source_tz_offset */
        allData.alarmServerEpoch = alarmResult.value.server_epoch || null;
        allData.alarmSourceTzOffset = alarmResult.value.source_tz_offset || null;
        dbAlarms = Array.isArray(alarmResult.value.alarms) ? alarmResult.value.alarms : [];
    } else if (lastSuccessfulAlarmData) {
        dbAlarms = Array.isArray(lastSuccessfulAlarmData.alarms) ? lastSuccessfulAlarmData.alarms : [];
    }

    let liveEfPanel = [];
    let liveEfG8 = [];
    if (efSuccess) {
        lastSuccessfulEfData = efResult.value;
        allData.efServerTime = efResult.value.server_time || null;
        /* Phase 2 Tahap B: Simpan server_epoch dan source_tz_offset */
        allData.efServerEpoch = efResult.value.server_epoch || null;
        allData.efSourceTzOffset = efResult.value.source_tz_offset || null;
        const eq = efResult.value.equipment || {};
        liveEfPanel = Array.isArray(eq.EXHAUST_FAN) ? eq.EXHAUST_FAN : [];
        liveEfG8 = Array.isArray(eq.EXHAUST_FAN_G8) ? eq.EXHAUST_FAN_G8 : [];
        allData.EXHAUST_FAN = liveEfPanel;
        allData.EXHAUST_FAN_G8 = liveEfG8;
    } else if (lastSuccessfulEfData) {
        const eq = lastSuccessfulEfData.equipment || {};
        liveEfPanel = Array.isArray(eq.EXHAUST_FAN) ? eq.EXHAUST_FAN : [];
        liveEfG8 = Array.isArray(eq.EXHAUST_FAN_G8) ? eq.EXHAUST_FAN_G8 : [];
    }
    updateSourceFreshness();

    /* S1 on-demand fetch: verify run state if an active ALARM or WARNING is on an AHU or Chiller */
    if (dbSuccess) {
        const activeEvents = dbAlarms.filter(a => a.status === "ACTIVE");
        const needAhu = activeEvents.some(a => {
            if (a.equip_type !== "AHU" && !/^AHU\s+\d+$/i.test(a.equipment)) return false;
            if (!allData.AHU || !allData.AHU.length || (Date.now() - lastAhuFetchTime > RUN_STATE_MAX_AGE_MS)) return true;
            const eqName = String(a.equipment || "").trim().toUpperCase();
            return !allData.AHU.some(u => u && String(u.name).trim().toUpperCase() === eqName);
        });
        const needHvacSc = activeEvents.some(a => {
            const et = String(a.equip_type || "").trim().toUpperCase();
            if (!["CHILLER", "CT", "CCP", "CHWP"].includes(et)) return false;
            if (!allData[et] || (Date.now() - lastHvacScFetchTime > RUN_STATE_MAX_AGE_MS)) return true;
            const rawUnits = allData[et];
            const units = Array.isArray(rawUnits) ? rawUnits : (rawUnits && typeof rawUnits === "object" ? Object.values(rawUnits) : []);
            const cleanName = String(a.equipment || "").replace(/^[A-Z]+\s+/i, "").trim().toUpperCase();
            const eqName = String(a.equipment || "").trim().toUpperCase();
            return !units.some(u => {
                if (!u) return false;
                const iname = String(u.name || "").trim().toUpperCase();
                return iname === eqName || iname === cleanName || (et + " " + iname) === eqName;
            });
        });

        if (needAhu) {
            try {
                const controller = new AbortController();
                const timeoutId = setTimeout(() => controller.abort(), 4000);
                const r = await fetch("api_ahu.php?t=" + Date.now(), { cache: "no-store", signal: controller.signal });
                clearTimeout(timeoutId);
                if (r.ok) {
                    const d = await r.json();
                    if (d.success && d.equipment && d.equipment.AHU) {
                        allData.AHU = d.equipment.AHU;
                        lastAhuFetchTime = Date.now();
                    }
                }
            } catch (_) {
                /* Targeted fetch failed or timed out: lastAhuFetchTime remains old, so checkUnitIsDefinitivelyOff fails safe and sounds */
            }
        }
        if (needHvacSc) {
            try {
                const controller = new AbortController();
                const timeoutId = setTimeout(() => controller.abort(), 4000);
                const r = await fetch("api_hvac_sc.php?t=" + Date.now(), { cache: "no-store", signal: controller.signal });
                clearTimeout(timeoutId);
                if (r.ok) {
                    const d = await r.json();
                    if (d.success && d.equipment) {
                        Object.assign(allData, d.equipment);
                        lastHvacScFetchTime = Date.now();
                    }
                }
            } catch (_) {
                /* Targeted fetch failed or timed out: lastHvacScFetchTime remains old, fails safe and sounds */
            }
        }
    }

    /* Evaluate triggers per S1, S2, S3, C1, C2, C5, C7, E1, E2 */
    evaluateAlarmTriggers(dbAlarms, liveEfPanel, liveEfG8, dbSuccess, efSuccess);

    /* Recompute unsuppressed alarm counts for allData.ALARM.counts (Koreksi D) */
    if (allData.ALARM) {
        if (!allData.ALARM.counts) allData.ALARM.counts = {};
        const unsuppressedActiveAlarms = dbAlarms.filter(a => a.status === "ACTIVE" && a.event_class === "ALARM" && !isAlarmSuppressedByPm(a, pmHistoryList));
        const unsuppressedSynthetic = (Array.isArray(syntheticLiveEfAlarms) ? syntheticLiveEfAlarms : []).filter(r => !isAlarmSuppressedByPm(r, pmHistoryList));
        const unsuppressedActiveWarnings = dbAlarms.filter(a => a.status === "ACTIVE" && a.event_class === "WARNING" && !checkUnitIsDefinitivelyOff(a) && !isAlarmSuppressedByPm(a, pmHistoryList));

        allData.ALARM.counts.active_alarm = unsuppressedActiveAlarms.length + unsuppressedSynthetic.length;
        allData.ALARM.counts.active_warning = unsuppressedActiveWarnings.length;
        allData.ALARM.counts.active_total = allData.ALARM.counts.active_alarm + allData.ALARM.counts.active_warning;
    }

    if (currentEquipment === "ALARM") {
        renderAlarm();
    } else if (currentEquipment === "EXHAUST_FAN" && typeof refreshUnitCardsNotes === "function") {
        refreshUnitCardsNotes();
    }
}

let loadingAlarmData = false;
let loadingAlarmStartTime = 0;

async function safeLoadAlarmData() {
    const now = Date.now();
    if (loadingAlarmData && (now - loadingAlarmStartTime < ALARM_GUARD_EXPIRY_MS)) {
        return;
    }
    loadingAlarmData = true;
    loadingAlarmStartTime = now;

    try {
        await loadAlarmData();
    } catch (error) {
        console.error("HVAC alarm API error:", error);

        if (currentEquipment === "ALARM") {
            setConnection(false);
        }
    } finally {
        loadingAlarmData = false;
    }
}

/*
 * The sticky chrome stacks: topbar, then nav, then the alarm table's own
 * column header. CSS cannot know where the second one ends - the nav wraps to
 * two lines at narrower widths, and the topbar's height changes with the media
 * query - so both offsets are measured here and published as custom properties.
 *
 * Measured from the two elements' real rects rather than hardcoded, and only
 * while the ALARM page is on screen, so no other page pays for it. Called after
 * every alarm render and on resize.
 */
function syncAlarmStickyOffset() {
    if (currentEquipment !== "ALARM") {
        return;
    }

    const topbar = document.querySelector(".topbar");
    const nav = document.getElementById("equipmentNav");

    if (!topbar || !nav) {
        return;
    }

    /*
     * Both offsets are distances from the document top, which is exactly the
     * space each sticky bar must clear - so they are the bars' FLOW heights,
     * not their painted positions.
     *
     * This used to read `getBoundingClientRect().bottom + window.scrollY`.
     * That is only correct while the bars are still in flow. Once the page is
     * scrolled past them they are STUCK: getBoundingClientRect returns the
     * pinned viewport position (top 0 / 60), and adding scrollY then counts
     * the scroll offset twice. Measured on a phone at scrollY 900: the nav
     * resolved to top=960px instead of 60px, so it jumped down over the alarm
     * cards and left its own 72px flow slot empty - the blank band under the
     * header. The value then persisted, because a later render while still
     * scrolled re-measured the same wrong numbers, so scrolling back to the
     * top left the nav stranded mid-page.
     *
     * Heights are scroll-independent, and the topbar is the first element in
     * body (html/body carry no margin or padding), so its flow top is 0 and
     * the two heights are the whole stack. The nav's own height already
     * includes its wrap to two lines on a phone.
     */
    const navTop = topbar.offsetHeight;
    const headerTop = navTop + nav.offsetHeight;

    const root = document.documentElement;
    root.style.setProperty("--alarm-nav-top", Math.max(0, navTop) + "px");
    root.style.setProperty("--alarm-sticky-offset", Math.max(0, headerTop) + "px");
}

window.addEventListener("resize", () => {
    if (currentEquipment === "ALARM") {
        syncAlarmStickyOffset();
    }
});

/* =========================================================
   HISTORY VIEWS (ENERGY + the ROOM TEMP & RH hourly view)
   =========================================================

   These are historical tables rather than live cards, and they take filters,
   so they do not use the 10s auto-refresh the equipment pages use. They load
   once when opened and again when the user applies a filter — history does
   not change between two polls, and re-fetching it every 10s would be pure
   waste.

   The filter controls live in #pageFilters, outside #equipmentGrid, so a
   re-render does not destroy the inputs the user is typing into.
   ========================================================= */

const ENERGY_API_URL = "api_energy.php";
const TEMP_RH_HOURLY_API_URL = "api_temp_rh_hourly.php";

/*
 * ROOM TEMP & RH holds two views under one nav tab: the live room cards
 * ("current") and the hourly history table ("hourly"). The hourly view is NOT
 * a page of its own — it is a mode of this page, switched in place without
 * navigating. Only this page has the switch, so the mode is ignored elsewhere.
 */
const ROOM_VIEW_CURRENT = "current";
const ROOM_VIEW_HOURLY = "hourly";

let roomView = ROOM_VIEW_CURRENT;

/*
 * The ENERGY page's three view modes and its "all equipment" sentinel.
 *
 * Declared here, above `historyFilters`, because that object's initialiser runs
 * at load time and `const` has no hoisting - referencing these further down the
 * file would throw a ReferenceError before the page ever rendered.
 *
 * The sentinel is a string that cannot collide with a unit number, since unit
 * numbers come from the API as digits.
 */
const ENERGY_ALL_UNITS = "__all__";
const ENERGY_VIEW_OVERVIEW = "overview";
const ENERGY_VIEW_COMBINED = "combined";

/*
 * Equipment scope. "All Units" keeps the previous behaviour; "By Area"
 * narrows to the devices that belong to one area; "Individual Unit" charts
 * exactly one channel.
 *
 * Areas are keyed by ACC device id, which api_energy.php reads from the point
 * master and sends per unit. The mapping is a fact about the installation, not
 * about a particular response, so it lives here as a lookup rather than being
 * inferred from unit numbers (CT 1-6 sit on 10203 and CT 9-13 on 10202, but
 * the id is the thing that actually defines the area).
 */
const ENERGY_SCOPE_ALL = "all";
const ENERGY_SCOPE_AREA = "area";
const ENERGY_SCOPE_UNIT = "unit";

const ENERGY_DEVICE_AREA = {
    10202: "G3",
    10203: "G1-G2"
};

const ENERGY_AREA_ORDER = ["G1-G2", "G3"];

/*
 * ROOM TEMP & RH equipment scope: one area/equipment selector.
 *
 * Areas are keyed by the ACC device id the hourly rows already carry (10202 =
 * G3, 10203 = G1-G2). AHU 96-97 are deliberately a separate area, G8: their
 * readings come from the Daikin poller, not from the Azbil devices, and
 * folding them into either Azbil area would state a device identity they do
 * not have.
 *
 * The selector's values are the area names themselves, plus two sentinels:
 * "all" and the Individual Point mode, which reveals a second selector.
 */
const ROOM_AREA_ALL = "all";
const ROOM_AREA_POINT = "__point__";
const ROOM_ALL_POINTS = "__all__";

const ROOM_DEVICE_AREA = {
    10202: "G3",
    10203: "G1-G2"
};

/* Areas that are not a device: they are named by their own source. */
const ROOM_SOURCE_AREA = {
    daikin: "G8"
};

const ROOM_AREA_ORDER = ["G8", "G1-G2", "G3"];

/*
 * How each area is named in the selector. The area value stays the bare name
 * so the mapping above remains the single source of truth; only the text the
 * operator reads is spelled out, because "G3" alone does not say which
 * polled device it came from.
 */
const ROOM_AREA_LABEL = {
    "G8": "G8: AHU 96–97 (Daikin poller)",
    "G3": "G3: device ID 10202",
    "G1-G2": "G1-G2: device ID 10203"
};

/* Area of one room, or null when neither its device nor source is known. */
function roomPointArea(room) {
    if (!room) {
        return null;
    }

    if (room.source && ROOM_SOURCE_AREA[room.source]) {
        return ROOM_SOURCE_AREA[room.source];
    }

    const device = Number(room.device);

    if (!Number.isFinite(device) || device === 0) {
        return null;
    }

    return ROOM_DEVICE_AREA[device] ?? null;
}

/* Area of one unit, or null when its device is unknown/outside the map. */
function energyUnitArea(unit) {
    const device = Number(unit && unit.device);

    if (!Number.isFinite(device) || device === 0) {
        return null;
    }

    return ENERGY_DEVICE_AREA[device] ?? null;
}

/* Active filter values, kept out of the DOM so a re-render can restore them. */
const historyFilters = {
    ENERGY: {
        category: "CT",
        from: "",
        to: "",
        scope: ENERGY_SCOPE_ALL,
        area: "",
        unit: ENERGY_ALL_UNITS,
        view: ENERGY_VIEW_OVERVIEW
    },
    TEMP_RH_HOURLY: {
        metric: "combined",
        from: "",
        to: "",
        area: ROOM_AREA_ALL,
        point: ROOM_ALL_POINTS
    }
};

function clearPageFilters() {
    if (pageFilters) {
        pageFilters.innerHTML = "";
    }
}

function clearPageSwitch() {
    if (pageSwitch) {
        pageSwitch.innerHTML = "";
    }
}

/*
 * The Current / Hourly History switch. Built with the same markup and classes
 * as the filter controls so it matches the existing bar styling, and rendered
 * into its own container so switching views never disturbs the filters.
 */
function buildPageSwitch(options, current, onSelect) {
    clearPageSwitch();

    if (!pageSwitch) {
        return;
    }

    options.forEach(opt => {
        const button = document.createElement("button");
        button.type = "button";
        button.className = "switch-button" + (opt.value === current ? " is-active" : "");
        button.textContent = opt.label;
        button.addEventListener("click", () => onSelect(opt.value));
        pageSwitch.appendChild(button);
    });
}

function buildFilterBar(defs, values, onApply) {
    clearPageFilters();

    if (!pageFilters) {
        return;
    }

    const inputs = {};

    const addSelect = (name, label, options, current, onChange) => {
        const wrap = document.createElement("label");
        wrap.className = "filter-field";

        const text = document.createElement("span");
        text.className = "filter-label";
        text.textContent = label;
        wrap.appendChild(text);

        const select = document.createElement("select");
        select.className = "filter-input";
        select.name = name;

        options.forEach(opt => {
            const o = document.createElement("option");
            o.value = opt.value;
            o.textContent = opt.text;
            if (String(opt.value) === String(current)) {
                o.selected = true;
            }
            select.appendChild(o);
        });

        /*
         * Optional live reaction to a selection. The ENERGY page uses it so
         * the scope control can repopulate the area/unit list before APPLY,
         * without a round trip and without losing the dates already typed.
         */
        if (onChange) {
            select.addEventListener("change", () => onChange(select.value, inputs));
        }

        inputs[name] = select;
        wrap.appendChild(select);
        pageFilters.appendChild(wrap);

        return { wrap: wrap, select: select };
    };

    const addDate = (name, label, value) => {
        const wrap = document.createElement("label");
        wrap.className = "filter-field";

        const text = document.createElement("span");
        text.className = "filter-label";
        text.textContent = label;
        wrap.appendChild(text);

        const input = document.createElement("input");
        input.type = "date";
        input.className = "filter-input";
        input.name = name;
        input.value = value || "";
        inputs[name] = input;
        wrap.appendChild(input);
        pageFilters.appendChild(wrap);
    };

    defs.forEach(def => {
        if (def.type === "select") {
            const field = addSelect(def.name, def.label, def.options, values[def.name], def.onChange);

            /*
             * A selector that only applies to one scope (Area, Unit) starts
             * hidden. It stays in the DOM so its value survives switching
             * scope, and so APPLY always sees it.
             */
            if (def.hidden) {
                field.wrap.hidden = true;
            }
        } else {
            addDate(def.name, def.label, values[def.name]);
        }
    });

    const apply = document.createElement("button");
    apply.type = "button";
    apply.className = "filter-button";
    apply.textContent = "APPLY";
    apply.addEventListener("click", () => onApply(inputs));
    pageFilters.appendChild(apply);

    const reset = document.createElement("button");
    reset.type = "button";
    reset.className = "filter-button filter-button-reset";
    reset.textContent = "RESET";
    reset.addEventListener("click", () => {
        Object.keys(inputs).forEach(k => {
            if (inputs[k].type === "date") {
                inputs[k].value = "";
            }
        });
        onApply(inputs, true);
    });
    pageFilters.appendChild(reset);

    /*
     * Returned so a page can append its own controls (CHART / EXPORT) to the
     * same bar rather than introducing a second one.
     */
    return pageFilters;
}

function filterNotice(available) {
    if (!available || !available.min || !available.max) {
        return "No history recorded yet.";
    }

    const min = String(available.min).slice(0, 10);
    const max = String(available.max).slice(0, 10);

    return min === max
        ? "History available for " + min + " only."
        : "History available " + min + " to " + max + ".";
}

/*
 * Values are written into textContent, never into markup, so a description
 * or room name coming from the database can never inject HTML.
 */
function createTable(columns, rows, options) {
    const wrap = document.createElement("div");
    wrap.className = "history-table-wrap";

    const table = document.createElement("div");
    table.className = "history-table" + (options && options.compact ? " is-compact" : "");

    table.style.setProperty("--history-cols", columns.length);

    const head = document.createElement("div");
    head.className = "history-row history-head";

    columns.forEach(col => {
        const cell = document.createElement("div");
        cell.className = "history-cell";
        cell.textContent = col.label;
        head.appendChild(cell);
    });

    table.appendChild(head);

    if (!rows.length) {
        const empty = document.createElement("div");
        empty.className = "history-empty";
        empty.textContent = (options && options.emptyText) || "No data for this filter.";
        table.appendChild(empty);
    } else {
        rows.forEach(row => {
            const line = document.createElement("div");
            line.className = "history-row" + (row.className ? " " + row.className : "");

            row.cells.forEach(cell => {
                const el = document.createElement("div");
                el.className = "history-cell" + (cell.className ? " " + cell.className : "");
                el.dataset.label = cell.label || "";
                el.textContent = cell.value;
                line.appendChild(el);
            });

            table.appendChild(line);
        });
    }

    wrap.appendChild(table);

    return wrap;
}

function formatNumber(value, digits) {
    if (value === null || value === undefined || !Number.isFinite(Number(value))) {
        return "--";
    }

    return Number(value).toLocaleString("en-US", {
        minimumFractionDigits: digits === undefined ? 0 : digits,
        maximumFractionDigits: digits === undefined ? 0 : digits
    });
}

function formatHour(value) {
    if (!value) {
        return "--";
    }

    /* "YYYY-MM-DD HH:MM:SS" -> "YYYY-MM-DD HH:00" */
    return String(value).replace("T", " ").slice(0, 16);
}

/* =========================================================
   ENERGY
   ========================================================= */

function renderEnergy() {
    const data = allData.ENERGY;

    grid.innerHTML = "";
    sectionTitle.textContent = "ENERGY";
    grid.classList.remove("hvac-view");

    /*
     * Energy data availability notice — only CT and pumps have kWh data.
     * This notice sits below the page header (section-header + page-filters)
     * and above the history-page content, NOT inside the flex header row.
     */
    const oldNotice = document.querySelector(".energy-availability-note");
    if (oldNotice) oldNotice.remove();
    const availabilityNote = document.createElement("div");
    availabilityNote.className = "energy-availability-note";
    availabilityNote.textContent = "Energy data: CT and pumps (CCP, CHWP) only.";
    pageFilters.insertAdjacentElement("afterend", availabilityNote);

    if (!data || !Array.isArray(data.days)) {
        unitCount.textContent = "0 days";
        const fallbackBar = buildFilterBar([
            { type: "select", name: "category", label: "Category", options: [{ value: "CT", text: "CT" }] },
            { type: "date", name: "from", label: "From" },
            { type: "date", name: "to", label: "To" }
        ], historyFilters.ENERGY, applyEnergyFilter);
        appendHistoryButtons(fallbackBar, {
            onToggle: () => {},
            onExport: () => {},
            updateTextId: "energyUpdateText"
        });
        updateStatusTextUI("ENERGY");
        return;
    }

    const units = data.units || [];
    const days = data.days || [];
    const category = data.category || "CT";

    unitCount.textContent = days.length + (days.length === 1 ? " day" : " days");

    /*
     * A unit can stop appearing in the response (a meter dropped from the
     * snapshot list, or a category swap that leaves a stale selection). Fall
     * back to All Units rather than charting equipment that is not there.
     */
    if (historyFilters.ENERGY.scope === ENERGY_SCOPE_UNIT
        && !units.some(u => String(u.unit) === String(historyFilters.ENERGY.unit))) {
        historyFilters.ENERGY.scope = ENERGY_SCOPE_ALL;
        historyFilters.ENERGY.unit = ENERGY_ALL_UNITS;
    }

    if (historyFilters.ENERGY.scope === ENERGY_SCOPE_AREA
        && !energyAreaUnits(units, historyFilters.ENERGY.area).length) {
        historyFilters.ENERGY.scope = ENERGY_SCOPE_ALL;
        historyFilters.ENERGY.area = "";
    }

    const bar = buildFilterBar([
        {
            type: "select",
            name: "category",
            label: "Category",
            options: (data.categories || ["CT"]).map(c => ({ value: c, text: c }))
        },
        {
            type: "select",
            name: "scope",
            label: "Equipment scope",
            options: [
                { value: ENERGY_SCOPE_ALL, text: "All Units" },
                { value: ENERGY_SCOPE_AREA, text: "By Area" },
                { value: ENERGY_SCOPE_UNIT, text: "Individual Unit" }
            ],
            onChange: (value, inputs) => syncEnergyScopeInputs(inputs, value)
        },
        {
            type: "select",
            name: "area",
            label: "Area",
            options: energyAreaOptions(units),
            hidden: historyFilters.ENERGY.scope !== ENERGY_SCOPE_AREA
        },
        {
            type: "select",
            name: "unit",
            label: "Unit",
            options: energyUnitOptions(units, category),
            hidden: historyFilters.ENERGY.scope !== ENERGY_SCOPE_UNIT
        },
        { type: "date", name: "from", label: "From" },
        { type: "date", name: "to", label: "To" }
    ], historyFilters.ENERGY, applyEnergyFilter);

    appendHistoryButtons(bar, {
        onToggle: () => {},
        onExport: () => exportEnergy(data),
        updateTextId: "energyUpdateText"
    });

    /*
     * The view switch now lives WITH the chart, not in #pageSwitch above the
     * filter bar: it only changes how the chart is drawn, so it belongs beside
     * the thing it changes. It is built inside the chart stack below.
     */
    clearPageSwitch();

    const page = document.createElement("div");
    page.className = "history-page";

    const notice = document.createElement("div");
    notice.className = "history-notice";
    notice.textContent = filterNotice(data.available)
        + " Showing " + (data.from || "--") + " to " + (data.to || "--")
        + " — daily usage in kWh.";
    page.appendChild(notice);

    /*
     * The chart sits directly under the notice, above the table. Rendered
     * oldest-first so time runs left to right, while the table keeps its own
     * newest-first order.
     *
     * Wrapped in .history-chart-stack so the stylesheet can tell "ENERGY with a
     * chart open" apart from "ENERGY with the chart closed" — the wall-display
     * overflow override keys off that class, and emitting it only when a chart
     * exists is what keeps the chartless page byte-identical to before.
     */
    if (showChart && units.length && days.length) {
        const stack = document.createElement("div");
        stack.className = "history-chart-stack";

        /* View switch + the equipment it applies to, right above the plot. */
        const controls = document.createElement("div");
        controls.className = "history-chart-controls";

        const viewSwitch = document.createElement("div");
        viewSwitch.className = "page-switch history-chart-view-switch";

        [
            { value: ENERGY_VIEW_OVERVIEW, label: "OVERVIEW — ONE PANEL EACH" },
            { value: ENERGY_VIEW_COMBINED, label: category + " COMBINED" }
        ].forEach(opt => {
            const button = document.createElement("button");
            button.type = "button";
            button.className = "switch-button"
                + (historyFilters.ENERGY.view === opt.value ? " is-active" : "");
            button.textContent = opt.label;
            button.addEventListener("click", () => setEnergyView(opt.value));
            viewSwitch.appendChild(button);
        });

        controls.appendChild(viewSwitch);

        const scopeLabel = document.createElement("span");
        scopeLabel.className = "history-chart-scope";
        scopeLabel.textContent = energyScopeLabel(units, category);
        controls.appendChild(scopeLabel);

        stack.appendChild(controls);

        const panels = document.createElement("div");
        panels.className = "history-chart-panels";
        panels.appendChild(buildEnergyChart(data));
        stack.appendChild(panels);

        page.appendChild(stack);
    }

    if (!units.length) {
        const empty = document.createElement("div");
        empty.className = "history-empty";
        empty.textContent = "No snapshots recorded for " + (data.category || "this category") + " yet.";
        page.appendChild(empty);
        grid.appendChild(page);
        return;
    }

    /*
     * One row per day, one column per unit, newest day first. ONLY the daily
     * usage is displayed — the cumulative TOTAL meter readings are backend
     * calculation data (they exist so kwh_daily_snapshot.php can diff one day
     * against the previous one) and are deliberately not shown here. The API
     * still returns them; the UI just never reads them.
     *
     * Headers are prefixed with the equipment category ("CT 1", "CCP 1",
     * "CHWP 1") rather than a generic "Unit 1", so a screenshot of the table
     * says which equipment it is about.
     *
     * The table always shows every unit in the category, in every view mode.
     * Narrowing it to the selected unit would hide the comparison the combined
     * chart exists to make, and would silently change what EXPORT writes — the
     * task requires the export to keep matching the table it sits beside.
     */
    const columns = [{ label: "Date" }];

    units.forEach(u => {
        columns.push({ label: category + " " + u.unit });
    });

    columns.push({ label: "Usage Sum" });

    const rows = days.map(day => {
        const cells = [{ label: "Date", value: day.date, className: "history-cell-key" }];

        units.forEach(u => {
            const v = (day.values || {})[String(u.unit)] || {};

            cells.push({
                label: category + " " + u.unit,
                value: formatNumber(v.usage, 1),
                className: v.usage === null || v.usage === undefined ? "history-cell-null" : "history-cell-num"
            });
        });

        cells.push({
            label: "Usage Sum",
            value: formatNumber(day.sum_usage, 1),
            className: "history-cell-num history-cell-sum"
        });

        return { cells: cells };
    });

    page.appendChild(createTable(columns, rows, {
        compact: true,
        emptyText: "No readings for this date range."
    }));

    grid.appendChild(page);

    /* Measure only once the table is in the document. */
    syncHistoryTableOffset();
    updateStatusTextUI("ENERGY");
}

/*
 * ENERGY chart: Overview / Combined.
 *
 * Both modes plot the same `usage` values the table's columns show, over the
 * same days, through the same formatters, so the chart and the table can
 * never disagree. They differ only in whether the units share a plot or get
 * one panel each.
 *
 * A null usage means "not derivable" (no previous day, or a meter reset). It is
 * left as a gap in the line and counted in the note — never plotted as 0, which
 * would invent a real reading of zero. That distinction is load-bearing on this
 * page: several channels (CT 3, CCP 8, CHWP 2, CHWP 7) read a genuine 0 every
 * single day, so a zero and a gap appear side by side in the same table and
 * must not be conflated.
 *
 * Every mode pins an explicit y-range and asks for real tick counts. That is
 * deliberate: the shared panel's facet path requests only two ticks and pins no
 * step, which on this data drew just "0" and "100" across a 0-152 band (CCP:
 * "0"/"500" on 0-696; CHWP: "0"/"500" on 0-888) and left the top of every plot
 * unlabelled.
 */

/* Units in one area, in unit order. Empty when the area has none. */
function energyAreaUnits(units, area) {
    if (!area) {
        return [];
    }

    return units.filter(u => energyUnitArea(u) === area);
}

/* Area options present in this response, in the project's usual order. */
function energyAreaOptions(units) {
    const present = new Set();

    units.forEach(u => {
        const area = energyUnitArea(u);
        if (area) present.add(area);
    });

    const ordered = ENERGY_AREA_ORDER.filter(a => present.has(a));

    /* Anything outside the known map still gets an option, never dropped. */
    Array.from(present).forEach(a => {
        if (ordered.indexOf(a) < 0) ordered.push(a);
    });

    return ordered.map(a => ({ value: a, text: a }));
}

function energyUnitOptions(units, category) {
    return units.map(u => ({
        value: String(u.unit),
        text: category + " " + u.unit + (energyUnitArea(u) ? " (" + energyUnitArea(u) + ")" : "")
    }));
}

/* The units the current scope selects. */
function energyScopeUnits(data) {
    const units = (data && data.units) || [];
    const f = historyFilters.ENERGY;

    if (f.scope === ENERGY_SCOPE_UNIT) {
        const one = units.filter(u => String(u.unit) === String(f.unit));
        return one.length ? one : units;
    }

    if (f.scope === ENERGY_SCOPE_AREA) {
        const area = energyAreaUnits(units, f.area);
        return area.length ? area : units;
    }

    return units;
}

/* Short description of what the chart is currently showing. */
function energyScopeLabel(units, category) {
    const f = historyFilters.ENERGY;
    const count = energyScopeUnits({ units: units }).length;

    if (f.scope === ENERGY_SCOPE_UNIT && f.unit !== ENERGY_ALL_UNITS) {
        return "Scope: " + category + " " + f.unit;
    }

    if (f.scope === ENERGY_SCOPE_AREA && f.area) {
        return "Scope: Area " + f.area + " (" + count + " units)";
    }

    return "Scope: All units (" + units.length + ")";
}

/*
 * Show only the selector the chosen scope uses. The other one is hidden rather
 * than removed so its value survives a round trip through All Units, and so
 * APPLY always sees both inputs.
 */
function syncEnergyScopeInputs(inputs, scope) {
    if (!inputs || !inputs.area || !inputs.unit) {
        return;
    }

    inputs.area.closest(".filter-field").hidden = scope !== ENERGY_SCOPE_AREA;
    inputs.unit.closest(".filter-field").hidden = scope !== ENERGY_SCOPE_UNIT;
}

function buildEnergyChart(data) {
    const units = data.units || [];
    const days = (data.days || []).slice().reverse();
    const category = data.category || "CT";
    const mode = historyFilters.ENERGY.view;

    /*
     * The scope decides which units are charted; the view mode only decides
     * how they are drawn. Keeping the two apart means switching Overview /
     * Combined never changes the subject of the chart.
     */
    const charted = energyScopeUnits(data);

    const isSubset = charted.length !== units.length;

    if (!charted.length) {
        return buildHistoryChartPanel({
            title: "DAILY ENERGY USAGE",
            meta: "No equipment selected",
            series: [],
            emptyText: "No equipment to chart for this filter.",
            options: energyChartOptions()
        });
    }

    /* Colour is keyed to the equipment's identity, never its array position. */
    const series = charted.map(u => ({
        name: category + " " + u.unit,
        color: energyChartColor(units, u.unit),
        points: days.map(day => {
            const v = (day.values || {})[String(u.unit)] || {};
            return {
                label: day.date,
                full: day.date,
                value: isMissingValue(v.usage) ? null : Number(v.usage)
            };
        })
    }));

    let missing = 0;

    series.forEach(s => s.points.forEach(p => {
        if (isMissingValue(p.value)) missing++;
    }));

    const note = missing
        ? missing + " of " + (series.length * days.length)
          + " readings have no derivable usage and are left as gaps (not plotted as 0)."
        : "All " + (series.length * days.length) + " readings have a derivable usage.";

    const dayWord = days.length === 1 ? " day" : " days";
    const channelWord = series.length === 1 ? " channel" : " channels";
    const span = (data.from || "--") + " to " + (data.to || "--");

    if (mode === ENERGY_VIEW_OVERVIEW) {
        /*
         * One small chart per unit, all on ONE shared scale, zero-based.
         *
         * A shared scale is what makes the panels comparable — separate scales
         * would make a channel that idles at 12 kWh look as busy as one that
         * swings between 400 and 858, and the reader would have no way to tell
         * which panel is the big consumer. The band starts at 0 for the same
         * reason: usage is a quantity, and two panels whose axes start at
         * different heights cannot be compared by eye at all.
         *
         * The top is padded so the tallest line never rides the frame.
         */
        let peak = 0;

        series.forEach(s => s.points.forEach(p => {
            if (!isMissingValue(p.value) && p.value > peak) peak = p.value;
        }));

        /* All-zero category: give the panels a clean 0-1 axis to sit on rather
         * than a zero-height band. */
        if (!(peak > 0)) peak = 1;

        const top = peak * 1.08;

        return buildHistoryChartPanel({
            title: "DAILY ENERGY USAGE — " + category + " OVERVIEW (" + days.length + dayWord + ")",
            meta: span + " — " + series.length + channelWord + ", one panel each, shared 0-" + formatCompactNumber(Math.round(top)) + " kWh scale",
            series: series,
            note: note,
            /*
             * `combine` keeps the shared panel from applying its own faceting
             * rule, so this mode controls the layout. `forceFacets` asks for the
             * one-panel-per-channel layout explicitly, and the pinned range is
             * the shared band computed above.
             */
            combine: true,
            forceFacets: true,
            facetColumns: 3,
            facetTickTarget: 5,
            facetRange: { min: 0, max: top },
            emptyText: "No daily usage to chart for this filter.",
            options: energyChartOptions()
        });
    }

    /*
     * Combined: every unit in scope on ONE shared axis, with a legend that
     * shows and hides individual series.
     *
     * This is the only mode that can carry more series than the palette has
     * slots, which is why the palette was extended to eleven validated hues
     * rather than cycled. `combine` opts out of the shared panel's faceting
     * fallback; the legend toggle is opted into separately so ROOM TEMP & RH,
     * which shares this panel, keeps its current display-only legend.
     */
    return buildHistoryChartPanel({
        title: "DAILY ENERGY USAGE — " + (isSubset ? "SELECTED " : "ALL ") + category
            + " (" + days.length + dayWord + ")",
        meta: span + " — " + series.length + channelWord + " on one shared scale (kWh)",
        series: series,
        note: note,
        combine: true,
        legendToggle: true,
        legendActions: true,
        emptyText: "No daily usage to chart for this filter.",
        options: energyChartOptions()
    });
}

/*
 * Shared chart options for all ENERGY modes.
 *
 * `padFraction` is what switches on adaptive scaling in the geometry (a caller
 * passing neither it nor `autoScale` gets the plain data range), so every mode
 * gets a padded, outward-snapped band that keeps the extreme lines off the
 * frame and can never clip an outlier.
 *
 * The tick target is 6, not the facet path's 2, and `preferredSteps` lists the
 * steps that read cleanly for energy in kWh — 50/100/200/250/500 and their
 * powers-of-ten relatives. A preferred step is only taken when it leaves a
 * legible number of intervals, so a narrow range falls back to the general
 * ladder rather than collapsing to one or two giant intervals.
 */
function energyChartOptions() {
    return {
        unit: "kWh",
        axisLabel: formatAxisDate,
        tipTitle: label => label,
        padFraction: 0.06,
        tickTarget: 6,
        preferredSteps: [50, 100, 200, 250, 500, 1000, 2000, 2500, 5000],
        /*
         * Daily usage is a non-negative quantity, so the axis is floored at 0
         * rather than padded below it. Without this a 0-858 channel is drawn on
         * a -200..1000 axis, which labels negative energy.
         */
        nonNegative: true
    };
}

/*
 * Export exactly what the table shows: same days, same columns, same
 * newest-first order, same numbers. Nulls are written as empty cells so a
 * missing reading is not silently exported as 0.
 */
function exportEnergy(data) {
    const units = data.units || [];
    const days = data.days || [];
    const category = data.category || "CT";

    const columns = ["Date"];

    units.forEach(u => columns.push(category + " " + u.unit + " (kWh)"));

    columns.push("Usage Sum (kWh)");

    const rows = days.map(day => {
        const row = [day.date];

        units.forEach(u => {
            const v = (day.values || {})[String(u.unit)] || {};
            row.push(isMissingValue(v.usage) ? null : Number(v.usage));
        });

        row.push(isMissingValue(day.sum_usage) ? null : Number(day.sum_usage));

        return row;
    });

    const bytes = buildXlsxWorkbook(
        "ENERGY " + category,
        columns,
        rows
    );

    downloadXlsx(exportFilename("energy_" + category, data.from, data.to), bytes);
}

/*
 * APPLY and RESET both come through here.
 *
 * Category, scope and view mode are NOT date fields, so RESET deliberately
 * leaves them alone: it clears the date range, which is the only thing the
 * RESET button has ever cleared on this page. Silently resetting the category
 * to CT or the view to Overview as well would make one button do three jobs and
 * lose the reader's place.
 *
 * Changing category always re-fetches, because the unit list (and with it the
 * area and unit options) is derived from the response. Changing the scope only
 * re-renders from data already in hand: it selects a subset of the same rows,
 * so making the reader wait on an identical request would only flash the page
 * empty.
 */
function applyEnergyFilter(inputs, isReset) {
    const f = historyFilters.ENERGY;
    const prev = { category: f.category, unit: f.unit, from: f.from, to: f.to };

    f.category = inputs.category.value;
    f.scope = inputs.scope ? inputs.scope.value : ENERGY_SCOPE_ALL;
    f.area = inputs.area ? inputs.area.value : "";
    f.unit = inputs.unit ? inputs.unit.value : ENERGY_ALL_UNITS;
    f.from = isReset ? "" : inputs.from.value;
    f.to = isReset ? "" : inputs.to.value;

    /*
     * A unit selection belongs to the category it was made in — CT 11 is not a
     * CCP channel — so a category change drops it back to All Units rather
     * than carrying a stale selection across.
     */
    if (f.category !== prev.category) {
        f.scope = ENERGY_SCOPE_ALL;
        f.area = "";
        f.unit = ENERGY_ALL_UNITS;
    }

    const dataUnchanged = f.category === prev.category
        && f.from === prev.from && f.to === prev.to;

    if (dataUnchanged && allData.ENERGY) {
        renderEquipment();
        return;
    }

    safeLoadData();
}

/*
 * Switch view mode in place. Re-renders from the data already loaded, so the
 * two modes can be compared without a round trip.
 */
function setEnergyView(view) {
    if (historyFilters.ENERGY.view === view) return;

    historyFilters.ENERGY.view = view;
    renderEquipment();
}

function buildEnergyUrl() {
    const f = historyFilters.ENERGY;
    let url = ENERGY_API_URL + "?category=" + encodeURIComponent(f.category);

    if (f.from) {
        url += "&from=" + encodeURIComponent(f.from);
    }

    if (f.to) {
        url += "&to=" + encodeURIComponent(f.to);
    }

    return url + "&t=" + Date.now();
}

async function fetchEnergyData(isAutoRefresh = false) {
    const url = buildEnergyUrl();
    const res = await fetch(url, { cache: "no-store" });
    if (!res.ok) {
        throw new Error("HTTP " + res.status);
    }
    const resText = await res.text();
    const data = JSON.parse(resText);
    if (!data.success) {
        throw new Error("API reported failure");
    }

    const regKey = "ENERGY";
    const state = refreshState[regKey];
    const isIdentical = (isAutoRefresh && state && state.lastSignature !== null && state.lastSignature === resText);

    if (state) {
        state.lastSignature = resText;
        state.lastSuccessTime = Date.now();
        state.backoffStep = 0;
    }

    if (isIdentical) {
        updateStatusTextUI(regKey);
        return { changed: false, data: allData.ENERGY };
    }

    allData.ENERGY = data;

    if (currentEquipment === "ENERGY") {
        const scrollY = window.scrollY;
        renderEnergy();
        window.scrollTo(0, scrollY);
        setConnection(true);
        lastUpdate.textContent = "Energy history: " + (allData.ENERGY.from || "--")
            + " to " + (allData.ENERGY.to || "--");
        updateStatusTextUI(regKey);
    }

    return { changed: true, data: data };
}

/* =========================================================
   ROOM TEMP & RH — HOURLY HISTORY VIEW
   =========================================================

   Rendered INSIDE the ROOM TEMP & RH page, below the Current / Hourly
   History switch. There is no separate nav tab or page for this view.

   The caller (renderRoomTempRh) has already set the section title, built the
   switch and cleared the grid, so this only builds the filter bar and the
   table. Both views share the one page, so switching never navigates.
   ========================================================= */

/* "2026-10-17 21:00" -> two lines, so the sticky Hour column stays narrow. */
function roomHourStamp(text) {
    const s = String(text);
    const k = s.indexOf(" ");

    return k > 0 ? s.slice(0, k) + "\n" + s.slice(k + 1) : s;
}

function renderRoomHourly() {
    const data = allData.TEMP_RH_HOURLY;

    if (!data || !Array.isArray(data.hours)) {
        unitCount.textContent = "0 hours";
        const fallbackBar = buildFilterBar([
            {
                type: "select",
                name: "metric",
                label: "Metric",
                options: [
                    { value: "combined", text: "COMBINED (TEMP + RH)" },
                    { value: "temp", text: "TEMPERATURE (°C)" },
                    { value: "rh", text: "HUMIDITY (%RH)" }
                ]
            },
            { type: "date", name: "from", label: "From" },
            { type: "date", name: "to", label: "To" }
        ], historyFilters.TEMP_RH_HOURLY, applyTempRhFilter);
        appendHistoryButtons(fallbackBar, {
            onToggle: () => {},
            onExport: () => {},
            onRefresh: () => triggerManualRefresh("ROOM_TEMP_RH_HOURLY"),
            updateTextId: "roomHourlyUpdateText"
        });
        updateStatusTextUI("ROOM_TEMP_RH_HOURLY");
        return;
    }

    const allRooms = data.rooms || [];

    /*
     * A selection can stop being valid (a room drops out of the response
     * after a range change). Fall back to All Units rather than showing an
     * empty frame that reads as "this filter has no data".
     */
    if (historyFilters.TEMP_RH_HOURLY.area !== ROOM_AREA_ALL
        && historyFilters.TEMP_RH_HOURLY.area !== ROOM_AREA_POINT
        && !roomScopeAreaRooms(allRooms, historyFilters.TEMP_RH_HOURLY.area).length) {
        historyFilters.TEMP_RH_HOURLY.area = ROOM_AREA_ALL;
    }

    if (historyFilters.TEMP_RH_HOURLY.area === ROOM_AREA_POINT
        && !allRooms.some(r => r.key === historyFilters.TEMP_RH_HOURLY.point)) {
        historyFilters.TEMP_RH_HOURLY.area = ROOM_AREA_ALL;
        historyFilters.TEMP_RH_HOURLY.point = ROOM_ALL_POINTS;
    }

    const bar = buildFilterBar([
        {
            type: "select",
            name: "metric",
            label: "Metric",
            options: [
                { value: "combined", text: "COMBINED (TEMP + RH)" },
                { value: "temp", text: "TEMPERATURE (°C)" },
                { value: "rh", text: "HUMIDITY (%RH)" }
            ]
        },
        {
            type: "select",
            name: "area",
            label: "Equipment scope",
            options: roomAreaOptions(allRooms),
            onChange: (value, inputs) => syncRoomScopeInputs(inputs, value)
        },
        {
            type: "select",
            name: "point",
            label: "Point",
            options: roomPointOptions(allRooms),
            hidden: historyFilters.TEMP_RH_HOURLY.area !== ROOM_AREA_POINT
        },
        { type: "date", name: "from", label: "From" },
        { type: "date", name: "to", label: "To" }
    ], historyFilters.TEMP_RH_HOURLY, applyTempRhFilter);

    const peerData = allData.TEMP_RH_HOURLY_PEER;

    appendHistoryButtons(bar, {
        onToggle: () => {},
        onExport: () => exportTempRh(data, peerData),
        onRefresh: () => triggerManualRefresh("ROOM_TEMP_RH_HOURLY"),
        updateTextId: "roomHourlyUpdateText"
    });

    /*
     * Everything below reads from the scoped set, so the table, the charts and
     * the export are three views of the same rooms and hours.
     */
    const rooms = roomScopeRooms(allRooms);
    const hours = data.hours || [];

    unitCount.textContent = hours.length + (hours.length === 1 ? " hour" : " hours");

    const page = document.createElement("div");
    page.className = "history-page is-room-history";

    const f = historyFilters.TEMP_RH_HOURLY;
    const isCombined = f.metric === "combined";
    const metricSummary = isCombined
        ? "hourly temperature & humidity in °C & %RH"
        : (f.metric === "rh" ? "hourly humidity in %RH" : "hourly temperature in °C");

    const notice = document.createElement("div");
    notice.className = "history-notice";
    notice.textContent = filterNotice(data.available)
        + " Showing " + (data.from || "--") + " to " + (data.to || "--")
        + " — " + metricSummary + "."
        + " " + roomScopeLabel(allRooms) + ".";
    page.appendChild(notice);

    if (!rooms.length || !hours.length) {
        const empty = document.createElement("div");
        empty.className = "history-empty";
        empty.textContent = "No hourly snapshots recorded for this date range.";
        page.appendChild(empty);
        grid.appendChild(page);
        return;
    }

    if (showChart) {
        page.appendChild(buildRoomCharts(data, allData.TEMP_RH_HOURLY_PEER));
    }

    const hasPeer = isCombined && peerData && Array.isArray(peerData.hours) && peerData.hours.length > 0;
    const peerMap = hasPeer ? new Map(peerData.hours.map(h => [h.recorded_at, h])) : null;

    const columns = [{ label: "Hour" }];
    if (hasPeer) {
        rooms.forEach(r => {
            columns.push({ label: r.label + "\n(°C)" });
            columns.push({ label: r.label + "\n(%RH)" });
        });
    } else {
        const unitSuffix = f.metric === "rh" ? "\n(%RH)" : "\n(°C)";
        rooms.forEach(r => columns.push({ label: r.label + unitSuffix }));
    }
    columns.push({ label: "Reading at" });

    const rows = hours.map(hour => {
        const cells = [{
            label: "Hour",
            value: roomHourStamp(formatHour(hour.recorded_at)),
            className: "history-cell-key history-cell-stamp"
        }];

        const peerHour = peerMap ? peerMap.get(hour.recorded_at) : null;

        if (hasPeer) {
            rooms.forEach(room => {
                const tempVal = (hour.values || {})[room.key];
                const rhVal = peerHour ? (peerHour.values || {})[room.key] : null;

                cells.push({
                    label: room.label + " (°C)",
                    value: isMissingValue(tempVal) ? "--" : formatNumber(tempVal, 1),
                    className: isMissingValue(tempVal) ? "history-cell-null" : "history-cell-num"
                });
                cells.push({
                    label: room.label + " (%RH)",
                    value: isMissingValue(rhVal) ? "--" : formatNumber(rhVal, 1),
                    className: isMissingValue(rhVal) ? "history-cell-null" : "history-cell-num"
                });
            });
        } else {
            rooms.forEach(room => {
                const value = (hour.values || {})[room.key];

                cells.push({
                    label: room.label,
                    value: isMissingValue(value) ? "--" : formatNumber(value, 1),
                    className: isMissingValue(value) ? "history-cell-null" : "history-cell-num"
                });
            });
        }

        /*
         * read_at is the poller's own timestamp. If it differs across the
         * hour's points the spread is shown, because a frozen point is a
         * real condition and hiding it would make stale data look live.
         *
         * The spread is taken over the rooms IN SCOPE, not over every room in
         * the response: a spread across rooms that are no longer on screen
         * would describe a different set of points than the columns do.
         */
        const readAt = roomReadAtLabel(hour, rooms) || "--";

        cells.push({ label: "Reading at", value: readAt, className: "history-cell-time" });

        return { cells: cells };
    });

    page.appendChild(createTable(columns, rows, {
        compact: true,
        emptyText: "No readings for this date range."
    }));

    grid.appendChild(page);

    /* Measure only once the table is in the document. */
    syncHistoryTableOffset();
    updateStatusTextUI("ROOM_TEMP_RH_HOURLY");
}

/*
 * One combined chart for one metric: every room is a line, all sharing the
 * hours the table is showing.
 *
 * The series list is built from the rooms the API reports for the range, and
 * each line is keyed to the room's own key — so a room keeps its colour when
 * the range narrows and the same room is the same colour in both charts.
 *
 * A missing reading stays null. The chart geometry skips nulls, which leaves a
 * real gap in the line; it is never coerced to 0, which would draw a plunge to
 * the baseline and read as a genuine measurement.
 */
/*
 * The chart-local chip filter (buildPointFilter / roomChartSel) is gone. It
 * selected chart series only, so the table and the export could disagree with
 * what was on screen. The equipment scope in the filter bar replaces it and
 * drives all three.
 */

/* =========================================================
   ROOM TEMP & RH — EQUIPMENT SCOPE
   =========================================================

   One selector narrows the whole view — the table, both charts and the
   export — to a set of points:

     All Units          every room the API reports
     G8                 AHU 96-97 (Daikin poller)
     G1-G2              rooms on device 10203
     G3                 rooms on device 10202
     Individual Point   exactly one room

   The filtering is client-side: the API already sends every room with the
   device id it was read from, and the export is built from the same arrays
   the table is built from, so the two cannot disagree.
   ========================================================= */

/* Rooms in one area, in the order the API sent them. */
function roomScopeAreaRooms(rooms, area) {
    if (!area || area === ROOM_AREA_ALL || area === ROOM_AREA_POINT) {
        return [];
    }

    return rooms.filter(r => roomPointArea(r) === area);
}

/* Areas present in this response, in the project's usual order. */
function roomAreaOptions(rooms) {
    const present = new Set();

    rooms.forEach(r => {
        const area = roomPointArea(r);
        if (area) present.add(area);
    });

    const ordered = ROOM_AREA_ORDER.filter(a => present.has(a));

    /* Anything outside the known map still gets an option, never dropped. */
    Array.from(present).forEach(a => {
        if (ordered.indexOf(a) < 0) ordered.push(a);
    });

    return [{ value: ROOM_AREA_ALL, text: "All Units" }]
        .concat(ordered.map(a => ({ value: a, text: ROOM_AREA_LABEL[a] || a })))
        .concat([{ value: ROOM_AREA_POINT, text: "Individual Point" }]);
}

function roomPointOptions(rooms) {
    return rooms.map(r => ({
        value: r.key,
        text: r.label
    }));
}

/* The rooms the current scope selects. */
function roomScopeRooms(rooms) {
    const f = historyFilters.TEMP_RH_HOURLY;

    if (f.area === ROOM_AREA_POINT) {
        const one = rooms.filter(r => r.key === f.point);
        return one.length ? one : rooms;
    }

    if (f.area && f.area !== ROOM_AREA_ALL) {
        const area = roomScopeAreaRooms(rooms, f.area);
        return area.length ? area : rooms;
    }

    return rooms;
}

/* Short description of what the table and charts are currently showing. */
function roomScopeLabel(rooms) {
    const f = historyFilters.TEMP_RH_HOURLY;
    const count = roomScopeRooms(rooms).length;

    if (f.area === ROOM_AREA_POINT) {
        const one = rooms.find(r => r.key === f.point);
        return "Scope: " + (one ? one.label : "one point");
    }

    if (f.area && f.area !== ROOM_AREA_ALL) {
        return "Scope: " + f.area + " (" + count + (count === 1 ? " point)" : " points)");
    }

    return "Scope: All points (" + rooms.length + ")";
}

/* Show only the selector the current mode uses; both stay in the DOM. */
function syncRoomScopeInputs(inputs, area) {
    if (!inputs || !inputs.point) {
        return;
    }

    inputs.point.closest(".filter-field").hidden = area !== ROOM_AREA_POINT;
}

/*
 * Re-render from the data already in hand — no request needed.
 *
 * Goes through renderRoomTempRh() rather than renderRoomHourly() directly:
 * the page's grid is cleared there, so the new table replaces the old one
 * instead of being appended below it.
 */
function redrawRoomHourly() {
    renderRoomTempRh();
}

/*
 * Earliest/latest read_at across the rooms in scope for one hour.
 *
 * The API's own read_at_min/read_at_max cover every room in the response, so
 * they cannot be used once the scope narrows the columns. The fallback to
 * them is for a response that predates per-room read times (no read_at map at
 * all); once the map exists, a room missing from it has no reading that hour
 * and must report none — falling back then would print another room's
 * timestamp beside an empty cell.
 */
function roomReadAtExtreme(hour, rooms, which) {
    const byRoom = hour.read_at || {};
    const hasMap = Object.keys(byRoom).length > 0;
    let best = null;

    rooms.forEach(room => {
        const at = byRoom[room.key];

        if (!at) {
            return;
        }

        if (best === null
            || (which === "min" ? at < best : at > best)) {
            best = at;
        }
    });

    if (best !== null || hasMap) {
        return best;
    }

    return which === "min" ? hour.read_at_min : hour.read_at_max;
}

/*
 * The "Reading at" text for one hour, over the rooms in scope.
 *
 * The spread is compared AFTER formatting: two readings taken seconds apart
 * (the Daikin samples are 07:38:28 and 07:38:38) format to the same minute,
 * and "07:38 … 07:38" would read as a bug rather than as the spread it is.
 */
function roomReadAtLabel(hour, rooms) {
    const min = roomReadAtExtreme(hour, rooms, "min");
    const max = roomReadAtExtreme(hour, rooms, "max");

    if (!min || !max) {
        return "";
    }

    const lo = formatHour(min);
    const hi = formatHour(max);

    return lo === hi ? lo : lo + " … " + hi;
}

function buildRoomChartPanel(data, metricKey, panelId, extraConfig) {
    const extra = extraConfig || {};
    const allRooms = data.rooms || [];

    /*
     * The equipment scope decides which rooms are drawn; the table uses the
     * same helper, so the chart and the table always describe the same set.
     * `roomChartSel` (the old chip filter) is gone — one selector, one answer.
     */
    const rooms = roomScopeRooms(allRooms);

    const hours = (data.hours || []).slice().reverse();
    const isRh = metricKey === "rh";
    /*
     * The API reports the temperature unit as plain "C". The chart is asked for
     * degrees, so the display unit is mapped here — in the chart only. The
     * table, the notice and the export keep reading `data.unit`, so nothing
     * outside this panel changes spelling.
     */
    const unit = isRh ? (data.unit || "%RH") : "°C";
    const ref = ROOM_CHART_REFERENCE[isRh ? "rh" : "temp"];
    const axis = ROOM_CHART_AXIS[isRh ? "rh" : "temp"];

    const series = rooms.map(room => ({
        name: room.label,
        color: roomChartColor(room.key),
        points: hours.map(hour => {
            const v = (hour.values || {})[room.key];
            return {
                label: hour.recorded_at,
                full: hour.recorded_at,
                value: isMissingValue(v) ? null : Number(v)
            };
        })
    }));

    let missing = 0;

    series.forEach(s => s.points.forEach(p => {
        if (isMissingValue(p.value)) missing++;
    }));

    const total = series.length * hours.length;

    const note = missing
        ? missing + " of " + total
          + " readings are missing and are left as gaps (not plotted as 0)."
        : "All " + total + " readings are present.";

    return buildHistoryChartPanel({
        panelId: panelId,
        title: (isRh ? "HUMIDITY" : "TEMPERATURE")
            + (rooms.length === allRooms.length ? " — ALL ROOMS (" : " — SELECTED ROOMS (")
            + hours.length + (hours.length === 1 ? " hour" : " hours") + ")",
        meta: (data.from || "--") + " to " + (data.to || "--")
            + " — " + series.length + " rooms, reference line at " + ref.label,
        series: series,
        note: note,
        combine: true,
        legendToggle: true,
        sharedHidden: extra.sharedHidden,
        legendActions: extra.legendActions,
        onToggle: extra.onToggle,
        onSelectAll: extra.onSelectAll,
        onUnselectAll: extra.onUnselectAll,
        registerRedraw: extra.registerRedraw,
        emptyText: "No hourly readings to chart for this filter.",
        options: {
            unit: unit,
            axisLabel: formatAxisHour,
            tipTitle: label => formatHour(label),
            /*
             * No pinned range: the band is derived from the readings in view,
             * padded and snapped outward, and re-derived on every filter
             * change. `preferred` only steers the tick step — 2/5 °C and
             * 5/10 %RH read best for these two metrics. `unit` above is the
             * chart's own spelling and does not feed the tooltip; the tooltip
             * header unit still comes from `data.unit`, so it is unchanged.
             */
            padFraction: axis.pad,
            tickTarget: axis.target,
            preferredSteps: axis.preferred,
            referenceLines: [{ value: ref.value, label: ref.label }]
        }
    });
}

function buildRoomCharts(primary, peer) {
    const wrap = document.createElement("div");
    wrap.className = "history-chart-stack";

    const panels = document.createElement("div");
    panels.className = "history-chart-panels";

    const f = historyFilters.TEMP_RH_HOURLY;
    const selectedMetric = f.metric;

    const allRooms = (primary && primary.rooms) || (peer && peer.rooms) || [];
    const rooms = roomScopeRooms(allRooms);
    const allSeriesNames = rooms.map(r => r.label);

    const sharedHidden = new Set();
    const redrawFns = [];
    const panelElements = [];

    const updateLegendStates = () => {
        panelElements.forEach(p => {
            const items = p.querySelectorAll(".history-chart-legend-item[data-series-name]");
            items.forEach(item => {
                const sName = item.dataset.seriesName;
                const isHidden = sharedHidden.has(sName);
                item.classList.toggle("is-hidden", isHidden);
                item.setAttribute("aria-pressed", isHidden ? "false" : "true");
            });
        });
    };

    const redrawAll = () => {
        redrawFns.forEach(fn => fn());
    };

    const sharedConfig = {
        sharedHidden: sharedHidden,
        legendActions: true,
        onToggle: (seriesName) => {
            if (sharedHidden.has(seriesName)) {
                sharedHidden.delete(seriesName);
            } else {
                sharedHidden.add(seriesName);
            }
            updateLegendStates();
            redrawAll();
        },
        onSelectAll: () => {
            sharedHidden.clear();
            updateLegendStates();
            redrawAll();
        },
        onUnselectAll: () => {
            allSeriesNames.forEach(name => sharedHidden.add(name));
            updateLegendStates();
            redrawAll();
        },
        registerRedraw: (fn) => {
            redrawFns.push(fn);
        }
    };

    const render = () => {
        panels.textContent = "";
        redrawFns.length = 0;
        panelElements.length = 0;

        if (selectedMetric === "temp") {
            const p = buildRoomChartPanel(primary, "temp", "temp", sharedConfig);
            panelElements.push(p);
            panels.appendChild(p);
            return;
        }

        if (selectedMetric === "rh") {
            const p = buildRoomChartPanel(primary, "rh", "rh", sharedConfig);
            panelElements.push(p);
            panels.appendChild(p);
            return;
        }

        // Combined mode
        const primaryMetric = primary && primary.metric === "rh" ? "rh" : "temp";
        const peerMetric = primaryMetric === "rh" ? "temp" : "rh";
        const hasPeer = peer && Array.isArray(peer.hours) && peer.hours.length > 0;

        if (hasPeer) {
            const byMetric = {};
            byMetric[primaryMetric] = primary;
            byMetric[peerMetric] = peer;

            /* Fixed order: Temperature first, then Humidity. */
            ["temp", "rh"].forEach(metricKey => {
                const p = buildRoomChartPanel(byMetric[metricKey], metricKey, metricKey, sharedConfig);
                panelElements.push(p);
                panels.appendChild(p);
            });

            return;
        }

        const p = buildRoomChartPanel(primary, primaryMetric, primaryMetric, sharedConfig);
        panelElements.push(p);
        panels.appendChild(p);

        const warn = document.createElement("div");
        warn.className = "history-chart-note";
        warn.textContent = "The " + (peerMetric === "rh" ? "humidity" : "temperature")
            + " chart is unavailable: that reading could not be loaded for this range.";
        panels.appendChild(warn);
    };

    wrap.appendChild(panels);
    render();

    return wrap;
}

/*
 * Export exactly what the table shows: same hours, same room columns, same
 * newest-first order, same timestamp rendering. "Reading at" is written with
 * the same formatter the table uses (a spread is shown as "min … max" rather
 * than silently collapsed), so every cell in the file matches the screen.
 *
 * The room list comes through the same scope helper the table uses, so the
 * equipment filter applies to the file exactly as it applies to the screen.
 */
function exportTempRh(data, peer) {
    const f = historyFilters.TEMP_RH_HOURLY;
    const isCombined = f.metric === "combined";
    const allRooms = data.rooms || [];
    const rooms = roomScopeRooms(allRooms);
    const hours = data.hours || [];

    const hasPeer = isCombined && peer && Array.isArray(peer.hours) && peer.hours.length > 0;
    const peerMap = hasPeer ? new Map(peer.hours.map(h => [h.recorded_at, h])) : null;

    const columns = ["Hour"];
    if (hasPeer) {
        rooms.forEach(r => {
            columns.push(r.label + " (°C)");
            columns.push(r.label + " (%RH)");
        });
    } else {
        const unit = data.unit || (data.metric === "rh" ? "%RH" : "C");
        rooms.forEach(r => columns.push(r.label + " (" + unit + ")"));
    }
    columns.push("Reading at");

    const rows = hours.map(hour => {
        const row = [formatHour(hour.recorded_at)];
        const peerHour = peerMap ? peerMap.get(hour.recorded_at) : null;

        if (hasPeer) {
            rooms.forEach(room => {
                const tv = (hour.values || {})[room.key];
                const rv = peerHour ? (peerHour.values || {})[room.key] : null;
                row.push(isMissingValue(tv) ? null : Number(tv));
                row.push(isMissingValue(rv) ? null : Number(rv));
            });
        } else {
            rooms.forEach(room => {
                const v = (hour.values || {})[room.key];
                row.push(isMissingValue(v) ? null : Number(v));
            });
        }

        row.push(roomReadAtLabel(hour, rooms));
        return row;
    });

    const sheetTitle = isCombined
        ? "TEMP RH COMBINED"
        : ("TEMP RH " + (data.metric === "rh" ? "HUMIDITY" : "TEMPERATURE"));

    const bytes = buildXlsxWorkbook(sheetTitle, columns, rows);
    downloadXlsx(exportFilename("temp_rh_" + (isCombined ? "combined" : (data.metric || "temp")), data.from, data.to), bytes);
}

/*
 * APPLY and RESET both come through here.
 *
 * Only the metric and the dates need a request: the equipment scope selects a
 * subset of rows already in hand, so it re-renders from cache instead of
 * flashing the page empty for a response that would carry the same numbers.
 *
 * RESET clears the dates — the only thing it has ever cleared here — and
 * leaves the scope and the metric alone, so one button does not silently do
 * three jobs and lose the reader's place.
 */
function applyTempRhFilter(inputs, isReset) {
    const f = historyFilters.TEMP_RH_HOURLY;
    const prevMetric = f.metric;
    const prevFrom = f.from;
    const prevTo = f.to;

    f.metric = inputs.metric.value;
    f.area = inputs.area ? inputs.area.value : ROOM_AREA_ALL;
    f.point = inputs.point ? inputs.point.value : ROOM_ALL_POINTS;
    f.from = isReset ? "" : inputs.from.value;
    f.to = isReset ? "" : inputs.to.value;

    if (f.area !== ROOM_AREA_POINT) {
        f.point = ROOM_ALL_POINTS;
    }

    /*
     * Nothing the API serves has changed, so redraw rather than refetch. The
     * date inputs still hold what the reader typed, and renderRoomHourly()
     * rebuilds the bar from the stored values, so no state is lost.
     */
    if (f.metric === prevMetric && f.from === prevFrom && f.to === prevTo) {
        redrawRoomHourly();
        return;
    }

    safeLoadData();
}

/*
 * The ROOM page needs BOTH metrics at once — one chart each — but the endpoint
 * serves one metric per request, so the caller may ask for the other half
 * explicitly. Everything else about the query (the date range, the cache
 * buster) stays identical, so the two responses describe the same hours.
 */
function buildTempRhHourlyUrl(metricOverride) {
    const f = historyFilters.TEMP_RH_HOURLY;
    let metric = metricOverride || f.metric;
    if (metric === "combined") {
        metric = "temp";
    }
    let url = TEMP_RH_HOURLY_API_URL + "?metric=" + encodeURIComponent(metric);

    if (f.from) {
        url += "&from=" + encodeURIComponent(f.from);
    }

    if (f.to) {
        url += "&to=" + encodeURIComponent(f.to);
    }

    return url + "&t=" + Date.now();
}

async function fetchRoomHourlyData(isAutoRefresh = false) {
    const selectedMetric = historyFilters.TEMP_RH_HOURLY.metric;
    const isCombined = selectedMetric === "combined";
    const primaryMetric = isCombined ? "temp" : selectedMetric;
    const peerMetric = primaryMetric === "rh" ? "temp" : "rh";

    const resPrimary = await fetch(buildTempRhHourlyUrl(primaryMetric), { cache: "no-store" });
    if (!resPrimary.ok) {
        throw new Error("HTTP " + resPrimary.status);
    }
    const textPrimary = await resPrimary.text();
    const dataPrimary = JSON.parse(textPrimary);
    if (!dataPrimary.success) {
        throw new Error("Primary metric fetch failed");
    }

    let textPeer = "";
    let dataPeer = null;

    if (isCombined) {
        try {
            const resPeer = await fetch(buildTempRhHourlyUrl(peerMetric), { cache: "no-store" });
            if (resPeer.ok) {
                textPeer = await resPeer.text();
                dataPeer = JSON.parse(textPeer);
            }
        } catch (peerError) {
            console.warn("HVAC peer metric unavailable:", peerError);
        }
    }

    const regKey = "ROOM_TEMP_RH_HOURLY";
    const state = refreshState[regKey];
    const signature = textPrimary + "|||" + textPeer;
    const isIdentical = (isAutoRefresh && state && state.lastSignature !== null && state.lastSignature === signature);

    if (state) {
        state.lastSignature = signature;
        state.lastSuccessTime = Date.now();
        state.backoffStep = 0;
    }

    if (isIdentical) {
        updateStatusTextUI(regKey);
        return { changed: false, data: allData.TEMP_RH_HOURLY };
    }

    allData.TEMP_RH_HOURLY = dataPrimary;
    allData.TEMP_RH_HOURLY_PEER = dataPeer;

    if (currentEquipment === "ROOM_TEMP_RH" && roomView === ROOM_VIEW_HOURLY) {
        const scrollY = window.scrollY;
        renderRoomTempRh();
        window.scrollTo(0, scrollY);
        setConnection(true);
        lastUpdate.textContent = "Hourly history: " + (allData.TEMP_RH_HOURLY.from || "--")
            + " to " + (allData.TEMP_RH_HOURLY.to || "--");
        updateStatusTextUI(regKey);
    }

    return { changed: true, data: dataPrimary };
}

async function loadHistoryPage(apiUrl) {
    const response = await fetch(apiUrl, { cache: "no-store" });

    if (!response.ok) {
        throw new Error("HTTP " + response.status);
    }

    const data = await response.json();

    if (!data.success) {
        throw new Error("API returned success=false");
    }

    return data;
}

/* =========================================================
   AHU SEVERITY DASHBOARD
   ========================================================= */

const AHU_VIEW_ISSUES = "issues";
const AHU_VIEW_ALL = "all";

/*
 * View state lives outside the DOM, like historyFilters, so the 10s poll's
 * re-render cannot silently reset the reader's sort or search.
 */
const ahuView = {
    mode: AHU_VIEW_ISSUES,
    /* Exactly what the reader typed, so the box redraws unchanged. */
    searchRaw: "",
    /* Normalised once here; matching never re-derives it. */
    search: "",
    /*
     * Whether the search box held focus at the last render.
     *
     * Captured by reading document.activeElement at the TOP of
     * renderEquipment(), before the grid is cleared. A focus/blur listener
     * cannot do this job: focus events do not fire at all while the document
     * itself is unfocused, and clearing the grid detaches the input without
     * firing blur, so both the event and a post-clear activeElement read
     * report nothing. Before the clear is the only moment the answer exists.
     */
    searchFocused: false
};

let ahuSectionsHost = null;
let ahuUnits = [];

/*
 * HEALTH bands only. Whether a unit is running is a separate axis and is
 * drawn as the RUN dot on every card (see ahuRunState / ahuCreateCard), so a
 * stopped unit no longer disappears from NORMAL and an unread run point no
 * longer counts as OFF.
 */
const AHU_BANDS = [
    { key: "critical", title: "CRITICAL", note: "action required" },
    { key: "warning",  title: "WARNING", note: "outside normal range" },
    { key: "normal",   title: "NORMAL", note: "within limits" },
    { key: "unknown",  title: "UNKNOWN", note: "no health reading" }
];

function ahuUnitNumber(name) {
    const m = String(name ?? "").match(/(\d+)/);
    return m ? Number(m[1]) : Number.MAX_SAFE_INTEGER;
}

/*
 * Read a numeric field WITHOUT letting a missing value become a number.
 *
 * Number(null) is 0 and Number("") is 0, so a plain Number() turns "nobody
 * measured this" into a measured zero. On this page that would report an
 * unread AHU as 0.0 °C and as switched off — two claims the data does not
 * support. api_ahu.php emits run=null for AHU 94/95 whenever its hnx_g8
 * source is unavailable, so this is a reachable state, not a hypothetical.
 *
 * Returns null for absent, empty and non-finite input; otherwise the number.
 */
function ahuNum(value) {
    if (value === null || value === undefined || value === "") {
        return null;
    }

    const n = Number(value);

    return Number.isFinite(n) ? n : null;
}

function ahuCompareName(a, b) {
    return ahuUnitNumber(a.name) - ahuUnitNumber(b.name);
}

/*
 * The reading that represents this unit's HEALTH, with the limit that
 * belongs to it.
 *
 * Most AHUs publish a duct temperature (temp / temp_min / temp_max). The
 * Daikin units in the G8 building (AHU 96-97) have no duct sensor at all —
 * that is the installed design, not a failed sensor — and publish a ROOM
 * temperature instead (RoomTemp1, surfaced as room_temp with the ROOM limit
 * as room_temp_max).
 *
 * Judging those two units on `temp` alone made them permanently UNKNOWN: the
 * reading existed and was valid, but it was not the field the band looked at,
 * so the page called them "NO DATA" and printed "-- °C". The absence of a
 * duct sensor was being reported as the absence of every reading.
 *
 * Precedence is duct first, room second, so a unit that has both is judged on
 * its duct reading exactly as before. Only units with no duct reading but a
 * valid room reading change behaviour, which is AHU 96-97.
 *
 * The limits travel WITH the value. A room reading must never be judged
 * against the AHU duct limit (25 °C): 29 °C of room air is inside the ROOM
 * limit (30 °C) and would otherwise be reported as a duct fault.
 */
function ahuHealth(unit) {
    const temp = ahuNum(unit.temp);

    if (temp !== null) {
        return {
            value: temp,
            min: ahuNum(unit.temp_min),
            max: ahuNum(unit.temp_max),
            room: false
        };
    }

    const room = ahuNum(unit.room_temp);

    if (room !== null) {
        return {
            value: room,
            min: null,
            max: ahuNum(unit.room_temp_max),
            room: true
        };
    }

    return { value: null, min: null, max: null, room: false };
}

/*
 * HEALTH band: what the unit's own readings say about its condition.
 *
 * This deliberately does NOT look at `run`. "Not running" and "not healthy"
 * are different questions, and folding them together is what made a unit
 * whose run point never reported look switched off. Operating state is a
 * second, independent axis drawn as the RUN dot on every card (see
 * ahuRunState / ahuCreateCard) and in the operating-status line under the
 * summary.
 *
 * Precedence is alarm > out-of-range temperature > no health reading. A
 * measured violation is a real fault, so it must not be hidden by a missing
 * alarm point.
 *
 * UNKNOWN means there is no health evidence at all: no alarm point and no
 * temperature of either kind (see ahuHealth). AHU 96-97 are NOT this case —
 * they have no duct sensor, but they do publish a room temperature, so they
 * carry a real health reading and are banded on it. Calling them NORMAL would
 * be wrong only if that reading did not exist; calling them UNKNOWN while it
 * does is what this function used to do.
 */
function ahuBandOf(unit) {
    if (!unit) return "unknown";
    const serverTime = allData.ahuServerTime || allData.efServerTime || (allData.ALARM && allData.ALARM.server_time) || null;
    const serverEpoch = allData.ahuServerEpoch || allData.efServerEpoch || (allData.ALARM && allData.ALARM.server_epoch) || null;
    const sourceTzOffset = allData.ahuSourceTzOffset || allData.efSourceTzOffset || (allData.ALARM && allData.ALARM.source_tz_offset) || null;
    if (isTelemetryStale(unit, serverTime, STALE_THRESHOLD_SECONDS, unit.age_seconds)) {
        return "unknown";
    }

    if (ahuNum(unit.alarm) === 1) {
        return "critical";
    }

    const health = ahuHealth(unit);

    if (isOutOfRange(health.value, health.min, health.max)) {
        return "warning";
    }

    if (ahuNum(unit.alarm) === null && health.value === null) {
        return "unknown";
    }

    return "normal";
}

/*
 * OPERATING state: what the unit's run point says.
 *
 * run=1 is running, run=0 is stopped, and anything else — null, absent, or
 * non-numeric — is UNKNOWN. It is never inferred from temperature, and it is
 * never collapsed into "off": Number(null) === 0 would turn "nobody could
 * look" into "switched off", which is the one claim the data cannot support.
 * api_ahu.php emits run=null for AHU 94/95 when its hnx_g8 source cannot be
 * read, so this is a reachable state.
 */
function ahuRunState(unit) {
    if (!unit) return "unknown";
    const serverTime = allData.ahuServerTime || allData.efServerTime || (allData.ALARM && allData.ALARM.server_time) || null;
    const serverEpoch = allData.ahuServerEpoch || allData.efServerEpoch || (allData.ALARM && allData.ALARM.server_epoch) || null;
    const sourceTzOffset = allData.ahuSourceTzOffset || allData.efSourceTzOffset || (allData.ALARM && allData.ALARM.source_tz_offset) || null;
    if (isTelemetryStale(unit, serverTime, STALE_THRESHOLD_SECONDS, unit.age_seconds)) {
        return "unknown";
    }

    const run = ahuNum(unit.run ?? unit.run_state ?? unit.status);

    if (run === 1) {
        return "on";
    }

    if (run === 0) {
        return "off";
    }

    return "unknown";
}

/* Signed distance outside the configured bounds, or null when inside them. */
function ahuDeviation(unit) {
    const health = ahuHealth(unit);
    const t = health.value;

    if (t === null) {
        return null;
    }

    const max = health.max;

    if (max !== null && t > max) {
        return t - max;
    }

    const min = health.min;

    if (min !== null && t < min) {
        return t - min;
    }

    return null;
}

function ahuFormatTemp(value) {
    const t = ahuNum(value);

    return t === null ? "-- °C" : t.toFixed(1) + " °C";
}

/*
 * The value line a card prints, or null when it prints none.
 *
 * Duct temperature is the normal case, and "-- °C" when a duct unit has no
 * reading — the behaviour every other AHU already had.
 *
 * AHU 96-97 have no duct sensor. Their room temperature and RH are monitored
 * on the Room Temp & RH page, so their card here carries operating status
 * only: no value line, no RH line. Returning null means "draw no reading".
 */
function ahuCardReading(unit) {
    const health = ahuHealth(unit);

    if (health.room) {
        return null;
    }

    return ahuFormatTemp(health.value);
}

/*
 * The health tag. It describes the HEALTH band only — operating state has its
 * own dot and label, so a stopped unit that is otherwise within limits keeps
 * its health reading instead of having the word OFF written over it.
 */
function ahuTagFor(unit, band) {
    if (band === "critical") {
        return "ALARM";
    }

    if (band === "warning") {
        /*
         * Room-only units (AHU 96-97) print no temperature on this card, so a
         * signed "▲ +1.0" would be a bare number with nothing to compare it
         * to. They still get the warning band — the room reading is real
         * evidence — but the tag names the condition instead of a delta.
         */
        if (ahuHealth(unit).room) {
            return "OUT OF RANGE";
        }

        const d = ahuDeviation(unit);

        if (d === null) {
            return "OUT OF RANGE";
        }

        return (d > 0 ? "▲ +" : "▼ ") + d.toFixed(1);
    }

    if (band === "unknown") {
        return "NO DATA";
    }

    return "";
}

/* =========================================================
   OPERATOR STICKY NOTES & PREVENTIVE MAINTENANCE (PM)
   ========================================================= */

const NOTES_API_URL = "api_notes.php";
const NOTES_POLL_MS = 30000;

// Keyed by noteKey(equipType, unitId) -> Note object
const notesByUnit = new Map();

// Draft map to preserve typing in textarea across 10s re-renders: key -> string
const noteDraftsByUnit = new Map();
let notesUnavailable = false;

/* Preventive Maintenance (PM) State */
const MAINTENANCE_API_URL = "api_maintenance.php";
let pmEditEnabled = false;
let pmResetTime = "18:00";
let maintenanceFetchSuccess = false;
// Keyed by maintenanceKey(equipType, unitName) -> Maintenance object
const maintenanceByUnit = new Map();

function maintenanceKey(equipType, unitName) {
    return String(equipType || "").toUpperCase() + ":" + String(unitName || "").trim().toUpperCase();
}

function isUnitInMaintenance(equipType, unitName) {
    // Fail-safe: if maintenance status failed to load or not yet loaded, alarms sound normally
    if (!maintenanceFetchSuccess) return false;
    const k = maintenanceKey(equipType, unitName);
    const m = maintenanceByUnit.get(k);
    if (!m || m.active !== 1 || !m.is_active) return false;
    // Check remaining seconds minus elapsed client time
    const elapsedSec = Math.floor((Date.now() - (m.fetched_at || Date.now())) / 1000);
    const remaining = (m.remaining_seconds || 0) - elapsedSec;
    return remaining > 0;
}

function getUnitMaintenance(equipType, unitName) {
    if (!maintenanceFetchSuccess) return null;
    const k = maintenanceKey(equipType, unitName);
    const m = maintenanceByUnit.get(k);
    if (!m || m.active !== 1 || !m.is_active) return null;
    const elapsedSec = Math.floor((Date.now() - (m.fetched_at || Date.now())) / 1000);
    const remaining = Math.max(0, (m.remaining_seconds || 0) - elapsedSec);
    return Object.assign({}, m, { client_remaining_seconds: remaining });
}

function formatRemainingSeconds(seconds) {
    if (seconds <= 0) return "kedaluwarsa";
    const h = Math.floor(seconds / 3600);
    const m = Math.floor((seconds % 3600) / 60);
    if (h > 0) {
        return h + "j " + (m > 0 ? m + "m " : "") + "tersisa";
    }
    return Math.max(1, m) + "m tersisa";
}

let activePopoverAnchor = null; // { equipType, unitId, tileElement, unit, note, hoveringPopover }
let activeDetailModal = null;   // { equipType, unitId, unit, anchorTile, serverUpdatedAt }
let notesPollTimer = null;
let isNotesPollPaused = false;

function noteKey(equipType, unitId) {
    return String(equipType || "").toUpperCase() + ":" + String(unitId || "");
}

function getUnitAutoReason(equipType, unit) {
    if (equipType === "AHU") {
        const band = ahuBandOf(unit);
        const reading = ahuCardReading(unit);
        const tag = ahuTagFor(unit, band);
        const parts = [];
        if (reading) parts.push(reading);
        if (tag) parts.push(tag);
        if (unit.temp_max !== null && unit.temp_max !== undefined) {
            parts.push("limit " + Number(unit.temp_max).toFixed(1) + "°C");
        }
        return parts.length ? parts.join(", ") : (band ? band.toUpperCase() : "NORMAL");
    }
    if (equipType === "EXHAUST_FAN") {
        const status = getEfStatus(unit);
        const isPm = isUnitInMaintenance("EXHAUST_FAN", unit.name);
        if (status === "run") {
            return isPm ? "RUNNING (PM aktif)" : "RUNNING";
        } else if (status === "off") {
            return isPm ? "STOPPED (PM aktif)" : "STOPPED";
        }
        return isPm ? "UNKNOWN (PM aktif)" : "UNKNOWN";
    }
    return "Status Normal";
}

/* ---- Shared Popover ---- */

function getOrCreateNotePopover() {
    let popover = document.getElementById("unitNotePopover");
    if (!popover) {
        popover = document.createElement("div");
        popover.id = "unitNotePopover";
        popover.className = "unit-note-popover";
        popover.setAttribute("role", "dialog");
        popover.setAttribute("aria-label", "Unit Sticky Note");
        popover.setAttribute("aria-hidden", "true");

        const reason = document.createElement("div");
        reason.className = "unp-reason";
        popover.appendChild(reason);

        const pmRow = document.createElement("div");
        pmRow.className = "unp-pm-row";
        pmRow.style.display = "none";
        popover.appendChild(pmRow);

        const text = document.createElement("div");
        text.className = "unp-text";
        popover.appendChild(text);

        const meta = document.createElement("div");
        meta.className = "unp-meta";
        popover.appendChild(meta);

        const actions = document.createElement("div");
        actions.className = "unp-actions";
        const editBtn = document.createElement("button");
        editBtn.type = "button";
        editBtn.className = "unp-edit-btn";
        editBtn.textContent = "Edit Note";
        actions.appendChild(editBtn);
        popover.appendChild(actions);

        document.body.appendChild(popover);

        popover.addEventListener("pointerenter", (e) => {
            if (e.pointerType === "mouse" && activePopoverAnchor) {
                activePopoverAnchor.hoveringPopover = true;
            }
        });
        popover.addEventListener("pointerleave", (e) => {
            if (e.pointerType === "mouse") {
                if (activePopoverAnchor) activePopoverAnchor.hoveringPopover = false;
                hideNotePopover();
            }
        });
    }
    return popover;
}

function positionNotePopover(tile, popover) {
    const rect = tile.getBoundingClientRect();
    const popRect = popover.getBoundingClientRect();
    const margin = 8;

    let top = rect.bottom + 6;
    if (top + popRect.height > window.innerHeight - margin) {
        top = Math.max(margin, rect.top - popRect.height - 6);
    }

    let left = rect.left;
    if (left + popRect.width > window.innerWidth - margin) {
        left = Math.max(margin, rect.right - popRect.width);
    }
    if (left < margin) {
        left = margin;
    }

    popover.style.top = Math.round(top) + "px";
    popover.style.left = Math.round(left) + "px";
}

function showNotePopover(tile, equipType, unit, note) {
    const popover = getOrCreateNotePopover();
    const reasonEl = popover.querySelector(".unp-reason");
    const pmRowEl = popover.querySelector(".unp-pm-row");
    const textEl = popover.querySelector(".unp-text");
    const metaEl = popover.querySelector(".unp-meta");
    const editBtn = popover.querySelector(".unp-edit-btn");

    reasonEl.textContent = getUnitAutoReason(equipType, unit);

    if (equipType === "EXHAUST_FAN") {
        const maint = getUnitMaintenance("EXHAUST_FAN", unit.name);
        const isPm = Boolean(maint && maint.client_remaining_seconds > 0);
        pmRowEl.style.display = "flex";
        pmRowEl.innerHTML = "";

        const pmBadge = document.createElement("span");
        pmBadge.className = "unp-pm-badge" + (isPm ? " is-active" : "");
        pmBadge.textContent = isPm ? "PM AKTIF" : "PM NONAKTIF";
        pmRowEl.appendChild(pmBadge);

        const pmTimer = document.createElement("span");
        pmTimer.className = "unp-pm-timer";
        if (isPm) {
            pmTimer.textContent = "(" + formatRemainingSeconds(maint.client_remaining_seconds) + ")";
        } else {
            pmTimer.textContent = "";
        }
        pmRowEl.appendChild(pmTimer);

        const pmResetSpan = document.createElement("span");
        pmResetSpan.className = "unp-pm-reset";
        pmResetSpan.textContent = "Otomatis reset pukul " + (pmResetTime || "18:00");
        pmRowEl.appendChild(pmResetSpan);

        editBtn.textContent = "Edit Note / PM";
    } else {
        pmRowEl.style.display = "none";
        editBtn.textContent = "Edit Note";
    }

    if (note) {
        textEl.textContent = note.note || "";
        textEl.style.color = "var(--note-ink)";
        metaEl.style.display = "block";
        metaEl.textContent = "— " + (note.author || "operator") + " • " + (note.updated_at || "").slice(0, 16);
    } else {
        textEl.textContent = "Tidak ada catatan operator.";
        textEl.style.color = "var(--note-meta)";
        metaEl.style.display = "none";
    }

    editBtn.onclick = (e) => {
        e.stopPropagation();
        hideNotePopover();
        openUnitDetailModal(equipType, unit, tile);
    };

    popover.removeAttribute("aria-hidden");
    activePopoverAnchor = {
        equipType,
        unitId: unit.name,
        tileElement: tile,
        unit,
        note,
        hoveringPopover: false
    };

    positionNotePopover(tile, popover);
}

function hideNotePopover() {
    const popover = document.getElementById("unitNotePopover");
    if (popover) {
        popover.setAttribute("aria-hidden", "true");
    }
    activePopoverAnchor = null;
}

function reanchorOrHideNotePopover() {
    if (!activePopoverAnchor) return;
    const { equipType, unitId } = activePopoverAnchor;

    const selector = equipType === "EXHAUST_FAN" ? ".ef-card" : ".ahu-card";
    const nameSelector = equipType === "EXHAUST_FAN" ? ".ef-name" : ".ahu-card-name";
    const cards = document.querySelectorAll(selector);
    let foundTile = null;
    for (let i = 0; i < cards.length; i++) {
        const nameEl = cards[i].querySelector(nameSelector);
        if (nameEl && nameEl.textContent.trim() === unitId) {
            foundTile = cards[i];
            break;
        }
    }

    const currentNote = notesByUnit.get(noteKey(equipType, unitId));
    const isPm = equipType === "EXHAUST_FAN" && isUnitInMaintenance("EXHAUST_FAN", unitId);
    if (foundTile && (currentNote || isPm)) {
        activePopoverAnchor.tileElement = foundTile;
        activePopoverAnchor.note = currentNote;
        const popover = document.getElementById("unitNotePopover");
        if (popover && popover.getAttribute("aria-hidden") !== "true") {
            positionNotePopover(foundTile, popover);
            return;
        }
    }
    hideNotePopover();
}

/* Dismiss popover when clicking elsewhere or pressing Escape */
document.addEventListener("pointerdown", (e) => {
    if (!activePopoverAnchor) return;
    const popover = document.getElementById("unitNotePopover");
    if (popover && (popover.contains(e.target) || activePopoverAnchor.tileElement.contains(e.target))) {
        return;
    }
    hideNotePopover();
});

document.addEventListener("keydown", (e) => {
    if (e.key === "Escape") {
        if (activeDetailModal) {
            closeUnitDetailModal();
        } else if (activePopoverAnchor) {
            hideNotePopover();
        }
    }
});

/* ---- Note Icon Builder Helper ---- */

function buildNoteIconButton(equipType, unit, note) {
    const btn = document.createElement("button");
    btn.type = "button";
    btn.className = "ahu-note-btn";
    btn.setAttribute("aria-label", "Operator note for " + (unit.name || "") + ": " + (note.note || ""));
    btn.title = "Operator note: " + (note.note || "");

    btn.innerHTML = `<svg viewBox="0 0 16 16" width="16" height="16" aria-hidden="true" class="ahu-note-icon">
        <path d="M3 1h7l4 4v9a1 1 0 0 1-1 1H3a1 1 0 0 1-1-1V2a1 1 0 0 1 1-1z" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round"/>
        <path d="M10 1v4h4" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>
        <line x1="5" y1="8" x2="11" y2="8" stroke="currentColor" stroke-width="1.2" stroke-linecap="round"/>
        <line x1="5" y1="11" x2="9" y2="11" stroke="currentColor" stroke-width="1.2" stroke-linecap="round"/>
    </svg>`;

    btn.addEventListener("click", (e) => {
        e.stopPropagation();
        const card = btn.closest(".ahu-card, .ef-card");
        if (activePopoverAnchor && activePopoverAnchor.unitId === unit.name) {
            hideNotePopover();
        } else if (card) {
            showNotePopover(card, equipType, unit, note);
        }
    });

    btn.addEventListener("focus", () => {
        const card = btn.closest(".ahu-card, .ef-card");
        if (card) showNotePopover(card, equipType, unit, note);
    });

    btn.addEventListener("blur", () => {
        setTimeout(() => {
            const popover = document.getElementById("unitNotePopover");
            if (popover && popover.contains(document.activeElement)) return;
            hideNotePopover();
        }, 150);
    });

    return btn;
}

/* ---- Unit Detail & Note Editor Modal ---- */

function getOrCreateDetailModalBackdrop() {
    let backdrop = document.getElementById("ahuDetailModalBackdrop");
    if (!backdrop) {
        backdrop = document.createElement("div");
        backdrop.id = "ahuDetailModalBackdrop";
        backdrop.className = "ahu-detail-modal-backdrop";
        backdrop.setAttribute("role", "dialog");
        backdrop.setAttribute("aria-modal", "true");
        backdrop.setAttribute("aria-label", "Unit Details and Notes");
        backdrop.setAttribute("aria-hidden", "true");

        backdrop.addEventListener("click", (e) => {
            if (e.target === backdrop) {
                closeUnitDetailModal();
            }
        });

        document.body.appendChild(backdrop);
    }
    return backdrop;
}

function openUnitDetailModal(equipType, unit, anchorTile) {
    const key = noteKey(equipType, unit.name);
    const existingNote = notesByUnit.get(key) || null;
    const existingDraft = noteDraftsByUnit.get(key);

    activeDetailModal = {
        equipType,
        unitId: unit.name,
        unit,
        anchorTile,
        serverUpdatedAt: existingNote ? existingNote.updated_at : null
    };

    const backdrop = getOrCreateDetailModalBackdrop();
    backdrop.innerHTML = "";

    const modal = document.createElement("div");
    modal.className = "ahu-detail-modal";

    const head = document.createElement("div");
    head.className = "ahu-detail-modal-head";

    const title = document.createElement("div");
    title.className = "ahu-detail-modal-title";
    title.textContent = (unit.name || "Unit") + " Details";
    head.appendChild(title);

    const closeBtn = document.createElement("button");
    closeBtn.type = "button";
    closeBtn.className = "ahu-detail-modal-close";
    closeBtn.setAttribute("aria-label", "Close modal");
    closeBtn.innerHTML = "&times;";
    closeBtn.onclick = () => closeUnitDetailModal();
    head.appendChild(closeBtn);
    modal.appendChild(head);

    const statRow = document.createElement("div");
    statRow.className = "ahu-detail-summary-row";

    if (equipType === "EXHAUST_FAN") {
        const isPm = isUnitInMaintenance("EXHAUST_FAN", unit.name);
        const isTrip = unit.trip === 1;
        const status = getEfStatus(unit);
        let statusText = status === "run" ? "RUNNING" : (status === "off" ? "STOPPED" : "UNKNOWN");
        let statusClass = status === "run" ? "is-run" : (status === "off" ? "is-off" : "is-unknown");

        /* Phase 2 Tahap 2: Teks status jujur TRIP pada modal jika unit trip */
        if (isTrip) {
            statusText = "TRIP";
            statusClass = "is-trip";
        }

        const panelText = unit.panel_no !== undefined ? "Panel " + unit.panel_no : (unit.source || "G8");

        let conditionNote = "Normal";
        if (isTrip) {
            conditionNote = isPm ? "Trip aktif, PM aktif (alarm dibisukan)" : "Trip Protection Active (trip kontak proteksi)";
        } else if (status === "run" && isPm) {
            conditionNote = "EF sudah RUN, PM masih aktif";
        } else if (isPm) {
            conditionNote = "Alarm OFF dibisukan";
        }

        /*
         * Phase 2 Tahap 2: Baris Trip pada modal detail EF 58-61:
         * - trip = 1 -> "TRIP"
         * - trip = 0 -> "Normal"
         * - trip = null -> "—" (tidak ditampilkan sebagai normal)
         * - unit non-G8 (unit.trip undefined) -> baris tidak ditampilkan agar tidak mengubah unit lain.
         */
        let tripColHtml = "";
        if (unit.trip !== undefined) {
            const tripValText = unit.trip === 1 ? "TRIP" : (unit.trip === 0 ? "Normal" : "—");
            const tripValClass = unit.trip === 1 ? "is-trip" : (unit.trip === 0 ? "is-normal" : "is-unknown");
            tripColHtml = `
            <div>
                <div class="ahu-detail-stat-label">Trip</div>
                <div class="ahu-detail-stat-value ${tripValClass}">${tripValText}</div>
            </div>
            `;
        }

        /*
         * Baris metrik Motor Current & Frequency untuk EF G8 (EF 58-61):
         * - Stale: nilai tampil diredupkan (.is-metric-stale) dengan tooltip "nilai belum diperbarui (stale)".
         * - Bad: nilai "—".
         * - Normal: nilai normal.
         */
        let g8MetricsHtml = "";
        if (unit.frequency !== undefined || unit.motor_current !== undefined) {
            const pq = unit.point_quality || {};

            if (unit.frequency !== undefined) {
                const isFreqStale = pq.frequency === "stale";
                const isFreqBad = pq.frequency === "bad" || unit.frequency === null;
                const freqText = isFreqBad ? "—" : g8Format(unit.frequency, " Hz");
                const freqCls = isFreqStale ? "is-metric-stale" : "";
                const freqTitle = isFreqStale ? 'title="nilai belum diperbarui (stale)"' : '';
                g8MetricsHtml += `
                <div>
                    <div class="ahu-detail-stat-label">Frequency</div>
                    <div class="ahu-detail-stat-value ${freqCls}" ${freqTitle}>${freqText}</div>
                </div>
                `;
            }

            if (unit.motor_current !== undefined) {
                const isCurStale = pq.motor_current === "stale";
                const isCurBad = pq.motor_current === "bad" || unit.motor_current === null;
                const curText = isCurBad ? "—" : g8Format(unit.motor_current, " A");
                const curCls = isCurStale ? "is-metric-stale" : "";
                const curTitle = isCurStale ? 'title="nilai belum diperbarui (stale)"' : '';
                g8MetricsHtml += `
                <div>
                    <div class="ahu-detail-stat-label">Motor Current</div>
                    <div class="ahu-detail-stat-value ${curCls}" ${curTitle}>${curText}</div>
                </div>
                `;
            }
        }

        statRow.innerHTML = `
            <div>
                <div class="ahu-detail-stat-label">Operating Status</div>
                <div class="ahu-detail-stat-value ${statusClass}">${statusText}</div>
            </div>
            <div>
                <div class="ahu-detail-stat-label">Panel / Group</div>
                <div class="ahu-detail-stat-value">${panelText}</div>
            </div>
            ${tripColHtml}
            ${g8MetricsHtml}
            <div>
                <div class="ahu-detail-stat-label">Maintenance (PM)</div>
                <div class="ahu-detail-stat-value is-pm-stat">${isPm ? 'AKTIF' : 'NONAKTIF'}</div>
            </div>
            <div>
                <div class="ahu-detail-stat-label">Condition Note</div>
                <div class="ahu-detail-stat-value is-pm-notice">${conditionNote}</div>
            </div>
        `;
    } else {
        const band = ahuBandOf(unit);
        const runState = ahuRunState(unit);
        const reading = ahuCardReading(unit);
        const tag = ahuTagFor(unit, band);

        statRow.innerHTML = `
            <div>
                <div class="ahu-detail-stat-label">Health Status</div>
                <div class="ahu-detail-stat-value is-${band}">${band.toUpperCase()}</div>
            </div>
            <div>
                <div class="ahu-detail-stat-label">Operating</div>
                <div class="ahu-detail-stat-value is-${runState}">${runState === 'on' ? 'RUNNING' : (runState === 'off' ? 'STOPPED' : 'UNKNOWN')}</div>
            </div>
            <div>
                <div class="ahu-detail-stat-label">${isDaikinUnit(unit) ? 'Room Temp' : 'Reading'}</div>
                <div class="ahu-detail-stat-value"></div>
            </div>
            <div>
                <div class="ahu-detail-stat-label">Deviation / Condition</div>
                <div class="ahu-detail-stat-value"></div>
            </div>
        `;
        const statVals = statRow.querySelectorAll(".ahu-detail-stat-value");
        if (statVals[2]) {
            if (isDaikinUnit(unit) && unit.room_temp !== undefined) {
                const pq = unit.point_quality || {};
                const isTempStale = pq.room_temp === "stale";
                const isTempBad = pq.room_temp === "bad" || unit.room_temp === null;
                statVals[2].textContent = isTempBad ? "—" : g8Format(unit.room_temp, " °C");
                if (isTempStale) {
                    statVals[2].classList.add("is-metric-stale");
                    statVals[2].title = "nilai belum diperbarui (stale)";
                }
            } else {
                statVals[2].textContent = reading || "—";
            }
        }
        if (statVals[3]) statVals[3].textContent = tag || "Within Limits";
    }

    modal.appendChild(statRow);

    /* ---- Preventive Maintenance (PM) Toggle Section (Exhaust Fan) ---- */
    if (equipType === "EXHAUST_FAN") {
        const pmSec = document.createElement("div");
        pmSec.className = "ef-pm-modal-section";

        const pmHeader = document.createElement("div");
        pmHeader.className = "ef-pm-modal-header";

        const pmLabel = document.createElement("label");
        pmLabel.className = "ef-pm-toggle-label";

        const pmCheckbox = document.createElement("input");
        pmCheckbox.type = "checkbox";
        pmCheckbox.className = "ef-pm-checkbox";

        const maint = getUnitMaintenance("EXHAUST_FAN", unit.name);
        const isPmActive = Boolean(maint && maint.client_remaining_seconds > 0);
        pmCheckbox.checked = isPmActive;

        const pmTitleSpan = document.createElement("span");
        pmTitleSpan.className = "ef-pm-toggle-title";
        pmTitleSpan.textContent = "PM (Preventive Maintenance)";

        pmLabel.appendChild(pmCheckbox);
        pmLabel.appendChild(pmTitleSpan);
        pmHeader.appendChild(pmLabel);

        const pmMetaDiv = document.createElement("div");
        pmMetaDiv.className = "ef-pm-modal-meta";

        const pmTimerSpan = document.createElement("span");
        pmTimerSpan.className = "ef-pm-modal-timer";
        if (isPmActive) {
            pmTimerSpan.textContent = "(" + formatRemainingSeconds(maint.client_remaining_seconds) + ")";
        }

        const pmResetSpan = document.createElement("span");
        pmResetSpan.className = "ef-pm-modal-reset";
        pmResetSpan.textContent = "Otomatis reset pukul " + (pmResetTime || "18:00");

        pmMetaDiv.appendChild(pmTimerSpan);
        pmMetaDiv.appendChild(pmResetSpan);
        pmHeader.appendChild(pmMetaDiv);
        pmSec.appendChild(pmHeader);

        const pmNotice = document.createElement("div");
        pmNotice.className = "ef-pm-modal-notice";
        if (!pmEditEnabled) {
            pmCheckbox.disabled = true;
            pmNotice.textContent = "PM hanya dapat diatur dari PC control room";
            pmNotice.classList.add("is-disabled-notice");
        } else if (isPmActive) {
            pmNotice.textContent = "PM aktif: Alarm EF OFF dibisukan untuk unit ini.";
            pmNotice.classList.add("is-active-notice");
        } else {
            pmNotice.textContent = "Centang untuk membisukan alarm EF OFF selama maintenance.";
        }
        pmSec.appendChild(pmNotice);

        pmCheckbox.addEventListener("change", async () => {
            if (!pmEditEnabled) return;
            const targetActive = pmCheckbox.checked;
            pmCheckbox.disabled = true;
            pmNotice.textContent = targetActive ? "Mengaktifkan PM..." : "Menonaktifkan PM...";

            try {
                const res = await fetch(MAINTENANCE_API_URL, {
                    method: "POST",
                    headers: { "Content-Type": "application/json" },
                    body: JSON.stringify({
                        action: targetActive ? "enable" : "disable",
                        equip_type: "EXHAUST_FAN",
                        unit_name: unit.name
                    })
                });

                const data = await res.json().catch(() => ({}));
                if (!res.ok || !data.success) {
                    throw new Error(data.message || data.error || "Gagal mengubah status PM");
                }

                if (data.pm_reset_time) {
                    pmResetTime = String(data.pm_reset_time);
                }

                const k = maintenanceKey("EXHAUST_FAN", unit.name);
                if (data.active && data.maintenance) {
                    maintenanceByUnit.set(k, Object.assign({}, data.maintenance, { fetched_at: Date.now() }));
                    pmCheckbox.checked = true;
                    pmNotice.textContent = "PM aktif: Alarm EF OFF dibisukan untuk unit ini.";
                    pmNotice.className = "ef-pm-modal-notice is-active-notice";
                    pmTimerSpan.textContent = "(" + formatRemainingSeconds(data.maintenance.remaining_seconds) + ")";
                    pmResetSpan.textContent = "Otomatis reset pukul " + (pmResetTime || "18:00");
                } else {
                    maintenanceByUnit.delete(k);
                    pmCheckbox.checked = false;
                    pmNotice.textContent = "PM nonaktif: Alarm EF OFF kembali normal.";
                    pmNotice.className = "ef-pm-modal-notice";
                    pmTimerSpan.textContent = "";
                    pmResetSpan.textContent = "Otomatis reset pukul " + (pmResetTime || "18:00");
                }

                // Re-evaluate alarms immediately (instant PLAY_ALARM / STOP_ALARM)
                const currentAlarms = allData.ALARM?.alarms || [];
                const liveEf = allData.EXHAUST_FAN || [];
                const liveG8 = allData.EXHAUST_FAN_G8 || [];
                evaluateAlarmTriggers(currentAlarms, liveEf, liveG8, true, true);

                // Refresh EF cards UI
                refreshUnitCardsNotes();

                // Update summary values in open modal
                const statPm = statRow.querySelector(".is-pm-stat");
                if (statPm) statPm.textContent = data.active ? "AKTIF" : "NONAKTIF";
                const statNotice = statRow.querySelector(".is-pm-notice");
                if (statNotice) {
                    const st = getEfStatus(unit);
                    /* Phase 2 Tahap 2: Pertahankan pesan Trip Protection bila unit trip saat toggle PM */
                    if (unit.trip === 1) {
                        statNotice.textContent = data.active ? "Trip aktif, PM aktif (alarm dibisukan)" : "Trip Protection Active (trip kontak proteksi)";
                    } else {
                        statNotice.textContent = (st === "run" && data.active) ? "EF sudah RUN, PM masih aktif" : (data.active ? "Alarm OFF dibisukan" : "Normal");
                    }
                }

            } catch (err) {
                console.error("PM toggle error:", err);
                pmCheckbox.checked = !targetActive; // revert checkbox
                pmNotice.textContent = err.message || "Gagal mengubah status PM";
                pmNotice.className = "ef-pm-modal-notice is-error-notice";
            } finally {
                pmCheckbox.disabled = false;
            }
        });

        modal.appendChild(pmSec);
    }

    const noteSec = document.createElement("div");
    noteSec.className = "ahu-note-editor-section";

    const noteTitleRow = document.createElement("div");
    noteTitleRow.className = "ahu-note-editor-title";
    const noteHeading = document.createElement("span");
    noteHeading.textContent = "Operator Sticky Note";
    const counter = document.createElement("span");
    counter.className = "ahu-note-counter";
    noteTitleRow.appendChild(noteHeading);
    noteTitleRow.appendChild(counter);
    noteSec.appendChild(noteTitleRow);

    const conflictBanner = document.createElement("div");
    conflictBanner.className = "ahu-note-conflict-alert";
    conflictBanner.style.display = "none";
    noteSec.appendChild(conflictBanner);

    const errorBanner = document.createElement("div");
    errorBanner.className = "ahu-note-error-banner";
    if (notesUnavailable) {
        errorBanner.textContent = "Notes are not set up on this server yet";
        errorBanner.style.display = "block";
    } else {
        errorBanner.style.display = "none";
    }
    noteSec.appendChild(errorBanner);

    const textarea = document.createElement("textarea");
    textarea.className = "ahu-note-textarea";
    textarea.placeholder = "Enter short note (e.g. Filter being replaced, tech Budi, done tomorrow)...";
    textarea.maxLength = 500;

    const initialText = existingDraft !== undefined ? existingDraft : (existingNote ? existingNote.note : "");
    textarea.value = initialText;

    const updateCounter = () => {
        const len = textarea.value.length;
        counter.textContent = len + " / 500";
        counter.classList.toggle("is-limit", len >= 500);
    };
    updateCounter();

    textarea.addEventListener("input", () => {
        noteDraftsByUnit.set(key, textarea.value);
        updateCounter();
        errorBanner.style.display = "none";
    });
    noteSec.appendChild(textarea);

    const actionsRow = document.createElement("div");
    actionsRow.className = "ahu-note-modal-actions";

    const resolveBtn = document.createElement("button");
    resolveBtn.type = "button";
    resolveBtn.className = "ahu-btn ahu-btn-resolve";
    resolveBtn.textContent = "Done (Resolve Note)";
    resolveBtn.style.display = existingNote ? "inline-block" : "none";

    const rightActions = document.createElement("div");
    rightActions.className = "ahu-note-actions-right";

    const cancelBtn = document.createElement("button");
    cancelBtn.type = "button";
    cancelBtn.className = "ahu-btn ahu-btn-cancel";
    cancelBtn.textContent = "Cancel";
    cancelBtn.onclick = () => closeUnitDetailModal();

    const saveBtn = document.createElement("button");
    saveBtn.type = "button";
    saveBtn.className = "ahu-btn ahu-btn-primary";
    saveBtn.textContent = "Save Note";

    saveBtn.onclick = async () => {
        const text = textarea.value.trim();
        if (text === "") {
            errorBanner.textContent = "Note text cannot be empty.";
            errorBanner.style.display = "block";
            return;
        }
        if (text.length > 500) {
            errorBanner.textContent = "Note exceeds maximum length of 500 characters.";
            errorBanner.style.display = "block";
            return;
        }

        saveBtn.disabled = true;
        resolveBtn.disabled = true;
        saveBtn.textContent = "Saving...";

        try {
            const res = await fetch(NOTES_API_URL, {
                method: "POST",
                headers: { "Content-Type": "application/json" },
                body: JSON.stringify({
                    action: "save",
                    equip_type: equipType,
                    unit_id: unit.name,
                    note: text
                })
            });

            const data = await res.json().catch(() => ({}));
            if (res.status === 503 || data.error === "notes_unavailable") {
                notesUnavailable = true;
                throw new Error("Notes are not set up on this server yet");
            }
            if (!res.ok || !data.success) {
                throw new Error(data.error || "Save failed");
            }

            notesByUnit.set(key, data.note);
            noteDraftsByUnit.delete(key);

            closeUnitDetailModal();
            refreshUnitCardsNotes();
        } catch (err) {
            const msg = (err && (err.message === "notes_unavailable" || err.message === "Notes are not set up on this server yet")) ? "Notes are not set up on this server yet" : (err && err.message ? err.message : "Failed to save note.");
            errorBanner.textContent = msg;
            errorBanner.style.display = "block";
            saveBtn.disabled = false;
            resolveBtn.disabled = false;
            saveBtn.textContent = "Save Note";
        }
    };

    resolveBtn.onclick = async () => {
        resolveBtn.disabled = true;
        saveBtn.disabled = true;
        resolveBtn.textContent = "Resolving...";

        try {
            const res = await fetch(NOTES_API_URL, {
                method: "POST",
                headers: { "Content-Type": "application/json" },
                body: JSON.stringify({
                    action: "resolve",
                    equip_type: equipType,
                    unit_id: unit.name
                })
            });

            const data = await res.json().catch(() => ({}));
            if (res.status === 503 || data.error === "notes_unavailable") {
                notesUnavailable = true;
                throw new Error("Notes are not set up on this server yet");
            }
            if (!res.ok || !data.success) {
                throw new Error(data.error || "Resolve failed");
            }

            notesByUnit.delete(key);
            noteDraftsByUnit.delete(key);

            closeUnitDetailModal();
            refreshUnitCardsNotes();
        } catch (err) {
            const msg = (err && (err.message === "notes_unavailable" || err.message === "Notes are not set up on this server yet")) ? "Notes are not set up on this server yet" : (err && err.message ? err.message : "Failed to resolve note.");
            errorBanner.textContent = msg;
            errorBanner.style.display = "block";
            resolveBtn.disabled = false;
            saveBtn.disabled = false;
            resolveBtn.textContent = "Done (Resolve Note)";
        }
    };

    actionsRow.appendChild(resolveBtn);
    rightActions.appendChild(cancelBtn);
    rightActions.appendChild(saveBtn);
    actionsRow.appendChild(rightActions);
    noteSec.appendChild(actionsRow);

    modal.appendChild(noteSec);
    backdrop.appendChild(modal);

    document.body.classList.add("modal-open");
    backdrop.removeAttribute("aria-hidden");
    textarea.focus();
}

function closeUnitDetailModal() {
    const backdrop = document.getElementById("ahuDetailModalBackdrop");
    if (backdrop) {
        backdrop.setAttribute("aria-hidden", "true");
        backdrop.innerHTML = "";
    }
    document.body.classList.remove("modal-open");

    if (activeDetailModal && activeDetailModal.anchorTile) {
        try {
            activeDetailModal.anchorTile.focus();
        } catch (e) {}
    }
    activeDetailModal = null;
}

function notifyDetailModalIfNoteChanged(serverNote) {
    if (!activeDetailModal) return;
    const modalKey = noteKey(activeDetailModal.equipType, activeDetailModal.unitId);
    if (!serverNote || noteKey(serverNote.equip_type, serverNote.unit_id) !== modalKey) return;

    if (activeDetailModal.serverUpdatedAt && serverNote.updated_at !== activeDetailModal.serverUpdatedAt) {
        const backdrop = document.getElementById("ahuDetailModalBackdrop");
        if (!backdrop) return;
        const banner = backdrop.querySelector(".ahu-note-conflict-alert");
        if (banner) {
            banner.textContent = "Note was updated on server by " + (serverNote.author || "another user") +
                " at " + (serverNote.updated_at || "").slice(0, 16) + ". Your local draft has been kept.";
            banner.style.display = "block";
        }
    }
}

function refreshUnitCardsNotes() {
    if (currentEquipment === "AHU") {
        const cards = document.querySelectorAll(".ahu-card");
        cards.forEach(card => {
            const nameEl = card.querySelector(".ahu-card-name");
            if (!nameEl) return;
            const unitName = nameEl.textContent.trim();
            const key = noteKey("AHU", unitName);
            const note = notesByUnit.get(key);

            let existingBtn = card.querySelector(".ahu-note-btn");
            if (note) {
                card.classList.add("has-note");
                if (!existingBtn) {
                    const unit = ahuUnits.find(u => u.name === unitName) || { name: unitName };
                    const btn = buildNoteIconButton("AHU", unit, note);
                    card.appendChild(btn);
                } else {
                    existingBtn.setAttribute("aria-label", "Operator note for " + unitName + ": " + (note.note || ""));
                    existingBtn.title = "Operator note: " + (note.note || "");
                }
            } else {
                card.classList.remove("has-note");
                if (existingBtn) existingBtn.remove();
            }
        });
        reanchorOrHideNotePopover();
    } else if (currentEquipment === "EXHAUST_FAN") {
        const cards = document.querySelectorAll(".ef-card");
        cards.forEach(card => {
            const nameEl = card.querySelector(".ef-name");
            if (!nameEl) return;
            const unitName = nameEl.textContent.trim();
            const key = noteKey("EXHAUST_FAN", unitName);
            const note = notesByUnit.get(key);
            const isPm = isUnitInMaintenance("EXHAUST_FAN", unitName);

            // 1. Note button / badge
            let existingBtn = card.querySelector(".ahu-note-btn");
            if (note) {
                card.classList.add("has-note");
                if (!existingBtn) {
                    const allEf = (allData.EXHAUST_FAN || []).concat(allData.EXHAUST_FAN_G8 || []);
                    const unit = allEf.find(u => u.name === unitName) || { name: unitName };
                    const btn = buildNoteIconButton("EXHAUST_FAN", unit, note);
                    card.appendChild(btn);
                } else {
                    existingBtn.setAttribute("aria-label", "Operator note for " + unitName + ": " + (note.note || ""));
                    existingBtn.title = "Operator note: " + (note.note || "");
                }
            } else {
                card.classList.remove("has-note");
                if (existingBtn) existingBtn.remove();
            }

            // 2. PM badge & notices
            let existingPmBadge = card.querySelector(".ef-pm-badge");
            let existingPmNotice = card.querySelector(".ef-pm-notice");
            const status = card.dataset.status;

            if (isPm) {
                card.classList.add("has-pm");
                if (!existingPmBadge) {
                    const pmBadge = document.createElement("span");
                    pmBadge.className = "ef-pm-badge";
                    pmBadge.textContent = "PM";
                    pmBadge.title = "Preventive Maintenance aktif (alarm OFF dibisukan)";
                    card.appendChild(pmBadge);
                }
                if (status === "run") {
                    if (!existingPmNotice) {
                        const notice = document.createElement("div");
                        notice.className = "ef-pm-notice";
                        notice.textContent = "EF RUN, PM aktif";
                        card.appendChild(notice);
                    }
                } else if (existingPmNotice) {
                    existingPmNotice.remove();
                }
            } else {
                card.classList.remove("has-pm");
                if (existingPmBadge) existingPmBadge.remove();
                if (existingPmNotice) existingPmNotice.remove();
            }
        });
        reanchorOrHideNotePopover();
    }
}

/* ---- Polling & Loading ---- */

async function loadNotes(equipType) {
    try {
        const url = NOTES_API_URL + "?equip_type=" + encodeURIComponent(equipType || "") + "&t=" + Date.now();
        const res = await fetch(url, { cache: "no-store" });

        if (res.status === 401) {
            console.warn("Notes API authentication required");
            return;
        }

        if (res.status === 503) {
            notesUnavailable = true;
            return;
        }

        if (!res.ok) {
            return;
        }

        const data = await res.json().catch(() => null);
        if (!data || !data.success || !Array.isArray(data.notes)) {
            if (data && data.error === "notes_unavailable") {
                notesUnavailable = true;
            }
            return;
        }

        notesUnavailable = false;

        const currentEquipUpper = String(equipType || "").toUpperCase();
        for (const [k] of notesByUnit) {
            if (k.startsWith(currentEquipUpper + ":")) {
                notesByUnit.delete(k);
            }
        }

        data.notes.forEach(n => {
            const k = noteKey(n.equip_type, n.unit_id);
            notesByUnit.set(k, n);
            notifyDetailModalIfNoteChanged(n);
        });

        refreshUnitCardsNotes();

    } catch (e) {
        console.warn("loadNotes error:", e);
    }
}

function startNotesPolling() {
    if (notesPollTimer) {
        clearInterval(notesPollTimer);
    }
    if (currentEquipment === "AHU" || currentEquipment === "EXHAUST_FAN") {
        loadNotes(currentEquipment);
    } else {
        loadNotes("AHU");
    }
    notesPollTimer = setInterval(() => {
        if (!isNotesPollPaused) {
            if (currentEquipment === "AHU") {
                loadNotes("AHU");
            } else if (currentEquipment === "EXHAUST_FAN") {
                loadNotes("EXHAUST_FAN");
            }
        }
    }, NOTES_POLL_MS);
}

document.addEventListener("visibilitychange", () => {
    if (document.hidden) {
        isNotesPollPaused = true;
    } else {
        isNotesPollPaused = false;
        if (currentEquipment === "AHU" || currentEquipment === "EXHAUST_FAN") {
            loadNotes(currentEquipment);
        }
    }
});

function ahuCreateCard(unit) {
    /*
     * Telemetry Freshness & Stale Check (Phase 2):
     * If telemetry is stale (> STALE_THRESHOLD_SECONDS), unit status is forced to "unknown",
     * operating label is "UNKNOWN", and subtext displays relative age.
     */
    const serverTime = allData.ahuServerTime || allData.efServerTime || (allData.ALARM && allData.ALARM.server_time) || null;
    const serverEpoch = allData.ahuServerEpoch || allData.efServerEpoch || (allData.ALARM && allData.ALARM.server_epoch) || null;
    const sourceTzOffset = allData.ahuSourceTzOffset || allData.efSourceTzOffset || (allData.ALARM && allData.ALARM.source_tz_offset) || null;
    const isStale = isTelemetryStale(unit, serverTime, STALE_THRESHOLD_SECONDS, unit.age_seconds);
    const band = isStale ? "unknown" : ahuBandOf(unit);
    const state = isStale ? "unknown" : ahuRunState(unit);

    const card = document.createElement("div");
    card.className = "ahu-card is-" + band + (isStale ? " is-stale" : "");
    card.dataset.band = band;
    card.dataset.run = state;
    card.tabIndex = 0;

    // Operator Sticky Note button (if open note exists)
    const k = noteKey("AHU", unit.name);
    const note = notesByUnit.get(k);
    if (note) {
        card.classList.add("has-note");
        card.appendChild(buildNoteIconButton("AHU", unit, note));
    }

    // Hover (mouse only): show popover
    card.addEventListener("pointerenter", (e) => {
        if (e.pointerType === "mouse") {
            const currentNote = notesByUnit.get(noteKey("AHU", unit.name));
            if (currentNote) {
                showNotePopover(card, "AHU", unit, currentNote);
            }
        }
    });

    card.addEventListener("pointerleave", (e) => {
        if (e.pointerType === "mouse") {
            setTimeout(() => {
                if (activePopoverAnchor && activePopoverAnchor.hoveringPopover) return;
                if (activePopoverAnchor && activePopoverAnchor.tileElement === card) {
                    hideNotePopover();
                }
            }, 50);
        }
    });

    // Mouse double-click opens detail modal (single click does nothing)
    card.addEventListener("dblclick", (e) => {
        if (e.target.closest(".ahu-note-btn")) return;
        openUnitDetailModal("AHU", unit, card);
    });

    // Touch: double-tap or long-press opens detail modal (single tap does nothing)
    let touchStartTime = 0;
    let touchStartX = 0;
    let touchStartY = 0;
    let touchMoved = false;
    let longPressTimer = null;
    let longPressTriggered = false;
    let lastTapTime = 0;
    let lastTapX = 0;
    let lastTapY = 0;

    card.addEventListener("touchstart", (e) => {
        if (e.target.closest(".ahu-note-btn")) return;
        if (e.touches.length !== 1) return;

        const touch = e.touches[0];
        touchStartX = touch.clientX;
        touchStartY = touch.clientY;
        touchStartTime = Date.now();
        touchMoved = false;
        longPressTriggered = false;

        if (longPressTimer) {
            clearTimeout(longPressTimer);
        }

        longPressTimer = setTimeout(() => {
            if (!touchMoved) {
                longPressTriggered = true;
                openUnitDetailModal("AHU", unit, card);
            }
        }, 500);
    }, { passive: true });

    card.addEventListener("touchmove", (e) => {
        if (e.touches.length !== 1) return;
        const touch = e.touches[0];
        const dx = Math.abs(touch.clientX - touchStartX);
        const dy = Math.abs(touch.clientY - touchStartY);
        if (dx > 10 || dy > 10) {
            touchMoved = true;
            if (longPressTimer) {
                clearTimeout(longPressTimer);
                longPressTimer = null;
            }
        }
    }, { passive: true });

    card.addEventListener("touchend", (e) => {
        if (longPressTimer) {
            clearTimeout(longPressTimer);
            longPressTimer = null;
        }

        if (e.target.closest(".ahu-note-btn")) return;
        if (longPressTriggered) {
            if (e.cancelable) e.preventDefault();
            return;
        }
        if (touchMoved) return;

        const now = Date.now();
        const tapDuration = now - touchStartTime;
        if (tapDuration > 450) {
            return;
        }

        const timeSinceLastTap = now - lastTapTime;
        const dx = Math.abs(touchStartX - lastTapX);
        const dy = Math.abs(touchStartY - lastTapY);

        if (timeSinceLastTap > 40 && timeSinceLastTap < 400 && dx < 35 && dy < 35) {
            if (e.cancelable) e.preventDefault();
            lastTapTime = 0;
            openUnitDetailModal("AHU", unit, card);
        } else {
            lastTapTime = now;
            lastTapX = touchStartX;
            lastTapY = touchStartY;
        }
    });

    card.addEventListener("touchcancel", () => {
        if (longPressTimer) {
            clearTimeout(longPressTimer);
            longPressTimer = null;
        }
        touchMoved = false;
        longPressTriggered = false;
    });

    // Keyboard Enter opens detail modal
    card.addEventListener("keydown", (e) => {
        if (e.target === card && e.key === "Enter") {
            e.preventDefault();
            openUnitDetailModal("AHU", unit, card);
        }
    });

    /*
     * RUN indicator: the OPERATING axis, drawn on every card in every health
     * band. Green when running, red when stopped, grey when no run point
     * reported. It is a separate element from the health band on purpose —
     * "this unit is stopped" and "this unit is in alarm" can both be true, and
     * neither may overwrite the other.
     *
     * The grey case is a real state, not a fallback: api_ahu.php emits
     * run=null for AHU 94/95 when its hnx_g8 source cannot be read, and
     * Number(null) === 0 would paint those red — "off" — when the truth is
     * that nobody could look.
     */
    const dot = document.createElement("span");
    dot.className = "ahu-run-dot is-" + (state === "on" ? "run" : state);
    dot.title = state === "on" ? "RUN" : (state === "off" ? "OFF" : "Operating status unknown");
    card.appendChild(dot);

    const tagText = ahuTagFor(unit, band);

    if (tagText) {
        const tag = document.createElement("span");
        tag.className = "ahu-card-tag";
        tag.textContent = tagText;
        card.appendChild(tag);
    }

    const name = document.createElement("span");
    name.className = "ahu-card-name";
    name.textContent = unit.name ?? "";
    card.appendChild(name);

    const reading = ahuCardReading(unit);

    /*
     * Null for AHU 96-97: those units report no duct temperature, and their
     * room readings live on the Room Temp & RH page, so their card shows
     * operating status only.
     */
    if (reading !== null) {
        const value = document.createElement("span");
        value.className = "ahu-card-value";
        value.textContent = reading;
        card.appendChild(value);
    }

    /*
     * Explicit operating label when the unit is not running. A green dot alone
     * is unambiguous; a grey one is not, so "UNKNOWN" has to be written out
     * rather than left to a colour nobody can interpret.
     */
    if (state !== "on") {
        const label = document.createElement("span");
        label.className = "ahu-run-label is-" + state;
        label.textContent = state === "off" ? "OFF" : "UNKNOWN";
        card.appendChild(label);
    }

    if (isStale) {
        const sub = document.createElement("div");
        sub.className = "ahu-stale-subtext";
        /* Phase 2 Tahap A: Teks kualitas data buruk bila status titik unit tidak ok */
        sub.textContent = isUnitQualityBad(unit)
            ? "kualitas data buruk (down/fault/stale)"
            : ("Data " + formatRelativeTime(unit.last_update, serverTime, serverEpoch, sourceTzOffset) + " lalu");
        card.appendChild(sub);
    }

    return card;
}

function ahuMatchesSearch(unit) {
    if (!ahuView.search) {
        return true;
    }

    return String(unit.name ?? "").toLowerCase().includes(ahuView.search);
}

/*
 * Rebuilds only the band sections, leaving the controls (and therefore the
 * search input's focus and caret) untouched. This is what makes typing in the
 * search box safe both between keystrokes and across the 10s poll.
 */
function ahuRenderSections() {
    if (!ahuSectionsHost) {
        return;
    }

    ahuSectionsHost.innerHTML = "";

    const visible = ahuUnits.filter(ahuMatchesSearch);

    if (visible.length === 0) {
        const empty = document.createElement("div");
        empty.className = "ahu-empty";
        empty.textContent = ahuView.search
            ? "No units match your search."
            : "No AHU units to display.";
        ahuSectionsHost.appendChild(empty);
        return;
    }

    /* "All" is one flat, name-ordered grid — no bands, no severity order. */
    if (ahuView.mode === AHU_VIEW_ALL) {
        ahuSectionsHost.appendChild(
            ahuBuildSection(
                { key: "normal", title: "ALL UNITS",
                  note: visible.length + (visible.length === 1 ? " unit" : " units") },
                visible.slice().sort(ahuCompareName)
            )
        );
        return;
    }

    AHU_BANDS.forEach(band => {
        const members = visible.filter(u => ahuBandOf(u) === band.key);

        if (members.length === 0) {
            return;
        }

        members.sort(band.key === "warning"
            ? (a, b) => (Math.abs(ahuDeviation(b) ?? 0) - Math.abs(ahuDeviation(a) ?? 0)) || ahuCompareName(a, b)
            : ahuCompareName);

        ahuSectionsHost.appendChild(
            ahuBuildSection(
                Object.assign({}, band, {
                    note: band.key === "normal"
                        ? members.length + (members.length === 1 ? " unit" : " units")
                        : band.note
                }),
                members
            )
        );
    });

    reanchorOrHideNotePopover();
}

function ahuBuildSection(band, units) {
    const section = document.createElement("section");
    section.className = "ahu-section is-" + band.key;

    const head = document.createElement("div");
    head.className = "ahu-section-head";

    const title = document.createElement("h2");
    title.className = "ahu-section-title";
    title.textContent = band.title;
    head.appendChild(title);

    if (band.note) {
        const note = document.createElement("span");
        note.className = "ahu-section-note";
        note.textContent = band.note;
        head.appendChild(note);
    }

    section.appendChild(head);

    const cards = document.createElement("div");
    cards.className = "ahu-cards";

    units.forEach(unit => cards.appendChild(ahuCreateCard(unit)));

    section.appendChild(cards);

    return section;
}

function ahuBuildTile(label, value, modifier) {
    const tile = document.createElement("div");
    tile.className = "ahu-tile " + modifier;

    const number = document.createElement("span");
    number.className = "ahu-tile-value";
    number.textContent = value;

    const text = document.createElement("span");
    text.className = "ahu-tile-label";
    text.textContent = label;

    tile.appendChild(number);
    tile.appendChild(text);

    return tile;
}

function renderAhuDashboard(units) {
    ahuUnits = Array.isArray(units) ? units : [];
    ahuSectionsHost = null;

    sectionTitle.textContent = "AHU";
    unitCount.textContent = ahuUnits.length + " units";

    /* Health counts, plus the independent operating counts. */
    const counts = { critical: 0, warning: 0, normal: 0, unknown: 0 };
    const ops = { on: 0, off: 0, unknown: 0 };

    ahuUnits.forEach(unit => {
        counts[ahuBandOf(unit)] += 1;
        ops[ahuRunState(unit)] += 1;
    });

    const page = document.createElement("div");
    page.className = "ahu-dashboard";

    /*
     * Freshness & quality banner for Daikin AHU 96-97:
     * Phase 2 Tahap A: Bila ada titik status unit dengan kualitas buruk, tampilkan pesan yang menyebut unitnya.
     */
    const serverTime = allData.ahuServerTime || (allData.ALARM && allData.ALARM.server_time) || null;
    const serverEpoch = allData.ahuServerEpoch || (allData.ALARM && allData.ALARM.server_epoch) || null;
    const sourceTzOffset = allData.ahuSourceTzOffset || (allData.ALARM && allData.ALARM.source_tz_offset) || null;
    const daikinAhus = ahuUnits.filter(u => u && (u.name === "AHU 96" || u.name === "AHU 97"));
    const badQualityAhu = daikinAhus.filter(u => isUnitQualityBad(u));
    const hasDaikinAhu = daikinAhus.length > 0;

    if (badQualityAhu.length > 0) {
        const names = badQualityAhu.map(u => u.name).join(", ");
        const bannerMsg = "Kualitas data telemetri buruk pada " + names + " (down/fault/stale).";
        page.appendChild(createStaleBanner(bannerMsg));
    } else if (hasDaikinAhu && allData.sourceFreshness && allData.sourceFreshness.DAIKIN === false) {
        const relTime = formatRelativeTime(allData.sourceFreshness.latestDaikinUpdate, serverTime, serverEpoch, sourceTzOffset);
        const bannerMsg = "Data telemetri Daikin (AHU 96-97) tidak diperbarui sejak " + relTime + " lalu (komunikasi terputus).";
        page.appendChild(createStaleBanner(bannerMsg));
    }

    /* ---- Summary tiles: HEALTH ---- */
    const summary = document.createElement("div");
    summary.className = "ahu-summary";
    summary.appendChild(ahuBuildTile("CRITICAL", counts.critical, "is-critical"));
    summary.appendChild(ahuBuildTile("WARNING", counts.warning, "is-warning"));
    summary.appendChild(ahuBuildTile("NORMAL", counts.normal, "is-normal"));
    summary.appendChild(ahuBuildTile("UNKNOWN", counts.unknown, "is-unknown"));
    page.appendChild(summary);

    /*
     * Operating status is its own row, not a fifth health tile. A unit can be
     * stopped and healthy at the same time, so summing these into the health
     * tiles would make the two rows disagree with the sections below.
     */
    const opRow = document.createElement("div");
    opRow.className = "ahu-ops";

    [
        { key: "on",      label: "RUNNING", count: ops.on },
        { key: "off",     label: "STOPPED", count: ops.off },
        { key: "unknown", label: "OP UNKNOWN", count: ops.unknown }
    ].forEach(item => {
        const el = document.createElement("span");
        el.className = "ahu-op is-" + item.key;

        const dot = document.createElement("span");
        dot.className = "ahu-op-dot";
        el.appendChild(dot);

        const text = document.createElement("span");
        text.textContent = item.label + " " + item.count;
        el.appendChild(text);

        opRow.appendChild(el);
    });

    page.appendChild(opRow);

    /* ---- Sort chips + search ---- */
    const controls = document.createElement("div");
    controls.className = "ahu-controls";

    const chips = [
        { mode: AHU_VIEW_ISSUES, label: "Issues First" },
        { mode: AHU_VIEW_ALL, label: "All " + ahuUnits.length }
    ];

    chips.forEach(chip => {
        const button = document.createElement("button");
        button.type = "button";
        button.className = "ahu-chip" + (ahuView.mode === chip.mode ? " is-on" : "");
        button.textContent = chip.label;
        button.addEventListener("click", () => {
            if (ahuView.mode === chip.mode) {
                return;
            }

            ahuView.mode = chip.mode;
            controls.querySelectorAll(".ahu-chip").forEach(other => {
                other.classList.toggle("is-on", other === button);
            });
            ahuRenderSections();
        });
        controls.appendChild(button);
    });

    const search = document.createElement("input");
    search.type = "search";
    search.className = "ahu-search";
    search.placeholder = "Search…";
    search.value = ahuView.searchRaw;
    search.setAttribute("aria-label", "Search AHU units");
    search.addEventListener("input", () => {
        ahuView.searchRaw = search.value;
        ahuView.search = search.value.trim().toLowerCase();
        ahuRenderSections();
    });
    controls.appendChild(search);

    page.appendChild(controls);

    /* ---- Band sections ---- */
    const host = document.createElement("div");
    ahuSectionsHost = host;
    page.appendChild(host);

    grid.appendChild(page);

    ahuRenderSections();

    /*
     * The 10s poll rebuilds this whole subtree, which would otherwise drop the
     * caret out of the search box mid-typing. The value survives in ahuView;
     * only the focus has to be handed back.
     */
    if (ahuView.searchFocused) {
        search.focus();
        search.setSelectionRange(search.value.length, search.value.length);
    }
}

/* =========================================================
   HVAC SC SEVERITY DASHBOARD
   ========================================================= */

const HVAC_SC_VIEW_ISSUES = "issues";
const HVAC_SC_VIEW_ALL = "all";

/*
 * View state lives outside the DOM, like ahuView, so the 10s poll's re-render
 * cannot silently reset the reader's sort, search, or open cards.
 */
const hvacScView = {
    mode: HVAC_SC_VIEW_ISSUES,
    /* Exactly what the reader typed, so the box redraws unchanged. */
    searchRaw: "",
    /* Normalised once here; matching never re-derives it. */
    search: "",
    /*
     * Whether the search box held focus at the last render. Captured by
     * reading document.activeElement at the TOP of renderEquipment(), before
     * the grid is cleared — clearing detaches the input without firing blur.
     */
    searchFocused: false,
    /* Which issue cards the reader opened, keyed by unit label, so the poll's
     * full re-render does not collapse them mid-read. */
    expanded: {}
};

/*
 * One state object per category page (CT / CCP / CHWP), built to the same
 * shape as hvacScView but never the same object. Sharing hvacScView would let
 * a search term typed into Cooling Tower pre-filter Condenser Pump, and would
 * make the poll restore the caret into whichever page rendered last rather
 * than the one the reader is on.
 */
function hvacScNewView() {
    return {
        mode: HVAC_SC_VIEW_ISSUES,
        /* Exactly what the reader typed, so the box redraws unchanged. */
        searchRaw: "",
        /* Normalised once here; matching never re-derives it. */
        search: "",
        /* Captured in renderEquipment() before the grid is cleared. */
        searchFocused: false,
        /* Which issue cards the reader opened, keyed by unit label. */
        expanded: {}
    };
}

const ctView   = hvacScNewView();
const ccpView  = hvacScNewView();
const chwpView = hvacScNewView();

/*
 * The pages that share the severity renderer.
 *
 * `host` is the element that page's sections are redrawn into. It lives here,
 * per page, instead of in the module-level hvacScSectionsHost it replaces: one
 * variable would mean the last-rendered page's host, so an expander click on a
 * stale card would repaint a different page's subtree.
 */
const HVAC_SC_PAGES = {
    HVAC_SC: { view: hvacScView, host: null, title: "HVAC SC",             kind: null   },
    CT:      { view: ctView,     host: null, title: "COOLING TOWER",       kind: "CT"   },
    CCP:     { view: ccpView,    host: null, title: "CONDENSER PUMP",      kind: "CCP"  },
    CHWP:    { view: chwpView,   host: null, title: "CHILLED WATER PUMP",  kind: "CHWP" }
};

/*
 * Which severity page an active search input belongs to, or null if the
 * element is not one. The page is read from the dashboard wrapper the input
 * sits in (renderHvacScPage() stamps data-page-key on it), because all four
 * pages use the same .hsc-search class and the class alone cannot tell them
 * apart.
 */
function hvacScSearchPageKey(el) {
    if (!el || !el.classList || !el.classList.contains("hsc-search")) {
        return null;
    }

    const dashboard = el.closest(".hvac-sc-dashboard");

    return (dashboard && dashboard.dataset.pageKey) || null;
}

const HVAC_SC_BANDS = [
    { key: "critical", title: "CRITICAL", note: "alarm from the system" },
    { key: "warning",  title: "WARNING",  note: "value outside its configured limit" },
    { key: "normal",   title: "NORMAL",   note: "values within limits" },
    { key: "unknown",  title: "UNKNOWN",  note: "no health reading" }
];

/*
 * Read a numeric field WITHOUT letting a missing value become a number.
 *
 * Number(null) is 0 and Number("") is 0, so a plain Number() turns "nobody
 * measured this" into a measured zero — which on this page would report an
 * unread chiller as 0.0 °C and as stopped. api_hvac_sc.php leaves every field
 * null when its point is absent, so this is a reachable state, not a
 * hypothetical. Kept separate from the AHU dashboard's reader so neither
 * page's behaviour can drift when the other changes.
 */
function hvacScNum(value) {
    if (value === null || value === undefined || value === "") {
        return null;
    }

    const n = Number(value);

    return Number.isFinite(n) ? n : null;
}

/*
 * Pumps are the compact units WITHOUT the CT-only return_temp key. Cooling
 * tower cells keep their own rule: a genuine 0 there is not "no VSD data".
 */
function hvacScIsPump(unit) {
    return !!unit && !Object.prototype.hasOwnProperty.call(unit, "return_temp");
}

/*
 * A RUN pump whose frequency, current and drive temperature are all exactly 0
 * is reporting no usable VSD data. The tab renders "—" with a tooltip; it never
 * turns the absence into a measured 0.0.
 */
function hvacScPumpRunWithoutVsd(unit) {
    return hvacScNum(unit.run) === 1 &&
        hvacScNum(unit.frequency) === 0 &&
        hvacScNum(unit.current) === 0 &&
        hvacScNum(unit.drive_temperature) === 0;
}

/*
 * Display-only frequency sanity check.
 *
 * Deliberately NOT part of hvacScViolations(): adding it there would move the
 * unit into the WARNING band and change the KPI buckets. The tab shows this as
 * a marker on the Freq chip while the unit's health band stays as it was.
 */
function hvacScFreqOutOfSanity(unit) {
    const n = hvacScNum(unit.frequency);

    return n !== null && n > FREQ_SANITY_MAX_HZ;
}

/*
 * The metrics shown per unit, with exactly the bounds the existing cards
 * already use — no new comparison rule is introduced here. Chiller EL/CE
 * carry the API's evap_leaving_temp_max / cond_entering_temp_max; CCP/CHWP/CT
 * current carries current_min/current_max; CT Ret Tmp carries
 * return_temp_max. SP, RLA, EE, CL, Freq and Drv Tmp have no bound in the
 * data, so they can never raise a WARNING.
 */
function hvacScMetrics(kind, unit) {
    if (kind === "chiller") {
        return [
            { label: "SP",  value: unit.setpoint,           suffix: " °C" },
            { label: "RLA", value: unit.rla,                suffix: " %" },
            { label: "EL",  value: unit.evap_leaving_temp,  suffix: " °C", max: unit.evap_leaving_temp_max },
            { label: "EE",  value: unit.evap_entering_temp, suffix: " °C" },
            { label: "CE",  value: unit.cond_entering_temp, suffix: " °C", max: unit.cond_entering_temp_max },
            { label: "CL",  value: unit.cond_leaving_temp,  suffix: " °C" }
        ];
    }

    /*
     * Pump-specific display flags. `sanityBad` marks the Freq chip only;
     * `missing` replaces 0.0 with "—" for a RUN pump whose VSD points are all
     * zero. Neither flag feeds the health band or the KPI counts.
     */
    const pumpUnit = kind === "compact" && hvacScIsPump(unit);
    const pumpWithoutVsd = pumpUnit && hvacScPumpRunWithoutVsd(unit);
    const freqSanityBad = pumpUnit && hvacScFreqOutOfSanity(unit);

    const metrics = [
        { label: "Freq",    value: unit.frequency,         suffix: " Hz", sanityBad: freqSanityBad },
        { label: "Curr",    value: unit.current,           suffix: " A", min: unit.current_min, max: unit.current_max },
        { label: "Drv Tmp", value: unit.drive_temperature, suffix: " °C" }
    ];

    if (pumpWithoutVsd) {
        metrics.forEach(metric => {
            if (metric.label === "Freq" || metric.label === "Curr" || metric.label === "Drv Tmp") {
                metric.missing = true;
                metric.missingTitle = "RUN but no VSD data";
            }
        });
    }

    /*
     * return_temp is a CT-only reading: the API fills it from the cell's own
     * "Return Temp" point and leaves the key absent on CCP / CHWP. Testing for
     * the key rather than for the type keeps this honest if a CCP ever gains
     * the point — and stops a permanently "-- °C" chip appearing on every
     * pump that can never have one.
     *
     * The bound travels with the value, exactly like EL/CE and Curr above:
     * return_temp_max is 32.0, so the existing isOutOfRange() rule marks the
     * chip, the card band, the badge and the reason line on its own. No
     * CT-specific comparison is made here, and a missing reading stays "--"
     * rather than being compared against the limit.
     */
    if (Object.prototype.hasOwnProperty.call(unit, "return_temp")) {
        metrics.push({
            label: "Ret Tmp",
            value: unit.return_temp,
            suffix: " °C",
            max: unit.return_temp_max
        });
    }

    return metrics;
}

function hvacScFormat(value, suffix) {
    const n = hvacScNum(value);

    return n === null ? "--" + suffix : n.toFixed(1) + suffix;
}

/* Is this one metric outside its own configured bound? */
function hvacScIsViolation(metric) {
    /*
     * A "RUN but no VSD data" metric is deliberately absent, not out of range.
     * Keeping it out of this check is what leaves the unit's band and the KPI
     * buckets untouched by the Stage-2 display marker.
     */
    if (metric && metric.missing === true) {
        return false;
    }

    return isOutOfRange(metric.value, metric.min, metric.max);
}

/*
 * Display-only state for one metric chip.
 *
 * - "n"      : no reading / RUN but no VSD data (dashed chip, never 0.0)
 * - "is-bad" : outside its configured bound OR above the frequency sanity max
 * - ""       : ordinary reading
 *
 * The `sanityBad` flag is checked here only; hvacScViolations() still uses
 * hvacScIsViolation() and therefore does not move the unit to WARNING.
 */
function hvacScMetricState(metric) {
    if (!metric || metric.missing === true || hvacScNum(metric.value) === null) {
        return "n";
    }

    if (metric.sanityBad === true || isOutOfRange(metric.value, metric.min, metric.max)) {
        return "is-bad";
    }

    return "";
}

/* Metrics currently outside their own configured bound. Empty when none are. */
function hvacScViolations(kind, unit) {
    return hvacScMetrics(kind, unit).filter(hvacScIsViolation);
}

/*
 * HEALTH band for HVAC SC: what the unit's own readings say.
 *
 * `run` is deliberately NOT part of this decision. A stopped unit is not
 * necessarily unhealthy, and a unit whose status point never reported is not
 * stopped. Operating state is the separate hvacScRunState axis, drawn as the
 * dot on every card and counted in its own summary tile.
 *
 * Precedence is alarm > out-of-range value > no health reading.
 */
function hvacScBandOf(kind, unit) {
    if (hvacScNum(unit.alarm) === 1) {
        return "critical";
    }

    if (hvacScViolations(kind, unit).length > 0) {
        return "warning";
    }

    /*
     * No alarm point AND no readings at all: nothing was measured, so there is
     * no basis for calling the unit healthy. This is the same UNKNOWN band the
     * AHU page uses.
     */
    if (hvacScNum(unit.alarm) === null &&
        !hvacScMetrics(kind, unit).some(m => hvacScNum(m.value) !== null)) {
        return "unknown";
    }

    return "normal";
}

/*
 * OPERATING state: what the unit's status point says. run=1 on, run=0 off,
 * anything else UNKNOWN. Never inferred from current, frequency, temperature
 * or the health bounds — a CHWP reporting 0.0 Hz is only known to be stopped
 * if its own status point says so.
 */
function hvacScRunState(unit) {
    const run = hvacScNum(unit.run);

    if (run === 1) {
        return "on";
    }

    if (run === 0) {
        return "off";
    }

    return "unknown";
}

/*
 * "We cannot see this unit" and "this unit is switched off" are different
 * facts, so they get different words rather than both reading as OFF.
 */
function hvacScRunTag(unit) {
    const state = hvacScRunState(unit);

    if (state === "off") {
        return "OFF";
    }

    return state === "on" ? "" : "UNKNOWN";
}

function hvacScBadge(kind, unit, band) {
    if (band === "critical") {
        return "ALARM";
    }

    if (band === "warning") {
        const v = hvacScViolations(kind, unit)[0];

        if (!v) {
            return "OUT OF RANGE";
        }

        const n = hvacScNum(v.value);
        const max = hvacScNum(v.max);
        const min = hvacScNum(v.min);

        if (max !== null && n !== null && n > max) {
            return "▲ OUT OF RANGE";
        }

        if (min !== null && n !== null && n < min) {
            return "▼ OUT OF RANGE";
        }

        return "OUT OF RANGE";
    }

    if (band === "unknown") {
        return "NO DATA";
    }

    return "";
}

/*
 * One line saying why this unit is in this band, in the reader's terms. Only
 * claims what the data supports: for an alarm it says the cause is not in this
 * data source rather than guessing one, and for a violation it names the
 * metric and the limit it crossed.
 */
function hvacScReason(kind, unit, band) {
    if (band === "critical") {
        return "Alarm reported by the system. The cause is not included in this data source.";
    }

    if (band === "warning") {
        return hvacScViolations(kind, unit).map(m => {
            const n = hvacScNum(m.value);
            const max = hvacScNum(m.max);
            const min = hvacScNum(m.min);

            if (max !== null && n !== null && n > max) {
                return m.label + " " + hvacScFormat(m.value, m.suffix)
                    + " is above its limit of " + max + m.suffix + ".";
            }

            if (min !== null && n !== null && n < min) {
                return m.label + " " + hvacScFormat(m.value, m.suffix)
                    + " is below its limit of " + min + m.suffix + ".";
            }

            return m.label + " is outside its configured limit.";
        }).join(" ");
    }

    if (band === "unknown") {
        return "Neither an alarm point nor any reading was reported by this data source.";
    }

    return "";
}

/* Compact one-line summary for a healthy row, e.g. "SP 9.0 °C · RLA 55.9 %". */
function hvacScSummary(kind, unit) {
    const picks = kind === "chiller"
        ? [["SP", unit.setpoint, " °C"], ["RLA", unit.rla, " %"]]
        : [["Freq", unit.frequency, " Hz"], ["Curr", unit.current, " A"]];

    return picks
        .filter(p => hvacScNum(p[1]) !== null)
        .map(p => p[0] + " " + hvacScFormat(p[1], p[2]))
        .join(" · ");
}

function hvacScAllUnits() {
    const chiller = Array.isArray(allData.CHILLER) ? allData.CHILLER : [];
    const ccp = Array.isArray(allData.CCP) ? allData.CCP : [];
    const chwp = Array.isArray(allData.CHWP) ? allData.CHWP : [];
    const ct = Array.isArray(allData.CT) ? allData.CT : [];

    const out = [];

    chiller.forEach(u => out.push({ kind: "chiller", prefix: "Chiller", label: "Chiller " + u.name, unit: u }));
    ccp.forEach(u => out.push({ kind: "compact", prefix: "CCP", label: "CCP " + u.name, unit: u }));
    chwp.forEach(u => out.push({ kind: "compact", prefix: "CHWP", label: "CHWP " + u.name, unit: u }));
    ct.forEach(u => out.push({ kind: "compact", prefix: "CT", label: "CT " + u.name, unit: u }));

    return out;
}

const HVAC_SC_PREFIX_ORDER = { "Chiller": 0, "CCP": 1, "CHWP": 2, "CT": 3 };

function hvacScCompare(a, b) {
    const pa = HVAC_SC_PREFIX_ORDER[a.prefix] ?? 9;
    const pb = HVAC_SC_PREFIX_ORDER[b.prefix] ?? 9;

    if (pa !== pb) {
        return pa - pb;
    }

    const na = hvacScNum(String(a.unit.name).match(/\d+/)?.[0]);
    const nb = hvacScNum(String(b.unit.name).match(/\d+/)?.[0]);

    if (na !== nb) {
        return (na ?? 0) - (nb ?? 0);
    }

    return String(a.unit.name).localeCompare(String(b.unit.name));
}

/*
 * Search matching for one page's state object. The view is passed in rather
 * than read from a module-level global, so the CT / CCP / CHWP pages cannot
 * share a filter term with HVAC SC or with each other.
 */
function hvacScMatchesSearch(label, view = hvacScView) {
    if (!view.search) {
        return true;
    }

    return String(label).toLowerCase().includes(view.search);
}

/*
 * The chips and the search box, built once per render and left in place when
 * only the sections are redrawn — that is what keeps the caret in the box
 * across keystrokes and across the 10s poll.
 */
function hvacScValueChip(metric, state) {
    const chip = document.createElement("span");
    chip.className = "hsc-v" + (state ? " " + state : "");

    const small = document.createElement("small");
    small.textContent = metric.label;
    chip.appendChild(small);

    const val = document.createElement("b");
    /*
     * A RUN pump with no VSD data is shown as an em dash with a tooltip, not
     * as a measured 0.0. Ordinary missing values keep the existing "--".
     */
    if (metric.missing === true) {
        val.textContent = "—";
        chip.title = metric.missingTitle || "No data";
    } else {
        val.textContent = hvacScFormat(metric.value, metric.suffix);
    }
    chip.appendChild(val);

    if (state === "is-bad") {
        const n = hvacScNum(metric.value);
        const mx = hvacScNum(metric.max);
        const mn = hvacScNum(metric.min);

        /*
         * The frequency sanity marker is display-only: the value stays as-is
         * (450.0), gets the existing bad chip colour, and says OUT OF RANGE.
         * It does not pass through hvacScViolations(), so no KPI changes.
         */
        if (metric.sanityBad === true) {
            const em = document.createElement("em");
            em.textContent = "OUT OF RANGE";
            chip.appendChild(em);
            chip.title = "Frequency above " + FREQ_SANITY_MAX_HZ + " Hz";
        } else {
            const lim = (mx !== null && n > mx) ? "max " + mx
                      : (mn !== null && n < mn) ? "min " + mn : "";

            if (lim) {
                const em = document.createElement("em");
                em.textContent = lim;
                chip.appendChild(em);
            }
        }
    }

    return chip;
}

/*
 * An issue card: operating dot, name, health badge, one line of reason, the
 * values that matter, and an expander for the rest. Open state is remembered
 * per unit in hvacScView.
 *
 * The badge states the HEALTH finding and the dot states the OPERATING state,
 * so "OUT OF RANGE while stopped" is readable as exactly that instead of one
 * of the two facts overwriting the other.
 */
function hvacScIssueCard(entry, pageKey = "HVAC_SC") {
    const { kind, label, unit } = entry;
    const view = HVAC_SC_PAGES[pageKey].view;
    const band = hvacScBandOf(kind, unit);
    const metrics = hvacScMetrics(kind, unit);

    const card = document.createElement("div");
    card.className = "hsc-card is-" + band;
    card.dataset.band = band;
    card.dataset.run = hvacScRunState(unit);

    const row = document.createElement("div");
    row.className = "hsc-card-row";

    row.appendChild(hvacScRunDot(unit));

    const name = document.createElement("span");
    name.className = "hsc-card-name";
    name.textContent = label;
    row.appendChild(name);

    const badgeText = hvacScBadge(kind, unit, band);

    if (badgeText) {
        const badge = document.createElement("span");
        badge.className = "hsc-badge";
        badge.textContent = badgeText;
        row.appendChild(badge);
    }

    card.appendChild(row);

    const reason = hvacScReason(kind, unit, band);

    if (reason) {
        const why = document.createElement("p");
        why.className = "hsc-why";
        why.textContent = reason;
        card.appendChild(why);
    }

    const isOpen = view.expanded[label] === true;

    /*
     * Collapsed: every metric that actually has a reading.
     *
     * It used to show only the violated metrics, which meant a chiller whose CE
     * had crossed its limit rendered as a single CE chip — the other five
     * parameters it was reporting (SP, RLA, EL, EE, CL) were invisible until
     * the reader knew to press "Show all values". The violation is still the
     * thing that stands out, because hvacScValueChip paints it with is-bad and
     * the card itself carries the warning band, but it no longer hides the rest
     * of the unit's state.
     *
     * Missing readings are still never dressed up as values: they stay in the
     * expanded view as "--", where their absence is visible but not implied.
     */
    const shown = metrics.filter(m => hvacScNum(m.value) !== null);

    const chips = document.createElement("div");
    chips.className = "hsc-chips";
    chips.dataset.n = shown.length;

    if (shown.length === 0) {
        const none = document.createElement("span");
        none.className = "hsc-v n";
        none.textContent = "no readings";
        chips.appendChild(none);
    } else {
        shown.forEach(m => chips.appendChild(
            hvacScValueChip(m, hvacScMetricState(m))
        ));
    }

    if (!isOpen) {
        card.appendChild(chips);
    }

    /*
     * Expanded: every metric, including the ones with no reading, so the
     * absence is visible rather than hidden by the collapse. The collapsed
     * chip row is intentionally NOT appended when open - showing both would
     * render every parameter twice.
     */
    if (isOpen) {
        const all = document.createElement("div");
        all.className = "hsc-chips is-all";
        all.dataset.n = metrics.length;

        metrics.forEach(m => all.appendChild(
            hvacScValueChip(m, hvacScMetricState(m))
        ));

        card.appendChild(all);
    }

    const more = document.createElement("button");
    more.type = "button";
    more.className = "hsc-more";
    more.textContent = isOpen ? "Hide values ▴" : "Show all values ▾";
    more.setAttribute("aria-expanded", isOpen ? "true" : "false");
    more.addEventListener("click", () => {
        if (isOpen) {
            delete view.expanded[label];
        } else {
            view.expanded[label] = true;
        }

        hvacScRenderSections(pageKey);
    });

    card.appendChild(more);

    return card;
}

function hvacScSummaryParts(kind, unit) {
    const picks = kind === "chiller"
        ? [["SP", unit.setpoint, " \u00b0C"], ["RLA", unit.rla, " %"]]
        : [["Freq", unit.frequency, " Hz"], ["Curr", unit.current, " A"]];

    return picks.map(p => [p[0], hvacScFormat(p[1], p[2])]);
}

function hvacScNormalRow(entry) {
    const { kind, label, unit } = entry;
    const run = hvacScRunState(unit);

    const row = document.createElement("div");
    row.className = "hsc-o";
    row.dataset.run = run;

    const head = document.createElement("div");
    head.className = "hsc-o-head";
    head.appendChild(hvacScRunDot(unit));

    const name = document.createElement("b");
    name.textContent = label;

    const st = document.createElement("small");
    st.textContent = run === "on" ? "Running" : (run === "off" ? "Stopped" : "Unknown");
    name.appendChild(st);
    head.appendChild(name);
    row.appendChild(head);

    /* Every unit shows every parameter, same as the All Units tab. */
    const metrics = hvacScMetrics(kind, unit);

    const chips = document.createElement("div");
    chips.className = "hsc-chips";
    chips.dataset.n = metrics.length;

    metrics.forEach(m => chips.appendChild(
        hvacScValueChip(m, hvacScMetricState(m))
    ));

    row.appendChild(chips);

    return row;
}

function hvacScBuildSection(band, entries, pageKey = "HVAC_SC") {
    const section = document.createElement("section");
    section.className = "hsc-section is-" + band.key;

    const head = document.createElement("div");
    head.className = "hsc-section-head";

    const title = document.createElement("h2");
    title.className = "hsc-section-title";
    title.textContent = band.title;
    head.appendChild(title);

    const note = document.createElement("span");
    note.className = "hsc-section-note";
    note.textContent = entries.length + (entries.length === 1 ? " unit" : " units");
    head.appendChild(note);

    section.appendChild(head);

    if (band.key === "normal") {
        /* Healthy units are one compact container of rows, not full cards. */
        const box = document.createElement("div");
        box.className = "hsc-ok";
        entries.forEach(e => box.appendChild(hvacScNormalRow(e)));
        section.appendChild(box);
        return section;
    }

    /*
     * The cards get their own grid container so the stylesheet can flow them
     * into columns on a wide display. On a phone that grid is a single column,
     * so this is the same stack of full-width cards it has always been.
     */
    const cards = document.createElement("div");
    cards.className = "hsc-cards";
    entries.forEach(e => cards.appendChild(hvacScIssueCard(e, pageKey)));
    section.appendChild(cards);

    return section;
}

/*
 * Rebuilds only the band sections, leaving the controls (and therefore the
 * search input's focus and caret) untouched.
 *
 * The page is named explicitly by every caller. Defaulting to HVAC_SC keeps
 * the old calls working, but the CT / CCP / CHWP expanders pass their own key
 * so a click repaints the page it was made on and writes to that page's
 * `expanded` map, not HVAC SC's.
 */
function hvacScRenderSections(pageKey = "HVAC_SC") {
    const page = HVAC_SC_PAGES[pageKey];
    const view = page.view;
    const host = page.host;

    if (!host) {
        return;
    }

    /*
     * Mark which view is on screen so the stylesheet can hand the All Units
     * matrix its original grid padding back. Without this the issues view's
     * padding rule (same specificity, later in the file) would silently
     * shrink the matrix's bottom and mobile gutters.
     */
    const dashboard = host.closest(".hvac-sc-dashboard");

    if (dashboard) {
        dashboard.classList.toggle("is-all", view.mode === HVAC_SC_VIEW_ALL);
        dashboard.classList.toggle("is-category", page.kind !== null);
    }

    host.innerHTML = "";

    /*
     * The unit set for this page, narrowed by the search box. Computed before
     * either branch so the All view and the Issues view can never disagree
     * about which units exist — the All view is not exempt from the filter,
     * because a search that returns nothing must say so on both views.
     */
    const visible = hvacScAllUnits()
        .filter(e => page.kind === null || e.prefix === page.kind)
        .filter(e => hvacScMatchesSearch(e.label, view));

    if (visible.length === 0) {
        const empty = document.createElement("div");
        empty.className = "hsc-empty";
        empty.textContent = view.search
            ? "No units match your search."
            : (page.kind === null
                ? "No HVAC SC units to display."
                : "No " + page.kind + " units to display.");
        host.appendChild(empty);
        return;
    }

    /*
     * All Units is the full plant matrix on HVAC SC. On a category page the
     * same chip means "all N of THIS equipment", so it must not fall through
     * to the 49-unit plant matrix — that would show every category under a
     * button that says "All 22".
     */
    if (view.mode === HVAC_SC_VIEW_ALL) {
        host.appendChild(page.kind === null
            ? hvacScMatrixElement()
            : hvacScCategoryMatrixElement(visible, pageKey));
        return;
    }

    /*
     * HVAC SC keeps its flat critical -> warning -> normal -> unknown list:
     * that page is the all-equipment overview, and grouping it by building
     * would change the behaviour the user asked to leave untouched.
     */
    if (page.kind === null) {
        HVAC_SC_BANDS.forEach(band => {
            const members = visible.filter(e => hvacScBandOf(e.kind, e.unit) === band.key);

            if (members.length === 0) {
                return;
            }

            members.sort(hvacScCompare);

            host.appendChild(hvacScBuildSection(band, members, pageKey));
        });
        return;
    }

    /*
     * CT / CCP / CHWP: the building group is the OUTER level and the health
     * band is the INNER one, so an operator scanning the plant sees G1-G2 and
     * G3 first and then, within each, CRITICAL -> WARNING -> NORMAL -> UNKNOWN.
     */
    host.appendChild(hvacScCategoryGroups(visible, pageKey));
}

/*
 * The two buildings, in the order they are shown. 10203 is the G1-G2 panel and
 * 10202 the G3 one — the same device_ids the All Units matrix has always
 * grouped on, so the split is taken from the data, not hard-coded per unit.
 *
 * Built on demand rather than stored in a top-level const: the
 * HVAC_SC_DEVICE_* constants are declared further down the file, and reading
 * them at script-evaluation time would hit their temporal dead zone.
 */
function hvacScCategoryGroupDefs() {
    return [
        { deviceId: HVAC_SC_DEVICE_G1G2, title: "G1-G2 Building" },
        { deviceId: HVAC_SC_DEVICE_G3,   title: "G3 Building" }
    ];
}

/*
 * Which building a unit belongs to, or null when the point carries no usable
 * device_id. Mirrors the null handling in hvacScMatrixElement(): a missing
 * device_id is its own case, never coerced to 0 or to the first group.
 */
function hvacScDeviceOf(unit) {
    const dev = (unit && unit.device_id !== null && unit.device_id !== undefined)
        ? Number(unit.device_id)
        : NaN;

    return Number.isFinite(dev) ? dev : null;
}

/*
 * One building group: a titled card carrying its own unit count, with the four
 * health bands nested inside it in severity order.
 *
 * A unit whose device_id matches neither building is NOT dropped — it is
 * collected into "Unassigned" and logged the way the matrix already does, so
 * a bad point name in the database shows up as a visible group instead of
 * quietly disappearing from the page total.
 */
function hvacScCategoryGroups(entries, pageKey) {
    const view = HVAC_SC_PAGES[pageKey].view;
    const container = document.createElement("div");
    container.className = "hvac-sc-container is-category";

    const defs = hvacScCategoryGroupDefs();

    const buckets = defs.map(g => ({
        deviceId: g.deviceId,
        title: g.title,
        members: entries.filter(e => hvacScDeviceOf(e.unit) === g.deviceId)
    }));

    const knownIds = defs.map(g => g.deviceId);
    const unassigned = entries.filter(e => !knownIds.includes(hvacScDeviceOf(e.unit)));

    if (unassigned.length > 0) {
        console.warn("HVAC SC: " + pageKey + " units with an unexpected or missing Device ID:", unassigned);
        buckets.push({ deviceId: null, title: "Unassigned", members: unassigned });
    }

    buckets.forEach(bucket => {
        if (bucket.members.length === 0) {
            return;
        }

        container.appendChild(hvacScCategoryGroupElement(bucket, pageKey));
    });

    /*
     * Nothing matched the search anywhere. Without this the page would show
     * two empty group shells instead of saying so once.
     */
    if (container.children.length === 0) {
        const empty = document.createElement("div");
        empty.className = "hsc-empty";
        empty.textContent = view.search
            ? "No units match your search."
            : "No units in this group.";
        container.appendChild(empty);
    }

    return container;
}

/*
 * The "All N" view on a category page: the same equipment inventory the
 * HVAC SC matrix shows for that one category, in the same G1-G2 / G3 building
 * groups and the same card style, but carrying every reading rather than the
 * three-line collapsed set.
 *
 * It reuses hvacScGroupElement() rather than the matrix's four-category
 * builder, so a unit whose device_id matches neither building still lands in
 * "Unassigned" and is logged, exactly as it does on the full matrix.
 */
function hvacScCategoryMatrixElement(entries, pageKey) {
    const kind = HVAC_SC_PAGES[pageKey].kind;
    const view = HVAC_SC_PAGES[pageKey].view;
    const defs = hvacScCategoryGroupDefs();

    /*
     * One category block, its header carrying the name range the full matrix
     * shows ("CT 1A-13B"), so the two views label the same thing the same way.
     */
    const categoryBlock = units => {
        const range = units.length > 0
            ? " (" + units[0].name + "-" + units[units.length - 1].name + ")"
            : "";
        return [{ kind, header: kind + " " + range, units }];
    };

    const container = document.createElement("div");
    container.className = "hvac-sc-container";

    defs.forEach(def => {
        const matched = entries.filter(e => hvacScDeviceOf(e.unit) === def.deviceId);
        if (matched.length === 0) {
            return;
        }
        container.appendChild(hvacScGroupElement(
            def.title,
            categoryBlock(hvacScSortUnits(matched.map(e => e.unit))),
            String(def.deviceId),
            view
        ));
    });

    const knownIds = defs.map(d => d.deviceId);
    const unassigned = entries.filter(e => !knownIds.includes(hvacScDeviceOf(e.unit)));

    if (unassigned.length > 0) {
        console.warn("HVAC SC: " + pageKey + " units with an unexpected or missing Device ID:", unassigned);
        container.appendChild(hvacScGroupElement(
            "Unassigned",
            categoryBlock(hvacScSortUnits(unassigned.map(e => e.unit))),
            "unexpected",
            view
        ));
    }

    if (container.children.length === 0) {
        const empty = document.createElement("div");
        empty.className = "hsc-empty";
        empty.textContent = view.search ? "No units match your search." : "No units to display.";
        container.appendChild(empty);
    }

    return container;
}

/*
 * The building card itself. It reuses the All Units matrix's group chrome
 * (.hvac-group-card / -header / -title / -count) so the two views of the same
 * plant look like one design, and only the body differs: band sections rather
 * than category blocks.
 */
function hvacScCategoryGroupElement(bucket, pageKey) {
    const group = document.createElement("section");
    group.className = "hvac-group-card";

    if (bucket.deviceId !== null) {
        group.dataset.deviceId = String(bucket.deviceId);
    }

    const header = document.createElement("div");
    header.className = "hvac-group-header";

    const titleEl = document.createElement("span");
    titleEl.className = "hvac-group-title";
    titleEl.textContent = bucket.title;

    const countEl = document.createElement("span");
    countEl.className = "hvac-group-count";
    /*
     * Counted from what is actually rendered, not from bucket.members.length:
     * the header must agree with the page when a search is narrowing the list.
     */
    countEl.textContent = bucket.members.length + (bucket.members.length === 1 ? " unit" : " units");

    header.appendChild(titleEl);
    header.appendChild(countEl);
    group.appendChild(header);

    const body = document.createElement("div");
    body.className = "hvac-group-body";

    HVAC_SC_BANDS.forEach(band => {
        const members = bucket.members.filter(e => hvacScBandOf(e.kind, e.unit) === band.key);

        if (members.length === 0) {
            return;
        }

        members.sort(hvacScCompare);

        body.appendChild(hvacScBuildSection(band, members, pageKey));
    });

    group.appendChild(body);

    return group;
}

function hvacScBuildTile(label, value, modifier) {
    const tile = document.createElement("div");
    tile.className = "hsc-tile " + modifier;

    const number = document.createElement("b");
    number.textContent = value;

    const text = document.createElement("span");
    text.textContent = label;

    tile.appendChild(number);
    tile.appendChild(text);

    return tile;
}

/*
 * Renders one severity page. HVAC SC, CT, CCP and CHWP all come through here,
 * so the summary tiles, the operating strip, the chips, the search box and the
 * focus restore are one implementation rather than four copies that can drift.
 *
 * What differs per page is only what genuinely differs: the title, the set of
 * units (all four categories, or one), the state object, and — for the single
 * category pages — whether the sections are nested inside building groups.
 */
function renderHvacScPage(pageKey = "HVAC_SC") {
    const meta = HVAC_SC_PAGES[pageKey];
    const view = meta.view;

    sectionTitle.textContent = meta.title;

    /* HVAC SC shows every category; the category pages only their own. */
    const units = meta.kind === null
        ? hvacScAllUnits()
        : hvacScAllUnits().filter(e => e.prefix === meta.kind);

    unitCount.textContent = units.length + " units";

    /* Health counts, plus the independent operating counts. */
    const counts = { critical: 0, warning: 0, normal: 0, unknown: 0 };
    const ops = { on: 0, off: 0, unknown: 0 };

    units.forEach(e => {
        counts[hvacScBandOf(e.kind, e.unit)] += 1;
        ops[hvacScRunState(e.unit)] += 1;
    });

    const page = document.createElement("div");
    page.className = "hvac-sc-dashboard";
    if (meta.kind !== null) {
        page.classList.add("is-category");
    }
    /* Lets renderEquipment() tell the four .hsc-search boxes apart. */
    page.dataset.pageKey = pageKey;

    /* ---- Summary: health tiles ---- */
    const summary = document.createElement("div");
    summary.className = "hsc-summary";
    summary.appendChild(hvacScBuildTile("CRITICAL", counts.critical, "is-critical"));
    summary.appendChild(hvacScBuildTile("WARNING", counts.warning, "is-warning"));
    summary.appendChild(hvacScBuildTile("TOTAL UNIT", units.length, "is-total"));
    page.appendChild(summary);

    /*
     * Operating status is a separate strip, not more health tiles: a stopped
     * unit can be perfectly healthy, so the two counts are not partitions of
     * the same total.
     */
    const opRow = document.createElement("div");
    opRow.className = "hsc-ops";

    [
        { key: "on",      label: "RUNNING", count: ops.on },
        { key: "off",     label: "STOPPED", count: ops.off },
        { key: "unknown", label: "OP UNKNOWN", count: ops.unknown }
    ].forEach(item => {
        const el = document.createElement("span");
        el.className = "hsc-op is-" + item.key;

        const dot = document.createElement("span");
        dot.className = "hsc-op-dot";
        el.appendChild(dot);

        const text = document.createElement("span");
        text.textContent = item.label + " " + item.count;
        el.appendChild(text);

        opRow.appendChild(el);
    });

    page.appendChild(opRow);

    /* ---- Sort chips + search ---- */
    const controls = document.createElement("div");
    controls.className = "hsc-controls";

    /*
     * HVAC SC keeps its "Issues First" / "All Units" pair word for word. On a
     * category page the second chip carries the count ("All 22") because the
     * inventory there is a single equipment type, where the number is the
     * thing worth putting on the button.
     */
    const chips = [
        { mode: HVAC_SC_VIEW_ISSUES, label: "Issues First" },
        { mode: HVAC_SC_VIEW_ALL,    label: meta.kind === null ? "All Units" : "All " + units.length }
    ];

    chips.forEach(chip => {
        const button = document.createElement("button");
        button.type = "button";
        button.className = "hsc-chip" + (view.mode === chip.mode ? " is-on" : "");
        button.textContent = chip.label;
        button.addEventListener("click", () => {
            if (view.mode === chip.mode) {
                return;
            }

            view.mode = chip.mode;
            controls.querySelectorAll(".hsc-chip").forEach(other => {
                other.classList.toggle("is-on", other === button);
            });
            hvacScRenderSections(pageKey);
        });
        controls.appendChild(button);
    });

    const search = document.createElement("input");
    search.type = "search";
    search.className = "hsc-search";
    search.placeholder = "Search…";
    search.value = view.searchRaw;
    search.setAttribute("aria-label", meta.kind === null
        ? "Search HVAC SC units"
        : "Search " + meta.kind + " units");
    search.addEventListener("input", () => {
        view.searchRaw = search.value;
        view.search = search.value.trim().toLowerCase();
        hvacScRenderSections(pageKey);
    });
    controls.appendChild(search);

    page.appendChild(controls);

    /*
     * Published per page, not in one module-level variable: the expander
     * buttons call hvacScRenderSections(pageKey), which looks the host up
     * here, so a stale card can only ever repaint the page it belongs to.
     */
    const host = document.createElement("div");
    meta.host = host;
    page.appendChild(host);

    grid.appendChild(page);

    hvacScRenderSections(pageKey);

    /* The poll rebuilds this subtree; hand the caret back if it was ours. */
    if (view.searchFocused) {
        search.focus();
        search.setSelectionRange(search.value.length, search.value.length);
    }
}

/*
 * HVAC SC's entry point. Kept as its own name because that is what
 * renderEquipment() and the rest of the file already call.
 */
function renderHvacSc() {
    renderHvacScPage("HVAC_SC");
}

/*
 * The "All Units" view.
 *
 * Same inventory as before — the G1-G2 / G3 groups, the four categories, the
 * per-category name lists and the exact name lookups are unchanged, so the
 * membership and ordering are identical. What changed is the presentation:
 * each category is now a full-width block whose unit cards flow into as many
 * columns as the display has room for, instead of four hand-tuned matrix
 * columns that wrapped names and values at narrow widths.
 *
 * The category name lists are the original ones: chillers/CCP/CHWP are matched
 * on the bare number, cooling towers on the upper-cased tower name.
 */
const HVAC_SC_DEVICE_G1G2 = 10203;
const HVAC_SC_DEVICE_G3   = 10202;

function hvacScSortUnits(list) {
    return list.slice().sort((a, b) => {
        return String(a.name).localeCompare(String(b.name), undefined, { numeric: true, sensitivity: "base" });
    });
}

/*
 * One titled building group of unit cards. Shared by the full HVAC SC matrix
 * and the category pages' "All N" view.
 *
 * The view defaults to HVAC SC's, which is what the matrix wants; a category
 * page passes its own so the group's per-category filtering and its
 * "No matching units" note both read the same search term as the rest of that
 * page rather than HVAC SC's.
 */
function hvacScGroupElement(title, categories, deviceId, view = hvacScView) {
    const group = document.createElement("section");
    group.className = "hvac-group-card";
    if (deviceId !== undefined && deviceId !== null) {
        group.dataset.deviceId = String(deviceId);
    }

    const body = document.createElement("div");
    body.className = "hvac-group-body";

    let count = 0;

    categories.forEach(cat => {
        if (!cat.units || cat.units.length === 0) {
            return;
        }

        const block = document.createElement("div");
        /*
         * The category kind drives the card grid's minimum track width. A
         * chiller card carries six two-part chips plus a name row that must
         * hold "▲ OUT OF RANGE", so it needs far more width than a pump card
         * with three short chips.
         */
        block.className = "hvac-cat is-" + String(cat.kind).toLowerCase();

        const head = document.createElement("div");
        head.className = "hvac-col-header";
        head.textContent = cat.header;
        block.appendChild(head);

        const items = document.createElement("div");
        items.className = "hvac-cat-items";

        cat.units.forEach(u => {
            const entry = {
                kind: cat.kind === "CHILLER" ? "chiller" : "compact",
                prefix: cat.kind === "CHILLER" ? "Chiller" : cat.kind,
                label: (cat.kind === "CHILLER" ? "Chiller " : cat.kind + " ") + u.name,
                unit: u
            };

            if (hvacScMatchesSearch(entry.label, view)) {
                items.appendChild(hvacScUnitCard(entry));
                count++;
            }
        });

        if (items.children.length > 0) {
            block.appendChild(items);
            body.appendChild(block);
        }
    });

    if (body.children.length === 0) {
        const noMatch = document.createElement("div");
        noMatch.className = "hsc-section-note";
        noMatch.style.padding = "10px 0";
        noMatch.textContent = view.search ? "No matching units in this group." : "No units in this group.";
        body.appendChild(noMatch);
    }

    const header = document.createElement("div");
    header.className = "hvac-group-header";

    const titleEl = document.createElement("span");
    titleEl.className = "hvac-group-title";
    titleEl.textContent = title;

    const countEl = document.createElement("span");
    countEl.className = "hvac-group-count";
    countEl.textContent = count + " units";

    header.appendChild(titleEl);
    header.appendChild(countEl);
    group.appendChild(header);
    group.appendChild(body);

    return group;
}

function hvacScMatrixElement() {
    const chiller = Array.isArray(allData.CHILLER) ? allData.CHILLER : [];
    const ccp     = Array.isArray(allData.CCP) ? allData.CCP : [];
    const chwp    = Array.isArray(allData.CHWP) ? allData.CHWP : [];
    const ct      = Array.isArray(allData.CT) ? allData.CT : [];

    const categories = [
        { kind: "CHILLER", prefix: "CHILLER",       units: chiller },
        { kind: "CCP",     prefix: "CCP",           units: ccp },
        { kind: "CHWP",    prefix: "CHWP",          units: chwp },
        { kind: "CT",      prefix: "COOLING TOWER", units: ct }
    ];

    const filterCategoryByDeviceId = (cat, targetDeviceId) => {
        const matched = cat.units.filter(u => {
            const dev = (u && u.device_id !== null && u.device_id !== undefined) ? Number(u.device_id) : null;
            return dev === targetDeviceId;
        });
        const sorted = hvacScSortUnits(matched);
        const range = sorted.length > 0 ? " (" + sorted[0].name + "-" + sorted[sorted.length - 1].name + ")" : "";
        return {
            kind: cat.kind,
            header: cat.prefix + range,
            units: sorted
        };
    };

    const container = document.createElement("div");
    container.className = "hvac-sc-container";

    container.appendChild(hvacScGroupElement("HVAC G1-G2", categories.map(cat => filterCategoryByDeviceId(cat, HVAC_SC_DEVICE_G1G2)), "10203"));
    container.appendChild(hvacScGroupElement("HVAC G3", categories.map(cat => filterCategoryByDeviceId(cat, HVAC_SC_DEVICE_G3)), "10202"));

    const unexpectedCategories = categories.map(cat => {
        const matched = cat.units.filter(u => {
            const dev = (u && u.device_id !== null && u.device_id !== undefined) ? Number(u.device_id) : null;
            return dev !== HVAC_SC_DEVICE_G1G2 && dev !== HVAC_SC_DEVICE_G3;
        });
        const sorted = hvacScSortUnits(matched);
        const range = sorted.length > 0 ? " (" + sorted[0].name + "-" + sorted[sorted.length - 1].name + ")" : "";
        return {
            kind: cat.kind,
            header: cat.prefix + range,
            units: sorted
        };
    }).filter(cat => cat.units.length > 0);

    if (unexpectedCategories.length > 0) {
        console.warn("HVAC SC: Unexpected or missing Device IDs detected:", unexpectedCategories);
        container.appendChild(hvacScGroupElement("HVAC UNASSIGNED", unexpectedCategories, "unexpected"));
    }

    return container;
}

/* =========================================================
   CHILLER MODBUS DASHBOARD
   ========================================================= */

const chillerView = {
    filter: "ALL", // "ALL" | "RUNNING" | "STOPPED" | "WARNING" | "OFFLINE" | "NO_DATA"
    searchRaw: "",
    search: "",
    searchFocused: false,
    expandedAll: false,
    expandedMap: {}
};

function chillerFormatVal(val, suffix, decimals) {
    if (val === null || val === undefined || isNaN(val)) {
        return "--" + (suffix || "");
    }
    const n = Number(val);
    return (decimals === 0 ? Math.round(n) : n.toFixed(decimals ?? 1)) + (suffix || "");
}

function chillerCalcApproach(valA, valB) {
    if (valA === null || valA === undefined || valA === "" || isNaN(Number(valA))) return null;
    if (valB === null || valB === undefined || valB === "" || isNaN(Number(valB))) return null;
    const a = Number(valA);
    const b = Number(valB);
    return Math.round((a - b) * 10) / 10;
}

function isChillerModbusRunning(u) {
    return u.status === "RUNNING" || u.run_state === "on" || (u.points && Number(u.points.status) === 1);
}

function isChillerModbusWarning(u) {
    return u.is_warning === true || u.status === "WARNING" || (Array.isArray(u.warning_reasons) && u.warning_reasons.length > 0);
}

function isChillerModbusStopped(u) {
    if (isChillerModbusRunning(u)) return false;
    return u.status === "STOPPED" || u.run_state === "off" || (u.points && Number(u.points.status) === 0 && u.status !== "NO DATA" && u.status !== "OFFLINE");
}

function isChillerModbusOffline(u) {
    return u.status === "OFFLINE";
}

function isChillerModbusNoData(u) {
    return u.status === "NO DATA";
}

function isChillerModbusG1G2(u) {
    const dev = Number(u.device_id);
    if (dev === 10203 || dev === 11008) return true;
    if (dev === 10202 || dev === 11007) return false;
    const num = Number(u.id) || (u.name ? Number(String(u.name).replace(/\D/g, "")) : 0);
    return num >= 1 && num <= 5;
}

function isChillerModbusG3(u) {
    return !isChillerModbusG1G2(u);
}

function chillerMatchesFilter(u) {
    if (chillerView.filter === "RUNNING") return isChillerModbusRunning(u);
    if (chillerView.filter === "STOPPED") return isChillerModbusStopped(u);
    if (chillerView.filter === "WARNING") return isChillerModbusWarning(u);
    if (chillerView.filter === "OFFLINE") return isChillerModbusOffline(u);
    if (chillerView.filter === "NO_DATA") return isChillerModbusNoData(u);
    return true;
}

function chillerMatchesSearch(u) {
    if (!chillerView.search) return true;
    const term = chillerView.search;
    const isG1 = isChillerModbusG1G2(u);
    const bldName = isG1 ? "g1-g2 building g1 g2" : "g3 building g3";
    const devId = String(u.device_id || "");
    const gwId = isG1 ? "11008" : "11007";
    const ddcId = isG1 ? "10203" : "10202";

    return (u.name && u.name.toLowerCase().includes(term)) ||
           (u.status && u.status.toLowerCase().includes(term)) ||
           (u.equip_type && u.equip_type.toLowerCase().includes(term)) ||
           bldName.includes(term) ||
           devId.includes(term) ||
           gwId.includes(term) ||
           ddcId.includes(term);
}

function renderChillerDashboard() {
    sectionTitle.textContent = "CHILLER";

    // Build Tab Switch (Modbus | BACnet | Setpoint & Max RLA) into #pageSwitch
    buildPageSwitch([
        { value: "MODBUS", label: "Modbus" },
        { value: "BACNET", label: "BACnet" },
        { value: "SETPOINT", label: "Setpoint & Max RLA" }
    ], chillerTab, (newTab) => {
        if (chillerTab === newTab) return;
        chillerTab = newTab;
        updateChillerHash();
        renderEquipment();
        safeLoadData();
    });

    if (chillerTab === "BACNET") {
        renderChillerBacnet();
    } else if (chillerTab === "SETPOINT") {
        renderChillerSetpoint();
    } else {
        renderChillerModbus();
    }
}

function renderChillerModbus() {
    sectionTitle.textContent = "CHILLER";

    const units = Array.isArray(allData.CHILLER_MODBUS)
        ? allData.CHILLER_MODBUS
        : (Array.isArray(allData.CHILLER) ? allData.CHILLER : []);

    unitCount.textContent = (units.length || 9) + " units (Modbus)";

    // Hitung summary dari unit aktual
    const summary = {
        total: units.length,
        running: 0,
        stopped: 0,
        warning: 0,
        offline: 0,
        no_data: 0
    };

    units.forEach(u => {
        const isRun = isChillerModbusRunning(u);
        const isWarn = isChillerModbusWarning(u);
        const isStop = isChillerModbusStopped(u);
        const isOff = isChillerModbusOffline(u);
        const isNoData = isChillerModbusNoData(u);

        if (isRun) summary.running++;
        if (isWarn) summary.warning++;
        if (isStop) summary.stopped++;
        if (isOff) summary.offline++;
        if (isNoData) summary.no_data++;
    });

    const page = document.createElement("div");
    page.className = "chiller-dashboard";

    // 1. Summary Tiles (6 Tiles)
    const summaryRow = document.createElement("div");
    summaryRow.className = "chiller-summary";

    const tileConfigs = [
        { key: "ALL",      label: "TOTAL CHILLER", count: summary.total,   cls: "is-total" },
        { key: "RUNNING",  label: "RUNNING",       count: summary.running, cls: "is-running" },
        { key: "STOPPED",  label: "STOPPED",       count: summary.stopped, cls: "is-stopped" },
        { key: "WARNING",  label: "WARNING",       count: summary.warning, cls: "is-warning" },
        { key: "OFFLINE",  label: "OFFLINE",       count: summary.offline, cls: "is-offline" },
        { key: "NO_DATA",  label: "NO DATA",       count: summary.no_data, cls: "is-nodata" },
    ];

    tileConfigs.forEach(tc => {
        const tile = document.createElement("div");
        tile.className = "chiller-tile " + tc.cls + (chillerView.filter === tc.key ? " is-active" : "");
        tile.title = "Filter: " + tc.label;

        const valEl = document.createElement("b");
        valEl.textContent = tc.count;
        tile.appendChild(valEl);

        const lblEl = document.createElement("span");
        lblEl.textContent = tc.label;
        tile.appendChild(lblEl);

        tile.addEventListener("click", () => {
            chillerView.filter = chillerView.filter === tc.key ? "ALL" : tc.key;
            renderEquipment();
        });

        summaryRow.appendChild(tile);
    });

    page.appendChild(summaryRow);

    // 2. Controls Toolbar (Filter Chips, Search, Expand All)
    const controls = document.createElement("div");
    controls.className = "chiller-controls";

    const chipGroup = document.createElement("div");
    chipGroup.className = "chiller-chip-group";

    const chipConfigs = [
        { key: "ALL",     label: "All Units (" + summary.total + ")" },
        { key: "RUNNING", label: "Running (" + summary.running + ")" },
        { key: "WARNING", label: "Warning (" + summary.warning + ")" },
        { key: "STOPPED", label: "Stopped (" + summary.stopped + ")" },
        { key: "OFFLINE", label: "Offline (" + summary.offline + ")" },
        { key: "NO_DATA", label: "No Data (" + summary.no_data + ")" },
    ];

    chipConfigs.forEach(cc => {
        const btn = document.createElement("button");
        btn.type = "button";
        btn.className = "hsc-chip" + (chillerView.filter === cc.key ? " is-on" : "");
        btn.textContent = cc.label;
        btn.addEventListener("click", () => {
            chillerView.filter = cc.key;
            renderEquipment();
        });
        chipGroup.appendChild(btn);
    });

    // Expand All / Collapse All Toggle Button
    const toggleAllBtn = document.createElement("button");
    toggleAllBtn.type = "button";
    toggleAllBtn.className = "hsc-chip";
    toggleAllBtn.textContent = chillerView.expandedAll ? "Collapse Details" : "Expand All Details";
    toggleAllBtn.addEventListener("click", () => {
        chillerView.expandedAll = !chillerView.expandedAll;
        units.forEach(u => {
            chillerView.expandedMap[u.id] = chillerView.expandedAll;
        });
        renderEquipment();
    });
    chipGroup.appendChild(toggleAllBtn);

    controls.appendChild(chipGroup);

    // Search Input
    const search = document.createElement("input");
    search.type = "search";
    search.className = "chiller-search";
    search.placeholder = "Search Chiller (Modbus)…";
    search.value = chillerView.searchRaw;
    search.setAttribute("aria-label", "Search Chiller Modbus units");
    search.addEventListener("input", () => {
        chillerView.searchRaw = search.value;
        chillerView.search = search.value.trim().toLowerCase();
        renderEquipment();
    });
    controls.appendChild(search);

    page.appendChild(controls);

    // 3. Building Sections (G1–G2 Building & G3 Building)
    const filteredUnits = units.filter(u => chillerMatchesFilter(u) && chillerMatchesSearch(u));

    if (filteredUnits.length === 0) {
        const empty = document.createElement("div");
        empty.className = "chiller-nodata-box";
        empty.style.textAlign = "center";
        empty.style.padding = "24px";
        empty.textContent = "No chiller units match the current filter or search criteria.";
        page.appendChild(empty);
    } else {
        const buildingConfigs = [
            {
                key: "G1-G2",
                title: "G1–G2 Building",
                meta: "Device 10203 • Gateway 11008 • Chiller 1–5",
                match: isChillerModbusG1G2
            },
            {
                key: "G3",
                title: "G3 Building",
                meta: "Device 10202 • Gateway 11007 • Chiller 6–9",
                match: isChillerModbusG3
            }
        ];

        buildingConfigs.forEach(bld => {
            const bldUnits = filteredUnits.filter(bld.match);
            if (bldUnits.length === 0) {
                // Sembunyikan grup jika filter/search tidak menghasilkan unit pada grup tersebut
                return;
            }

            const section = document.createElement("section");
            section.className = "chiller-building-group";
            section.setAttribute("data-building", bld.key);

            // Header Section
            const bldHeader = document.createElement("div");
            bldHeader.className = "chiller-building-header";

            const titleRow = document.createElement("div");
            titleRow.className = "chiller-building-title-row";

            const titleEl = document.createElement("h2");
            titleEl.className = "chiller-building-title";
            titleEl.textContent = bld.title;
            titleRow.appendChild(titleEl);

            const metaEl = document.createElement("span");
            metaEl.className = "chiller-building-meta";
            metaEl.textContent = bld.meta;
            titleRow.appendChild(metaEl);

            bldHeader.appendChild(titleRow);

            const countEl = document.createElement("span");
            countEl.className = "chiller-building-badge";
            countEl.textContent = bldUnits.length + " unit" + (bldUnits.length > 1 ? "s" : "");
            bldHeader.appendChild(countEl);

            section.appendChild(bldHeader);

            // Cards Grid
            const cardsGrid = document.createElement("div");
            cardsGrid.className = "chiller-cards-grid";

            bldUnits.forEach(unit => {
                cardsGrid.appendChild(chillerBuildCard(unit));
            });

            section.appendChild(cardsGrid);
            page.appendChild(section);
        });
    }
    grid.appendChild(page);

    if (chillerView.searchFocused) {
        search.focus();
        search.setSelectionRange(search.value.length, search.value.length);
    }
}

function chillerBuildCard(unit) {
    const p = unit.points || {};
    const th = unit.thresholds || {};
    const isNoData = isChillerModbusNoData(unit);
    const isOffline = isChillerModbusOffline(unit);
    const isStopped = isChillerModbusStopped(unit);
    const isRunning = isChillerModbusRunning(unit);
    const isWarn = isChillerModbusWarning(unit);

    const card = document.createElement("div");
    let cardCls = "chiller-card";
    if (isNoData) cardCls += " is-nodata";
    else if (isOffline) cardCls += " is-offline";
    else if (isWarn) cardCls += " is-warning";
    else if (isRunning) cardCls += " is-running";
    else if (isStopped) cardCls += " is-stopped";
    card.className = cardCls;

    // A. Header Row
    const header = document.createElement("div");
    header.className = "chiller-card-header";

    const titleBox = document.createElement("div");
    titleBox.className = "chiller-card-title-box";

    // Status dot: Green for RUNNING, Slate/Offline for others
    const dot = document.createElement("span");
    dot.className = "connection-dot " + (
        isRunning ? "online" : "offline"
    );
    titleBox.appendChild(dot);

    const name = document.createElement("span");
    name.className = "chiller-card-name";
    name.textContent = unit.name;
    titleBox.appendChild(name);

    header.appendChild(titleBox);

    // Status Badges (Alarm & Operational State)
    const badgesBox = document.createElement("div");
    badgesBox.className = "chiller-card-badges";

    // 1. Alarm Badge (OUT OF RANGE) - shown independently if isWarn
    if (isWarn) {
        const warnBadge = document.createElement("span");
        warnBadge.className = "chiller-card-badge is-warning";
        warnBadge.textContent = "▲ OUT OF RANGE";
        badgesBox.appendChild(warnBadge);
    }

    // 2. Operational Status Badge (RUNNING, STOPPED, OFFLINE, NO DATA) - ALWAYS PRESERVED
    const opBadge = document.createElement("span");
    let opBadgeCls = "chiller-card-badge ";
    let opBadgeText = unit.status || "UNKNOWN";

    if (isNoData) {
        opBadgeCls += "is-nodata";
        opBadgeText = "NO DATA";
    } else if (isOffline) {
        opBadgeCls += "is-offline";
        opBadgeText = "OFFLINE";
    } else if (isRunning) {
        opBadgeCls += "is-running";
        opBadgeText = "RUNNING";
    } else if (isStopped) {
        opBadgeCls += "is-stopped";
        opBadgeText = "STOPPED";
    } else {
        opBadgeCls += "is-stopped";
    }
    opBadge.className = opBadgeCls;
    opBadge.textContent = opBadgeText;
    badgesBox.appendChild(opBadge);

    header.appendChild(badgesBox);

    card.appendChild(header);

    // Meta Row (Device Gateway & Last Update)
    const metaRow = document.createElement("div");
    metaRow.className = "chiller-meta-row";

    const devInfo = document.createElement("span");
    devInfo.textContent = "Gateway " + (unit.device_id || (Number(unit.id) <= 5 ? "11008" : "11007")) + " • Modbus RTU";
    metaRow.appendChild(devInfo);

    const timeInfo = document.createElement("span");
    timeInfo.textContent = unit.last_update ? "Updated " + unit.last_update.slice(11, 19) : "--";
    metaRow.appendChild(timeInfo);

    card.appendChild(metaRow);

    // Banners for Warning or No Data
    if (isWarn && unit.warning_reasons && unit.warning_reasons.length > 0) {
        const warnBox = document.createElement("div");
        warnBox.className = "chiller-warn-box";
        warnBox.textContent = "⚠ " + unit.warning_reasons.join(" | ");
        card.appendChild(warnBox);
    }

    if (isNoData) {
        const nodataBox = document.createElement("div");
        nodataBox.className = "chiller-nodata-box";
        nodataBox.textContent = "ℹ No Modbus analog telemetry available";
        card.appendChild(nodataBox);
    }

    // Helper to create a chip
    function makeChip(label, valStr, isBad, extraCls) {
        const chip = document.createElement("div");
        chip.className = "chiller-v" + (isBad ? " is-bad" : "") + (extraCls ? " " + extraCls : "");
        if (valStr.startsWith("--")) chip.classList.add("is-null");

        const lbl = document.createElement("small");
        lbl.textContent = label;
        chip.appendChild(lbl);

        const val = document.createElement("b");
        val.textContent = valStr;
        chip.appendChild(val);

        return chip;
    }

    // B. Group: CORE OPERATION
    const coreTitle = document.createElement("div");
    coreTitle.className = "chiller-group-title";
    coreTitle.textContent = "Core Operation";
    card.appendChild(coreTitle);

    const coreChips = document.createElement("div");
    coreChips.className = "chiller-chips";

    coreChips.appendChild(makeChip("Setpoint (SP)", chillerFormatVal(p.setpoint, " °C", 1)));
    coreChips.appendChild(makeChip("RLA", chillerFormatVal(p.rla, " %", 1)));
    coreChips.appendChild(makeChip("Starter Power", chillerFormatVal(p.starter_input_power, " kW", 0)));
    coreChips.appendChild(makeChip("Run Hours", chillerFormatVal(p.run_hour, " h", 0)));
    card.appendChild(coreChips);

    // C. Group: WATER TEMPERATURES (8 points: Leaving/Entering, Saturation, Approach)
    const waterTitle = document.createElement("div");
    waterTitle.className = "chiller-group-title";
    waterTitle.textContent = "Water Temperatures";
    card.appendChild(waterTitle);

    const waterChips = document.createElement("div");
    waterChips.className = "chiller-chips";

    const elBad = isRunning && th.evap_leaving_temp_max !== null && p.evap_leaving_temp !== null && p.evap_leaving_temp > th.evap_leaving_temp_max;
    const ceBad = isRunning && th.cond_entering_temp_max !== null && p.cond_entering_temp !== null && p.cond_entering_temp > th.cond_entering_temp_max;

    // Approach Temperatures:
    // Evap Approach Temp = Evap Leaving (EL) - Evap Saturation Temp (Evap Sat Temp)
    // Cond Approach Temp = Cond Saturation Temp (Cond Sat Temp) - Cond Leaving (CL)
    const evapAppr = chillerCalcApproach(p.evap_leaving_temp, p.evap_sat_rfgt_temp);
    const condAppr = chillerCalcApproach(p.cond_sat_rfgt_temp, p.cond_leaving_temp);

    waterChips.appendChild(makeChip("Evap Leaving (EL)", chillerFormatVal(p.evap_leaving_temp, " °C", 1), elBad));
    waterChips.appendChild(makeChip("Evap Entering (EE)", chillerFormatVal(p.evap_entering_temp, " °C", 1)));
    waterChips.appendChild(makeChip("Cond Entering (CE)", chillerFormatVal(p.cond_entering_temp, " °C", 1), ceBad));
    waterChips.appendChild(makeChip("Cond Leaving (CL)", chillerFormatVal(p.cond_leaving_temp, " °C", 1)));
    waterChips.appendChild(makeChip("Evap Sat Temp", chillerFormatVal(p.evap_sat_rfgt_temp, " °C", 1)));
    waterChips.appendChild(makeChip("Cond Sat Temp", chillerFormatVal(p.cond_sat_rfgt_temp, " °C", 1)));
    waterChips.appendChild(makeChip("Evap Approach Temp", chillerFormatVal(evapAppr, " °C", 1), false, "is-approach"));
    waterChips.appendChild(makeChip("Cond Approach Temp", chillerFormatVal(condAppr, " °C", 1), false, "is-approach"));
    card.appendChild(waterChips);

    // D. Group: WATER FLOW STATUS
    const flowTitle = document.createElement("div");
    flowTitle.className = "chiller-group-title";
    flowTitle.textContent = "Water Flow";
    card.appendChild(flowTitle);

    const flowChips = document.createElement("div");
    flowChips.className = "chiller-chips";

    const cFlowStr = p.cond_water_flow === 1 ? "FLOW" : (p.cond_water_flow === 0 ? "NO FLOW" : "--");
    const eFlowStr = p.evap_water_flow === 1 ? "FLOW" : (p.evap_water_flow === 0 ? "NO FLOW" : "--");
    flowChips.appendChild(makeChip("Cond Water Flow", cFlowStr, false, p.cond_water_flow === 1 ? "is-flow-ok" : "is-flow-no"));
    flowChips.appendChild(makeChip("Evap Water Flow", eFlowStr, false, p.evap_water_flow === 1 ? "is-flow-ok" : "is-flow-no"));
    card.appendChild(flowChips);

    // E, F, G: EXPANDABLE TECHNICAL DETAILS
    const isExpanded = chillerView.expandedMap[unit.id] ?? chillerView.expandedAll;

    const expandBtn = document.createElement("button");
    expandBtn.type = "button";
    expandBtn.className = "chiller-expand-btn";
    expandBtn.setAttribute("aria-expanded", isExpanded ? "true" : "false");

    const btnTitle = document.createElement("span");
    btnTitle.textContent = "Technical Details (17 points)";
    expandBtn.appendChild(btnTitle);

    const btnIcon = document.createElement("span");
    btnIcon.textContent = isExpanded ? "▲ Hide" : "▼ Show";
    expandBtn.appendChild(btnIcon);

    expandBtn.addEventListener("click", () => {
        chillerView.expandedMap[unit.id] = !isExpanded;
        renderEquipment();
    });

    card.appendChild(expandBtn);

    if (isExpanded) {
        const detailsPanel = document.createElement("div");
        detailsPanel.className = "chiller-details-panel";

        // Refrigerant & Compressor
        const refTitle = document.createElement("div");
        refTitle.className = "chiller-group-title";
        refTitle.textContent = "Refrigerant & Compressor";
        detailsPanel.appendChild(refTitle);

        const refChips = document.createElement("div");
        refChips.className = "chiller-chips";
        refChips.appendChild(makeChip("Evap Refr P", chillerFormatVal(p.evap_refr_press, "", 0)));
        refChips.appendChild(makeChip("Cond Refr P", chillerFormatVal(p.cond_refr_press, "", 0)));
        refChips.appendChild(makeChip("Evap Sat Temp", chillerFormatVal(p.evap_sat_rfgt_temp, " °C", 1)));
        refChips.appendChild(makeChip("Cond Sat Temp", chillerFormatVal(p.cond_sat_rfgt_temp, " °C", 1)));
        refChips.appendChild(makeChip("Oil Tank Temp", chillerFormatVal(p.oil_tank_temp, " °C", 1)));
        refChips.appendChild(makeChip("IGV Position", chillerFormatVal(p.igv_position, " %", 1)));
        refChips.appendChild(makeChip("Active RLA SP", chillerFormatVal(p.active_setpoint_rla, " %", 0)));
        detailsPanel.appendChild(refChips);

        // Electrical: Current & Voltage
        const elecTitle = document.createElement("div");
        elecTitle.className = "chiller-group-title";
        elecTitle.textContent = "Electrical (Current & Voltage)";
        detailsPanel.appendChild(elecTitle);

        const elecChips = document.createElement("div");
        elecChips.className = "chiller-chips is-3col";
        elecChips.appendChild(makeChip("Ampere R", chillerFormatVal(p.ampere_r, " A", 0)));
        elecChips.appendChild(makeChip("Ampere S", chillerFormatVal(p.ampere_s, " A", 0)));
        elecChips.appendChild(makeChip("Ampere T", chillerFormatVal(p.ampere_t, " A", 0)));
        elecChips.appendChild(makeChip("Voltage R", chillerFormatVal(p.voltage_r, " V", 0)));
        elecChips.appendChild(makeChip("Voltage S", chillerFormatVal(p.voltage_s, " V", 0)));
        elecChips.appendChild(makeChip("Voltage T", chillerFormatVal(p.voltage_t, " V", 0)));
        detailsPanel.appendChild(elecChips);

        // Motor: Winding Temperatures
        const motorTitle = document.createElement("div");
        motorTitle.className = "chiller-group-title";
        motorTitle.textContent = "Motor Winding Temperatures";
        detailsPanel.appendChild(motorTitle);

        const motorChips = document.createElement("div");
        motorChips.className = "chiller-chips is-3col";
        motorChips.appendChild(makeChip("Winding Temp R", chillerFormatVal(p.winding_temp_r, " °C", 1)));
        motorChips.appendChild(makeChip("Winding Temp S", chillerFormatVal(p.winding_temp_s, " °C", 1)));
        motorChips.appendChild(makeChip("Winding Temp T", chillerFormatVal(p.winding_temp_t, " °C", 1)));
        detailsPanel.appendChild(motorChips);

        card.appendChild(detailsPanel);
    }

    return card;
}

/* =========================================================
   CHILLER BACNET DASHBOARD
   ========================================================= */

const chillerBacnetView = {
    filter: "ALL", // "ALL" | "RUNNING" | "STOPPED" | "WARNING" | "ALARM" | "NO_DATA"
    searchRaw: "",
    search: "",
    searchFocused: false,
};

function getChillerBacnetBuilding(unit) {
    const dev = Number(unit.device_id);
    if (dev === 10203) return "G1-G2 Building";
    if (dev === 10202) return "G3 Building";
    return dev ? "Device " + dev : "BACnet DDC";
}

function getChillerBacnetStatus(unit) {
    const isAlarm = Number(unit.alarm) === 1;
    const isRunning = Number(unit.run) === 1;
    const isStopped = Number(unit.run) === 0;
    const hasAnyReading = unit.run !== null || unit.alarm !== null || unit.evap_leaving_temp !== null || unit.cond_entering_temp !== null;
    const isNoData = !hasAnyReading;

    const warning_reasons = [];
    if (unit.evap_leaving_temp !== null && unit.evap_leaving_temp_max !== null && Number(unit.evap_leaving_temp) > Number(unit.evap_leaving_temp_max)) {
        warning_reasons.push("Evaporator Leaving " + chillerFormatVal(unit.evap_leaving_temp, " °C", 1) + " > " + unit.evap_leaving_temp_max + " °C");
    }
    if (unit.cond_entering_temp !== null && unit.cond_entering_temp_max !== null && Number(unit.cond_entering_temp) > Number(unit.cond_entering_temp_max)) {
        warning_reasons.push("Condenser Entering " + chillerFormatVal(unit.cond_entering_temp, " °C", 1) + " > " + unit.cond_entering_temp_max + " °C");
    }
    const isWarning = warning_reasons.length > 0;

    return { isAlarm, isRunning, isStopped, isNoData, isWarning, warning_reasons };
}

function chillerBacnetMatchesFilter(u, statusInfo) {
    if (chillerBacnetView.filter === "RUNNING") return statusInfo.isRunning;
    if (chillerBacnetView.filter === "STOPPED") return statusInfo.isStopped;
    if (chillerBacnetView.filter === "WARNING") return statusInfo.isWarning;
    if (chillerBacnetView.filter === "ALARM") return statusInfo.isAlarm;
    if (chillerBacnetView.filter === "NO_DATA") return statusInfo.isNoData;
    return true;
}

function chillerBacnetMatchesSearch(u, buildingName) {
    if (!chillerBacnetView.search) return true;
    const term = chillerBacnetView.search;
    return (u.name && String(u.name).toLowerCase().includes(term)) ||
           ("chiller " + u.name).toLowerCase().includes(term) ||
           (buildingName && buildingName.toLowerCase().includes(term)) ||
           (u.device_id && String(u.device_id).includes(term));
}

function chillerBacnetBuildCard(unit) {
    const statusInfo = getChillerBacnetStatus(unit);
    const { isAlarm, isRunning, isStopped, isNoData, isWarning, warning_reasons } = statusInfo;
    const buildingName = getChillerBacnetBuilding(unit);

    const card = document.createElement("div");
    let cardCls = "chiller-card";
    if (isAlarm) cardCls += " is-offline";
    else if (isWarning) cardCls += " is-warning";
    else if (isRunning) cardCls += " is-running";
    else if (isStopped) cardCls += " is-stopped";
    else if (isNoData) cardCls += " is-nodata";
    card.className = cardCls;

    // A. Header Row
    const header = document.createElement("div");
    header.className = "chiller-card-header";

    const titleBox = document.createElement("div");
    titleBox.className = "chiller-card-title-box";

    // Status dot
    const dot = document.createElement("span");
    dot.className = "connection-dot " + (
        isAlarm ? "offline" : (isRunning ? "online" : "offline")
    );
    if (isAlarm) {
        dot.style.background = "#f87171";
        dot.style.boxShadow = "0 0 6px rgba(248, 113, 113, 0.6)";
    }
    titleBox.appendChild(dot);

    const name = document.createElement("span");
    name.className = "chiller-card-name";
    name.textContent = "CHILLER " + unit.name;
    titleBox.appendChild(name);

    header.appendChild(titleBox);

    // Badges
    const badgesBox = document.createElement("div");
    badgesBox.className = "chiller-card-badges";

    if (isAlarm) {
        const alarmBadge = document.createElement("span");
        alarmBadge.className = "chiller-card-badge is-offline";
        alarmBadge.textContent = "ALARM";
        badgesBox.appendChild(alarmBadge);
    }

    if (isWarning) {
        const warnBadge = document.createElement("span");
        warnBadge.className = "chiller-card-badge is-warning";
        warnBadge.textContent = "▲ OUT OF RANGE";
        badgesBox.appendChild(warnBadge);
    }

    const opBadge = document.createElement("span");
    let opBadgeCls = "chiller-card-badge ";
    let opBadgeText = "UNKNOWN";

    if (isNoData) {
        opBadgeCls += "is-nodata";
        opBadgeText = "NO DATA";
    } else if (isRunning) {
        opBadgeCls += "is-running";
        opBadgeText = "RUNNING";
    } else if (isStopped) {
        opBadgeCls += "is-stopped";
        opBadgeText = "STOPPED";
    } else {
        opBadgeCls += "is-stopped";
    }
    opBadge.className = opBadgeCls;
    opBadge.textContent = opBadgeText;
    badgesBox.appendChild(opBadge);

    header.appendChild(badgesBox);
    card.appendChild(header);

    // Meta Row
    const metaRow = document.createElement("div");
    metaRow.className = "chiller-meta-row";

    const devInfo = document.createElement("span");
    devInfo.textContent = "Device " + (unit.device_id || "--") + " (" + buildingName + ") • BACnet IP";
    metaRow.appendChild(devInfo);

    const timeInfo = document.createElement("span");
    timeInfo.textContent = unit.last_update ? "Updated " + unit.last_update.slice(11, 19) : "--";
    metaRow.appendChild(timeInfo);

    card.appendChild(metaRow);

    // Banners
    if (isAlarm) {
        const alarmBox = document.createElement("div");
        alarmBox.className = "chiller-warn-box";
        alarmBox.style.borderColor = "#f87171";
        alarmBox.style.background = "rgba(248, 113, 113, 0.1)";
        alarmBox.style.color = "#fca5a5";
        alarmBox.textContent = "⚠ Alarm reported by BACnet controller";
        card.appendChild(alarmBox);
    }

    if (isWarning && warning_reasons.length > 0) {
        const warnBox = document.createElement("div");
        warnBox.className = "chiller-warn-box";
        warnBox.textContent = "⚠ " + warning_reasons.join(" | ");
        card.appendChild(warnBox);
    }

    if (isNoData) {
        const nodataBox = document.createElement("div");
        nodataBox.className = "chiller-nodata-box";
        nodataBox.textContent = "ℹ No BACnet telemetry available";
        card.appendChild(nodataBox);
    }

    // Chip Helper
    function makeChip(label, valStr, isBad, extraCls) {
        const chip = document.createElement("div");
        chip.className = "chiller-v" + (isBad ? " is-bad" : "") + (extraCls ? " " + extraCls : "");
        if (valStr.startsWith("--")) chip.classList.add("is-null");

        const lbl = document.createElement("small");
        lbl.textContent = label;
        chip.appendChild(lbl);

        const val = document.createElement("b");
        val.textContent = valStr;
        chip.appendChild(val);

        return chip;
    }

    // Water Temperatures (BACnet Telemetry)
    const waterTitle = document.createElement("div");
    waterTitle.className = "chiller-group-title";
    waterTitle.textContent = "Water Temperatures";
    card.appendChild(waterTitle);

    const waterChips = document.createElement("div");
    waterChips.className = "chiller-chips";

    const elBad = unit.evap_leaving_temp_max !== null && unit.evap_leaving_temp !== null && Number(unit.evap_leaving_temp) > Number(unit.evap_leaving_temp_max);
    const ceBad = unit.cond_entering_temp_max !== null && unit.cond_entering_temp !== null && Number(unit.cond_entering_temp) > Number(unit.cond_entering_temp_max);

    waterChips.appendChild(makeChip("Evap Leaving (EL)", chillerFormatVal(unit.evap_leaving_temp, " °C", 1), elBad));
    waterChips.appendChild(makeChip("Evap Entering (EE)", chillerFormatVal(unit.evap_entering_temp, " °C", 1)));
    waterChips.appendChild(makeChip("Cond Entering (CE)", chillerFormatVal(unit.cond_entering_temp, " °C", 1), ceBad));
    waterChips.appendChild(makeChip("Cond Leaving (CL)", chillerFormatVal(unit.cond_leaving_temp, " °C", 1)));
    card.appendChild(waterChips);

    return card;
}

function renderChillerBacnet() {
    sectionTitle.textContent = "CHILLER";

    const rawUnits = Array.isArray(allData.CHILLER) ? allData.CHILLER.slice() : [];
    rawUnits.sort((a, b) => {
        const na = Number(a.name) || 0;
        const nb = Number(b.name) || 0;
        return na - nb;
    });
    const units = rawUnits;

    unitCount.textContent = (units.length || 9) + " units (BACnet)";

    // Summary counts
    const summary = {
        total: units.length,
        running: 0,
        stopped: 0,
        warning: 0,
        alarm: 0,
        no_data: 0
    };

    units.forEach(u => {
        const st = getChillerBacnetStatus(u);
        if (st.isAlarm) summary.alarm++;
        if (st.isRunning) summary.running++;
        else if (st.isStopped) summary.stopped++;
        if (st.isWarning) summary.warning++;
        if (st.isNoData) summary.no_data++;
    });

    const page = document.createElement("div");
    page.className = "chiller-dashboard";

    // 1. Summary Tiles
    const summaryRow = document.createElement("div");
    summaryRow.className = "chiller-summary";

    const tileConfigs = [
        { key: "ALL",     label: "TOTAL CHILLER", count: summary.total,   cls: "is-total" },
        { key: "RUNNING", label: "RUNNING",       count: summary.running, cls: "is-running" },
        { key: "STOPPED", label: "STOPPED",       count: summary.stopped, cls: "is-stopped" },
        { key: "WARNING", label: "WARNING",       count: summary.warning, cls: "is-warning" },
        { key: "ALARM",   label: "ALARM",         count: summary.alarm,   cls: "is-offline" },
        { key: "NO_DATA", label: "NO DATA",       count: summary.no_data, cls: "is-nodata" },
    ];

    tileConfigs.forEach(tc => {
        const tile = document.createElement("div");
        tile.className = "chiller-tile " + tc.cls + (chillerBacnetView.filter === tc.key ? " is-active" : "");
        tile.title = "Filter: " + tc.label;

        const valEl = document.createElement("b");
        valEl.textContent = tc.count;
        tile.appendChild(valEl);

        const lblEl = document.createElement("span");
        lblEl.textContent = tc.label;
        tile.appendChild(lblEl);

        tile.addEventListener("click", () => {
            chillerBacnetView.filter = chillerBacnetView.filter === tc.key ? "ALL" : tc.key;
            renderEquipment();
        });

        summaryRow.appendChild(tile);
    });

    page.appendChild(summaryRow);

    // 2. Controls Toolbar
    const controls = document.createElement("div");
    controls.className = "chiller-controls";

    const chipGroup = document.createElement("div");
    chipGroup.className = "chiller-chip-group";

    const chipConfigs = [
        { key: "ALL",     label: "All Units (" + summary.total + ")" },
        { key: "RUNNING", label: "Running (" + summary.running + ")" },
        { key: "WARNING", label: "Warning (" + summary.warning + ")" },
        { key: "ALARM",   label: "Alarm (" + summary.alarm + ")" },
        { key: "STOPPED", label: "Stopped (" + summary.stopped + ")" },
        { key: "NO_DATA", label: "No Data (" + summary.no_data + ")" },
    ];

    chipConfigs.forEach(cc => {
        const btn = document.createElement("button");
        btn.type = "button";
        btn.className = "hsc-chip" + (chillerBacnetView.filter === cc.key ? " is-on" : "");
        btn.textContent = cc.label;
        btn.addEventListener("click", () => {
            chillerBacnetView.filter = cc.key;
            renderEquipment();
        });
        chipGroup.appendChild(btn);
    });


    controls.appendChild(chipGroup);

    // Search Input
    const search = document.createElement("input");
    search.type = "search";
    search.className = "chiller-search chiller-bacnet-search";
    search.placeholder = "Search Chiller (BACnet)…";
    search.value = chillerBacnetView.searchRaw;
    search.setAttribute("aria-label", "Search Chiller BACnet units");
    search.addEventListener("input", () => {
        chillerBacnetView.searchRaw = search.value;
        chillerBacnetView.search = search.value.trim().toLowerCase();
        renderEquipment();
    });
    controls.appendChild(search);

    page.appendChild(controls);

    // 3. Building Sections (G1–G2 Building & G3 Building)
    const filteredUnits = units.filter(u => {
        const st = getChillerBacnetStatus(u);
        const bld = getChillerBacnetBuilding(u);
        return chillerBacnetMatchesFilter(u, st) && chillerBacnetMatchesSearch(u, bld);
    });

    if (filteredUnits.length === 0) {
        const empty = document.createElement("div");
        empty.className = "chiller-nodata-box";
        empty.style.textAlign = "center";
        empty.style.padding = "24px";
        empty.textContent = "No chiller units match the current filter or search criteria.";
        page.appendChild(empty);
    } else {
        const buildingConfigs = [
            {
                key: "G1-G2",
                title: "G1–G2 Building",
                meta: "Device 10203 • Chiller 1–5",
                match: (u) => {
                    const n = Number(u.name);
                    return (n >= 1 && n <= 5) || Number(u.device_id) === 10203;
                }
            },
            {
                key: "G3",
                title: "G3 Building",
                meta: "Device 10202 • Chiller 6–9",
                match: (u) => {
                    const n = Number(u.name);
                    return (n >= 6 && n <= 9) || Number(u.device_id) === 10202;
                }
            }
        ];

        buildingConfigs.forEach(bld => {
            const bldUnits = filteredUnits.filter(bld.match);
            if (bldUnits.length === 0) {
                // Sembunyikan section jika tidak ada unit yang cocok dengan filter / search
                return;
            }

            const section = document.createElement("section");
            section.className = "chiller-building-group";
            section.setAttribute("data-building", bld.key);

            // Header Section
            const bldHeader = document.createElement("div");
            bldHeader.className = "chiller-building-header";

            const titleRow = document.createElement("div");
            titleRow.className = "chiller-building-title-row";

            const titleEl = document.createElement("h2");
            titleEl.className = "chiller-building-title";
            titleEl.textContent = bld.title;
            titleRow.appendChild(titleEl);

            const metaEl = document.createElement("span");
            metaEl.className = "chiller-building-meta";
            metaEl.textContent = bld.meta;
            titleRow.appendChild(metaEl);

            bldHeader.appendChild(titleRow);

            const countEl = document.createElement("span");
            countEl.className = "chiller-building-badge";
            countEl.textContent = bldUnits.length + " unit" + (bldUnits.length > 1 ? "s" : "");
            bldHeader.appendChild(countEl);

            section.appendChild(bldHeader);

            // Cards Grid
            const cardsGrid = document.createElement("div");
            cardsGrid.className = "chiller-cards-grid";

            bldUnits.forEach(unit => {
                cardsGrid.appendChild(chillerBacnetBuildCard(unit));
            });

            section.appendChild(cardsGrid);
            page.appendChild(section);
        });
    }
    grid.appendChild(page);

    if (chillerBacnetView.searchFocused) {
        search.focus();
        search.setSelectionRange(search.value.length, search.value.length);
    }
}

/* =========================================================
   CHILLER SETPOINT & MAX RLA (HOURLY TELEMETRY)
   ========================================================= */

let chillerSetpointState = {
    data: null,
    isLoading: false,
    lastFetchTime: null,
    error: null,
};

async function fetchChillerSetpointData(force = false) {
    if (chillerSetpointState.isLoading) return;
    chillerSetpointState.isLoading = true;
    if (force || !chillerSetpointState.data) {
        renderChillerSetpoint();
    }

    try {
        const res = await fetch("api_chiller_setpoint.php?t=" + Date.now(), { cache: "no-store" });
        if (!res.ok) throw new Error("HTTP " + res.status);
        const json = await res.json();
        if (!json.success) throw new Error(json.error || "Failed to load setpoint data");
        chillerSetpointState.data = json;
        chillerSetpointState.error = null;
        chillerSetpointState.lastFetchTime = Date.now();
    } catch (err) {
        console.error("fetchChillerSetpointData error:", err);
        chillerSetpointState.error = err.message || "Network error";
    } finally {
        chillerSetpointState.isLoading = false;
        if (currentEquipment === "CHILLER" && chillerTab === "SETPOINT") {
            renderChillerSetpoint();
        }
    }
}

function renderChillerSetpoint() {
    sectionTitle.textContent = "CHILLER";

    // Pastikan tab switch Modbus | BACnet | Setpoint & Max RLA selalu ter-render persisten di #pageSwitch
    buildPageSwitch([
        { value: "MODBUS", label: "Modbus" },
        { value: "BACNET", label: "BACnet" },
        { value: "SETPOINT", label: "Setpoint & Max RLA" }
    ], "SETPOINT", (newTab) => {
        if (chillerTab === newTab) return;
        chillerTab = newTab;
        updateChillerHash();
        renderEquipment();
        safeLoadData();
    });

    const state = chillerSetpointState;
    const data = state.data;

    if (data && data.data_timestamp) {
        unitCount.textContent = "Hourly Snapshot: " + data.data_timestamp;
    } else if (state.isLoading) {
        unitCount.textContent = "Loading Setpoint Telemetry...";
    } else {
        unitCount.textContent = "Setpoint & Max RLA";
    }

    grid.innerHTML = "";

    const page = document.createElement("div");
    page.className = "chiller-dashboard";

    // 1. Control & Status Bar (termasuk Navigasi Tab Modbus & BACnet persisten)
    const toolbar = document.createElement("div");
    toolbar.className = "chiller-summary";
    toolbar.style.display = "flex";
    toolbar.style.justifyContent = "space-between";
    toolbar.style.alignItems = "center";
    toolbar.style.flexWrap = "wrap";
    toolbar.style.gap = "12px";
    toolbar.style.padding = "10px 16px";
    toolbar.style.background = "#151b22";
    toolbar.style.border = "1px solid #2c3846";
    toolbar.style.borderRadius = "10px";
    toolbar.style.marginBottom = "18px";

    // Left Box: Status & Info Snapshot
    const leftBox = document.createElement("div");
    leftBox.style.display = "flex";
    leftBox.style.alignItems = "center";
    leftBox.style.gap = "8px";

    const statusDot = document.createElement("span");
    statusDot.className = "connection-dot " + (data ? "online" : (state.isLoading ? "warning" : "offline"));
    leftBox.appendChild(statusDot);

    const infoText = document.createElement("span");
    infoText.style.fontSize = "13px";
    infoText.style.color = "#94a3b8";
    infoText.textContent = data
        ? ("Source: chiller_setpoint_hourly • Snapshot: " + (data.data_timestamp || "--"))
        : (state.isLoading ? "Loading snapshot..." : "No data");
    leftBox.appendChild(infoText);

    toolbar.appendChild(leftBox);

    // Right Box: Filter Tampilan Tabel & Tombol Refresh
    const actionDiv = document.createElement("div");
    actionDiv.style.display = "flex";
    actionDiv.style.alignItems = "center";
    actionDiv.style.flexWrap = "wrap";
    actionDiv.style.gap = "8px";

    if (!chillerSetpointState.tableMode) chillerSetpointState.tableMode = "ALL";

    const modes = [
        { key: "ALL", label: "Semua Tabel" },
        { key: "LATEST", label: "Status Terkini" },
        { key: "HISTORY", label: "Riwayat Log" }
    ];

    modes.forEach(m => {
        const btn = document.createElement("button");
        btn.type = "button";
        btn.className = "nav-button" + (chillerSetpointState.tableMode === m.key ? " active" : "");
        btn.style.padding = "5px 12px";
        btn.style.fontSize = "12px";
        btn.style.borderRadius = "6px";
        btn.textContent = m.label;
        btn.addEventListener("click", () => {
            chillerSetpointState.tableMode = m.key;
            renderChillerSetpoint();
        });
        actionDiv.appendChild(btn);
    });

    const refreshBtn = document.createElement("button");
    refreshBtn.type = "button";
    refreshBtn.className = "nav-button";
    refreshBtn.style.padding = "5px 12px";
    refreshBtn.style.fontSize = "12px";
    refreshBtn.style.borderRadius = "6px";
    refreshBtn.textContent = state.isLoading ? "Refreshing..." : "↻ Refresh";
    refreshBtn.disabled = state.isLoading;
    refreshBtn.addEventListener("click", () => fetchChillerSetpointData(true));
    actionDiv.appendChild(refreshBtn);

    toolbar.appendChild(actionDiv);
    page.appendChild(toolbar);

    if (state.error) {
        const errBox = document.createElement("div");
        errBox.className = "chiller-warn-box";
        errBox.style.marginBottom = "16px";
        errBox.textContent = "⚠ " + state.error;
        page.appendChild(errBox);
    }

    const units = (data && Array.isArray(data.units)) ? data.units : [];
    const historyList = (data && Array.isArray(data.history)) ? data.history : [];

    if (units.length === 0 && historyList.length === 0 && !state.isLoading) {
        const emptyBox = document.createElement("div");
        emptyBox.className = "chiller-empty";
        emptyBox.textContent = "Data setpoint belum tersedia.";
        page.appendChild(emptyBox);
        grid.appendChild(page);
        return;
    }

    // 2. Table 1: Status Terkini (Chiller 1–9)
    if (chillerSetpointState.tableMode === "ALL" || chillerSetpointState.tableMode === "LATEST") {
        const latestSection = document.createElement("section");
        latestSection.className = "chiller-building-group";
        latestSection.style.marginBottom = "24px";

        const secHeader = document.createElement("div");
        secHeader.className = "chiller-building-header";

        const titleRow = document.createElement("div");
        titleRow.className = "chiller-building-title-row";

        const titleEl = document.createElement("h2");
        titleEl.className = "chiller-building-title";
        titleEl.textContent = "Status Terkini (Latest Snapshot)";
        titleRow.appendChild(titleEl);

        const metaEl = document.createElement("span");
        metaEl.className = "chiller-building-meta";
        metaEl.textContent = "Data Setpoint & Active Setpoint RLA terbaru per unit Chiller";
        titleRow.appendChild(metaEl);

        secHeader.appendChild(titleRow);

        const countEl = document.createElement("span");
        countEl.className = "chiller-building-badge";
        countEl.textContent = units.length + " unit Chiller";
        secHeader.appendChild(countEl);

        latestSection.appendChild(secHeader);

        const tableWrap = document.createElement("div");
        tableWrap.style.overflowX = "auto";
        tableWrap.style.background = "#151b22";
        tableWrap.style.border = "1px solid #2c3846";
        tableWrap.style.borderRadius = "10px";
        tableWrap.style.marginTop = "12px";

        const table = document.createElement("table");
        table.style.width = "100%";
        table.style.borderCollapse = "collapse";
        table.style.fontSize = "13px";
        table.style.textAlign = "left";

        const thead = document.createElement("thead");
        thead.style.background = "#1e293b";
        thead.style.borderBottom = "1px solid #334155";
        thead.innerHTML = `
            <tr>
                <th style="padding: 10px 14px; color: #94a3b8; font-weight: 600;">Unit</th>
                <th style="padding: 10px 14px; color: #94a3b8; font-weight: 600;">Gedung</th>
                <th style="padding: 10px 14px; color: #94a3b8; font-weight: 600;">Gateway</th>
                <th style="padding: 10px 14px; color: #94a3b8; font-weight: 600;">Setpoint (SP)</th>
                <th style="padding: 10px 14px; color: #94a3b8; font-weight: 600;">Active Setpoint RLA</th>
                <th style="padding: 10px 14px; color: #94a3b8; font-weight: 600;">Status Telemetri</th>
                <th style="padding: 10px 14px; color: #94a3b8; font-weight: 600;">Snapshot Time</th>
            </tr>
        `;
        table.appendChild(thead);

        const tbody = document.createElement("tbody");
        units.forEach((unit, idx) => {
            const hasData = unit.setpoint !== null || unit.active_setpoint_rla !== null;
            const tr = document.createElement("tr");
            tr.style.borderBottom = "1px solid #232d3b";
            if (idx % 2 === 1) tr.style.background = "#11161d";

            tr.innerHTML = `
                <td style="padding: 10px 14px; color: #f8fafc; font-weight: 600;">
                    <span class="connection-dot ${hasData ? 'online' : 'offline'}" style="display:inline-block; margin-right:8px; vertical-align:middle;"></span>
                    ${unit.name}
                </td>
                <td style="padding: 10px 14px; color: #cbd5e1;">${unit.building} Building</td>
                <td style="padding: 10px 14px; color: #94a3b8; font-family: monospace;">${unit.gateway}</td>
                <td style="padding: 10px 14px; color: ${unit.setpoint !== null ? '#38bdf8' : '#64748b'}; font-weight: 700; font-size: 14px;">
                    ${unit.setpoint !== null ? (unit.setpoint.toFixed(1) + ' °C') : '--'}
                </td>
                <td style="padding: 10px 14px; color: ${unit.active_setpoint_rla !== null ? '#4ade80' : '#64748b'}; font-weight: 700; font-size: 14px;">
                    ${unit.active_setpoint_rla !== null ? (unit.active_setpoint_rla.toFixed(0) + ' %') : '--'}
                </td>
                <td style="padding: 10px 14px;">
                    <span class="chiller-badge ${hasData ? 'is-running' : 'is-nodata'}">
                        ${hasData ? 'TELEMETRY OK' : 'NO DATA'}
                    </span>
                </td>
                <td style="padding: 10px 14px; color: #cbd5e1; font-family: monospace;">${unit.timestamp || '--'}</td>
            `;
            tbody.appendChild(tr);
        });
        table.appendChild(tbody);
        tableWrap.appendChild(table);
        latestSection.appendChild(tableWrap);
        page.appendChild(latestSection);
    }

    // 3. Table 2: Riwayat Log Hourly (History) dengan Tombol Export to CSV
    if (chillerSetpointState.tableMode === "ALL" || chillerSetpointState.tableMode === "HISTORY") {
        if (historyList.length > 0) {
            const historySection = document.createElement("section");
            historySection.className = "chiller-building-group";

            const histHeader = document.createElement("div");
            histHeader.className = "chiller-building-header";

            const histTitleRow = document.createElement("div");
            histTitleRow.className = "chiller-building-title-row";

            const histTitle = document.createElement("h2");
            histTitle.className = "chiller-building-title";
            histTitle.textContent = "Riwayat Log Hourly (Hourly History)";
            histTitleRow.appendChild(histTitle);

            const histMeta = document.createElement("span");
            histMeta.className = "chiller-building-meta";
            histMeta.textContent = "Catatan rekaman historis dari tabel chiller_setpoint_hourly";
            histTitleRow.appendChild(histMeta);

            histHeader.appendChild(histTitleRow);

            // Container sisi kanan header (Badge Jumlah Rekaman & Tombol Export CSV)
            const headerRight = document.createElement("div");
            headerRight.style.display = "flex";
            headerRight.style.alignItems = "center";
            headerRight.style.gap = "10px";

            const histCount = document.createElement("span");
            histCount.className = "chiller-building-badge";
            histCount.textContent = historyList.length + " rekaman";
            headerRight.appendChild(histCount);

            // Tombol Export to CSV
            const exportBtn = document.createElement("button");
            exportBtn.id = "btnExportCsv";
            exportBtn.className = "btn btn-sm btn-outline-light nav-button";
            exportBtn.type = "button";
            exportBtn.style.padding = "4px 12px";
            exportBtn.style.fontSize = "12px";
            exportBtn.style.borderRadius = "6px";
            exportBtn.style.cursor = "pointer";
            exportBtn.style.display = "inline-flex";
            exportBtn.style.alignItems = "center";
            exportBtn.style.gap = "6px";
            exportBtn.style.background = "#1e293b";
            exportBtn.style.border = "1px solid #475569";
            exportBtn.style.color = "#f8fafc";
            exportBtn.innerHTML = "📥 Export to CSV";
            exportBtn.addEventListener("click", exportChillerHistoryTableToCsv);
            headerRight.appendChild(exportBtn);

            histHeader.appendChild(headerRight);

            historySection.appendChild(histHeader);

            const tableWrap = document.createElement("div");
            tableWrap.style.overflowX = "auto";
            tableWrap.style.background = "#151b22";
            tableWrap.style.border = "1px solid #2c3846";
            tableWrap.style.borderRadius = "10px";
            tableWrap.style.marginTop = "12px";

            const table = document.createElement("table");
            table.id = "chillerHistoryTable";
            table.style.width = "100%";
            table.style.borderCollapse = "collapse";
            table.style.fontSize = "13px";
            table.style.textAlign = "left";

            const thead = document.createElement("thead");
            thead.style.background = "#1e293b";
            thead.style.borderBottom = "1px solid #334155";
            thead.innerHTML = `
                <tr>
                    <th style="padding: 10px 14px; color: #94a3b8; font-weight: 600;">Timestamp</th>
                    <th style="padding: 10px 14px; color: #94a3b8; font-weight: 600;">Chiller</th>
                    <th style="padding: 10px 14px; color: #94a3b8; font-weight: 600;">Setpoint (SP)</th>
                    <th style="padding: 10px 14px; color: #94a3b8; font-weight: 600;">Active Setpoint RLA</th>
                    <th style="padding: 10px 14px; color: #94a3b8; font-weight: 600;">Created At</th>
                </tr>
            `;
            table.appendChild(thead);

            const tbody = document.createElement("tbody");
            historyList.forEach((row, idx) => {
                const tr = document.createElement("tr");
                tr.style.borderBottom = "1px solid #232d3b";
                if (idx % 2 === 1) tr.style.background = "#11161d";

                tr.innerHTML = `
                    <td style="padding: 8px 14px; color: #cbd5e1; font-family: monospace;">${row.timestamp || '--'}</td>
                    <td style="padding: 8px 14px; color: #f8fafc; font-weight: 600;">${row.chiller_name || row.equip_type}</td>
                    <td style="padding: 8px 14px; color: ${row.setpoint !== null ? '#38bdf8' : '#64748b'}; font-weight: 600;">
                        ${row.setpoint !== null ? (row.setpoint.toFixed(1) + ' °C') : '--'}
                    </td>
                    <td style="padding: 8px 14px; color: ${row.active_setpoint_rla !== null ? '#4ade80' : '#64748b'}; font-weight: 600;">
                        ${row.active_setpoint_rla !== null ? (row.active_setpoint_rla.toFixed(0) + ' %') : '--'}
                    </td>
                    <td style="padding: 8px 14px; color: #64748b; font-size: 12px; font-family: monospace;">${row.created_at || '--'}</td>
                `;
                tbody.appendChild(tr);
            });
            table.appendChild(tbody);
            tableWrap.appendChild(table);
            historySection.appendChild(tableWrap);
            page.appendChild(historySection);
        }
    }

    grid.appendChild(page);
}

// Fungsi Export Data Tabel Riwayat ke File CSV
function exportChillerHistoryTableToCsv() {
    const table = document.getElementById("chillerHistoryTable");
    if (!table) {
        alert("Tabel riwayat tidak ditemukan untuk diekspor.");
        return;
    }

    // Inisialisasi konten CSV dengan UTF-8 BOM agar Excel otomatis membaca encoding UTF-8 (simbol °C aman)
    let csvContent = "\uFEFF";
    const lines = [];

    // 1. Ambil Baris Header
    const thElements = table.querySelectorAll("thead tr th");
    if (thElements.length > 0) {
        const headerCols = Array.from(thElements).map(th => {
            let text = th.textContent.trim().replace(/"/g, '""');
            return '"' + text + '"';
        });
        lines.push(headerCols.join(";"));
    } else {
        lines.push('"Timestamp";"Chiller";"Setpoint (SP)";"Active Setpoint RLA";"Created At"');
    }

    // 2. Ambil Baris Data Body
    const trElements = table.querySelectorAll("tbody tr");
    trElements.forEach(tr => {
        const tdElements = tr.querySelectorAll("td");
        if (tdElements.length === 0) return;
        const rowCols = Array.from(tdElements).map(td => {
            let text = td.textContent.trim().replace(/"/g, '""');
            return '"' + text + '"';
        });
        lines.push(rowCols.join(";"));
    });

    if (lines.length <= 1) {
        alert("Tidak ada data riwayat untuk diekspor.");
        return;
    }

    // Gabungkan baris-baris dengan pemisah baris baru
    csvContent += lines.join("\r\n");

    // 3. Trigger Download Blob CSV
    const blob = new Blob([csvContent], { type: "text/csv;charset=utf-8;" });
    const url = URL.createObjectURL(blob);
    const link = document.createElement("a");
    link.href = url;
    link.download = "chiller_setpoint_log.csv";
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
    URL.revokeObjectURL(url);
}

/* =========================================================
   MAIN DASHBOARD
   ========================================================= */

function escapeHtml(str) {
    if (str == null) return "";
    return String(str)
        .replace(/&/g, "&amp;")
        .replace(/</g, "&lt;")
        .replace(/>/g, "&gt;")
        .replace(/"/g, "&quot;")
        .replace(/'/g, "&#39;");
}

function showAllIssuesModal(issues) {
    const existing = document.getElementById("allIssuesModal");
    if (existing) existing.remove();

    const overlay = document.createElement("div");
    overlay.id = "allIssuesModal";
    overlay.className = "issues-modal-overlay";

    const modal = document.createElement("div");
    modal.className = "issues-modal";

    modal.innerHTML = `
        <div class="issues-modal-head">
            <div class="issues-modal-title">
                Needs Attention (${issues.length})
            </div>
            <button class="issues-modal-close" aria-label="Close">&times;</button>
        </div>
        <div class="issues-modal-body">
            ${issues.map(item => {
                const isCrit = item.severity === "critical";
                return `
                    <div class="attn-item is-modal-item" data-target="${escapeHtml(item.target)}" data-filter="${escapeHtml(item.filter || '')}">
                        <div class="attn-dot ${isCrit ? 'r' : 'y'}"></div>
                        <div class="attn-info">
                            <div class="attn-name">${escapeHtml(item.equipment)} · ${escapeHtml(item.value)}</div>
                            <div class="attn-desc">${escapeHtml(item.reason)}</div>
                        </div>
                        <div class="attn-time" style="color:#60a5fa;font-weight:600;">Inspect &rarr;</div>
                    </div>
                `;
            }).join("")}
        </div>
    `;

    overlay.appendChild(modal);

    const close = () => overlay.remove();
    overlay.onclick = (e) => { if (e.target === overlay) close(); };
    modal.querySelector(".issues-modal-close").onclick = close;

    modal.querySelectorAll(".is-modal-item").forEach(el => {
        el.onclick = () => {
            const target = el.dataset.target;
            const filter = el.dataset.filter;
            close();
            if (target) navigateTo(target, filter || "");
        };
    });

    document.body.appendChild(overlay);
}

function buildMainDesktopDashboard(d) {
    const page = document.createElement("div");
    page.className = "main-dashboard desktop-only";

    const now = new Date();
    const timeStr = String(now.getHours()).padStart(2, '0') + ":" + String(now.getMinutes()).padStart(2, '0');

    // 1. Status Banner
    const src = d.sourceStatus || {};
    const anyEquipLoaded = !!(src.AHU || src.CHILLER || src.CT || src.CCP || src.CHWP || src.EF || src.G8);
    const allEquipFailed = !anyEquipLoaded;
    const isPartial = anyEquipLoaded && (!src.AHU || !src.CHILLER || !src.CT || !src.CCP || !src.CHWP || !src.EF || !src.G8 || !src.ALARM);

    const isCrit = d.totalCritical > 0;
    const isWarn = !isCrit && d.totalWarning > 0;
    const bannerClass = allEquipFailed
        ? "is-empty"
        : (isCrit ? "is-crit" : (isWarn ? "is-warn" : "is-normal"));
    const bannerTitle = allEquipFailed
        ? "Telemetry data unavailable"
        : (isCrit
            ? "Operating with critical issues"
            : (isWarn ? "Operating with warnings" : "All systems operational"));
    const bannerSub = allEquipFailed
        ? "Could not retrieve system telemetry."
        : (isCrit
            ? `${d.totalCritical} critical alert(s) across systems — immediate action required.${isPartial ? ' (partial data)' : ''}`
            : (isWarn
                ? `No critical issue. ${d.totalWarning} warnings active across all systems — no immediate action required.${isPartial ? ' (partial data)' : ''}`
                : (d.totalUnknown > 0
                    ? `No critical issue or warning. ${d.totalNormal} units normal, ${d.totalUnknown} unknown/stale.${isPartial ? ' (partial data)' : ''}`
                    : `No critical issue or warning. All ${d.totalEquip} units operating within normal target ranges.${isPartial ? ' (partial data)' : ''}`)));

    const banner = document.createElement("div");
    banner.className = "status-banner " + bannerClass;
    banner.innerHTML = `
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"></path>
            <line x1="12" y1="9" x2="12" y2="13"></line>
            <line x1="12" y1="17" x2="12.01" y2="17"></line>
        </svg>
        <div class="banner-text">
            <div class="banner-title">${bannerTitle}</div>
            <div class="banner-sub">${bannerSub}</div>
        </div>
        <span class="banner-time">${timeStr}</span>
    `;
    page.appendChild(banner);

    // 2. KPI Row (5 boxes normally; 6 boxes if unknown/stale units exist)
    const kpiRow = document.createElement("div");
    kpiRow.className = "kpi-row";
    kpiRow.innerHTML = `
        <div class="kpi red">
            <div class="kpi-val">${d.totalCritical}</div>
            <div class="kpi-label">Critical</div>
        </div>
        <div class="kpi yellow">
            <div class="kpi-val">${d.totalWarning}</div>
            <div class="kpi-label">Warning</div>
        </div>
        <div class="kpi">
            <div class="kpi-val">${d.totalNormal}</div>
            <div class="kpi-label">Normal</div>
        </div>
        <div class="kpi">
            <div class="kpi-val" style="color:#ef4444">${d.totalStopped}</div>
            <div class="kpi-label">Stopped</div>
        </div>
        ${d.totalUnknown > 0 ? `
        <div class="kpi unknown" style="background:#1f2328; border-color:#30363d">
            <div class="kpi-val" style="color:#8b949e">${d.totalUnknown}</div>
            <div class="kpi-label">Unknown</div>
        </div>` : ''}
        <div class="kpi">
            <div class="kpi-val">${d.totalEquip}</div>
            <div class="kpi-label">Total units</div>
        </div>
    `;
    page.appendChild(kpiRow);

    // 3. Content Row (Left Systems + Right Attention & Energy)
    const contentRow = document.createElement("div");
    contentRow.className = "content-row";

    // LEFT COLUMN: Systems
    const sysCol = document.createElement("div");
    sysCol.className = "systems-col";

    // --- Section 1: Air Handling & Ventilation ---
    const sec1Label = document.createElement("div");
    sec1Label.className = "section-label";
    sec1Label.textContent = "Air handling & ventilation";
    sysCol.appendChild(sec1Label);

    const grid1 = document.createElement("div");
    grid1.className = "sys-grid";

    // Card 1: AHU
    const ahuCard = document.createElement("div");
    ahuCard.className = "scard";
    ahuCard.onclick = () => navigateTo("AHU", "");
    const ahuLoaded = !!d.sourceStatus?.AHU;
    const ahuTotal = ahuLoaded ? d.ahuUnits.length : "-";
    const ahuOn = ahuLoaded ? d.ahuOps.on : "-";
    const ahuGPct = (ahuLoaded && ahuTotal > 0) ? Math.round((d.ahuCounts.normal / ahuTotal) * 100) : 0;
    const ahuYPct = (ahuLoaded && ahuTotal > 0) ? Math.round((d.ahuCounts.warning / ahuTotal) * 100) : 0;
    const ahuRPct = (ahuLoaded && ahuTotal > 0) ? Math.round((d.ahuCounts.critical / ahuTotal) * 100) : 0;
    const ahuSample = (d.ahuUnits || []).find(u => u.temp_min != null && u.temp_max != null);
    const ahuTarget = ahuSample ? `target ${ahuSample.temp_min}–${ahuSample.temp_max} °C` : "";
    ahuCard.innerHTML = `
        <div class="scard-head">
            <span class="scard-name">Air handling unit (AHU)</span>
            <span class="scard-badge">${ahuLoaded ? ahuTotal + ' units' : '-'}</span>
        </div>
        <div class="scard-num">${ahuOn} <span class="scard-total">/ ${ahuTotal}</span></div>
        <div class="scard-sub">Avg ${d.ahuAvgTemp !== "-" ? d.ahuAvgTemp + " °C" : "-"}${ahuTarget ? ' · ' + ahuTarget : ''}</div>
        <div class="bar-wrap">
            <div class="bar-g" style="width:${ahuGPct}%"></div>
            <div class="bar-y" style="width:${ahuYPct}%"></div>
            <div class="bar-r" style="width:${ahuRPct}%"></div>
        </div>
        <div class="scard-footer">
            ${ahuLoaded ? (d.ahuCounts.warning > 0 ? `<span class="warn-tag">${d.ahuCounts.warning} warning</span>` : (d.ahuCounts.critical > 0 ? `<span class="crit-tag">${d.ahuCounts.critical} critical</span>` : `<span class="ok-tag">All healthy</span>`)) + ` · <span class="stop-tag">${d.ahuOps.off} standby</span>` : '-'}
        </div>
    `;
    grid1.appendChild(ahuCard);

    // Card 2: Exhaust Fan
    const efCard = document.createElement("div");
    efCard.className = "scard";
    efCard.onclick = () => navigateTo("EXHAUST_FAN", "");
    const efLoaded = !!d.sourceStatus?.EF;
    const efTotal = efLoaded ? d.efTotal.length : "-";
    const efRun = efLoaded ? d.efRun : "-";
    const efGPct = (efLoaded && efTotal > 0) ? Math.round((d.efRun / efTotal) * 100) : 0;
    const efUnk = efLoaded ? (d.efUnk || 0) : 0;
    const efFooter = efLoaded
        ? ((d.efCrit || 0) > 0
            ? `<span class="crit-tag" style="color:#ef4444">${d.efCrit} critical alert(s)</span>${(d.efStop || 0) > 0 ? ` · ${d.efStop} standby/PM` : ''}`
            : (efUnk > 0
                ? `<span class="unknown-tag" style="color:#8b949e">${efUnk} unknown/stale</span>${(d.efStop || 0) > 0 ? ` · ${d.efStop} standby/PM` : ''}`
                : `<span class="ok-tag">All healthy</span>${(d.efStop || 0) > 0 ? ` · ${d.efStop} scheduled standby` : ''}`))
        : '-';
    efCard.innerHTML = `
        <div class="scard-head">
            <span class="scard-name">Exhaust fan (EF)</span>
            <span class="scard-badge">${efLoaded ? efTotal + ' fans' : '-'}</span>
        </div>
        <div class="scard-num">${efRun} <span class="scard-total">/ ${efTotal}</span></div>
        <div class="scard-sub">All panels monitored via Modbus</div>
        <div class="bar-wrap"><div class="bar-g" style="width:${efGPct}%"></div></div>
        <div class="scard-footer">${efFooter}</div>
    `;
    grid1.appendChild(efCard);

    // Card 3: AHU / EF G8 building
    const g8Card = document.createElement("div");
    g8Card.className = "scard";
    g8Card.onclick = () => navigateTo("AHU_G8", "");
    const g8Loaded = !!d.sourceStatus?.G8;
    const g8Total = g8Loaded ? 8 : "-";
    const g8Norm = g8Loaded ? (d.g8Counts.normal ?? 0) : "-";
    const g8GPct = g8Loaded ? Math.round((g8Norm / 8) * 100) : 0;
    const g8YPct = g8Loaded ? Math.round((d.g8Counts.warning / 8) * 100) : 0;
    const g8RPct = g8Loaded ? Math.round((d.g8Counts.critical / 8) * 100) : 0;
    const g8Unk = g8Loaded ? (d.g8Counts.unknown || 0) : 0;
    const g8WarnText = g8Loaded
        ? (d.g8Warnings.length > 0
            ? `<span class="warn-tag">${d.g8Counts.warning} warning</span> · ${escapeHtml(d.g8Warnings[0].name)} ${escapeHtml(d.g8Warnings[0].reason)}`
            : (g8Unk > 0
                ? `<span class="unknown-tag" style="color:#8b949e">${g8Unk} unknown/stale</span>`
                : `<span class="ok-tag">All healthy</span> · normal`))
        : '-';
    g8Card.innerHTML = `
        <div class="scard-head">
            <span class="scard-name">AHU / EF G8 building</span>
            <span class="scard-badge">${g8Loaded ? '8 units' : '-'}</span>
        </div>
        <div class="scard-num">${g8Norm} <span class="scard-total">/ ${g8Total}</span></div>
        <div class="scard-sub">AHU 94–97 + EF 58–61</div>
        <div class="bar-wrap">
            <div class="bar-g" style="width:${g8GPct}%"></div>
            <div class="bar-y" style="width:${g8YPct}%"></div>
            <div class="bar-r" style="width:${g8RPct}%"></div>
        </div>
        <div class="scard-footer">${g8WarnText}</div>
    `;
    grid1.appendChild(g8Card);
    sysCol.appendChild(grid1);

    // --- Section 2: Central Chilled Water Plant (HVAC SC) ---
    const sec2Label = document.createElement("div");
    sec2Label.className = "section-label";
    sec2Label.textContent = "Central chilled water plant (HVAC SC)";
    sysCol.appendChild(sec2Label);

    const grid2 = document.createElement("div");
    grid2.className = "sys-grid";

    // Card 4: Chiller Plant
    const chillerCard = document.createElement("div");
    chillerCard.className = "scard";
    chillerCard.onclick = () => navigateTo("CHILLER");
    const chillLoaded = !!d.sourceStatus?.CHILLER;
    const chillTotal = chillLoaded ? d.chillers.length : "-";
    const cNorm = chillLoaded ? d.hscCat.CHILLER.norm : "-";
    const cWarn = chillLoaded ? d.hscCat.CHILLER.warn : 0;
    const cCrit = chillLoaded ? d.hscCat.CHILLER.crit : 0;
    const cOn = chillLoaded ? d.hscCat.CHILLER.on : "-";
    const cGPct = (chillLoaded && chillTotal > 0) ? Math.round((cNorm / chillTotal) * 100) : 0;
    const cYPct = (chillLoaded && chillTotal > 0) ? Math.round((cWarn / chillTotal) * 100) : 0;
    const cRPct = (chillLoaded && chillTotal > 0) ? Math.round((cCrit / chillTotal) * 100) : 0;
    const chillSample = (d.chillers || []).find(c => c.cond_entering_temp_max != null || c.evap_leaving_temp_max != null);
    const chillLimitText = chillSample ? `CE ≤ ${(chillSample.cond_entering_temp_max || 32.0).toFixed(1)} °C · EL ≤ ${(chillSample.evap_leaving_temp_max || 12.0).toFixed(1)} °C` : "";
    chillerCard.innerHTML = `
        <div class="scard-head">
            <span class="scard-name">Chiller plant</span>
            <span class="scard-badge">${chillLoaded ? chillTotal + ' units' : '-'}</span>
        </div>
        <div class="scard-num">${cOn} <span class="scard-total">/ ${chillTotal}</span></div>
        <div class="scard-sub">${chillLoaded ? (chillLimitText || "CE/EL within bounds") : "-"}</div>
        <div class="bar-wrap">
            <div class="bar-g" style="width:${cGPct}%"></div>
            <div class="bar-y" style="width:${cYPct}%"></div>
            <div class="bar-r" style="width:${cRPct}%"></div>
        </div>
        <div class="scard-footer">
            ${chillLoaded ? (cWarn > 0 ? `<span class="warn-tag">${cWarn} warning</span>` : (cCrit > 0 ? `<span class="crit-tag">${cCrit} critical</span>` : `<span class="ok-tag">All normal</span>`)) + ` · <span class="stop-tag">${d.hscCat.CHILLER.off} stopped</span>` : '-'}
        </div>
    `;
    grid2.appendChild(chillerCard);

    // Card 5: Cooling Tower (CT)
    const ctCard = document.createElement("div");
    ctCard.className = "scard";
    ctCard.onclick = () => navigateTo("CT");
    const ctLoaded = !!d.sourceStatus?.CT;
    const ctTotal = ctLoaded ? d.cts.length : "-";
    const ctNorm = ctLoaded ? d.hscCat.CT.norm : "-";
    const ctWarn = ctLoaded ? d.hscCat.CT.warn : 0;
    const ctCrit = ctLoaded ? d.hscCat.CT.crit : 0;
    const ctOn = ctLoaded ? d.hscCat.CT.on : "-";
    const ctGPct = (ctLoaded && ctTotal > 0) ? Math.round((ctNorm / ctTotal) * 100) : 0;
    const ctYPct = (ctLoaded && ctTotal > 0) ? Math.round((ctWarn / ctTotal) * 100) : 0;
    const ctSample = (d.cts || []).find(c => c.return_temp_max != null);
    const ctLimitText = ctSample ? `limit ≤ ${ctSample.return_temp_max.toFixed(1)} °C` : "";
    ctCard.innerHTML = `
        <div class="scard-head">
            <span class="scard-name">Cooling tower (CT)</span>
            <span class="scard-badge">${ctLoaded ? ctTotal + ' cells' : '-'}</span>
        </div>
        <div class="scard-num">${ctOn} <span class="scard-total">/ ${ctTotal}</span></div>
        <div class="scard-sub">Avg ret ${d.ctAvgTemp !== "-" ? d.ctAvgTemp + " °C" : "-"}${ctLimitText ? ' · ' + ctLimitText : ''}</div>
        <div class="bar-wrap">
            <div class="bar-g" style="width:${ctGPct}%"></div>
            <div class="bar-y" style="width:${ctYPct}%"></div>
        </div>
        <div class="scard-footer">
            ${ctLoaded ? (ctWarn > 0 ? `<span class="warn-tag">${ctWarn} warning</span> · ret temp above threshold` : (ctCrit > 0 ? `<span class="crit-tag">${ctCrit} critical</span>` : `<span class="ok-tag">All normal</span> · within limits`)) : '-'}
        </div>
    `;
    grid2.appendChild(ctCard);

    // Card 6: Condenser Pump (CCP)
    const ccpCard = document.createElement("div");
    ccpCard.className = "scard";
    ccpCard.onclick = () => navigateTo("CCP");
    const ccpLoaded = !!d.sourceStatus?.CCP;
    const ccpTotal = ccpLoaded ? d.ccpCount : "-";
    const ccpCrit = ccpLoaded ? (d.ccpCrit || 0) : 0;
    const ccpWarn = ccpLoaded ? (d.ccpWarn || 0) : 0;
    const ccpNorm = ccpLoaded ? Math.max(0, d.ccpCount - (ccpCrit + ccpWarn)) : "-";
    const ccpOn = ccpLoaded ? d.hscCat.CCP.on : "-";
    const ccpGPct = (ccpLoaded && d.ccpCount > 0) ? Math.round((ccpNorm / d.ccpCount) * 100) : 0;
    const ccpYPct = (ccpLoaded && d.ccpCount > 0) ? Math.round((ccpWarn / d.ccpCount) * 100) : 0;
    const ccpRPct = (ccpLoaded && d.ccpCount > 0) ? Math.round((ccpCrit / d.ccpCount) * 100) : 0;
    /*
     * Main Dashboard average line. It is computed from RUN pumps with usable
     * VSD readings only; when none qualify, "—" is shown for both values
     * instead of 0.0. The note is a separate small line so the counts remain
     * readable on the narrow desktop cards.
     */
    const ccpSub = ccpLoaded
        ? (d.ccpAvgHz != null && d.ccpAvgA != null
            ? `Avg ${d.ccpAvgHz} Hz · current ${d.ccpAvgA} A`
            : `Avg — Hz · current — A`)
        : "-";
    const ccpNote = (ccpLoaded && d.ccpAvgNote)
        ? `<span class="scard-sub-note">${d.ccpAvgNote}</span>`
        : "";
    ccpCard.innerHTML = `
        <div class="scard-head">
            <span class="scard-name">Condenser pump (CCP)</span>
            <span class="scard-badge">${ccpLoaded ? ccpTotal + ' pumps' : '-'}</span>
        </div>
        <div class="scard-num">${ccpOn} <span class="scard-total">/ ${ccpTotal}</span></div>
        <div class="scard-sub${ccpNote ? ' has-note' : ''}">${ccpSub}${ccpNote}</div>
        <div class="bar-wrap">
            <div class="bar-g" style="width:${ccpGPct}%"></div>
            <div class="bar-y" style="width:${ccpYPct}%"></div>
            <div class="bar-r" style="width:${ccpRPct}%"></div>
        </div>
        <div class="scard-footer">${ccpLoaded ? (ccpCrit > 0 ? `<span class="crit-tag">${ccpCrit} alarm</span>` : (ccpWarn > 0 ? `<span class="warn-tag">${ccpWarn} warning</span>` : `<span class="ok-tag">All normal</span>`)) + ` · ${d.hscCat.CCP.off} standby rotation` : '-'}</div>
    `;
    grid2.appendChild(ccpCard);
    sysCol.appendChild(grid2);

    // --- Section 3: Environment & Operations ---
    const sec3Label = document.createElement("div");
    sec3Label.className = "section-label";
    sec3Label.textContent = "Environment & operations";
    sysCol.appendChild(sec3Label);

    const grid3 = document.createElement("div");
    grid3.className = "sys-grid";

    // Card 7: Room Temp & RH
    const roomCard = document.createElement("div");
    roomCard.className = "scard";
    roomCard.onclick = () => navigateTo("ROOM_TEMP_RH", "");
    const roomLoaded = !!d.sourceStatus?.ROOM_TEMP_RH;
    const roomTotal = roomLoaded ? d.rooms.length : "-";
    const roomNorm = roomLoaded ? Math.max(0, d.rooms.length - d.roomTotalWarn) : "-";
    const rGPct = (roomLoaded && roomTotal > 0) ? Math.round((roomNorm / roomTotal) * 100) : 0;
    const rYPct = (roomLoaded && roomTotal > 0) ? Math.round((d.roomTotalWarn / roomTotal) * 100) : 0;
    const roomSample = (d.rooms || []).find(r => r.temp_max != null || r.rh_max != null);
    const roomLimits = roomSample ? `limit ≤ ${roomSample.temp_max || 30} °C, ≤ ${roomSample.rh_max || 65}% RH` : "";
    const roomFooter = roomLoaded
        ? (d.roomTotalWarn > 0
            ? `<span class="warn-tag">${d.roomTotalWarn} ${d.roomRhWarn > 0 ? 'RH ' : ''}warning</span> · all temp normal`
            : `<span class="ok-tag">All normal</span> · compliant`)
        : '-';
    roomCard.innerHTML = `
        <div class="scard-head">
            <span class="scard-name">Room temp &amp; RH</span>
            <span class="scard-badge">${roomLoaded ? roomTotal + ' rooms' : '-'}</span>
        </div>
        <div class="scard-num">${roomNorm} <span class="scard-total">/ ${roomTotal}</span></div>
        <div class="scard-sub">Avg ${d.roomAvgTemp !== "-" ? d.roomAvgTemp + " °C" : "-"} · ${d.roomAvgRh !== "-" ? d.roomAvgRh + "% RH" : "-"}${roomLimits ? ' (' + roomLimits + ')' : ''}</div>
        <div class="bar-wrap">
            <div class="bar-g" style="width:${rGPct}%"></div>
            <div class="bar-y" style="width:${rYPct}%"></div>
        </div>
        <div class="scard-footer">${roomFooter}</div>
    `;
    grid3.appendChild(roomCard);

    // Card 8: Global Alarm System
    const alarmCard = document.createElement("div");
    alarmCard.className = "scard";
    alarmCard.onclick = () => navigateTo("ALARM", "");
    const alarmLoaded = !!d.sourceStatus?.ALARM;
    const alarmTotal = alarmLoaded ? d.activeTotal : "-";
    const isAlarmCrit = alarmLoaded && d.activeAlarms > 0;
    alarmCard.innerHTML = `
        <div class="scard-head">
            <span class="scard-name">Global alarm system</span>
            <span class="scard-badge">${alarmLoaded ? alarmTotal + ' active' : '-'}</span>
        </div>
        <div class="scard-num" style="color:${isAlarmCrit ? '#ef4444' : '#f59e0b'}">
            ${alarmTotal} <span class="scard-total" style="color:var(--text-secondary,#8b98a8);font-size:14px;font-weight:400">${alarmLoaded ? (isAlarmCrit ? 'alarms' : 'warnings') : 'events'}</span>
        </div>
        <div class="scard-sub">${alarmLoaded && typeof d.totalEvents === 'number' ? d.totalEvents.toLocaleString() + ' logged · lifecycle engine active' : '-'}</div>
        <div class="bar-wrap"><div class="${isAlarmCrit ? 'bar-r' : 'bar-y'}" style="width:${alarmLoaded ? 100 : 0}%"></div></div>
        <div class="scard-footer">${alarmLoaded ? (d.newIn24h + ' new in 24 h · ' + (d.activeAlarms === 0 ? 'no alarm state' : d.activeAlarms + ' critical alarms')) : '-'}</div>
    `;
    grid3.appendChild(alarmCard);

    // Card 9: Chilled Water Pump (CHWP)
    const chwpCard = document.createElement("div");
    chwpCard.className = "scard";
    chwpCard.onclick = () => navigateTo("CHWP");
    const chwpLoaded = !!d.sourceStatus?.CHWP;
    const chwpTotal = chwpLoaded ? d.chwpCount : "-";
    const chwpCrit = chwpLoaded ? (d.chwpCrit || 0) : 0;
    const chwpWarn = chwpLoaded ? (d.chwpWarn || 0) : 0;
    const chwpNorm = chwpLoaded ? Math.max(0, d.chwpCount - (chwpCrit + chwpWarn)) : "-";
    const chwpOn = chwpLoaded ? d.hscCat.CHWP.on : "-";
    const chwpGPct = (chwpLoaded && d.chwpCount > 0) ? Math.round((chwpNorm / d.chwpCount) * 100) : 0;
    const chwpYPct = (chwpLoaded && d.chwpCount > 0) ? Math.round((chwpWarn / d.chwpCount) * 100) : 0;
    const chwpRPct = (chwpLoaded && d.chwpCount > 0) ? Math.round((chwpCrit / d.chwpCount) * 100) : 0;
    /*
     * CHWP uses the same RUN-only, sanity-filtered stats as CCP. Four CHWP
     * units can be RUN while their VSD points all read 0; those are excluded
     * from both means and the note says how many actually reported.
     */
    const chwpSub = chwpLoaded
        ? (d.chwpAvgHz != null && d.chwpAvgA != null
            ? `Avg ${d.chwpAvgHz} Hz · current ${d.chwpAvgA} A`
            : `Avg — Hz · current — A`)
        : "-";
    const chwpNote = (chwpLoaded && d.chwpAvgNote)
        ? `<span class="scard-sub-note">${d.chwpAvgNote}</span>`
        : "";
    chwpCard.innerHTML = `
        <div class="scard-head">
            <span class="scard-name">Chilled water pump (CHWP)</span>
            <span class="scard-badge">${chwpLoaded ? chwpTotal + ' pumps' : '-'}</span>
        </div>
        <div class="scard-num">${chwpOn} <span class="scard-total">/ ${chwpTotal}</span></div>
        <div class="scard-sub${chwpNote ? ' has-note' : ''}">${chwpSub}${chwpNote}</div>
        <div class="bar-wrap">
            <div class="bar-g" style="width:${chwpGPct}%"></div>
            <div class="bar-y" style="width:${chwpYPct}%"></div>
            <div class="bar-r" style="width:${chwpRPct}%"></div>
        </div>
        <div class="scard-footer">${chwpLoaded ? (chwpCrit > 0 ? `<span class="crit-tag">${chwpCrit} alarm</span>` : (chwpWarn > 0 ? `<span class="warn-tag">${chwpWarn} warning</span>` : `<span class="ok-tag">All normal</span>`)) + ` · ${d.hscCat.CHWP.off} standby` : '-'}</div>
    `;
    grid3.appendChild(chwpCard);
    sysCol.appendChild(grid3);

    contentRow.appendChild(sysCol);

    // RIGHT COLUMN: Needs attention & Energy today
    const rightCol = document.createElement("div");
    rightCol.className = "right-col";

    // Card A: Needs Attention
    const attnCard = document.createElement("div");
    attnCard.className = "attn-card";

    const topIssues = d.issues.slice(0, 5);
    const serverTime = (allData.ALARM && allData.ALARM.server_time) || null;
    const serverEpoch = (allData.ALARM && allData.ALARM.server_epoch) || allData.alarmServerEpoch || null;
    const sourceTzOffset = (allData.ALARM && allData.ALARM.source_tz_offset) || allData.alarmSourceTzOffset || null;

    const itemsHtml = topIssues.length > 0
        ? topIssues.map((issue) => {
            const isCrit = issue.severity === "critical";
            const dotClass = isCrit ? "r" : "y";
            const timeTag = issue.raised_at
                ? formatRelativeTime(issue.raised_at, serverTime, serverEpoch, sourceTzOffset)
                : "live";
            return `
                <div class="attn-item" data-target="${escapeHtml(issue.target)}" data-filter="${escapeHtml(issue.filter || '')}">
                    <div class="attn-dot ${dotClass}"></div>
                    <div class="attn-info">
                        <div class="attn-name">${escapeHtml(issue.equipment)} · ${escapeHtml(issue.value)}</div>
                        <div class="attn-desc">${escapeHtml(issue.reason)}</div>
                    </div>
                    <div class="attn-time">${timeTag}</div>
                </div>
            `;
        }).join("")
        : `<div style="padding:16px 14px;color:#8b98a8;text-align:center;font-size:12px;">${anyEquipLoaded ? '✓ All systems healthy with no active warnings' : 'No issue data available'}</div>`;

    attnCard.innerHTML = `
        <div class="attn-head">
            <span>Needs attention</span>
            <span class="view-all" id="btnViewAllIssues">
                View all ${d.issues.length}
                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:middle;margin-left:2px"><line x1="7" y1="17" x2="17" y2="7"></line><polyline points="7 7 17 7 17 17"></polyline></svg>
            </span>
        </div>
        <div class="attn-list">${itemsHtml}</div>
    `;

    // Add click listeners to attention items
    attnCard.querySelectorAll(".attn-item").forEach(item => {
        item.onclick = () => {
            const target = item.dataset.target;
            const filter = item.dataset.filter;
            if (target) navigateTo(target, filter || "");
        };
    });

    const viewAllBtn = attnCard.querySelector("#btnViewAllIssues");
    if (viewAllBtn) {
        viewAllBtn.onclick = () => {
            navigateTo("ALARM", "");
        };
    }

    rightCol.appendChild(attnCard);

    // Card B: Daily Energy (7 Days) - H-1 Reporting
    const energyCard = document.createElement("div");
    energyCard.className = "energy-card";

    const energyLoaded = !!d.sourceStatus?.ENERGY_SUMMARY;
    const enSummary = d.energyData || {};
    const reportKwhNum = (energyLoaded && d.reportKwh != null) ? Math.round(d.reportKwh) : (energyLoaded && enSummary.report_kwh != null ? Math.round(enSummary.report_kwh) : null);
    const reportKwhVal = reportKwhNum != null ? reportKwhNum.toLocaleString() : '-';
    const isDown = d.diffKwh != null ? d.diffKwh <= 0 : false;
    const pct = d.pctChange != null ? Math.abs(d.pctChange).toFixed(1) : null;
    const pctSign = isDown ? '▼ -' : '▲ +';
    const pctClass = isDown ? 'is-down' : 'is-up';

    /* Daily history from API summary; no fabricated fallback */
    const dailyHistory = (Array.isArray(enSummary.daily_history) && enSummary.daily_history.length > 0)
        ? enSummary.daily_history
        : [];

    let peakDay = enSummary.peak_day;
    if (!peakDay && dailyHistory.length > 0) {
        let maxItem = dailyHistory[0];
        dailyHistory.forEach(item => { if (item.kwh > maxItem.kwh) maxItem = item; });
        peakDay = { date: maxItem.date, label: maxItem.label, kwh: maxItem.kwh };
    }

    let avgDaily = enSummary.avg_daily_kwh;
    if (!avgDaily && dailyHistory.length > 0) {
        const sum = dailyHistory.reduce((acc, cur) => acc + cur.kwh, 0);
        avgDaily = Math.round(sum / dailyHistory.length);
    }

    // Dynamic bar height — zero-based scale: height = value / peak * 100
    // This gives proportional heights: a day at 96% of peak shows as 96% tall,
    // not 38% (the old min-max formula with a forced 38% floor was misleading).
    const kwhValues = dailyHistory.map(item => item.kwh);
    const maxKwh = Math.max(...kwhValues) || 1;

    let barsHtml = '';
    if (dailyHistory.length === 0) {
        barsHtml = '<div style="padding:24px 10px;text-align:center;color:#8b98a8;font-size:12px;width:100%;">No energy history data available</div>';
    } else {
        dailyHistory.forEach(item => {
            const rawPct  = item.kwh > 0 ? (item.kwh / maxKwh) * 100 : 0;
            // 2 % minimum so a very-low bar is still visible; 0 kWh = hairline "no data"
            const heightPct = item.kwh > 0 ? Math.max(2, Math.round(rawPct)) : 2;
            const isZero    = item.kwh === 0;
            const isPeak    = peakDay && (item.date === peakDay.date || item.kwh === peakDay.kwh);
            const barClass  = 'daily-bar'
                + (item.is_latest ? ' is-latest' : '')
                + (isPeak         ? ' is-peak'   : '')
                + (isZero         ? ' is-zero'   : '');
            const dateNum  = item.date ? item.date.split('-')[2] : '';
            const titleTxt = `${item.label}: ${item.kwh > 0 ? Number(item.kwh).toLocaleString() + ' kWh' : 'No data'}`;

            barsHtml += `
                <div class="daily-col ${item.is_latest ? 'is-latest' : ''}"
                     title="${titleTxt}"
                     aria-label="${titleTxt}">
                    <div class="daily-bar-track">
                        <div class="${barClass}" style="height: ${heightPct}%;"></div>
                    </div>
                    <div class="daily-label">
                        <span class="daily-short">${item.short_day || ''}</span>
                        <span class="daily-date">${dateNum}</span>
                    </div>
                </div>
            `;
        });
    }

    const shortDate = value => value ? value.slice(5).replace('-', '/') : '';
    const reportDateLabel = shortDate(enSummary.report_date);
    const reportDayLabel = enSummary.report_date
        ? (enSummary.is_yesterday ? 'Yesterday' : 'Last day')
        : 'No data';
    const prevDateLabel = shortDate(enSummary.prev_date);

    const pctHtml = (pct != null && prevDateLabel)
        ? `<div class="energy-pct ${pctClass}">
                ${pctSign}${pct}% vs ${prevDateLabel}
            </div>`
        : '';

    energyCard.innerHTML = `
        <div class="energy-head">
            <span>Daily energy (7 days)</span>
            <span class="energy-link" id="btnEnergyDetails">
                Details
                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:middle;margin-left:2px"><line x1="7" y1="17" x2="17" y2="7"></line><polyline points="7 7 17 7 17 17"></polyline></svg>
            </span>
        </div>
        <div class="energy-avail-note">Energy data: CT and pumps (CCP, CHWP) only.</div>
        <div class="energy-top">
            <div>
                <div class="energy-val"><b>${reportKwhVal}</b> <span class="energy-unit">kWh</span></div>
                <div class="energy-sub">${reportDayLabel}${reportDateLabel ? ' &middot; ' + reportDateLabel : ''}</div>
            </div>
            ${pctHtml}
        </div>
        <div class="daily-chart-wrap">
            <div class="daily-chart-grid">
                ${barsHtml}
            </div>
        </div>
        <div class="energy-stats">
            <div class="stat-box">
                <span class="stat-box-lbl">Peak day</span>
                <span class="stat-box-val"><b>${peakDay ? Number(Math.round(peakDay.kwh)).toLocaleString() + ' kWh' : '-'}</b> <span class="stat-box-sub">${peakDay ? peakDay.label : ''}</span></span>
            </div>
            <div class="stat-box">
                <span class="stat-box-lbl">Daily average</span>
                <span class="stat-box-val"><b>${avgDaily ? Number(Math.round(avgDaily)).toLocaleString() + ' kWh' : '-'}</b> <span class="stat-box-sub">${avgDaily ? '/ day' : ''}</span></span>
            </div>
        </div>
    `;

    const energyDetailsBtn = energyCard.querySelector("#btnEnergyDetails");
    if (energyDetailsBtn) {
        energyDetailsBtn.onclick = () => navigateTo("ENERGY", "");
    }

    rightCol.appendChild(energyCard);
    contentRow.appendChild(rightCol);

    page.appendChild(contentRow);

    // 4. Desktop Footer
    const deskFooter = document.createElement("div");
    deskFooter.className = "desk-footer";
    const appVer = window.APP_VERSION || {};
    deskFooter.innerHTML = `
        <span>DB update ${latestDbUpdate()}</span>
        <span>Version ${appVer.short || 'a71be35'}</span>
        <span>master ${appVer.time ? '· ' + appVer.time : ''}</span>
        <span style="margin-left:auto"><span class="live-dot"></span> Online</span>
    `;
    page.appendChild(deskFooter);

    return page;
}

function buildMainMobileDashboard(d) {
    const wrap = document.createElement("div");
    wrap.className = "main-dashboard-mobile mobile-only";

    const now = new Date();
    const timeStr = String(now.getHours()).padStart(2, '0') + ":" + String(now.getMinutes()).padStart(2, '0');

    // 1. Mobile Header: "Overview" + "● Live · HH:mm"
    const head = document.createElement("div");
    head.className = "mob-head";
    head.innerHTML = `
        <h1 class="mob-head-title">Overview</h1>
        <div class="mob-live-badge">
            <span class="mob-live-dot"></span>
            <span class="mob-live-text">Live &middot; ${timeStr}</span>
        </div>
    `;
    wrap.appendChild(head);

    // 2. Hero Status Banner
    const src = d.sourceStatus || {};
    const anyEquipLoaded = !!(src.AHU || src.CHILLER || src.CT || src.CCP || src.CHWP || src.EF || src.G8);
    const allEquipFailed = !anyEquipLoaded;
    const isPartial = anyEquipLoaded && (!src.AHU || !src.CHILLER || !src.CT || !src.CCP || !src.CHWP || !src.EF || !src.G8 || !src.ALARM);

    const totalWarn = d.totalWarning;
    const totalCrit = d.totalCritical;
    const hasCrit = totalCrit > 0;
    const hasWarn = !hasCrit && totalWarn > 0;
    const bannerState = allEquipFailed
        ? 'is-empty'
        : (hasCrit ? 'is-crit' : (hasWarn ? 'is-warn' : 'is-norm'));
    const bannerIcon = allEquipFailed
        ? '—'
        : (hasCrit ? '✕' : (hasWarn ? '⚠' : '✓'));
    const bannerTitle = allEquipFailed
        ? 'Telemetry data unavailable'
        : (hasCrit 
            ? 'Operating with critical issues' 
            : (hasWarn ? 'Operating with warnings' : 'All systems normal'));
    const bannerSubtitle = allEquipFailed
        ? 'Could not retrieve system telemetry.'
        : (hasCrit 
            ? `${totalCrit} critical unit${totalCrit > 1 ? 's' : ''} require immediate attention.${isPartial ? ' (partial data)' : ''}`
            : (hasWarn
                ? `No critical issue. ${totalWarn} units need a look.${isPartial ? ' (partial data)' : ''}`
                : (d.totalUnknown > 0
                    ? `No critical issue or warning. ${d.totalNormal} units normal, ${d.totalUnknown} unknown/stale.${isPartial ? ' (partial data)' : ''}`
                    : `All ${d.totalEquip} monitored units operating within limits.${isPartial ? ' (partial data)' : ''}`)));

    const banner = document.createElement("div");
    banner.className = `mob-hero-banner ${bannerState}`;
    banner.innerHTML = `
        <div class="mob-hero-icon">${bannerIcon}</div>
        <div class="mob-hero-body">
            <div class="mob-hero-title">${bannerTitle}</div>
            <div class="mob-hero-sub">${bannerSubtitle}</div>
        </div>
    `;
    wrap.appendChild(banner);

    // 3. 2x2 KPI Grid
    const kpiGrid = document.createElement("div");
    kpiGrid.className = "mob-kpi-grid";
    kpiGrid.innerHTML = `
        <div class="mob-kpi-card is-crit" onclick="navigateTo('ALARM')">
            <div class="mob-kpi-num">${d.totalCritical}</div>
            <div class="mob-kpi-label">CRITICAL</div>
        </div>
        <div class="mob-kpi-card is-warn" onclick="navigateTo('AHU')">
            <div class="mob-kpi-num">${d.totalWarning}</div>
            <div class="mob-kpi-label">WARNING</div>
        </div>
        <div class="mob-kpi-card is-stopped" onclick="navigateTo('EXHAUST_FAN')">
            <div class="mob-kpi-num">${d.totalStopped}</div>
            <div class="mob-kpi-label">STOPPED</div>
        </div>
        <div class="mob-kpi-card is-alarm" onclick="navigateTo('ALARM')">
            <div class="mob-kpi-num">${d.activeAlarms}</div>
            <div class="mob-kpi-label">ACTIVE ALARMS</div>
        </div>
    `;
    wrap.appendChild(kpiGrid);

    // 4. NEEDS ATTENTION Section
    const naWrap = document.createElement("div");
    naWrap.className = "mob-section";
    const naHead = document.createElement("div");
    naHead.className = "mob-sec-head";
    naHead.innerHTML = `
        <span class="mob-sec-title">NEEDS ATTENTION</span>
        <a class="mob-sec-link" href="javascript:void(0)" onclick="navigateTo('ALARM')">View all</a>
    `;
    naWrap.appendChild(naHead);

    const issuesCard = document.createElement("div");
    issuesCard.className = "mob-card-list";

    const displayIssues = (d.issues || []).slice(0, 4);
    const serverTime = (allData.ALARM && allData.ALARM.server_time) || null;
    const serverEpoch = (allData.ALARM && allData.ALARM.server_epoch) || allData.alarmServerEpoch || null;
    const sourceTzOffset = (allData.ALARM && allData.ALARM.source_tz_offset) || allData.alarmSourceTzOffset || null;
    if (displayIssues.length === 0) {
        issuesCard.innerHTML = `
            <div class="mob-issue-item mob-empty-clean">
                <span style="color: ${anyEquipLoaded ? '#4ade80' : '#8b98a8'}; font-size: 14px; font-weight: bold;">${anyEquipLoaded ? '✓' : '—'}</span>
                <span style="color: #8b98a8; font-size: 12px;">${anyEquipLoaded ? 'All systems healthy with no active warnings' : 'No issue data available'}</span>
            </div>
        `;
    } else {
        displayIssues.forEach((issue) => {
            const isCrit = issue.severity === 'critical';
            const icon = isCrit ? '✕' : '⚠';
            const stateClass = isCrit ? 'is-crit' : 'is-warn';
            const timeTag = issue.raised_at
                ? formatRelativeTime(issue.raised_at, serverTime, serverEpoch, sourceTzOffset)
                : 'live';

            let titleText = `${issue.equipment} &middot; ${issue.value || issue.param}`;
            if (issue.reason && issue.reason.toLowerCase().includes('stop')) {
                titleText = `${issue.equipment} stopped`;
            }

            const item = document.createElement("div");
            item.className = "mob-issue-item";
            item.onclick = () => navigateTo(issue.target, issue.filter || "");
            item.innerHTML = `
                <div class="mob-issue-icon ${stateClass}">${icon}</div>
                <div class="mob-issue-info">
                    <div class="mob-issue-title">${titleText}</div>
                    <div class="mob-issue-desc">${issue.reason || issue.threshold || ''}</div>
                </div>
                <div class="mob-issue-time">${timeTag}</div>
            `;
            issuesCard.appendChild(item);
        });
    }
    naWrap.appendChild(issuesCard);
    wrap.appendChild(naWrap);

    // 5. SYSTEMS Section (2-Column Grid)
    const sysWrap = document.createElement("div");
    sysWrap.className = "mob-section";
    const sysHead = document.createElement("div");
    sysHead.className = "mob-sec-head";
    sysHead.innerHTML = `
        <span class="mob-sec-title">SYSTEMS</span>
        <span class="mob-sec-hint">tap to open</span>
    `;
    sysWrap.appendChild(sysHead);

    const sysGrid = document.createElement("div");
    sysGrid.className = "mob-systems-grid";

    // 1. Chiller (Modbus)
    const chillLoaded = !!d.sourceStatus?.CHILLER;
    const chillTotal = chillLoaded ? (d.chillers && d.chillers.length ? d.chillers.length : 0) : "-";
    const chillNorm = chillLoaded ? ((d.hscCat && d.hscCat.CHILLER) ? d.hscCat.CHILLER.norm : 0) : "-";
    const chillWarn = chillLoaded ? ((d.hscCat && d.hscCat.CHILLER) ? d.hscCat.CHILLER.warn : 0) : 0;
    const chillCrit = chillLoaded ? ((d.hscCat && d.hscCat.CHILLER) ? d.hscCat.CHILLER.crit : 0) : 0;
    const chillOn = chillLoaded ? ((d.hscCat && d.hscCat.CHILLER) ? d.hscCat.CHILLER.on : 0) : "-";
    const chillNormPct = (chillLoaded && chillTotal > 0) ? Math.min(100, Math.round((chillNorm / chillTotal) * 100)) : 0;
    const chillWarnPct = (chillLoaded && chillTotal > 0) ? Math.min(100 - chillNormPct, Math.round(((chillWarn + chillCrit) / chillTotal) * 100)) : 0;
    const chillSub = chillLoaded
        ? (chillCrit > 0
            ? `${chillCrit} critical`
            : (chillWarn > 0 ? `${chillWarn} warning` : `${chillOn} running · CE/EL normal`))
        : "-";
    const catStat = key => {
        const isLoaded = !!d.sourceStatus?.[key];
        if (!isLoaded) {
            return { total: "-", norm: "-", crit: 0, warn: 0, normPct: 0, warnPct: 0, sub: "-" };
        }
        const c = (d.hscCat && d.hscCat[key]) ? d.hscCat[key] : { total: 0, crit: 0, warn: 0, norm: 0, on: 0, off: 0 };
        const total = c.total || 0;
        const bad = c.warn + c.crit;
        const normPct = total > 0 ? Math.min(100, Math.round((c.norm / total) * 100)) : 0;
        const warnPct = total > 0 ? Math.min(100 - normPct, Math.round((bad / total) * 100)) : 0;
        const sub = c.crit > 0
            ? `${c.crit} critical`
            : (c.warn > 0 ? `${c.warn} warning` : `All normal · ${c.on} running`);

        return { total, norm: c.norm, crit: c.crit, warn: c.warn, normPct, warnPct, sub };
    };

    const ctStat = catStat("CT");
    const ctTotal = ctStat.total;
    const ctNorm = ctStat.norm;
    const ctCrit = ctStat.crit;
    const ctNormPct = ctStat.normPct;
    const ctWarnPct = ctStat.warnPct;
    const ctSub = ctStat.sub;

    const ccpLoaded = !!d.sourceStatus?.CCP;
    const ccpTotal = ccpLoaded ? d.ccpCount : "-";
    const ccpCrit = ccpLoaded ? (d.ccpCrit || 0) : 0;
    const ccpWarn = ccpLoaded ? (d.ccpWarn || 0) : 0;
    const ccpNorm = ccpLoaded ? Math.max(0, d.ccpCount - (ccpCrit + ccpWarn)) : "-";
    const ccpNormPct = (ccpLoaded && d.ccpCount > 0) ? Math.round((ccpNorm / d.ccpCount) * 100) : 0;
    const ccpWarnPct = (ccpLoaded && d.ccpCount > 0) ? Math.round(((ccpWarn + ccpCrit) / d.ccpCount) * 100) : 0;
    const ccpSub = ccpLoaded
        ? (ccpCrit > 0
            ? `${ccpCrit} critical`
            : (ccpWarn > 0
                ? `${ccpWarn} warning`
                : (d.hscCat?.CCP?.on > 0 ? `All normal · ${d.hscCat.CCP.on} running` : 'All normal')))
        : "-";

    const chwpLoaded = !!d.sourceStatus?.CHWP;
    const chwpTotal = chwpLoaded ? d.chwpCount : "-";
    const chwpCrit = chwpLoaded ? (d.chwpCrit || 0) : 0;
    const chwpWarn = chwpLoaded ? (d.chwpWarn || 0) : 0;
    const chwpNorm = chwpLoaded ? Math.max(0, d.chwpCount - (chwpCrit + chwpWarn)) : "-";
    const chwpNormPct = (chwpLoaded && d.chwpCount > 0) ? Math.round((chwpNorm / d.chwpCount) * 100) : 0;
    const chwpWarnPct = (chwpLoaded && d.chwpCount > 0) ? Math.round(((chwpWarn + chwpCrit) / d.chwpCount) * 100) : 0;
    const chwpSub = chwpLoaded
        ? (chwpCrit > 0
            ? `${chwpCrit} critical`
            : (chwpWarn > 0
                ? `${chwpWarn} warning`
                : (d.hscCat?.CHWP?.on > 0 ? `All normal · ${d.hscCat.CHWP.on} running` : 'All normal')))
        : "-";

    // 3. AHU
    const ahuLoaded = !!d.sourceStatus?.AHU;
    const ahuTotal = ahuLoaded ? d.ahuUnits.length : "-";
    const ahuNorm = ahuLoaded ? d.ahuCounts.normal : "-";
    const ahuWarn = ahuLoaded ? d.ahuCounts.warning : 0;
    const ahuCrit = ahuLoaded ? d.ahuCounts.critical : 0;
    const ahuNormPct = (ahuLoaded && ahuTotal > 0) ? Math.min(100, Math.round((ahuNorm / ahuTotal) * 100)) : 0;
    const ahuWarnPct = (ahuLoaded && ahuTotal > 0) ? Math.min(100 - ahuNormPct, Math.round((ahuWarn / ahuTotal) * 100)) : 0;
    const ahuSub = ahuLoaded
        ? (ahuCrit > 0 ? `${ahuCrit} critical` : (ahuWarn > 0 ? `${ahuWarn} warning` : 'All normal'))
        : "-";

    // 4. Exhaust Fan
    const efLoaded = !!d.sourceStatus?.EF;
    const efTot = efLoaded ? d.efTotal.length : "-";
    const efRun = efLoaded ? d.efRun : "-";
    const efOff = efLoaded ? d.efOff : 0;
    const efCrit = efLoaded ? (d.efCrit || 0) : 0;
    const efStop = efLoaded ? (d.efStop || 0) : 0;
    const efRunPct = (efLoaded && efTot > 0) ? Math.min(100, Math.round((efRun / efTot) * 100)) : 0;
    const efOffPct = (efLoaded && efTot > 0) ? Math.min(100 - efRunPct, Math.round((efOff / efTot) * 100)) : 0;
    const efSub = efLoaded
        ? (efCrit > 0
            ? `${efCrit} critical${efStop > 0 ? ` · ${efStop} standby` : ''}`
            : (efStop > 0 ? `${efStop} standby` : 'All running'))
        : "-";

    // 5. AHU / EF G8
    const g8Loaded = !!d.sourceStatus?.G8;
    const g8Tot = g8Loaded ? 8 : "-";
    const g8Norm = g8Loaded ? d.g8Counts.normal : "-";
    const g8Warn = g8Loaded ? d.g8Counts.warning : 0;
    const g8NormPct = g8Loaded ? Math.min(100, Math.round((g8Norm / 8) * 100)) : 0;
    const g8WarnPct = g8Loaded ? Math.min(100 - g8NormPct, Math.round((g8Warn / 8) * 100)) : 0;
    const g8Sub = g8Loaded ? (g8Warn > 0 ? `${g8Warn} warning` : 'All normal') : "-";

    // 6. Room temp and RH
    const roomLoaded = !!d.sourceStatus?.ROOM_TEMP_RH;
    const roomTotal = roomLoaded ? (d.rooms && d.rooms.length ? d.rooms.length : 0) : "-";
    let sumT = 0, countT = 0, sumRh = 0, countRh = 0;
    (d.rooms || []).forEach(r => {
        if (typeof r.temp === 'number') { sumT += r.temp; countT++; }
        if (typeof r.rh === 'number') { sumRh += r.rh; countRh++; }
    });
    const avgT = (roomLoaded && countT > 0) ? (sumT / countT).toFixed(1) : "-";
    const avgRh = (roomLoaded && countRh > 0) ? Math.round(sumRh / countRh) : "-";
    const roomWarn = (roomLoaded && typeof d.roomTotalWarn === 'number') ? d.roomTotalWarn : 0;
    const roomNorm = roomLoaded ? Math.max(0, (d.rooms ? d.rooms.length : 0) - roomWarn) : "-";
    const roomNormPct = (roomLoaded && roomTotal > 0) ? Math.round((roomNorm / roomTotal) * 100) : 0;
    const roomWarnPct = (roomLoaded && roomTotal > 0) ? (100 - roomNormPct) : 0;
    const roomSub = roomLoaded
        ? (roomWarn > 0
            ? `${roomWarn} warning &middot; Avg ${avgT} &deg;C`
            : `Avg ${avgT !== '-' ? avgT + ' &deg;C' : '-'} &middot; ${avgRh !== '-' ? avgRh + '% RH' : '-'}`)
        : "-";

    // 7. Alarm System
    const alarmLoaded = !!d.sourceStatus?.ALARM;
    const alarmActive = (alarmLoaded && typeof d.activeAlarms === 'number') ? d.activeAlarms : 0;
    const alarmWarn = (alarmLoaded && typeof d.activeWarnings === 'number') ? d.activeWarnings : 0;
    const alarmTotal = alarmLoaded ? (typeof d.activeTotal === 'number' ? d.activeTotal : (alarmActive + alarmWarn)) : "-";
    const alarmSub = alarmLoaded
        ? `${d.newIn24h} new in 24 h &middot; ${alarmActive === 0 ? 'no alarms' : alarmActive + ' critical'}`
        : "-";
    const alarmBarClass = alarmLoaded ? (alarmActive > 0 ? 'is-red' : (alarmWarn > 0 ? 'is-amber' : 'is-green')) : '';

    // 8. Energy Overview
    const energyLoaded = !!d.sourceStatus?.ENERGY_SUMMARY;
    const enSummary = d.energyData || {};
    const enKwhVal = (energyLoaded && d.reportKwh != null) ? Math.round(d.reportKwh).toLocaleString() : '-';
    const enTrendSign = (d.diffKwh != null && d.diffKwh <= 0) ? '▼ -' : '▲ +';
    const hasComparison = energyLoaded && d.pctChange != null && d.diffKwh != null && enSummary.prev_date;
    const enTrendText = hasComparison
        ? `${enTrendSign}${Math.abs(d.pctChange).toFixed(1)}% vs prev day`
        : "-";

    sysGrid.innerHTML = `
        <!-- 1. Chiller -->
        <div class="mob-sys-card" onclick="navigateTo('CHILLER')">
            <div class="mob-sys-top">
                <span class="mob-sys-name">Chiller</span>
                <span class="mob-sys-arrow">&#x2197;</span>
            </div>
            <div class="mob-sys-val"><b>${chillNorm}</b> <span class="mob-sys-tot">/ ${chillTotal}</span></div>
            <div class="mob-sys-status">${chillSub}</div>
            <div class="mob-sys-bar">
                <div class="mob-bar-seg is-green" style="width: ${chillNormPct}%;"></div>
                ${chillWarnPct > 0 ? `<div class="mob-bar-seg ${chillCrit > 0 ? 'is-red' : 'is-amber'}" style="width: ${chillWarnPct}%;"></div>` : ''}
            </div>
        </div>

        <!-- 2b. Cooling Tower -->
        <div class="mob-sys-card" onclick="navigateTo('CT')">
            <div class="mob-sys-top">
                <span class="mob-sys-name">Cooling tower</span>
                <span class="mob-sys-arrow">&#x2197;</span>
            </div>
            <div class="mob-sys-val"><b>${ctNorm}</b> <span class="mob-sys-tot">/ ${ctTotal}</span></div>
            <div class="mob-sys-status">${ctSub}</div>
            <div class="mob-sys-bar">
                <div class="mob-bar-seg is-green" style="width: ${ctNormPct}%;"></div>
                ${ctWarnPct > 0 ? `<div class="mob-bar-seg ${ctCrit > 0 ? 'is-red' : 'is-amber'}" style="width: ${ctWarnPct}%;"></div>` : ''}
            </div>
        </div>

        <!-- 2c. Condenser Pump -->
        <div class="mob-sys-card" onclick="navigateTo('CCP')">
            <div class="mob-sys-top">
                <span class="mob-sys-name">Condenser pump</span>
                <span class="mob-sys-arrow">&#x2197;</span>
            </div>
            <div class="mob-sys-val"><b>${ccpNorm}</b> <span class="mob-sys-tot">/ ${ccpTotal}</span></div>
            <div class="mob-sys-status">${ccpSub}</div>
            <div class="mob-sys-bar">
                <div class="mob-bar-seg is-green" style="width: ${ccpNormPct}%;"></div>
                ${ccpWarnPct > 0 ? `<div class="mob-bar-seg ${ccpCrit > 0 ? 'is-red' : 'is-amber'}" style="width: ${ccpWarnPct}%;"></div>` : ''}
            </div>
        </div>

        <!-- 2d. Chilled Water Pump -->
        <div class="mob-sys-card" onclick="navigateTo('CHWP')">
            <div class="mob-sys-top">
                <span class="mob-sys-name">Chilled water pump</span>
                <span class="mob-sys-arrow">&#x2197;</span>
            </div>
            <div class="mob-sys-val"><b>${chwpNorm}</b> <span class="mob-sys-tot">/ ${chwpTotal}</span></div>
            <div class="mob-sys-status">${chwpSub}</div>
            <div class="mob-sys-bar">
                <div class="mob-bar-seg is-green" style="width: ${chwpNormPct}%;"></div>
                ${chwpWarnPct > 0 ? `<div class="mob-bar-seg ${chwpCrit > 0 ? 'is-red' : 'is-amber'}" style="width: ${chwpWarnPct}%;"></div>` : ''}
            </div>
        </div>

        <!-- 3. AHU -->
        <div class="mob-sys-card" onclick="navigateTo('AHU')">
            <div class="mob-sys-top">
                <span class="mob-sys-name">AHU</span>
                <span class="mob-sys-arrow">&#x2197;</span>
            </div>
            <div class="mob-sys-val"><b>${ahuNorm}</b> <span class="mob-sys-tot">/ ${ahuTotal}</span></div>
            <div class="mob-sys-status">${ahuSub}</div>
            <div class="mob-sys-bar">
                <div class="mob-bar-seg is-green" style="width: ${ahuNormPct}%;"></div>
                ${ahuWarnPct > 0 ? `<div class="mob-bar-seg is-amber" style="width: ${ahuWarnPct}%;"></div>` : ''}
            </div>
        </div>

        <!-- 4. Exhaust Fan -->
        <div class="mob-sys-card" onclick="navigateTo('EXHAUST_FAN')">
            <div class="mob-sys-top">
                <span class="mob-sys-name">Exhaust fan</span>
                <span class="mob-sys-arrow">&#x2197;</span>
            </div>
            <div class="mob-sys-val"><b>${efRun}</b> <span class="mob-sys-tot">/ ${efTot}</span></div>
            <div class="mob-sys-status">${efSub}</div>
            <div class="mob-sys-bar">
                <div class="mob-bar-seg is-green" style="width: ${efRunPct}%;"></div>
                ${efOffPct > 0 ? `<div class="mob-bar-seg is-red" style="width: ${efOffPct}%;"></div>` : ''}
            </div>
        </div>

        <!-- 5. AHU / EF G8 -->
        <div class="mob-sys-card" onclick="navigateTo('AHU_G8')">
            <div class="mob-sys-top">
                <span class="mob-sys-name">AHU / EF G8</span>
                <span class="mob-sys-arrow">&#x2197;</span>
            </div>
            <div class="mob-sys-val"><b>${g8Norm}</b> <span class="mob-sys-tot">/ ${g8Tot}</span></div>
            <div class="mob-sys-status">${g8Sub}</div>
            <div class="mob-sys-bar">
                <div class="mob-bar-seg is-green" style="width: ${g8NormPct}%;"></div>
                ${g8WarnPct > 0 ? `<div class="mob-bar-seg is-amber" style="width: ${g8WarnPct}%;"></div>` : ''}
            </div>
        </div>

        <!-- 6. Room temp and RH -->
        <div class="mob-sys-card" onclick="navigateTo('ROOM_TEMP_RH')">
            <div class="mob-sys-top">
                <span class="mob-sys-name">Room temp and RH</span>
                <span class="mob-sys-arrow">&#x2197;</span>
            </div>
            <div class="mob-sys-val"><b>${roomNorm}</b> <span class="mob-sys-tot">/ ${roomTotal}</span></div>
            <div class="mob-sys-status">${roomSub}</div>
            <div class="mob-sys-bar">
                <div class="mob-bar-seg is-green" style="width: ${roomNormPct}%;"></div>
                ${roomWarnPct > 0 ? `<div class="mob-bar-seg is-amber" style="width: ${roomWarnPct}%;"></div>` : ''}
            </div>
        </div>

        <!-- 7. Alarm -->
        <div class="mob-sys-card" onclick="navigateTo('ALARM')">
            <div class="mob-sys-top">
                <span class="mob-sys-name">Alarm</span>
                <span class="mob-sys-arrow">&#x2197;</span>
            </div>
            <div class="mob-sys-val"><b style="color:${alarmActive > 0 ? '#ef4444' : (alarmWarn > 0 ? '#f59e0b' : '#22c55e')}">${alarmTotal}</b> <span class="mob-sys-tot">active</span></div>
            <div class="mob-sys-status">${alarmSub}</div>
            <div class="mob-sys-bar">
                <div class="mob-bar-seg ${alarmBarClass}" style="width: 100%;"></div>
            </div>
        </div>

        <!-- 8. Energy -->
        <div class="mob-sys-card" onclick="navigateTo('ENERGY')">
            <div class="mob-sys-top">
                <span class="mob-sys-name">Energy</span>
                <span class="mob-sys-arrow">&#x2197;</span>
            </div>
            <div class="mob-sys-val"><b>${enKwhVal}</b> <span class="mob-sys-tot">kWh</span></div>
            <div class="mob-sys-status">${enTrendText}</div>
            <div class="mob-sys-bar">
                <div class="mob-bar-seg is-green" style="width: 100%;"></div>
            </div>
        </div>
    `;
    sysWrap.appendChild(sysGrid);
    wrap.appendChild(sysWrap);

    // Short energy availability note (CT and pumps only).
    const energyNote = document.createElement("div");
    energyNote.className = "mob-energy-scope-note";
    energyNote.style.cssText = "margin:8px 16px 0;font-size:11px;color:#8b98a8;";
    energyNote.textContent = "Energy: CT and pumps only";
    wrap.appendChild(energyNote);

    // 6. DAILY ENERGY (7 DAYS) Section
    const enWrap = document.createElement("div");
    enWrap.className = "mob-section";
    const enHead = document.createElement("div");
    enHead.className = "mob-sec-head";
    enHead.innerHTML = `
        <span class="mob-sec-title">DAILY ENERGY (7 DAYS)</span>
        <a class="mob-sec-link" href="javascript:void(0)" onclick="navigateTo('ENERGY')">Details</a>
    `;
    enWrap.appendChild(enHead);

    const energyCard = document.createElement("div");
    energyCard.className = "mob-energy-card";

    const reportKwhNum = (energyLoaded && d.reportKwh != null) ? Math.round(d.reportKwh) : (energyLoaded && enSummary.report_kwh != null ? Math.round(enSummary.report_kwh) : null);
    const reportKwhVal = reportKwhNum != null ? reportKwhNum.toLocaleString() : '-';
    const isDown = d.diffKwh != null ? d.diffKwh <= 0 : false;
    const pct = d.pctChange != null ? Math.abs(d.pctChange).toFixed(1) : null;
    const pctSign = isDown ? '▼ -' : '▲ +';
    const pctClass = isDown ? 'is-down' : 'is-up';

    /* Daily history from API summary; no fabricated fallback */
    const dailyHistory = (Array.isArray(enSummary.daily_history) && enSummary.daily_history.length > 0)
        ? enSummary.daily_history
        : [];

    let peakDay = enSummary.peak_day;
    if (!peakDay && dailyHistory.length > 0) {
        let maxItem = dailyHistory[0];
        dailyHistory.forEach(item => { if (item.kwh > maxItem.kwh) maxItem = item; });
        peakDay = { date: maxItem.date, label: maxItem.label, kwh: maxItem.kwh };
    }

    let avgDaily = enSummary.avg_daily_kwh;
    if (!avgDaily && dailyHistory.length > 0) {
        const sum = dailyHistory.reduce((acc, cur) => acc + cur.kwh, 0);
        avgDaily = Math.round(sum / dailyHistory.length);
    }

    // Dynamic bar height — zero-based scale: height = value / peak * 100
    // Mobile mirror of the desktop fix above.
    const kwhValues = dailyHistory.map(item => item.kwh);
    const maxKwh = Math.max(...kwhValues) || 1;

    let barsHtml = '';
    if (dailyHistory.length === 0) {
        barsHtml = '<div style="padding:24px 10px;text-align:center;color:#8b98a8;font-size:12px;width:100%;">No energy history data available</div>';
    } else {
        dailyHistory.forEach(item => {
            const rawPct  = item.kwh > 0 ? (item.kwh / maxKwh) * 100 : 0;
            const heightPct = item.kwh > 0 ? Math.max(2, Math.round(rawPct)) : 2;
            const isZero    = item.kwh === 0;
            const isPeak    = peakDay && (item.date === peakDay.date || item.kwh === peakDay.kwh);
            const barClass  = 'mob-daily-bar'
                + (item.is_latest ? ' is-latest' : '')
                + (isPeak         ? ' is-peak'   : '')
                + (isZero         ? ' is-zero'   : '');
            const dateNum  = item.date ? item.date.split('-')[2] : '';
            const titleTxt = `${item.label}: ${item.kwh > 0 ? Number(item.kwh).toLocaleString() + ' kWh' : 'No data'}`;

            barsHtml += `
                <div class="mob-daily-col ${item.is_latest ? 'is-latest' : ''}"
                     title="${titleTxt}"
                     aria-label="${titleTxt}">
                    <div class="mob-daily-bar-track">
                        <div class="${barClass}" style="height: ${heightPct}%;"></div>
                    </div>
                    <div class="mob-daily-label">
                        <span class="mob-daily-short">${item.short_day || ''}</span>
                        <span class="mob-daily-date">${dateNum}</span>
                    </div>
                </div>
            `;
        });
    }

    /* MM/DD, matching the date format already used under the headline. */
    const shortDate = value => value ? value.slice(5).replace('-', '/') : '';

    const reportDateLabel = shortDate(enSummary.report_date);
    /* The API reports yesterday normally; "Last day" if the snapshot has not run. */
    const reportDayLabel = enSummary.report_date
        ? (enSummary.is_yesterday ? 'Yesterday' : 'Last day')
        : 'No data';
    const prevDateLabel = shortDate(enSummary.prev_date);

    const pctHtml = (pct != null && prevDateLabel)
        ? `<div class="mob-energy-pct ${pctClass}">
                ${pctSign}${pct}% vs ${prevDateLabel}
            </div>`
        : '';

    energyCard.innerHTML = `
        <div class="mob-energy-top">
            <div>
                <div class="mob-energy-val"><b>${reportKwhVal}</b> <span class="mob-energy-unit">kWh</span></div>
                <div class="mob-energy-sub">${reportDayLabel}${reportDateLabel ? ' &middot; ' + reportDateLabel : ''}</div>
                <div class="mob-energy-note" style="margin-top:4px;font-size:11px;color:#8b98a8;">Energy: CT and pumps only (CHWP, CCP)</div>
            </div>
            ${pctHtml}
        </div>

        <div class="mob-energy-chart">
            <div class="mob-daily-chart-grid">
                ${barsHtml}
            </div>
        </div>

        <div class="mob-energy-stats">
            <div class="mob-energy-stat-box">
                <span class="mob-stat-box-lbl">Peak day</span>
                <span class="mob-stat-box-val"><b>${peakDay ? Number(Math.round(peakDay.kwh)).toLocaleString() + ' kWh' : '-'}</b> <span class="mob-stat-box-sub">${peakDay ? peakDay.label : ''}</span></span>
            </div>
            <div class="mob-energy-stat-box">
                <span class="mob-stat-box-lbl">Daily average</span>
                <span class="mob-stat-box-val"><b>${avgDaily ? Number(Math.round(avgDaily)).toLocaleString() + ' kWh' : '-'}</b> <span class="mob-stat-box-sub">${avgDaily ? '/ day' : ''}</span></span>
            </div>
        </div>
    `;
    enWrap.appendChild(energyCard);
    wrap.appendChild(enWrap);

    // 7. Footer
    const footer = document.createElement("div");
    footer.className = "mob-footer";
    /*
     * Same two facts as the header, from the same sources. Both were
     * hardcoded here before ("Version 9863410" and a 2026-10-18 timestamp),
     * so the footer disagreed with the header on every load.
     */
    const versionParts = [];
    if (APP_VERSION.short) {
        versionParts.push("Version " + APP_VERSION.short);
    }
    if (APP_VERSION.branch) {
        versionParts.push(APP_VERSION.branch);
    }
    footer.innerHTML = "DB update " + latestDbUpdate()
        + (versionParts.length ? " &middot; " + versionParts.join(" &middot; ") : "");
    wrap.appendChild(footer);

    return wrap;
}

function renderMainDashboard() {
    sectionTitle.textContent = "MAIN DASHBOARD";
    unitCount.textContent = "System Overview";

    grid.innerHTML = "";
    grid.className = "equipment-grid main-view";

    // 1. Data arrays
    const ahuUnits = Array.isArray(allData.AHU) ? allData.AHU : [];
    const hvacUnits = hvacScAllUnits();
    const efPanel = Array.isArray(allData.EXHAUST_FAN) ? allData.EXHAUST_FAN : [];
    const efG8 = Array.isArray(allData.EXHAUST_FAN_G8) ? allData.EXHAUST_FAN_G8 : [];
    const efTotal = efPanel.concat(efG8);

    // Active issues accumulator (backed by canonical Alarm page items + live telemetry additions)
    const issues = [];
    const canonicalAlarmRes = getActiveAlarmItems({ showHidden: false });
    const canonicalActive = canonicalAlarmRes.allActive || [];
    const coveredEquipment = new Set();

    canonicalActive.forEach(item => {
        const eqName = String(item.equipment || "").trim();
        coveredEquipment.add(eqName.toUpperCase());
        const isCrit = item.event_class === "ALARM";
        const equipType = String(item.equip_type || "").toUpperCase();
        let target = "ALARM";
        if (equipType === "AHU" || /^AHU\s+\d+$/i.test(eqName)) target = "AHU";
        else if (equipType === "CHILLER" || /^CHILLER\s+\d+$/i.test(eqName)) target = "CHILLER";
        else if (["CT", "CCP", "CHWP"].includes(equipType)) target = equipType;
        else if (equipType === "EF" || equipType === "EXHAUST_FAN" || /^EF\s+\d+$/i.test(eqName)) target = "EXHAUST_FAN";
        else if (equipType.includes("ROOM")) target = "ROOM_TEMP_RH";

        const valStr = item.value != null ? String(item.value) : (isCrit ? "ALARM" : "WARNING");
        issues.push({
            severity: isCrit ? "critical" : "warning",
            equipment: eqName,
            section: item.equip_type || target,
            target: target,
            filter: eqName,
            param: item.metric || (isCrit ? "Alarm" : "Warning"),
            value: valStr,
            threshold: item.threshold || (item.limit_max != null ? `Max ${item.limit_max}` : "--"),
            reason: item.description || item.reason || (isCrit ? "Active alarm state reported." : "Telemetry outside threshold."),
            raised_at: item.raised_at || null,
            is_live: Boolean(item.is_synthetic || item.source === "LIVE" || !item.raised_at)
        });
    });

    // --- AHU Aggregation ---
    const ahuCounts = { critical: 0, warning: 0, normal: 0, stopped: 0, unknown: 0 };
    const ahuOps = { on: 0, off: 0, unknown: 0 };

    ahuUnits.forEach(u => {
        const serverTime = allData.ahuServerTime || allData.efServerTime || null;
        const isStale = isTelemetryStale(u, serverTime, STALE_THRESHOLD_SECONDS, u.age_seconds);
        const band = ahuBandOf(u);
        const op = ahuRunState(u);
        ahuOps[op] = (ahuOps[op] || 0) + 1;

        if (isStale || band === "unknown") {
            ahuCounts.unknown++;
        } else if (band === "critical") {
            ahuCounts.critical++;
            if (!coveredEquipment.has(u.name.toUpperCase())) {
                coveredEquipment.add(u.name.toUpperCase());
                issues.push({
                    severity: "critical",
                    equipment: u.name,
                    section: "AHU",
                    target: "AHU",
                    filter: u.name,
                    param: "Alarm",
                    value: "ALARM",
                    threshold: "Status 1",
                    reason: "Unit reported an active alarm state.",
                    raised_at: null,
                    is_live: true
                });
            }
        } else if (op === "off") {
            // Principle: Unit OFF does NOT generate warnings (aligned with Alarm page)
            ahuCounts.stopped++;
        } else if (band === "warning") {
            ahuCounts.warning++;
            if (!coveredEquipment.has(u.name.toUpperCase())) {
                coveredEquipment.add(u.name.toUpperCase());
                const health = ahuHealth(u);
                const dev = ahuDeviation(u);
                const paramLabel = health.room ? "Room Temperature" : "Duct Temperature";
                const valStr = health.value != null ? health.value.toFixed(1) + " °C" : "--";
                const maxStr = health.max != null ? "Max " + health.max + " °C" : "--";
                const reason = dev != null
                    ? `${paramLabel} ${valStr} is ${dev > 0 ? "above" : "below"} limit of ${health.max || health.min} °C.`
                    : `${paramLabel} outside normal range.`;

                issues.push({
                    severity: "warning",
                    equipment: u.name,
                    section: "AHU",
                    target: "AHU",
                    filter: u.name,
                    param: paramLabel,
                    value: valStr,
                    threshold: maxStr,
                    reason: reason,
                    raised_at: null,
                    is_live: true
                });
            }
        } else {
            ahuCounts.normal++;
        }
    });

    // --- HVAC SC Aggregation ---
    const hscCounts = { critical: 0, warning: 0, normal: 0, stopped: 0, unknown: 0 };
    const hscOps = { on: 0, off: 0, unknown: 0 };
    const hscCat = {
        CHILLER: { total: 0, crit: 0, warn: 0, norm: 0, off: 0, on: 0 },
        CT:      { total: 0, crit: 0, warn: 0, norm: 0, off: 0, on: 0 },
        CCP:     { total: 0, crit: 0, warn: 0, norm: 0, off: 0, on: 0 },
        CHWP:    { total: 0, crit: 0, warn: 0, norm: 0, off: 0, on: 0 }
    };

    hvacUnits.forEach(item => {
        const kind = item.kind;
        const u = item.unit;
        const prefix = item.prefix;
        const band = hvacScBandOf(kind, u);
        const op = hvacScRunState(u);

        hscOps[op] = (hscOps[op] || 0) + 1;

        const catKey = prefix === "Chiller" ? "CHILLER" : prefix;
        if (hscCat[catKey]) {
            hscCat[catKey].total++;
            if (op === "on") hscCat[catKey].on++;
        }

        const issueTarget = item.prefix === "Chiller" ? "CHILLER" : item.prefix;
        const issueSection = item.prefix === "Chiller" ? "Chiller (BACnet)" : item.prefix;

        if (band === "critical") {
            hscCounts.critical++;
            if (hscCat[catKey]) hscCat[catKey].crit++;
            if (!coveredEquipment.has(item.label.toUpperCase())) {
                coveredEquipment.add(item.label.toUpperCase());
                issues.push({
                    severity: "critical",
                    equipment: item.label,
                    section: issueSection,
                    target: issueTarget,
                    filter: item.label,
                    param: "Alarm",
                    value: "ALARM",
                    threshold: "Status 1",
                    reason: hvacScReason(kind, u, "critical"),
                    raised_at: null,
                    is_live: true
                });
            }
        } else if (op === "off") {
            // Principle: Unit OFF does NOT generate warnings (aligned with Alarm page)
            hscCounts.stopped++;
            if (hscCat[catKey]) hscCat[catKey].off++;
        } else if (band === "warning") {
            hscCounts.warning++;
            if (hscCat[catKey]) hscCat[catKey].warn++;
            if (!coveredEquipment.has(item.label.toUpperCase())) {
                coveredEquipment.add(item.label.toUpperCase());
                const vList = hvacScViolations(kind, u);
                const v = vList[0];
                const reason = hvacScReason(kind, u, "warning");
                const param = v ? v.label : "Measurement";
                const valStr = v ? hvacScFormat(v.value, v.suffix) : "--";
                const threshStr = v ? (v.max != null ? "Max " + v.max + v.suffix : (v.min != null ? "Min " + v.min + v.suffix : "--")) : "--";
                issues.push({
                    severity: "warning",
                    equipment: item.label,
                    section: issueSection,
                    target: issueTarget,
                    filter: item.label,
                    param: param,
                    value: valStr,
                    threshold: threshStr,
                    reason: reason,
                    raised_at: null,
                    is_live: true
                });
            }
        } else {
            hscCounts.normal++;
            if (hscCat[catKey]) hscCat[catKey].norm++;
        }
    });
    const chillers = Array.isArray(allData.CHILLER) ? allData.CHILLER : [];
    const cts = Array.isArray(allData.CT) ? allData.CT : [];

    // Specific G8 Warnings
    const g8Warnings = [];
    const ahuByName = {};
    ahuUnits.forEach(u => { if (u && u.name) ahuByName[u.name] = u; });
    const efByName = {};
    efG8.forEach(f => { if (f && f.name) efByName[f.name] = f; });

    const g8Counts = { critical: 0, warning: 0, off: 0, unknown: 0, normal: 0 };
    G8_AHU_NAMES.forEach(name => {
        const u = ahuByName[name];
        const cond = u ? g8AhuCondition(u) : "unknown";
        g8Counts[cond]++;
        if (cond === "warning" || cond === "critical") {
            const h = u ? ahuHealth(u) : null;
            g8Warnings.push({
                name: name,
                reason: h && h.value != null ? "Temp " + h.value.toFixed(1) + "°C" : "Issue"
            });
        }
    });
    G8_EF_NAMES.forEach(name => {
        const f = efByName[name];
        let cond = f ? g8EfCondition(f) : "unknown";
        if (cond === "off") {
            const isPm = (typeof isUnitInMaintenance === "function") && isUnitInMaintenance("EXHAUST_FAN", name);
            if (!isPm) {
                cond = "critical"; // EF OFF without PM is critical
            }
        }
        g8Counts[cond]++;
        if (cond === "warning" || cond === "critical") {
            const isTrip = f && f.trip === 1;
            g8Warnings.push({
                name: name,
                reason: cond === "critical" ? (isTrip ? "Trip" : "Alarm (OFF)") : "Offline"
            });
        }
    });

    // --- ROOM TEMP & RH Aggregation ---
    const allRooms = Array.isArray(allData.ROOM_TEMP_RH) ? allData.ROOM_TEMP_RH : [];
    const rooms = allRooms.filter(r => r.type === "ROOM");
    const outdoor = allRooms.filter(r => r.type === "OUTDOOR");
    let roomTempWarn = 0;
    let roomRhWarn = 0;
    let roomTotalWarn = 0;

    rooms.forEach(r => {
        const tWarn = isOutOfRange(r.temp, null, r.temp_max);
        const rkWarn = isOutOfRange(r.rh, null, r.rh_max);
        if (tWarn) roomTempWarn++;
        if (rkWarn) roomRhWarn++;
        if (tWarn || rkWarn) {
            roomTotalWarn++;
            if (!coveredEquipment.has(r.name.toUpperCase())) {
                coveredEquipment.add(r.name.toUpperCase());
                const issuesText = [];
                if (tWarn) issuesText.push(`Temp ${r.temp} °C > ${r.temp_max} °C`);
                if (rkWarn) issuesText.push(`RH ${r.rh} % > ${r.rh_max} %`);

                issues.push({
                    severity: "warning",
                    equipment: r.name,
                    section: "ROOM TEMP & RH",
                    target: "ROOM_TEMP_RH",
                    filter: r.name,
                    param: tWarn && rkWarn ? "Temp & RH" : (tWarn ? "Temperature" : "Relative Humidity"),
                    value: (r.temp != null ? r.temp + " °C" : "--") + " · " + (r.rh != null ? r.rh + "%" : "--"),
                    threshold: "T ≤ " + (r.temp_max || 30) + "°C · RH ≤ " + (r.rh_max || 65) + "%",
                    reason: issuesText.join(", "),
                    raised_at: null,
                    is_live: true
                });
            }
        }
    });

    // --- EXHAUST FAN Aggregation ---
    let efRun = 0;
    let efOff = 0;
    let efCrit = 0;
    let efWarn = 0;
    let efNorm = 0;
    let efStop = 0;
    let efUnk = 0;

    efTotal.forEach(f => {
        const serverTime = allData.efServerTime || null;
        const isStale = isTelemetryStale(f, serverTime, STALE_THRESHOLD_SECONDS, f.age_seconds);
        if (isStale) {
            efUnk++;
            return;
        }

        /*
         * Phase 2 Tahap 3: Agregasi Main Dashboard untuk EF G8 (EF 58-61) dengan Trip:
         * - trip === null (dan isDaikinUnit): unknown
         * - trip === 1 tanpa PM: efCrit++, issue reason "Trip"
         * - trip === 1 dengan PM aktif: efStop++ (stopped/maintenance, bukan critical)
         * Invarian: critical + warning + normal + stopped + unknown = total.
         */
        const isTrip = f.trip === 1;
        const isPm = (typeof isUnitInMaintenance === "function") && isUnitInMaintenance("EXHAUST_FAN", f.name);

        if (isTrip) {
            if (isPm) {
                efStop++;
            } else {
                efCrit++;
                if (!coveredEquipment.has(f.name.toUpperCase())) {
                    coveredEquipment.add(f.name.toUpperCase());
                    issues.push({
                        severity: "critical",
                        equipment: f.name,
                        section: "Exhaust fan (EF)",
                        target: "EXHAUST_FAN",
                        filter: f.name,
                        param: "Trip",
                        value: "TRIP",
                        threshold: "Trip 0",
                        reason: "Trip",
                        raised_at: null,
                        is_live: true
                    });
                }
            }
            return;
        }

        if (f.trip === null && isDaikinUnit(f)) {
            efUnk++;
            return;
        }

        const s = getEfStatus(f);
        if (s === "off") {
            efOff++;
            if (isPm) {
                efStop++;
            } else {
                efCrit++;
                if (!coveredEquipment.has(f.name.toUpperCase())) {
                    coveredEquipment.add(f.name.toUpperCase());
                    issues.push({
                        severity: "critical",
                        equipment: f.name,
                        section: "Exhaust fan (EF)",
                        target: "EXHAUST_FAN",
                        filter: f.name,
                        param: "Status",
                        value: "OFF",
                        threshold: "Run 1",
                        reason: "Exhaust Fan stopped without active PM.",
                        raised_at: null,
                        is_live: true
                    });
                }
            }
        } else if (s === "run") {
            efRun++;
            efNorm++;
        } else {
            efUnk++;
        }
    });

    // --- ALARM Aggregation ---
    const src = allData.sourceStatus || {};
    const anyEquipLoaded = !!(src.AHU || src.CHILLER || src.CT || src.CCP || src.CHWP || src.EF || src.G8);

    const alarmData = allData.ALARM || {};
    const alarmCounts = alarmData.counts || {};
    const activeAlarms = src.ALARM ? Number(alarmCounts.active_alarm || 0) : "-";
    const activeWarnings = src.ALARM ? Number(alarmCounts.active_warning || 0) : "-";
    const activeTotal = src.ALARM ? Number(alarmCounts.active_total || 0) : "-";
    const totalEvents = src.ALARM ? Number(alarmData.total_events || 0) : "-";

    // --- ENERGY Aggregation (last completed day; see api_energy.php?summary=1) ---
    const energyData = src.ENERGY_SUMMARY ? allData.ENERGY_SUMMARY : null;
    const reportKwh = energyData?.report_kwh ?? null;
    const prevKwh = energyData?.prev_kwh ?? null;
    const diffKwh = reportKwh != null && prevKwh != null ? Math.round((reportKwh - prevKwh) * 10) / 10 : null;
    const pctChange = prevKwh > 0 && diffKwh != null ? (diffKwh / prevKwh * 100) : null;

    // --- OVERALL SYSTEM TOTALS (EXCLUSIVE BUCKETING) ---
    // Physical equipment units: AHU (97) + HVAC SC (49) + EF (59) = 205 (No double counting G8!)
    // Mathematical invariant: critical + warning + normal + stopped + unknown = totalEquip for loaded sources
    const totalEquip = anyEquipLoaded
        ? ((src.AHU ? ahuUnits.length : 0) + (src.CHILLER || src.CT || src.CCP || src.CHWP ? hvacUnits.length : 0) + (src.EF ? efTotal.length : 0))
        : "-";
    const totalCritical = anyEquipLoaded
        ? ((src.AHU ? (ahuCounts.critical || 0) : 0) + (src.CHILLER || src.CT || src.CCP || src.CHWP ? (hscCounts.critical || 0) : 0) + (src.EF ? efCrit : 0))
        : "-";
    const totalWarning = anyEquipLoaded
        ? ((src.AHU ? (ahuCounts.warning || 0) : 0) + (src.CHILLER || src.CT || src.CCP || src.CHWP ? (hscCounts.warning || 0) : 0) + (src.EF ? efWarn : 0))
        : "-";
    const totalNormal = anyEquipLoaded
        ? ((src.AHU ? (ahuCounts.normal || 0) : 0) + (src.CHILLER || src.CT || src.CCP || src.CHWP ? (hscCounts.normal || 0) : 0) + (src.EF ? efNorm : 0))
        : "-";
    const totalStopped = anyEquipLoaded
        ? ((src.AHU ? (ahuCounts.stopped || 0) : 0) + (src.CHILLER || src.CT || src.CCP || src.CHWP ? (hscCounts.stopped || 0) : 0) + (src.EF ? efStop : 0))
        : "-";
    const totalUnknown = anyEquipLoaded
        ? ((src.AHU ? (ahuCounts.unknown || 0) : 0) + (src.CHILLER || src.CT || src.CCP || src.CHWP ? (hscCounts.unknown || 0) : 0) + (src.EF ? efUnk : 0))
        : "-";

    // --- SORT ISSUES ---
    // Rule: Critical first, then warning; within each severity, NEWEST (largest raised_at) first.
    // Static time arrays are removed.
    issues.sort((a, b) => {
        if (a.severity !== b.severity) {
            return a.severity === "critical" ? -1 : 1;
        }
        const timeA = a.raised_at ? Date.parse(String(a.raised_at).replace(" ", "T")) : (a.is_live ? Infinity : 0);
        const timeB = b.raised_at ? Date.parse(String(b.raised_at).replace(" ", "T")) : (b.is_live ? Infinity : 0);
        const validA = !isNaN(timeA);
        const validB = !isNaN(timeB);
        if (validA && validB && timeA !== timeB) {
            return timeB - timeA; // Descending (newest first)
        }
        return String(a.equipment || "").localeCompare(String(b.equipment || ""), undefined, { numeric: true, sensitivity: 'base' });
    });

    let ahuSumTemp = 0;
    let ahuTempCount = 0;
    ahuUnits.forEach(u => {
        const h = ahuHealth(u);
        if (h && h.value != null && !isNaN(h.value)) {
            ahuSumTemp += h.value;
            ahuTempCount++;
        }
    });
    const ahuAvgTemp = (src.AHU && ahuTempCount > 0) ? (ahuSumTemp / ahuTempCount).toFixed(1) : "-";

    let ctSumTemp = 0;
    let ctTempCount = 0;
    cts.forEach(c => {
        if (c.return_temp != null && !isNaN(c.return_temp)) {
            ctSumTemp += Number(c.return_temp);
            ctTempCount++;
        }
    });
    const ctAvgTemp = (src.CT && ctTempCount > 0) ? (ctSumTemp / ctTempCount).toFixed(1) : "-";

    let roomSumTemp = 0;
    let roomTempCount = 0;
    let roomSumRh = 0;
    let roomRhCount = 0;
    rooms.forEach(r => {
        if (r.temp != null && !isNaN(r.temp)) {
            roomSumTemp += Number(r.temp);
            roomTempCount++;
        }
        if (r.rh != null && !isNaN(r.rh)) {
            roomSumRh += Number(r.rh);
            roomRhCount++;
        }
    });
    const roomAvgTemp = (src.ROOM_TEMP_RH && roomTempCount > 0) ? (roomSumTemp / roomTempCount).toFixed(1) : "-";
    const roomAvgRh = (src.ROOM_TEMP_RH && roomRhCount > 0) ? Math.round(roomSumRh / roomRhCount) : "-";

    // --- REAL 24H ALARM COUNT (matching Alarm tab with PM suppression) ---
    let newIn24h = "-";
    if (src.ALARM) {
        const rawAlarms = Array.isArray(allData.ALARM?.alarms) ? allData.ALARM.alarms : [];
        const nowMs = Date.now();
        const cutoff24h = nowMs - 24 * 3600 * 1000;
        const recentEvents = rawAlarms.filter(a => {
            if (!a || !a.raised_at) return false;
            const t = new Date(String(a.raised_at).replace(' ', 'T')).getTime();
            if (isNaN(t) || t < cutoff24h) return false;
            if (typeof isAlarmSuppressedByPm === "function" && isAlarmSuppressedByPm(a, pmHistoryList)) {
                return false;
            }
            return true;
        });
        newIn24h = recentEvents.length;
    }

    // --- REAL ALARM EVENTS FOR CCP & CHWP ---
    const activeAlarmRows = (src.ALARM && Array.isArray(allData.ALARM?.alarms))
        ? allData.ALARM.alarms.filter(a => a && a.status === 'ACTIVE' && !(typeof isAlarmSuppressedByPm === "function" && isAlarmSuppressedByPm(a, pmHistoryList)))
        : [];
    const ccpAlarms = activeAlarmRows.filter(a => a.equip_type === 'CCP');
    const ccpCrit = ccpAlarms.filter(a => a.event_class === 'ALARM').length;
    const ccpWarn = ccpAlarms.filter(a => a.event_class === 'WARNING').length;

    const chwpAlarms = activeAlarmRows.filter(a => a.equip_type === 'CHWP');
    const chwpCrit = chwpAlarms.filter(a => a.event_class === 'ALARM').length;
    const chwpWarn = chwpAlarms.filter(a => a.event_class === 'WARNING').length;

    /*
     * Main Dashboard pump averages. Both values come from the same RUN-only,
     * sanity-filtered set: an out-of-range frequency removes the pump from the
     * Hz mean AND the current mean. With no qualifying pump the values are
     * null, so the card shows "—" rather than 0.0.
     */
    const ccpStats = pumpAverageStats(allData.CCP);
    const ccpAvgHz = ccpStats.avgHz;
    const ccpAvgA = ccpStats.avgA;
    const ccpAvgNote = pumpAverageNote(ccpStats);

    const chwpStats = pumpAverageStats(allData.CHWP);
    const chwpAvgHz = chwpStats.avgHz;
    const chwpAvgA = chwpStats.avgA;
    const chwpAvgNote = pumpAverageNote(chwpStats);

    const page = buildMainDesktopDashboard({
        sourceStatus: src,
        totalEquip,
        totalCritical,
        totalWarning,
        totalNormal,
        totalStopped,
        totalUnknown,
        ahuUnits,
        ahuCounts,
        ahuOps,
        ahuAvgTemp,
        efTotal,
        efRun,
        efOff,
        efCrit,
        efStop,
        efUnk,
        g8Counts,
        g8Warnings,
        chillers,
        hscCat,
        cts,
        ctAvgTemp,
        ccpCount: (allData.CCP || []).length,
        ccpCrit,
        ccpWarn,
        ccpAvgHz,
        ccpAvgA,
        ccpAvgNote,
        chwpCount: (allData.CHWP || []).length,
        chwpCrit,
        chwpWarn,
        chwpAvgHz,
        chwpAvgA,
        chwpAvgNote,
        rooms,
        roomTotalWarn,
        roomRhWarn,
        roomTempWarn,
        roomAvgTemp,
        roomAvgRh,
        activeTotal,
        activeAlarms,
        activeWarnings,
        totalEvents,
        newIn24h,
        issues,
        energyData,
        reportKwh,
        prevKwh,
        diffKwh,
        pctChange
    });

    grid.appendChild(page);

    // 3. Build Mobile Overview Dashboard (matching mobile executive mockup)
    const mobilePage = buildMainMobileDashboard({
        sourceStatus: src,
        totalEquip,
        totalCritical,
        totalWarning,
        totalNormal,
        totalStopped,
        totalUnknown,
        activeTotal,
        activeAlarms,
        activeWarnings,
        totalEvents,
        newIn24h,
        issues,
        ahuCounts,
        ahuUnits,
        efRun,
        efOff,
        efCrit,
        efStop,
        efUnk,
        efTotal,
        g8Counts,
        hscCat,
        ccpCount: (allData.CCP || []).length,
        ccpCrit,
        ccpWarn,
        chwpCount: (allData.CHWP || []).length,
        chwpCrit,
        chwpWarn,
        chillers,
        rooms,
        outdoor,
        roomTotalWarn,
        energyData,
        reportKwh,
        pctChange,
        diffKwh
    });
    grid.appendChild(mobilePage);
}

function renderEquipment() {
    /*
     * Read focus BEFORE the grid is cleared. Clearing detaches the search
     * input without firing blur, and a detached node is no longer
     * document.activeElement, so after this point the answer is unrecoverable.
     * See the ahuView.searchFocused comment for why a listener cannot do it.
     */
    const active = document.activeElement;
    ahuView.searchFocused = !!(active && active.classList
        && active.classList.contains("ahu-search"));
    /*
     * HVAC SC, CT, CCP and CHWP all use .hsc-search, so the class alone no
     * longer says which page lost its caret. Resolve the page from the
     * dashboard the input sits in, then set that page's flag and leave the
     * other three false — otherwise switching from CT to HVAC SC would focus
     * a box the reader never touched here.
     */
    const hscFocusKey = hvacScSearchPageKey(active);
    ["HVAC_SC", "CT", "CCP", "CHWP"].forEach(key => {
        HVAC_SC_PAGES[key].view.searchFocused = (key === hscFocusKey);
    });
    roomFilter.searchFocused = !!(active && active.classList
        && active.classList.contains("room-search"));
    chillerView.searchFocused = !!(active && active.classList
        && active.classList.contains("chiller-search") && !active.classList.contains("chiller-bacnet-search"));
    chillerBacnetView.searchFocused = !!(active && active.classList
        && active.classList.contains("chiller-bacnet-search"));

    grid.innerHTML = "";

    /*
     * Page-level layout classes are cleared here rather than in each branch.
     * The branches that return early (EF, ALARM, ENERGY, AHU_G8) never reach a
     * trailing cleanup, so a class left by the previous page would otherwise
     * stay on the grid and restyle the next one.
     */
    grid.classList.remove("hvac-view", "ahu-view", "main-view", "chiller-view");
    document.body.classList.remove("is-chiller-view");
    document.body.classList.remove("is-actlog-view");
    document.documentElement.classList.remove("is-actlog-view");

    /*
     * Both bars are cleared up front, not at the end: several branches below
     * return early (EF, ALARM, ENERGY), so a trailing clear never ran for
     * them and a switch or filter bar left over from another page stayed on
     * screen. Each page that wants them builds its own.
     */
    clearPageFilters();
    clearPageSwitch();

    if (currentEquipment === "MAIN") {
        document.body.classList.add("is-main-view");
        grid.classList.add("main-view");
        renderMainDashboard();
        return;
    } else {
        document.body.classList.remove("is-main-view");
    }

    if (currentEquipment === "EXHAUST_FAN") {
        renderExhaustFan();
        return;
    }

    if (currentEquipment === "ROOM_TEMP_RH") {
        renderRoomTempRh();
        return;
    }

    if (currentEquipment === "ALARM") {
        renderAlarm();
        return;
    }

    if (currentEquipment === "ENERGY") {
        renderEnergy();
        return;
    }

    if (currentEquipment === "ACTIVITY_LOG") {
        document.body.classList.add("is-actlog-view");
        document.documentElement.classList.add("is-actlog-view");
        renderActivityLog();
        return;
    }

    if (currentEquipment === "AHU_G8") {
        renderAhuEfG8();
        return;
    }

    if (currentEquipment === "CHILLER") {
        document.body.classList.add("is-chiller-view");
        grid.classList.add("chiller-view");
        renderChillerDashboard();
        return;
    }

    if (currentEquipment === "HVAC_SC") {
        currentEquipment = "CHILLER";
        chillerTab = "BACNET";
        document.body.classList.add("is-chiller-view");
        grid.classList.add("chiller-view");
        renderChillerDashboard();
        return;
    }

    /*
     * CT / CCP / CHWP are the same dashboard narrowed to one category. They
     * reuse the HVAC SC renderer and grid class so the summary tiles, cards,
     * expanders and colours are literally the same code, and only the unit set
     * and the state object differ.
     */
    if (currentEquipment === "CT" || currentEquipment === "CCP" || currentEquipment === "CHWP") {
        grid.classList.add("hvac-view");
        renderHvacScPage(currentEquipment);
        return;
    }

    const data = allData[currentEquipment];

    if (!Array.isArray(data)) {
        unitCount.textContent = "0 units";
        return;
    }

    /*
     * AHU gets the severity dashboard: KRITIS / PERHATIAN / OFF / NORMAL bands,
     * issues first, with a search box. Every other equipment type keeps the
     * flat grid it has always had.
     */
    if (currentEquipment === "AHU") {
        renderAhuDashboard(data);
        return;
    }

    /*
     * AHU 94-95 are no longer placeholders: they now arrive as real units from
     * api_ahu.php (HNX G8 / Modbus TCP, hnx_g8_points + hnx_g8_current), so
     * they are rendered by the createCard() loop above. Keeping them here as
     * well would draw each of them twice.
     */
    const placeholderNumbers = [];

    sectionTitle.textContent = currentEquipment;
    unitCount.textContent = (data.length + placeholderNumbers.length) + " units";

    data.forEach(unit => {
        grid.appendChild(createCard(unit));
    });

    placeholderNumbers.forEach(num => {
        grid.appendChild(createAhuPlaceholderCard(num));
    });
}

async function loadData() {
    try {
        if (currentEquipment === "MAIN") {
            const [ahuRes, hvacRes, roomRes, efRes, alarmRes, energyRes] = await Promise.allSettled([
                fetch("api_ahu.php?t=" + Date.now(), { cache: "no-store" }).then(r => r.ok ? r.json() : null),
                fetch("api_hvac_sc.php?t=" + Date.now(), { cache: "no-store" }).then(r => r.ok ? r.json() : null),
                fetch("api_room.php?t=" + Date.now(), { cache: "no-store" }).then(r => r.ok ? r.json() : null),
                fetch("api_ef.php?t=" + Date.now(), { cache: "no-store" }).then(r => r.ok ? r.json() : null),
                fetch("api_alarm.php?limit=50&t=" + Date.now(), { cache: "no-store" }).then(r => r.ok ? r.json() : null),
                fetch("api_energy.php?summary=1&t=" + Date.now(), { cache: "no-store" }).then(r => r.ok ? r.json() : null)
            ]);

            allData.sourceStatus = allData.sourceStatus || {};

            if (ahuRes.status === "fulfilled" && ahuRes.value?.success) {
                allData.AHU = ahuRes.value.equipment?.AHU || [];
                allData.ahuServerTime = ahuRes.value.server_time || null;
                /* Phase 2 Tahap B: Simpan server_epoch dan source_tz_offset */
                allData.ahuServerEpoch = ahuRes.value.server_epoch || null;
                allData.ahuSourceTzOffset = ahuRes.value.source_tz_offset || null;
                allData.sourceStatus.AHU = true;
                lastAhuFetchTime = Date.now();
            } else {
                allData.sourceStatus.AHU = false;
            }

            if (hvacRes.status === "fulfilled" && hvacRes.value?.success) {
                Object.assign(allData, hvacRes.value.equipment || {});
                allData.sourceStatus.CHILLER = Array.isArray(hvacRes.value.equipment?.CHILLER);
                allData.sourceStatus.CT = Array.isArray(hvacRes.value.equipment?.CT);
                allData.sourceStatus.CCP = Array.isArray(hvacRes.value.equipment?.CCP);
                allData.sourceStatus.CHWP = Array.isArray(hvacRes.value.equipment?.CHWP);
                lastHvacScFetchTime = Date.now();
            } else {
                allData.sourceStatus.CHILLER = false;
                allData.sourceStatus.CT = false;
                allData.sourceStatus.CCP = false;
                allData.sourceStatus.CHWP = false;
            }

            if (roomRes.status === "fulfilled" && roomRes.value?.success) {
                allData.ROOM_TEMP_RH = roomRes.value.equipment?.ROOM_TEMP_RH || [];
                allData.sourceStatus.ROOM_TEMP_RH = true;
            } else {
                allData.sourceStatus.ROOM_TEMP_RH = false;
            }

            if (efRes.status === "fulfilled" && efRes.value?.success) {
                Object.assign(allData, efRes.value.equipment || {});
                allData.efServerTime = efRes.value.server_time || null;
                /* Phase 2 Tahap B: Simpan server_epoch dan source_tz_offset */
                allData.efServerEpoch = efRes.value.server_epoch || null;
                allData.efSourceTzOffset = efRes.value.source_tz_offset || null;
                allData.sourceStatus.EF = Array.isArray(efRes.value.equipment?.EXHAUST_FAN);
                allData.sourceStatus.G8 = Array.isArray(efRes.value.equipment?.EXHAUST_FAN_G8);
            } else {
                allData.sourceStatus.EF = false;
                allData.sourceStatus.G8 = false;
            }

            if (alarmRes.status === "fulfilled" && alarmRes.value?.success) {
                allData.ALARM = alarmRes.value;
                allData.alarmServerTime = alarmRes.value.server_time || null;
                /* Phase 2 Tahap B: Simpan server_epoch dan source_tz_offset */
                allData.alarmServerEpoch = alarmRes.value.server_epoch || null;
                allData.alarmSourceTzOffset = alarmRes.value.source_tz_offset || null;
                allData.sourceStatus.ALARM = true;
            } else {
                allData.sourceStatus.ALARM = false;
            }

            if (energyRes.status === "fulfilled" && energyRes.value?.success) {
                allData.ENERGY_SUMMARY = energyRes.value.summary || null;
                allData.sourceStatus.ENERGY_SUMMARY = true;
            } else {
                allData.sourceStatus.ENERGY_SUMMARY = false;
            }

            const anySuccess = [ahuRes, hvacRes, roomRes, efRes, alarmRes].some(r => r.status === "fulfilled" && r.value?.success);
            setConnection(anySuccess);

            updateSourceFreshness();

            renderMainDashboard();

            lastUpdate.textContent = "DB update: " + latestDbUpdate();
            return;
        }

        if (currentEquipment === "ALARM") {
            /*
             * The dedicated alarm poll owns fetching, so this path only fills
             * the gap on a first visit. Without this guard the two 10s timers
             * would request api_alarm.php twice per cycle.
             */
            if (!allData.ALARM) {
                await loadAlarmData();
            } else {
                renderAlarm();
            }

            setConnection(true);

            const serverTime = allData.ALARM && allData.ALARM.server_time;
            lastUpdate.textContent = "DB update: "
                + String(serverTime || "--").slice(0, 19);
            return;
        }

        if (currentEquipment === "ENERGY") {
            await fetchEnergyData(false);
            return;
        }

        /*
         * ROOM TEMP & RH serves two views from one tab, so which API to call
         * depends on the mode: the hourly history table reads
         * api_temp_rh_hourly.php, the live cards read api_room.php below.
         */
        if (currentEquipment === "ACTIVITY_LOG") {
            await loadActivityLogData(false);
            return;
        }

        if (currentEquipment === "ROOM_TEMP_RH" && roomView === ROOM_VIEW_HOURLY) {
            await fetchRoomHourlyData(false);
            return;
        }

        if (currentEquipment === "CHILLER" && chillerTab === "SETPOINT") {
            await fetchChillerSetpointData(false);
            return;
        }

        const apiUrl = currentEquipment === "CHILLER"
            ? (chillerTab === "BACNET" ? "api_hvac_sc.php" : "api_chiller.php")
            : (currentEquipment === "AHU" || currentEquipment === "AHU_G8"
                ? "api_ahu.php"
                : (currentEquipment === "CT"
                    || currentEquipment === "CCP"
                    || currentEquipment === "CHWP"
                    ? "api_hvac_sc.php"
                    : (currentEquipment === "EXHAUST_FAN"
                        ? "api_ef.php"
                        : (currentEquipment === "ROOM_TEMP_RH" ? "api_room.php" : API_URL))));
        const response = await fetch(apiUrl + "?t=" + Date.now(), {
            cache: "no-store"
        });

        if (!response.ok) {
            throw new Error("HTTP " + response.status);
        }

        const data = await response.json();

        if (!data.success) {
            throw new Error("API returned success=false");
        }

        allData = Object.assign({}, allData, data.equipment || {});
        if (currentEquipment === "AHU" || currentEquipment === "AHU_G8") {
            allData.ahuServerTime = data.server_time || null;
            /* Phase 2 Tahap B: Simpan server_epoch dan source_tz_offset */
            allData.ahuServerEpoch = data.server_epoch || null;
            allData.ahuSourceTzOffset = data.source_tz_offset || null;
            lastAhuFetchTime = Date.now();
        } else if (currentEquipment === "EXHAUST_FAN") {
            allData.efServerTime = data.server_time || null;
            /* Phase 2 Tahap B: Simpan server_epoch dan source_tz_offset */
            allData.efServerEpoch = data.server_epoch || null;
            allData.efSourceTzOffset = data.source_tz_offset || null;
        } else if (currentEquipment === "CHILLER") {
            lastHvacScFetchTime = Date.now();
        }
        if (currentEquipment === "CHILLER" && chillerTab === "MODBUS") {
            allData.CHILLER_SUMMARY = data.summary || null;
            allData.CHILLER_THRESHOLDS = data.thresholds || null;
        }

        /*
         * AHU / EF G8 is the one page fed by TWO endpoints: its AHU cards come
         * from api_ahu.php (above) and its EF cards from api_ef.php. Fetching
         * the second one here rather than duplicating either unit's data into a
         * third endpoint keeps every unit on exactly one source of truth — the
         * same one its own page uses.
         *
         * If this second call fails the catch below marks the connection
         * offline, but the AHU cards fetched above are already in allData and
         * stay on screen: a half-drawn page beats a blank one.
         */
        if (currentEquipment === "AHU_G8") {
            const efResponse = await fetch("api_ef.php?t=" + Date.now(), {
                cache: "no-store"
            });

            if (!efResponse.ok) {
                throw new Error("HTTP " + efResponse.status);
            }

            const efData = await efResponse.json();

            if (!efData.success) {
                throw new Error("API returned success=false");
            }

            allData = Object.assign({}, allData, efData.equipment || {});
            allData.efServerTime = efData.server_time || null;
            /* Phase 2 Tahap B: Simpan server_epoch dan source_tz_offset */
            allData.efServerEpoch = efData.server_epoch || null;
            allData.efSourceTzOffset = efData.source_tz_offset || null;
        }

        updateSourceFreshness();
        setConnection(true);
        renderEquipment();
        lastUpdate.textContent = "DB update: " + latestDbUpdate();

    } catch (error) {
        console.error("HVAC API error:", error);
        setConnection(false);
    }
}

function updateChillerHash() {
    try {
        let hashVal = "#CHILLER";
        if (chillerTab === "BACNET") {
            hashVal = "#CHILLER_BACNET";
        } else if (chillerTab === "SETPOINT") {
            hashVal = "#CHILLER_SETPOINT";
        }
        if (window.history && window.history.replaceState) {
            window.history.replaceState(null, "", hashVal);
        } else {
            window.location.hash = hashVal;
        }
    } catch (e) {
        // Safe fallback in restricted environments
    }
}

function navigateTo(equipment, filter = "") {
    if (equipment === "HVAC_SC") {
        equipment = "CHILLER";
        chillerTab = "BACNET";
    }

    const valid = ["MAIN", "CHILLER", "AHU", "CT", "CCP", "CHWP", "ROOM_TEMP_RH", "EXHAUST_FAN", "AHU_G8", "ALARM", "ENERGY", "ACTIVITY_LOG"];
    if (!valid.includes(equipment)) {
        equipment = "MAIN";
    }

    currentEquipment = equipment;

    if (equipment === "CHILLER") {
        if (filter === "BACNET") {
            chillerTab = "BACNET";
            filter = "";
        } else if (filter === "SETPOINT") {
            chillerTab = "SETPOINT";
            filter = "";
        } else if (filter === "MODBUS") {
            chillerTab = "MODBUS";
            filter = "";
        }
        if (chillerTab === "BACNET") {
            chillerBacnetView.searchRaw = filter || "";
            chillerBacnetView.search = (filter || "").trim().toLowerCase();
        } else {
            chillerView.searchRaw = filter || "";
            chillerView.search = (filter || "").trim().toLowerCase();
        }
    } else if (equipment === "AHU") {
        ahuView.searchRaw = filter || "";
        ahuView.search = (filter || "").trim().toLowerCase();
    } else if (equipment === "CT" || equipment === "CCP" || equipment === "CHWP") {
        /*
         * The category pages get their own state object, set the same way,
         * so opening Cooling Tower does not type the filter into HVAC SC.
         */
        const view = HVAC_SC_PAGES[equipment].view;
        view.searchRaw = filter || "";
        view.search = (filter || "").trim().toLowerCase();
    }

    document.querySelectorAll(".nav-button").forEach(btn => {
        btn.classList.toggle("active", btn.dataset.equipment === equipment);
    });

    try {
        if (window.history && window.history.replaceState) {
            let hashVal = equipment === "MAIN" ? window.location.pathname : "#" + equipment;
            if (equipment === "CHILLER" && chillerTab === "BACNET") {
                hashVal = "#CHILLER_BACNET";
            } else if (equipment === "CHILLER" && chillerTab === "SETPOINT") {
                hashVal = "#CHILLER_SETPOINT";
            }
            window.history.replaceState(null, "", hashVal);
        } else {
            window.location.hash = equipment === "MAIN" ? "" : (equipment === "CHILLER" && chillerTab === "BACNET" ? "CHILLER_BACNET" : (equipment === "CHILLER" && chillerTab === "SETPOINT" ? "CHILLER_SETPOINT" : equipment));
        }
    } catch (e) {
        // Safe fallback in restricted environments
    }

    /*
     * The chart toggle is per-visit: leaving a history page closes its
     * chart, so returning to it shows the page as it was before.
     */
    showChart = false;

    hideNotePopover();
    if (activeDetailModal) {
        closeUnitDetailModal();
    }
    if (equipment === "AHU" || equipment === "EXHAUST_FAN") {
        loadNotes(equipment);
    }

    renderEquipment();
    safeLoadData();
    safeLoadAlarmData();
    handleActivePageChanged();
}

document.querySelectorAll(".nav-button").forEach(button => {
    button.addEventListener("click", () => {
        navigateTo(button.dataset.equipment);
    });
});

window.addEventListener("hashchange", () => {
    const prevTab = chillerTab;
    const eq = getInitialEquipment();
    if (eq !== currentEquipment || (eq === "CHILLER" && prevTab !== chillerTab)) {
        navigateTo(eq);
    }
});

let loadingData = false;

async function safeLoadData() {
    if (loadingData) return;
    loadingData = true;
    try {
        await loadData();
    } finally {
        loadingData = false;
    }
}

/*
 * History views are not auto-refreshed: past days and past hours do not
 * change, so re-fetching them every 10s would be waste. The alarm poll is
 * also skipped there, because a sound triggered by a view that is showing
 * neither alarms nor live equipment is more confusing than useful.
 *
 * ROOM TEMP & RH counts as a history view only while its Hourly History mode
 * is on screen — the Current mode is live equipment and keeps both timers.
 */
function isHistoryPage() {
    if (currentEquipment === "ENERGY") {
        return true;
    }

    if (currentEquipment === "ACTIVITY_LOG") {
        return true;
    }

    return currentEquipment === "ROOM_TEMP_RH" && roomView === ROOM_VIEW_HOURLY;
}



/*
 * The wall display can change resolution, and the viewport can change when a
 * browser's UI appears or disappears. Re-fit rather than waiting for the next
 * poll, but only while the EF view is the one on screen.
 */
let efFitTimer = null;

window.addEventListener("resize", () => {
    if (currentEquipment !== "EXHAUST_FAN") return;

    clearTimeout(efFitTimer);
    efFitTimer = setTimeout(fitExhaustFanToViewport, 120);
});

/* =========================================================
   SHARED CELL FORMATTERS (table + chart + export)
   =========================================================

   The table, the chart's tooltip and the exported file all have to show the
   same number for the same reading. They therefore share these formatters
   rather than each formatting independently, so a value can never disagree
   with its own export.
   ========================================================= */

/*
 * formatNumber() renders 87 as "87.0", which is right for a table cell but
 * would turn a whole-number y-axis tick into "100.0". Ticks and tooltips drop
 * the decimal when the value is whole.
 */
function formatCompactNumber(value) {
    if (value === null || value === undefined || !Number.isFinite(Number(value))) {
        return "--";
    }

    const n = Number(value);

    return Number.isInteger(n) ? String(n) : formatNumber(n, 1);
}

/*
 * The x-axis label. ENERGY rows are days, so the date alone is the identity;
 * the hourly table keeps the hour. Shortened so 11 tick labels fit at 320px
 * without colliding.
 */
function formatAxisDate(value) {
    const s = String(value || "");

    return s.length >= 10 ? s.slice(5, 10) : s;
}

function formatAxisHour(value) {
    const s = String(value || "").replace("T", " ");

    return s.length >= 13 ? s.slice(11, 13) + ":00" : s;
}

/* Detect the honesty note behind a value: null means "no reading", not zero. */
function isMissingValue(value) {
    return value === null || value === undefined || value === "";
}

/* =========================================================
   HISTORY CHARTS
   =========================================================

   One canvas renderer serves both history pages. It is written by hand rather
   than with a library: the app loads no JS dependencies at all, and a single
   line chart does not justify introducing one (Chart.js alone is ~200KB).

   Every number plotted comes from the same `allData` payload the table is
   built from, through the same formatters, so the chart and the table can
   never disagree.

   Colour: the categorical slot-1 blue (#3987e5) for a single series, and the
   documented dark categorical order for the ENERGY multi-series view. A
   line's colour is keyed to its series identity (room key / unit number), not
   to its position in the array, so filtering never repaints the survivors.
   Validated against this panel's #161616 surface (see the task report).
   ========================================================= */

/* Documented dark categorical slots, in fixed order. Never cycled or generated. */
const HISTORY_SERIES_COLORS = [
    "#3987e5", "#d95926", "#199e70", "#c98500",
    "#d55181", "#008300", "#9085e9", "#e66767"
];

/*
 * ROOM TEMP & RH carries ten rooms, and the task requires every one of them as
 * a distinct line on ONE chart — so faceting is not available as the escape
 * hatch the eight-slot palette normally uses, and cycling would paint two rooms
 * the same colour.
 *
 * Slots 1-8 are the documented order above, unchanged. Slots 9-10 are DERIVED,
 * not from the documented palette: candidate hues were generated in OKLCH,
 * filtered to the dark lightness band (L 0.48-0.67), the chroma floor (C>=0.10)
 * and >=3:1 contrast on #161616, then scored with the same CVD model the
 * documented slots are validated against. The resulting ten-slot order passes
 * every adjacent-pair gate - worst CVD dE 8.4 (protan), worst normal-vision
 * dE 19.3. This deviation from the "documented palette only" rule is forced by
 * the task's ten-series, two-chart requirement and is reported as such.
 */
const ROOM_CHART_COLORS = HISTORY_SERIES_COLORS.concat(["#62891b", "#6274c1"]);

/*
 * Room -> colour slot, assigned on first sight and kept for the life of the
 * page. Colour follows the room's identity, not its position in the current
 * room list, so narrowing the date range never repaints the rooms that remain,
 * and the Temperature and Humidity charts always agree on a room's colour.
 *
 * Ten rooms fill ten slots exactly. An eleventh room would wrap onto slot 1,
 * which is why the count is asserted in the panel note rather than left
 * implicit.
 */
const ROOM_COLOR_SLOTS = new Map();

function roomChartColor(roomKey) {
    if (!ROOM_COLOR_SLOTS.has(roomKey)) {
        ROOM_COLOR_SLOTS.set(roomKey, ROOM_COLOR_SLOTS.size % ROOM_CHART_COLORS.length);
    }

    return ROOM_CHART_COLORS[ROOM_COLOR_SLOTS.get(roomKey)];
}

/*
 * ENERGY carries eleven CT channels, nine CCP and nine CHWP, and the task
 * requires every one of them as a distinct line on ONE combined chart — so the
 * eight documented slots cannot cover it and the usual "facet instead of
 * cycling" escape hatch is unavailable (facets are the Overview mode, not the
 * combined one).
 *
 * Slots 1-8 are the documented order, unchanged. Slots 9-11 are DERIVED, by the
 * same method as the ROOM extension above: candidates generated in OKLCH,
 * filtered to the dark lightness band (L 0.48-0.67), the chroma floor (C>=0.10)
 * and >=3:1 contrast on this panel's #161616 surface, then hill-climbed against
 * the same CVD model.
 *
 * Verified with the skill's validator on the real surface:
 *   node scripts/validate_palette.js "<11 slots>" --mode dark --surface "#161616"
 *   -> ALL CHECKS PASS, no warnings. Worst adjacent pair CVD dE 8.4 (protan),
 *      worst adjacent normal-vision dE 19.3.
 *
 * An earlier search reported that no clone-free eleven-hue set existed. That was
 * a sampling artefact, not a real ceiling: a hill-climb that trades adjacent
 * headroom against base-spread finds this trio, whose worst distance to ANY
 * other slot is 16.3 - comfortably clear of a near-clone.
 */
const ENERGY_CHART_COLORS = HISTORY_SERIES_COLORS.concat(["#7136f5", "#835c00", "#c91fe8"]);

/*
 * Unit -> colour slot.
 *
 * Keyed by the unit's POSITION in the category's full inventory, not by the
 * unit number and not by the order it appears in a chart. Three reasons:
 *
 *  - Unit numbers are not contiguous. CT is 1-6 then 9-13; indexing by number
 *    would run off the end of an eleven-slot palette and wrap CT 12 onto CT 1's
 *    colour, which is exactly the "two channels, one hue" failure the extended
 *    palette exists to prevent.
 *  - The inventory order is stable, so a channel's colour survives a legend
 *    hide/show and a date-range change. An insertion-ordered map would hand out
 *    a fresh slot on every rebuild and repaint the lines still on screen.
 *  - Each category numbers its own units from its own inventory, so CT 1, CCP 1
 *    and CHWP 1 all take slot 1 — the same convention the table's columns use,
 *    where "CT 1" and "CCP 1" are both the first column.
 *
 * `units` is the category's FULL unit list from the API, never the subset being
 * charted, so narrowing the view never shifts a colour.
 */
function energyChartColor(units, unit) {
    const i = units.findIndex(u => String(u.unit) === String(unit));

    return ENERGY_CHART_COLORS[(i < 0 ? 0 : i) % ENERGY_CHART_COLORS.length];
}

/*
 * Fixed, exact thresholds for the two ROOM charts. These are annotation only:
 * they colour nothing, alarm nothing and classify nothing — the panel merely
 * draws a line where the value is reached.
 */
const ROOM_CHART_REFERENCE = {
    temp: { value: 30, label: "30 °C" },
    rh:   { value: 65, label: "65 %RH" }
};

/*
 * Readable y-axes for the two ROOM charts.
 *
 * The band follows the readings currently in view. A fixed instrument range
 * reads well on paper but badly on a wall display: pinning 0-50 °C squeezes a
 * 26-36 °C day into the bottom fifth of the plot, and a 45-90 %RH day into the
 * middle half, so the lines flatten and the day-to-day shape — the thing the
 * chart exists to show — disappears.
 *
 * So the band is derived per draw: the data range (plus any reference line, so
 * the threshold stays on screen) is padded, then snapped outward to whole
 * multiples of the tick step. Snapping outward is what guarantees the axis
 * never clips an outlier — the bounds can only move away from the data, never
 * into it — and the padding is what keeps the extreme lines off the frame.
 *
 * `preferred` lists the steps that read best for each metric (2 or 5 °C,
 * 5 or 10 %RH). They are a preference, not a rule: a preferred step is used
 * only when it leaves a legible number of intervals, so a narrow filter falls
 * back to a finer step rather than collapsing to one or two giant intervals.
 * `pad` is a fraction of the data span, and `target` is the interval count the
 * step search aims for.
 */
const ROOM_CHART_AXIS = {
    temp: { pad: 0.06, target: 6, preferred: [2, 5] },
    rh:   { pad: 0.06, target: 6, preferred: [5, 10] }
};

const HISTORY_CHART = {
    gridline: "#2c2c2a",
    axis: "#383835",
    muted: "#898781",
    text: "#c3c2b7",
    /*
     * The reference line. The panel's primary ink, chosen by measurement over
     * the app's other ink and status colours: it separates from all ten room
     * colours (worst all-pairs dE 28.0 under CVD, 31.4 normal) and clears the
     * 15.7:1 contrast mark on #161616. The muted grey and the status reds
     * COLLIDE with room hues under CVD (dE 1.1 and 1.3) and are not usable here.
     */
    reference: "#f0efec"
};

/* Pad the x span so the first/last marker is not clipped by the plot edge. */
const HISTORY_X_PAD = 10;
const HISTORY_TOP_PAD = 10;
const HISTORY_BOTTOM_PAD = 22;
const HISTORY_LEFT_PAD = 54;
const HISTORY_RIGHT_PAD = 14;

/*
 * Facets are drawn a third of the width, so the y-axis gutter is trimmed and
 * only a few ticks are shown — at that size a full tick column would be wider
 * than the plot it labels.
 */
const HISTORY_FACET_LEFT_PAD = 38;

/*
 * The readable band for y-axis intervals. Below five the grid is coarse enough
 * that a reader cannot interpolate a value between the lines; above eight the
 * labels crowd and the chart turns into a ladder. The general step search only
 * considers steps that land inside this band, which is what stops a narrow date
 * filter from collapsing to two or three huge intervals.
 *
 * A step the caller explicitly prefers gets a wider band, so a 20 °C span can
 * still take the preferred 5 °C step (four intervals) rather than being pushed
 * to an unpreferred 2.5 °C just to reach five. Four intervals is still legible;
 * the lower bound here exists only to reject a preferred step that would leave
 * the axis nearly unlabelled.
 */
const HISTORY_TICK_MIN = 5;
const HISTORY_TICK_MAX = 8;
const HISTORY_PREFERRED_TICK_MIN = 4;
const HISTORY_PREFERRED_TICK_MAX = 10;

/*
 * Normalise `options.referenceLines` into a list of { value, label }.
 *
 * Optional everywhere: ENERGY never passes it, so its charts are untouched.
 * Anything that is not a finite number is dropped rather than coerced, so a
 * bad caller cannot silently draw a line at 0.
 */
function historyReferenceLines(opts) {
    const raw = opts && opts.referenceLines;

    if (!Array.isArray(raw)) return [];

    return raw
        .filter(r => r && Number.isFinite(Number(r.value)))
        .map(r => ({
            value: Number(r.value),
            label: r.label === undefined ? String(r.value) : String(r.label)
        }));
}

function historyChartGeometry(canvas, series, options) {
    const opts = options || {};
    const rect = canvas.getBoundingClientRect();
    const dpr = window.devicePixelRatio || 1;
    const w = Math.max(160, Math.round(rect.width));
    const h = Math.max(90, Math.round(rect.height));

    /* Backing store at device resolution; CSS size stays as laid out. */
    canvas.width = Math.round(w * dpr);
    canvas.height = Math.round(h * dpr);

    const ctx = canvas.getContext("2d");
    ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
    ctx.clearRect(0, 0, w, h);

    const plot = {
        left: opts.compact ? HISTORY_FACET_LEFT_PAD : HISTORY_LEFT_PAD,
        right: w - HISTORY_RIGHT_PAD,
        top: HISTORY_TOP_PAD,
        /*
         * A facet still draws its first/last x labels, so it needs the same
         * label band as a full chart — trimming it here clips the text.
         */
        bottom: h - HISTORY_BOTTOM_PAD
    };

    let min = Infinity;
    let max = -Infinity;

    series.forEach(s => s.points.forEach(p => {
        if (p.value === null || p.value === undefined) return;
        if (p.value < min) min = p.value;
        if (p.value > max) max = p.value;
    }));

    if (!Number.isFinite(min)) {
        min = 0;
        max = 1;
    }

    /*
     * A shared scale across facets is what makes them comparable, so the
     * caller can pin the range. Only fall back to the local range when it
     * was not supplied.
     */
    if (Number.isFinite(opts.yMin)) min = opts.yMin;
    if (Number.isFinite(opts.yMax)) max = opts.yMax;

    /*
     * A reference line has to be on screen to be a reference. When a narrow
     * date range leaves the threshold outside the data band, the band is
     * widened to reach it rather than letting the line vanish off-plot —
     * an invisible 30 °C line would read as "no threshold here". Only an
     * explicitly pinned range is left alone.
     *
     * A pinned range also means the band is the caller's fixed scale, and that
     * scale must not depend on whether a reference line was passed: widening it
     * would hand the same chart two different grids, one per call site.
     */
    const pinnedRange = Number.isFinite(opts.yMin) || Number.isFinite(opts.yMax);

    if (!pinnedRange) {
        historyReferenceLines(opts).forEach(ref => {
            if (ref.value < min) min = ref.value;
            if (ref.value > max) max = ref.value;
        });
    }

    if (min === max) {
        /* A flat series still needs a band, or every point sits on the edge. */
        min -= 1;
        max += 1;
    }

    /*
     * Headroom so the extreme line never rides the frame, and an outward snap
     * of the bounds to whole tick steps. Both are opt-in: ENERGY does not ask
     * for them and must keep the band it has always drawn, so a caller that
     * passes neither `autoScale` nor `padFraction` sees the plain data range.
     *
     * The padding is a fraction of the span (not a fixed amount), so the
     * proportion is the same whether the readings span 4 °C or 40. A flat
     * series — min and max already separated above — still pads, because the
     * span it is given is the widened one, not zero.
     */
    const autoScale = opts.autoScale === true || Number.isFinite(opts.padFraction);
    let step = Number.isFinite(opts.yStep) && opts.yStep > 0 ? opts.yStep : null;

    if (!pinnedRange && autoScale) {
        const frac = Number.isFinite(opts.padFraction) ? opts.padFraction : 0;
        /*
         * The flat-series case was already widened above, so the span here is
         * never zero and the padding is always a real fraction of it.
         */
        const pad = frac > 0 ? (max - min) * frac : 0;

        if (pad > 0) {
            min -= pad;
            max += pad;
        }

        /*
         * A quantity that cannot be negative must not be given a negative axis.
         *
         * Daily kWh usage is always >= 0, but the padding above is symmetric, so
         * a channel whose minimum is 0 gets its band pushed below zero — and
         * since the snap then rounds OUTWARD to a whole step, a 0-858 channel
         * with a 200 step lands on -200..1000. That draws negative energy on the
         * axis and wastes a fifth of the plot on a range that cannot occur.
         *
         * The floor is applied BEFORE the step is chosen and the bounds snapped,
         * so 0 stays an exact multiple of the step and the top gridline still
         * lands on the frame. Clamping after the snap would break that.
         */
        if (opts.nonNegative === true) {
            if (min < 0) min = 0;
            if (max <= min) max = min + 1;
        }

        /*
         * Snap the padded band outward to whole multiples of the tick step, so
         * the top and bottom gridlines land exactly on the plot frame instead
         * of floating just inside it. Outward only: the bounds can move away
         * from the data but never into it, which is what guarantees no outlier
         * is clipped even after rounding. The step is decided here rather than
         * in the tick builder so the bounds and the ticks cannot disagree.
         */
        step = historyAxisStep(max - min, opts.preferredSteps, opts.tickTarget);

        if (step > 0) {
            min = Math.floor(min / step + 1e-9) * step;
            max = Math.ceil(max / step - 1e-9) * step;
        }
    }

    const valueSpan = max - min;
    const pointCount = series.length ? series[0].points.length : 1;

    /*
     * A single point has no span to interpolate across, so it is centred
     * rather than left sitting on the y-axis.
     */
    const xAt = i => pointCount <= 1
        ? (plot.left + plot.right) / 2
        : plot.left + (plot.right - plot.left) * (i / (pointCount - 1));
    const yAt = v => plot.bottom - (plot.bottom - plot.top) * ((v - min) / valueSpan);

    return { ctx, w, h, plot, min, max, xAt, yAt, pointCount, dpr, step };
}

/*
 * Pick the y-axis interval for a band, preferring the steps that read best for
 * the metric (2/5 °C, 5/10 %RH).
 *
 * A preferred step is accepted over a wider interval count than the general
 * ladder, because "prefer 2 or 5 °C" is the stronger instruction: a 20 °C span
 * is better served by 5 °C (four intervals) than by a fallback 2.5 °C, even
 * though four is under the five-interval aim. Only when no preferred step is
 * reasonable at all — a narrow filter, where every preferred step collapses to
 * two or three intervals — does the search widen to the full 1/2/5 ladder, and
 * there the stricter five-to-eight band applies. Either way the count is
 * bounded, so the axis can never come out crowded.
 */
function historyAxisStep(span, preferred, target) {
    const goal = Math.max(2, Number.isFinite(target) ? target : 6);
    const mag = Math.pow(10, Math.floor(Math.log10(span / goal)));
    const band = (n, lo, hi) => n >= lo && n <= hi;
    /* Nearest to the target count wins; ties break toward the finer step. */
    const better = (a, b) => b === null
        || Math.abs(a.n - goal) < Math.abs(b.n - goal)
        || (Math.abs(a.n - goal) === Math.abs(b.n - goal) && a.step < b.step);

    let best = null;

    (Array.isArray(preferred) ? preferred : []).forEach(step => {
        if (!(step > 0)) return;
        const n = Math.round(span / step);
        if (band(n, HISTORY_PREFERRED_TICK_MIN, HISTORY_PREFERRED_TICK_MAX)
            && better({ step, n }, best)) {
            best = { step, n };
        }
    });

    if (best) return best.step;

    [0.5, 1, 2, 2.5, 5, 10, 20].forEach(m => {
        const step = m * mag;
        const n = Math.round(span / step);
        if (band(n, HISTORY_TICK_MIN, HISTORY_TICK_MAX) && better({ step, n }, best)) {
            best = { step, n };
        }
    });

    /* Nothing lands in the band (a very wide or very narrow span): take the
     * magnitude that comes closest rather than leaving the axis unlabelled. */
    if (!best) {
        const step = mag > 0 ? mag : span / goal;
        return step > 0 ? step : span;
    }

    return best.step;
}

/*
 * Axis ticks rounded to clean numbers.
 *
 * The step is chosen by how many ticks actually land inside the data range,
 * not by the span alone. A span-derived step can fall almost entirely outside
 * the range — a 25.6-37.8 band with a step of 10 leaves a single usable tick —
 * which is unreadable, so every candidate step is tried and the one closest to
 * the requested count (but never fewer than two) wins. Ticks are then built
 * from the first one at or above `min`, so none are drawn outside the plot.
 */
function historyAxisTicks(min, max, target, step) {
    const span = max - min;

    if (!(span > 0)) return [min];

    /*
     * A caller can pin the step, for an axis that must read the same on every
     * date range and every screen. Ticks are still built from the first
     * multiple at or above `min`, so a pinned step can never place a tick
     * outside the plot — the same guarantee the derived path below gives.
     */
    if (Number.isFinite(step) && step > 0) {
        const first = Math.ceil(min / step - 1e-9) * step;
        const ticks = [];

        for (let v = first; v <= max + 1e-9; v += step) {
            ticks.push(Number(v.toFixed(10)));
        }

        return ticks.length ? ticks : [min];
    }

    const goal = Math.max(2, target);
    const mag = Math.pow(10, Math.floor(Math.log10(span / goal)));

    let best = null;

    [0.5, 1, 2, 2.5, 5, 10, 20].forEach(m => {
        const step = m * mag;
        const first = Math.ceil(min / step) * step;
        const count = Math.floor((max - first) / step + 1e-9) + 1;

        if (count < 2) return;

        const score = Math.abs(count - goal);

        if (best === null || score < best.score) best = { step, first, count, score };
    });

    /* Too narrow for any step to fit twice: label the ends rather than nothing. */
    if (!best) return [min, max];

    const ticks = [];

    for (let i = 0; i < best.count; i++) {
        ticks.push(Number((best.first + i * best.step).toFixed(10)));
    }

    return ticks;
}

/*
 * Draw one chart. `series` is [{ name, color, points: [{ label, value, full }] }].
 *
 * A point whose value is null leaves a real gap in the line — the geometry
 * simply skips it — so a missing reading reads as missing rather than as zero
 * at the baseline.
 */
function drawHistoryChart(canvas, series, options) {
    const opts = options || {};
    const unit = opts.unit || "";
    const visible = series.filter(s => s.points.some(p => !isMissingValue(p.value)));

    if (!visible.length) {
        const dpr = window.devicePixelRatio || 1;
        const rect = canvas.getBoundingClientRect();
        if (rect.width > 0 && rect.height > 0) {
            canvas.width = Math.round(rect.width * dpr);
            canvas.height = Math.round(rect.height * dpr);
        }
        const ctx = canvas.getContext("2d");
        if (ctx) ctx.clearRect(0, 0, canvas.width, canvas.height);
        return null;
    }

    const geo = historyChartGeometry(canvas, visible, opts);
    const { ctx, plot, min, max, xAt, yAt, pointCount } = geo;

    canvas.dataset.chartMin = String(min);
    canvas.dataset.chartMax = String(max);

    /*
     * The step comes back from the geometry, which chose it to snap the bounds.
     * A facet is drawn a third of the width, so its labels are given more room
     * by asking for fewer intervals; the step preference is unchanged. An
     * explicit `tickTarget` overrides that default — a facet that carries a real
     * axis needs real ticks, and two is what left the ENERGY plots labelled only
     * at the bottom. When the geometry pinned a step, that step governs and this
     * count is not consulted at all.
     */
    const tickTarget = Number.isFinite(opts.tickTarget)
        ? opts.tickTarget
        : (opts.compact ? 2 : 5);
    const ticks = historyAxisTicks(min, max, tickTarget, geo.step || opts.yStep);

    /* Recessive chart chrome: solid hairlines one step off the surface. */
    ctx.lineWidth = 1;
    ctx.strokeStyle = HISTORY_CHART.gridline;
    ctx.fillStyle = HISTORY_CHART.muted;
    ctx.font = "10px Arial, Helvetica, sans-serif";
    ctx.textAlign = "right";
    ctx.textBaseline = "middle";

    ticks.forEach(t => {
        const y = Math.round(yAt(t)) + 0.5;
        ctx.beginPath();
        ctx.moveTo(plot.left, y);
        ctx.lineTo(plot.right, y);
        ctx.stroke();
        ctx.fillText(formatCompactNumber(t), plot.left - 6, y);
    });

    /* Baseline is a step stronger than the gridlines. */
    ctx.strokeStyle = HISTORY_CHART.axis;
    ctx.beginPath();
    ctx.moveTo(plot.left, Math.round(plot.bottom) + 0.5);
    ctx.lineTo(plot.right, Math.round(plot.bottom) + 0.5);
    ctx.stroke();

    /*
     * X labels: thinned so they never collide on a narrow screen. A facet
     * shows the first and last tick only — its title carries the identity.
     */
    ctx.textAlign = "center";
    ctx.textBaseline = "top";
    ctx.fillStyle = HISTORY_CHART.muted;

    if (opts.hideAxisLabels) {
        if (pointCount > 0) {
            const first = opts.axisLabel
                ? opts.axisLabel(visible[0].points[0].label)
                : visible[0].points[0].label;
            const last = opts.axisLabel
                ? opts.axisLabel(visible[0].points[pointCount - 1].label)
                : visible[0].points[pointCount - 1].label;
            ctx.textAlign = "left";
            ctx.fillText(first, plot.left, plot.bottom + 5);
            ctx.textAlign = "right";
            ctx.fillText(last, plot.right, plot.bottom + 5);
        }
    } else {
        const stepX = Math.max(1, Math.ceil(pointCount / Math.max(2, Math.floor(geo.w / 78))));

        visible[0].points.forEach((p, i) => {
            if (i % stepX !== 0 && i !== pointCount - 1) return;
            const label = opts.axisLabel ? opts.axisLabel(p.label) : p.label;
            ctx.fillText(label, xAt(i), plot.bottom + 6);
        });
    }

    /* Series, thinnest first so the loudest line ends on top. */
    visible.forEach(s => {
        ctx.strokeStyle = s.color;
        ctx.lineWidth = opts.compact ? 1.5 : 2;
        ctx.lineJoin = "round";
        ctx.lineCap = "round";
        ctx.beginPath();

        let open = false;

        s.points.forEach((p, i) => {
            if (isMissingValue(p.value)) {
                open = false;
                return;
            }

            const x = xAt(i);
            const y = yAt(p.value);

            if (open) {
                ctx.lineTo(x, y);
            } else {
                ctx.moveTo(x, y);
                open = true;
            }
        });

        ctx.stroke();
    });

    /*
     * End markers: one per series, never one per point. A 2px surface ring
     * keeps them legible where lines cross.
     */
    visible.forEach(s => {
        for (let i = s.points.length - 1; i >= 0; i--) {
            if (isMissingValue(s.points[i].value)) continue;

            const x = xAt(i);
            const y = yAt(s.points[i].value);

            ctx.beginPath();
            ctx.arc(x, y, opts.compact ? 3 : 4, 0, Math.PI * 2);
            ctx.fillStyle = s.color;
            ctx.fill();
            ctx.lineWidth = 2;
            ctx.strokeStyle = "#161616";
            ctx.stroke();
            break;
        }
    });

    /*
     * Reference lines are drawn AFTER the series and dashed on purpose.
     *
     * Underneath ten lines a solid rule would simply be painted over wherever
     * it matters, so it goes on top; and it is dashed rather than solid so a
     * room crossing the threshold stays visible through the gaps. The dash is
     * what separates it from the gridlines, which are solid and recessive —
     * dashing a gridline would be noise, dashing a real threshold is the
     * signal.
     */
    historyReferenceLines(opts).forEach(ref => {
        /* Skip a threshold that the plot band does not actually reach. */
        if (ref.value < min || ref.value > max) return;

        const y = Math.round(yAt(ref.value)) + 0.5;

        ctx.save();
        ctx.setLineDash([6, 4]);
        ctx.lineWidth = 1.5;
        ctx.strokeStyle = HISTORY_CHART.reference;
        ctx.beginPath();
        ctx.moveTo(plot.left, y);
        ctx.lineTo(plot.right, y);
        ctx.stroke();
        ctx.restore();

        /*
         * A label chip, so the value is read off the chart, not guessed.
         *
         * It sits at the LEFT edge, just inside the plot. The right edge is
         * where every series carries its end marker, and a 14px chip there
         * would cover one; the left edge is only line starts.
         */
        ctx.font = "10px Arial, Helvetica, sans-serif";
        ctx.textBaseline = "middle";
        ctx.textAlign = "left";

        const text = ref.label;
        const tw = ctx.measureText(text).width;
        const bx = plot.left + 3;
        const by = y - 7;

        ctx.fillStyle = HISTORY_CHART.reference;
        ctx.fillRect(bx, by, tw + 8, 14);

        ctx.fillStyle = "#161616";
        ctx.fillText(text, bx + 4, y + 0.5);
    });

    /* Y-axis unit caption, so the scale is never ambiguous. */
    if (unit && !opts.compact) {
        ctx.save();
        ctx.translate(12, (plot.top + plot.bottom) / 2);
        ctx.rotate(-Math.PI / 2);
        ctx.textAlign = "center";
        ctx.textBaseline = "top";
        ctx.fillStyle = HISTORY_CHART.muted;
        ctx.font = "10px Arial, Helvetica, sans-serif";
        ctx.fillText(unit, 0, 0);
        ctx.restore();
    }

    return geo;
}

/*
 * Tooltip. A crosshair picks the nearest x index rather than requiring the
 * pointer to land on a 4px dot, so the hit target is a whole column.
 */
function attachHistoryChartHover(canvas, series, options) {
    const geoState = canvas.__historyGeo;
    if (!geoState) return;

    const opts = options || {};
    const visible = series.filter(s => s.points.some(p => !isMissingValue(p.value)));

    if (!visible.length) return;

    let tip = canvas.parentElement.querySelector(".history-chart-tooltip");

    if (!tip) {
        tip = document.createElement("div");
        tip.className = "history-chart-tooltip";
        canvas.parentElement.appendChild(tip);
    }

    const move = ev => {
        const rect = canvas.getBoundingClientRect();
        const x = ev.clientX - rect.left;
        const points = visible[0].points;
        const span = geoState.plot.right - geoState.plot.left;

        let idx = 0;

        if (points.length > 1 && span > 0) {
            idx = Math.round((x - geoState.plot.left) / span * (points.length - 1));
            idx = Math.max(0, Math.min(points.length - 1, idx));
        }

        const rows = visible.map(s => {
            const p = s.points[idx] || {};
            return {
                name: s.name,
                color: s.color,
                value: formatCompactNumber(p.value),
                missing: isMissingValue(p.value)
            };
        });

        const head = opts.tipTitle
            ? opts.tipTitle(points[idx] ? points[idx].label : "")
            : (points[idx] ? points[idx].label : "");

        tip.innerHTML = "";

        const h = document.createElement("div");
        h.className = "history-chart-tip-head";
        h.textContent = head + (opts.unit ? "  (" + opts.unit + ")" : "");
        tip.appendChild(h);

        rows.forEach(r => {
            const line = document.createElement("div");
            line.className = "history-chart-tip-row";

            const sw = document.createElement("span");
            sw.className = "history-chart-swatch";
            sw.style.background = r.missing ? "transparent" : r.color;
            if (r.missing) sw.style.border = "1px solid " + HISTORY_CHART.muted;
            line.appendChild(sw);

            const nm = document.createElement("span");
            nm.className = "history-chart-tip-name";
            nm.textContent = r.name;
            line.appendChild(nm);

            const val = document.createElement("span");
            val.className = "history-chart-tip-value";
            val.textContent = r.missing ? "no reading" : r.value;
            if (r.missing) val.style.color = HISTORY_CHART.muted;
            line.appendChild(val);

            tip.appendChild(line);
        });

        tip.style.display = "block";

        /* Flip the tip to the other side of the crosshair near the right edge. */
        const tipW = tip.offsetWidth;
        const px = geoState.xAt(idx);
        tip.style.left = (px + 14 + tipW > rect.width ? px - 14 - tipW : px + 14) + "px";
        tip.style.top = "10px";
    };

    const leave = () => { tip.style.display = "none"; };

    /*
     * Replace rather than accumulate. A panel can now be redrawn without being
     * rebuilt - the ENERGY legend toggles a series on and off in place - and
     * stacking a second listener per redraw would leave stale closures holding
     * a superseded geometry, so a hover could report the previous filter's
     * values.
     */
    if (canvas.__historyHover) {
        canvas.removeEventListener("mousemove", canvas.__historyHover.move);
        canvas.removeEventListener("mouseleave", canvas.__historyHover.leave);
    }

    canvas.__historyHover = { move, leave };

    canvas.addEventListener("mousemove", move);
    canvas.addEventListener("mouseleave", leave);
}

/* Tracked so a re-render replaces the previous resize handler instead of
   stacking a new listener on every chart draw. */
let historyChartResizeEntries = [];
let historyChartResizePruneQueued = false;
let historyChartResizeHandler = null;
let historyChartResizeTimer = null;

/*
 * Build the chart panel. The caller supplies the series and the labels; this
 * owns only the DOM shell, so both pages look identical.
 */
function buildHistoryChartPanel(config) {
    const panel = document.createElement("div");
    panel.className = "history-chart-panel";

    if (config.panelId) {
        panel.dataset.chartPanel = config.panelId;
    }

    const head = document.createElement("div");
    head.className = "history-chart-head";

    const title = document.createElement("div");
    title.className = "history-chart-title";
    title.textContent = config.title;
    head.appendChild(title);

    const meta = document.createElement("div");
    meta.className = "history-chart-meta";
    meta.textContent = config.meta || "";
    head.appendChild(meta);

    panel.appendChild(head);

    const hasData = config.series.some(s => s.points.some(p => !isMissingValue(p.value)));

    if (!hasData) {
        const empty = document.createElement("div");
        empty.className = "history-chart-empty";
        empty.textContent = config.emptyText || "No chartable values for this filter.";
        panel.appendChild(empty);
        return panel;
    }

    /*
     * Series are drawn in the documented order and never cycled. Past the
     * eight slots the chart does not generate a ninth hue — it facets into
     * small multiples, one panel per series, each keeping its own slot colour.
     * That is also the honest choice for this data: eleven lines on one plot
     * would overlap into an unreadable band.
     *
     * `config.combine` opts out of that fallback. The ROOM page sets it because
     * its task requires exactly two charts with all ten rooms combined, and it
     * supplies its own validated ten-slot palette to make that legible. ENERGY
     * does not set it, so its faceting behaviour is unchanged.
     */
    const visible = config.series.filter(s => s.points.some(p => !isMissingValue(p.value)));

    if (config.forceFacets || (!config.combine && visible.length > HISTORY_SERIES_COLORS.length)) {
        return buildHistoryFacets(panel, config, visible);
    }

    const canvasWrap = document.createElement("div");
    canvasWrap.className = "history-chart-canvas-wrap";

    const canvas = document.createElement("canvas");
    canvasWrap.appendChild(canvas);
    panel.appendChild(canvasWrap);

    /*
     * A legend is shown only for two or more series. One series needs no
     * legend box — the panel title already names what is plotted.
     *
     * When `config.legendToggle` is set the legend becomes the series control:
     * clicking an entry hides or shows that one line, and the axis is re-derived
     * from whatever remains on screen. The flag is opt-in because this panel is
     * shared with ROOM TEMP & RH, whose legend stays exactly as it was.
     *
     * The hidden set is keyed by series NAME, not index: the same panel is
     * rebuilt on every filter change and the series array can be reordered or
     * shortened, and an index-keyed set would hide a different channel after a
     * re-render.
     */
    const hidden = config.sharedHidden || new Set();

    if (visible.length >= 2 || (config.legendActions && visible.length >= 1)) {
        const legend = document.createElement("div");
        legend.className = "history-chart-legend";

        visible.forEach(s => {
            const item = document.createElement("span");
            item.className = "history-chart-legend-item";
            item.dataset.seriesName = s.name;

            const sw = document.createElement("span");
            sw.className = "history-chart-swatch";
            sw.style.background = s.color;
            item.appendChild(sw);

            const txt = document.createElement("span");
            txt.textContent = s.name;
            item.appendChild(txt);

            if (config.legendToggle) {
                item.classList.add("is-toggleable");
                item.setAttribute("role", "button");
                item.setAttribute("tabindex", "0");

                const itemKey = s.name;

                const toggle = () => {
                    if (config.onToggle) {
                        config.onToggle(itemKey);
                        return;
                    }

                    /*
                     * Never hide the last line. An empty plot with a live legend
                     * reads as "this filter has no data", which is a different
                     * and false statement — so the final visible series stays.
                     */
                    if (hidden.has(itemKey)) {
                        hidden.delete(itemKey);
                    } else if (visible.length - hidden.size > 1) {
                        hidden.add(itemKey);
                    }

                    item.classList.toggle("is-hidden", hidden.has(itemKey));
                    item.setAttribute("aria-pressed", hidden.has(itemKey) ? "false" : "true");
                    redraw();
                };

                const isHidden = hidden.has(itemKey);
                item.classList.toggle("is-hidden", isHidden);
                item.setAttribute("aria-pressed", isHidden ? "false" : "true");
                item.addEventListener("click", toggle);
                item.addEventListener("keydown", ev => {
                    if (ev.key === "Enter" || ev.key === " ") {
                        ev.preventDefault();
                        toggle();
                    }
                });
            }

            legend.appendChild(item);
        });

        if (config.legendActions) {
            const actions = document.createElement("span");
            actions.className = "history-chart-legend-actions";

            const btnAll = document.createElement("button");
            btnAll.type = "button";
            btnAll.className = "history-chart-legend-btn history-chart-legend-btn-all";
            btnAll.title = "Select all series";
            btnAll.setAttribute("aria-label", "Select all series");
            btnAll.innerHTML = '<svg class="history-chart-legend-btn-icon" width="12" height="12" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="3.5 8.5 6.5 11.5 12.5 4.5"></polyline></svg><span>Select All</span>';
            btnAll.addEventListener("click", () => {
                if (config.onSelectAll) {
                    config.onSelectAll();
                } else {
                    hidden.clear();
                    legend.querySelectorAll(".history-chart-legend-item").forEach(item => {
                        item.classList.remove("is-hidden");
                        item.setAttribute("aria-pressed", "true");
                    });
                    redraw();
                }
            });

            const btnNone = document.createElement("button");
            btnNone.type = "button";
            btnNone.className = "history-chart-legend-btn history-chart-legend-btn-none";
            btnNone.title = "Unselect all series";
            btnNone.setAttribute("aria-label", "Unselect all series");
            btnNone.innerHTML = '<svg class="history-chart-legend-btn-icon" width="12" height="12" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="4" y1="4" x2="12" y2="12"></line><line x1="12" y1="4" x2="4" y2="12"></line></svg><span>Unselect All</span>';
            btnNone.addEventListener("click", () => {
                if (config.onUnselectAll) {
                    config.onUnselectAll();
                } else {
                    config.series.forEach(s => hidden.add(s.name));
                    legend.querySelectorAll(".history-chart-legend-item").forEach(item => {
                        item.classList.add("is-hidden");
                        item.setAttribute("aria-pressed", "false");
                    });
                    redraw();
                }
            });

            actions.appendChild(btnAll);
            actions.appendChild(btnNone);
            legend.appendChild(actions);
        }

        panel.appendChild(legend);
    }

    if (config.note) {
        const note = document.createElement("div");
        note.className = "history-chart-note";
        note.textContent = config.note;
        panel.appendChild(note);
    }

    const canvases = [canvas];

    /*
     * Draw after layout so the canvas has a real width. getBoundingClientRect
     * inside a 0-height parent would otherwise size the plot to nothing.
     *
     * `redraw` is what the legend calls: it re-derives the plot from the series
     * still shown, so hiding a line rescales the axis to the lines that remain
     * instead of leaving them squashed into the corner of a range set by a line
     * no longer on screen. It is deliberately the same function the resize path
     * uses, so both go through one code path.
     */
    const redraw = () => {
        const shown = config.series.filter(s => !hidden.has(s.name));
        const geo = drawHistoryChart(canvas, shown, config.options || {});
        canvas.__historyGeo = geo;
        if (geo) {
            attachHistoryChartHover(canvas, shown, config.options || {});
        } else {
            const tip = canvas.parentElement.querySelector(".history-chart-tooltip");
            if (tip) tip.style.display = "none";
        }
    };

    if (config.registerRedraw) {
        config.registerRedraw(redraw);
    }

    requestAnimationFrame(redraw);
    registerHistoryChartResize(canvases, redraw);

    return panel;
}

/*
 * Small multiples for a page with more series than the palette carries. Each
 * facet is its own canvas with its own title, all sharing ONE y-scale so the
 * panels stay comparable — separate scales would make a flat room look as
 * volatile as a swinging one.
 *
 * The shared band is normally computed here from the visible series. A caller
 * may instead pin it with `config.facetRange`, which ENERGY's Overview mode does
 * so the band can start at 0 (usage is a quantity, so a zero base is what makes
 * the panels comparable at all). The pinned range is also the natural place to
 * put that zero base: a facet is a fixed 116px tall, so a zero-based band on a
 * per-facet scale would collapse an all-zero channel to a degenerate 0-1 axis
 * and stack its ticks on top of each other.
 */
function buildHistoryFacets(panel, config, visible) {
    let yMin = Infinity;
    let yMax = -Infinity;

    if (config.facetRange && Number.isFinite(config.facetRange.min)
        && Number.isFinite(config.facetRange.max)) {
        yMin = config.facetRange.min;
        yMax = config.facetRange.max;
    } else {
        visible.forEach(s => s.points.forEach(p => {
            if (isMissingValue(p.value)) return;
            if (p.value < yMin) yMin = p.value;
            if (p.value > yMax) yMax = p.value;
        }));

        if (!Number.isFinite(yMin)) { yMin = 0; yMax = 1; }
        if (yMin === yMax) { yMin -= 1; yMax += 1; }
    }

    const grid = document.createElement("div");
    grid.className = "history-chart-facets";

    /*
     * A fixed column count, when asked for, instead of the stylesheet's
     * auto-fit. Eleven CT channels land as four tidy rows of three rather than
     * a ragged last row, which keeps the panels the same width as each other.
     */
    if (Number.isFinite(config.facetColumns) && config.facetColumns > 0) {
        grid.style.gridTemplateColumns = "repeat(" + config.facetColumns + ", minmax(0, 1fr))";
    }

    const canvases = [];
    const renders = [];

    visible.forEach(s => {
        const facet = document.createElement("div");
        facet.className = "history-chart-facet";

        const name = document.createElement("div");
        name.className = "history-chart-facet-name";
        name.textContent = s.name;
        facet.appendChild(name);

        const wrap = document.createElement("div");
        wrap.className = "history-chart-canvas-wrap is-facet";

        const canvas = document.createElement("canvas");
        wrap.appendChild(canvas);
        facet.appendChild(wrap);

        grid.appendChild(facet);

        canvases.push(canvas);

        renders.push(() => {
            const opts = Object.assign({}, config.options || {}, {
                compact: true,
                hideAxisLabels: true,
                /*
                 * The facet path normally asks for two ticks. That is what left
                 * every ENERGY plot with only its bottom tick labelled — "0" and
                 * "100" across a 0-152 band, "0" and "500" across 0-888 — so the
                 * caller can raise the count, and Overview does.
                 */
                tickTarget: Number.isFinite(config.facetTickTarget)
                    ? config.facetTickTarget
                    : 2,
                /* The shared band, pinned so every facet reads the same scale. */
                yMin: yMin,
                yMax: yMax
            });

            const geo = drawHistoryChart(canvas, [s], opts);
            canvas.__historyGeo = geo;
            if (geo) attachHistoryChartHover(canvas, [s], opts);
        });
    });

    panel.appendChild(grid);

    if (config.note) {
        const note = document.createElement("div");
        note.className = "history-chart-note";
        note.textContent = config.note;
        panel.appendChild(note);
    }

    const render = () => renders.forEach(fn => fn());

    requestAnimationFrame(render);
    registerHistoryChartResize(canvases, render);

    return panel;
}

/*
 * One resize listener for the whole page, shared by every chart panel.
 *
 * A page can now carry more than one panel (ROOM TEMP & RH draws two), and
 * each panel registers as it is built. Replacing the handler outright — as a
 * single-panel page could — would leave only the last panel redrawing on
 * resize, so registrations ACCUMULATE.
 *
 * Stale entries are pruned so the list does not grow across re-renders, but the
 * prune is deferred to the next frame. A panel registers while its canvas is
 * still detached — the caller appends the panel only after building it — so an
 * immediate prune would evict every panel of the current pass but the last,
 * which is exactly the bug it is meant to prevent.
 */
function registerHistoryChartResize(canvases, render) {
    historyChartResizeEntries.push({ canvases: canvases, render: render });

    if (!historyChartResizePruneQueued) {
        historyChartResizePruneQueued = true;

        requestAnimationFrame(() => {
            historyChartResizePruneQueued = false;
            historyChartResizeEntries = historyChartResizeEntries
                .filter(entry => entry.canvases.some(c => c.isConnected));
        });
    }

    if (historyChartResizeHandler) {
        window.removeEventListener("resize", historyChartResizeHandler);
    }

    historyChartResizeHandler = () => {
        clearTimeout(historyChartResizeTimer);
        historyChartResizeTimer = setTimeout(() => {
            /* Also skip anything detached, in case a prune has not run yet. */
            historyChartResizeEntries.forEach(entry => {
                if (entry.canvases.some(c => c.isConnected)) entry.render();
            });
        }, 150);
    };

    window.addEventListener("resize", historyChartResizeHandler);
}

/* =========================================================
   EXCEL EXPORT (.xlsx)
   =========================================================

   Writes a genuine OOXML workbook — a ZIP container holding the
   [Content_Types].xml, _rels/.rels, xl/workbook.xml, xl/styles.xml and
   xl/worksheets/sheet1.xml parts Excel actually reads. Not CSV or HTML
   renamed, and not the SpreadsheetML 2003 single-file XML this used to emit.

   Why it changed: SpreadsheetML 2003 is what Excel for Android refuses
   outright ("file format is not supported"), and desktop Excel only opened it
   behind a "the file format and extension don't match" warning. `.xlsx` is the
   format every Excel build opens without a warning, so the bytes now match the
   extension on Android as well as on desktop.

   The ZIP is STORE (method 0, no deflate): an uncompressed xlsx is valid and
   opens everywhere, and deflate would need an implementation. That keeps the
   export dependency-free — no library, no CDN, no build step — which is the
   constraint that forced SpreadsheetML in the first place.

   Number and NULL handling are unchanged from the SpreadsheetML version, so
   the exported data still matches the table exactly: numbers stay numbers and
   a NULL reading stays an EMPTY cell, never a 0. Exporting a gap as 0 would
   claim a measurement nobody took.
   ========================================================= */

function xmlEscape(value) {
    return String(value)
        /* XML 1.0 forbids most C0 controls outright; a stray one would make the
           part unparseable and the workbook unopenable. */
        .replace(/[\u0000-\u0008\u000B\u000C\u000E-\u001F]/g, "")
        .replace(/&/g, "&amp;")
        .replace(/</g, "&lt;")
        .replace(/>/g, "&gt;")
        .replace(/"/g, "&quot;")
        .replace(/'/g, "&apos;");
}

/* ---------- ZIP container (store-only) ---------- */

const CRC32_TABLE = (() => {
    const table = new Uint32Array(256);

    for (let n = 0; n < 256; n++) {
        let c = n;

        for (let k = 0; k < 8; k++) {
            c = (c & 1) ? (0xEDB88320 ^ (c >>> 1)) : (c >>> 1);
        }

        table[n] = c >>> 0;
    }

    return table;
})();

function crc32(bytes) {
    let c = 0xFFFFFFFF;

    for (let i = 0; i < bytes.length; i++) {
        c = CRC32_TABLE[(c ^ bytes[i]) & 0xFF] ^ (c >>> 8);
    }

    return (c ^ 0xFFFFFFFF) >>> 0;
}

/*
 * A ZIP archive with every entry stored uncompressed. `files` is a list of
 * { name, data } where data is a string (UTF-8 encoded here) or a Uint8Array.
 *
 * The modification time is the fixed DOS epoch 1980-01-01 rather than "now":
 * an export has no meaningful mtime, and a constant keeps two exports of the
 * same data byte-identical, which is what makes the output testable.
 */
function zipStore(files) {
    const encoder = new TextEncoder();
    const chunks = [];
    const central = [];
    let offset = 0;

    const dosTime = 0;
    const dosDate = 33; /* 1980-01-01 */

    files.forEach(file => {
        const nameBytes = encoder.encode(file.name);
        const data = typeof file.data === "string"
            ? encoder.encode(file.data)
            : file.data;
        const crc = crc32(data);

        const local = new Uint8Array(30 + nameBytes.length);
        const lv = new DataView(local.buffer);
        lv.setUint32(0, 0x04034B50, true);  /* local file header */
        lv.setUint16(4, 20, true);          /* version needed */
        lv.setUint16(6, 0x0800, true);      /* names are UTF-8 */
        lv.setUint16(8, 0, true);           /* method: store */
        lv.setUint16(10, dosTime, true);
        lv.setUint16(12, dosDate, true);
        lv.setUint32(14, crc, true);
        lv.setUint32(18, data.length, true);
        lv.setUint32(22, data.length, true);
        lv.setUint16(26, nameBytes.length, true);
        lv.setUint16(28, 0, true);          /* extra field length */
        local.set(nameBytes, 30);

        chunks.push(local, data);

        const cd = new Uint8Array(46 + nameBytes.length);
        const cv = new DataView(cd.buffer);
        cv.setUint32(0, 0x02014B50, true);  /* central directory header */
        cv.setUint16(4, 20, true);          /* version made by */
        cv.setUint16(6, 20, true);          /* version needed */
        cv.setUint16(8, 0x0800, true);
        cv.setUint16(10, 0, true);
        cv.setUint16(12, dosTime, true);
        cv.setUint16(14, dosDate, true);
        cv.setUint32(16, crc, true);
        cv.setUint32(20, data.length, true);
        cv.setUint32(24, data.length, true);
        cv.setUint16(28, nameBytes.length, true);
        cv.setUint16(30, 0, true);          /* extra */
        cv.setUint16(32, 0, true);          /* comment */
        cv.setUint16(34, 0, true);          /* disk number */
        cv.setUint16(36, 0, true);          /* internal attributes */
        cv.setUint32(38, 0, true);          /* external attributes */
        cv.setUint32(42, offset, true);     /* offset of local header */
        cd.set(nameBytes, 46);

        central.push(cd);
        offset += local.length + data.length;
    });

    const centralSize = central.reduce((n, c) => n + c.length, 0);

    const end = new Uint8Array(22);
    const ev = new DataView(end.buffer);
    ev.setUint32(0, 0x06054B50, true);      /* end of central directory */
    ev.setUint16(4, 0, true);
    ev.setUint16(6, 0, true);
    ev.setUint16(8, files.length, true);
    ev.setUint16(10, files.length, true);
    ev.setUint32(12, centralSize, true);
    ev.setUint32(16, offset, true);
    ev.setUint16(20, 0, true);              /* comment length */

    const out = new Uint8Array(offset + centralSize + end.length);
    let p = 0;

    chunks.forEach(c => { out.set(c, p); p += c.length; });
    central.forEach(c => { out.set(c, p); p += c.length; });
    out.set(end, p);

    return out;
}

/* ---------- OOXML parts ---------- */

/* A1, B1, ... Z1, AA1 — the reference each <c> must carry. */
function xlsxColumnName(index) {
    let name = "";
    let n = index + 1;

    while (n > 0) {
        const rem = (n - 1) % 26;
        name = String.fromCharCode(65 + rem) + name;
        n = Math.floor((n - 1) / 26);
    }

    return name;
}

/*
 * Excel rejects a sheet name containing []:*?/\ or longer than 31 characters,
 * so the caller's label is sanitised rather than trusted.
 */
function xlsxSheetName(name) {
    const clean = String(name).replace(/[\[\]:*?\/\\]/g, " ").trim();

    return (clean || "Sheet1").slice(0, 31);
}

function xlsxCell(ref, value, style) {
    const s = style ? ' s="' + style + '"' : "";

    if (value === null || value === undefined || value === "") {
        return '<c r="' + ref + '"' + s + '/>';
    }

    if (typeof value === "number" && Number.isFinite(value)) {
        return '<c r="' + ref + '"' + s + '><v>' + value + '</v></c>';
    }

    /* Inline strings avoid a sharedStrings part entirely, which is one fewer
       thing to get wrong, and Excel reads them identically. */
    return '<c r="' + ref + '"' + s + ' t="inlineStr"><is><t xml:space="preserve">'
        + xmlEscape(value) + '</t></is></c>';
}

function xlsxWorksheetXml(columns, rows) {
    const header = columns
        .map((v, c) => xlsxCell(xlsxColumnName(c) + "1", v, 1))
        .join("");

    const body = rows.map((row, r) => {
        const cells = row
            .map((v, c) => xlsxCell(xlsxColumnName(c) + (r + 2), v))
            .join("");

        return '<row r="' + (r + 2) + '">' + cells + '</row>';
    }).join("");

    const lastCol = xlsxColumnName(Math.max(0, columns.length - 1));
    const lastRow = rows.length + 1;

    return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        + '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        + '<dimension ref="A1:' + lastCol + lastRow + '"/>'
        + '<sheetData>'
        + '<row r="1">' + header + '</row>'
        + body
        + '</sheetData>'
        + '</worksheet>';
}

/*
 * Minimal but complete styles part. Only one style is used — xf index 1, the
 * bold header font — but a workbook that references a style must declare it,
 * and the fills/borders/cellStyleXfs boilerplate is required for Excel to
 * accept the part at all.
 */
function xlsxStylesXml() {
    return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        + '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        + '<fonts count="2">'
        + '<font><sz val="11"/><name val="Calibri"/></font>'
        + '<font><b/><sz val="11"/><name val="Calibri"/></font>'
        + '</fonts>'
        + '<fills count="2">'
        + '<fill><patternFill patternType="none"/></fill>'
        + '<fill><patternFill patternType="gray125"/></fill>'
        + '</fills>'
        + '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
        + '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        + '<cellXfs count="2">'
        + '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
        + '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
        + '</cellXfs>'
        + '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
        + '</styleSheet>';
}

/*
 * `columns` is a list of header strings; `rows` is a list of arrays whose
 * entries are string | number | null. Null becomes an empty cell.
 *
 * Returns the workbook as bytes, ready for a Blob.
 */
function buildXlsxWorkbook(sheetName, columns, rows) {
    const workbook = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        + '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
        + ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        + '<sheets><sheet name="' + xmlEscape(xlsxSheetName(sheetName))
        + '" sheetId="1" r:id="rId1"/></sheets>'
        + '</workbook>';

    const contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        + '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        + '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        + '<Default Extension="xml" ContentType="application/xml"/>'
        + '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        + '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
        + '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
        + '</Types>';

    const rootRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        + '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        + '<Relationship Id="rId1"'
        + ' Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument"'
        + ' Target="xl/workbook.xml"/>'
        + '</Relationships>';

    const workbookRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        + '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        + '<Relationship Id="rId1"'
        + ' Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet"'
        + ' Target="worksheets/sheet1.xml"/>'
        + '<Relationship Id="rId2"'
        + ' Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles"'
        + ' Target="styles.xml"/>'
        + '</Relationships>';

    /*
     * Order matters only for readability; OOXML resolves parts through the
     * relationship graph, not through archive order.
     */
    return zipStore([
        { name: "[Content_Types].xml", data: contentTypes },
        { name: "_rels/.rels", data: rootRels },
        { name: "xl/workbook.xml", data: workbook },
        { name: "xl/_rels/workbook.xml.rels", data: workbookRels },
        { name: "xl/styles.xml", data: xlsxStylesXml() },
        { name: "xl/worksheets/sheet1.xml", data: xlsxWorksheetXml(columns, rows) }
    ]);
}

/*
 * The MIME type is the one Excel for Android matches on before it even looks
 * inside, so it has to be the real xlsx type — not the generic
 * application/vnd.ms-excel the SpreadsheetML version used.
 */
function downloadXlsx(filename, bytes) {
    const blob = new Blob([bytes], {
        type: "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
    });

    const url = URL.createObjectURL(blob);
    const a = document.createElement("a");
    a.href = url;
    a.download = filename;
    document.body.appendChild(a);
    a.click();
    document.body.removeChild(a);

    /* Revoke on the next tick: revoking synchronously can cancel the download. */
    setTimeout(() => URL.revokeObjectURL(url), 1000);
}

function exportFilename(prefix, from, to) {
    const f = from || "all";
    const t = to || "all";

    return prefix + "_" + f + "_to_" + t + ".xlsx";
}

/* =========================================================
   HISTORY TABLE HEIGHT
   =========================================================

   Measured rather than hardcoded: the control bar above the table wraps to a
   different number of lines as the window narrows, so the space left below it
   is not a constant. Everything is measured relative to the top of the table
   wrapper, so an error in the offset cannot accumulate.
   ========================================================= */

function syncHistoryTableOffset() {
    const wrap = document.querySelector(".history-table-wrap");

    if (!wrap) return;

    const top = wrap.getBoundingClientRect().top + window.scrollY;
    document.documentElement.style.setProperty("--history-vh-offset", Math.round(top) + "px");
}

let historyTableOffsetTimer = null;

window.addEventListener("resize", () => {
    if (!document.querySelector(".history-table-wrap")) return;

    clearTimeout(historyTableOffsetTimer);
    historyTableOffsetTimer = setTimeout(syncHistoryTableOffset, 150);
});

/* =========================================================
   HISTORY CONTROLS (CHART + EXPORT TO EXCEL)
   =========================================================

   These live in the filter bar because that is the bar already carrying the
   page's controls, so the layout gains a button rather than a new region. The
   filter bar is rebuilt on every render, so the button state is read from
   `showChart` rather than from the DOM.
   ========================================================= */

let showChart = false;

/*
 * Appended after APPLY/RESET so the existing controls keep their order and
 * position. Returns nothing the caller has to wire up.
 */
function appendHistoryButtons(bar, config) {
    if (!bar) return;

    if (config && config.onRefresh) {
        const refreshBtn = document.createElement("button");
        refreshBtn.type = "button";
        refreshBtn.className = "filter-button filter-button-refresh";
        refreshBtn.textContent = "REFRESH";
        refreshBtn.setAttribute("aria-label", "Refresh data");
        refreshBtn.addEventListener("click", config.onRefresh);
        bar.appendChild(refreshBtn);
    }

    const chart = document.createElement("button");
    chart.type = "button";
    chart.className = "filter-button filter-button-chart" + (showChart ? " is-active" : "");
    chart.textContent = "CHART";
    chart.setAttribute("aria-pressed", showChart ? "true" : "false");
    chart.addEventListener("click", () => {
        showChart = !showChart;
        config.onToggle();
        renderEquipment();
    });
    bar.appendChild(chart);

    const exportBtn = document.createElement("button");
    exportBtn.type = "button";
    exportBtn.className = "filter-button filter-button-export";
    exportBtn.textContent = "EXPORT TO EXCEL";
    exportBtn.addEventListener("click", config.onExport);
    bar.appendChild(exportBtn);

    if (config && config.updateTextId) {
        const updateText = document.createElement("span");
        updateText.id = config.updateTextId;
        updateText.className = "page-update-text";
        bar.appendChild(updateText);
    }
}



/* =========================================================
   ACTIVITY LOG PAGE
   =========================================================

   Server-side paginated view over equipment_status_events.
   Filters are applied in the API (prepared statements).
   This page never auto-refreshes — it is a history view.
   ========================================================= */

const ACTLOG_API_URL  = "api_actlog.php";
const ACTLOG_PER_PAGE_OPTIONS = [10, 25, 50, 100, 200];
const ACTLOG_DEFAULT_PER_PAGE = 50;

/*
 * Persistent state for the Activity Log page.
 * Survives navigation away and back, so the reader's
 * filters and page position are preserved.
 */
let actlogState = {
    page:           1,
    perPage:        ACTLOG_DEFAULT_PER_PAGE,
    period:         "all",
    dateFrom:       "",
    dateTo:         "",
    equipType:      "",
    equipId:        "",
    search:         "",
    newStatus:      "",
    data:           null,   /* last successful API response */
    loading:        false,
    error:          null,
    dateDrawerOpen: false,
};

/* ---- Detail modal ---- */

function actlogOpenDetail(evt) {
    const existing = document.querySelector(".actlog-modal-backdrop");
    if (existing) existing.remove();

    const backdrop = document.createElement("div");
    backdrop.className = "actlog-modal-backdrop";
    backdrop.addEventListener("click", e => {
        if (e.target === backdrop) backdrop.remove();
    });

    const modal = document.createElement("div");
    modal.className = "actlog-modal";
    modal.setAttribute("role", "dialog");
    modal.setAttribute("aria-modal", "true");
    modal.setAttribute("aria-label", "Event Detail");

    const title = document.createElement("div");
    title.className = "actlog-modal-title";
    title.textContent = "EVENT DETAIL — " + (evt.equipment_id || "");
    modal.appendChild(title);

    const fields = [
        { label: "ID",              value: String(evt.id) },
        { label: "Event Time",      value: (evt.event_time || "").slice(0, 23) },
        { label: "Equipment",       value: evt.equipment_id  || "—" },
        { label: "Type",            value: evt.equipment_type || "—" },
        { label: "Previous Status", value: evt.previous_status || "—" },
        { label: "New Status",      value: evt.new_status || "—" },
        { label: "Source Poller",   value: evt.source_poller || "—" },
        { label: "Point ID",        value: evt.point_id || "—" },
        { label: "Record Created",  value: (evt.created_at || "").slice(0, 23) },
    ];

    fields.forEach(f => {
        const row = document.createElement("div");
        row.className = "actlog-modal-row";

        const lbl = document.createElement("div");
        lbl.className = "actlog-modal-label";
        lbl.textContent = f.label;

        const val = document.createElement("div");
        val.className = "actlog-modal-value";
        val.textContent = f.value;

        row.appendChild(lbl);
        row.appendChild(val);
        modal.appendChild(row);
    });

    const closeBtn = document.createElement("button");
    closeBtn.type = "button";
    closeBtn.className = "actlog-modal-close";
    closeBtn.textContent = "CLOSE";
    closeBtn.addEventListener("click", () => backdrop.remove());
    modal.appendChild(closeBtn);

    backdrop.appendChild(modal);
    document.body.appendChild(backdrop);

    closeBtn.focus();
}

/* ---- Status badge helper ---- */

function actlogBadge(status) {
    const span = document.createElement("span");
    span.className = "actlog-badge";
    const s = (status || "").toUpperCase();
    if (s === "ON") {
        span.classList.add("actlog-badge-on");
        span.textContent = "ON";
    } else if (s === "OFF") {
        span.classList.add("actlog-badge-off");
        span.textContent = "OFF";
    } else {
        span.classList.add("actlog-badge-unknown");
        span.textContent = s || "—";
    }
    return span;
}

/* ---- Build one table row ---- */

function actlogBuildRow(evt) {
    const row = document.createElement("div");
    const ns = (evt.new_status || "").toUpperCase();
    row.className = "actlog-row" + (ns === "ON" ? " actlog-row-on" : (ns === "OFF" ? " actlog-row-off" : ""));
    row.setAttribute("role", "row");

    /* Time */
    const cTime = document.createElement("div");
    cTime.className = "actlog-cell actlog-cell-time";
    cTime.setAttribute("data-label", "Time");
    cTime.textContent = (evt.event_time || "").slice(0, 19).replace("T", " ");
    row.appendChild(cTime);

    /* Equipment */
    const cEquip = document.createElement("div");
    cEquip.className = "actlog-cell actlog-cell-equip";
    cEquip.setAttribute("data-label", "Equipment");
    cEquip.textContent = evt.equipment_id || "—";
    row.appendChild(cEquip);

    /* Type */
    const cType = document.createElement("div");
    cType.className = "actlog-cell actlog-cell-type";
    cType.setAttribute("data-label", "Type");
    cType.textContent = evt.equipment_type || "—";
    row.appendChild(cType);

        /* Status */
    const cStatus = document.createElement("div");
    cStatus.className = "actlog-cell";
    cStatus.setAttribute("data-label", "Status");
    cStatus.appendChild(actlogBadge(evt.new_status));
    row.appendChild(cStatus);

    /* Source poller */
    const cSource = document.createElement("div");
    cSource.className = "actlog-cell actlog-cell-source";
    cSource.setAttribute("data-label", "Source");
    cSource.textContent = evt.source_poller || "—";
    row.appendChild(cSource);

    /* Point ID */
    const cPoint = document.createElement("div");
    cPoint.className = "actlog-cell actlog-cell-point";
    cPoint.setAttribute("data-label", "Point ID");
    cPoint.textContent = evt.point_id || "—";
    cPoint.title = evt.point_id || "";
    row.appendChild(cPoint);

    /* Detail button */
    const cDetail = document.createElement("div");
    cDetail.className = "actlog-cell actlog-cell-detail";
    const btn = document.createElement("button");
    btn.type = "button";
    btn.className = "actlog-detail-btn";
    btn.textContent = "⋯";
    btn.title = "View event detail";
    btn.addEventListener("click", e => {
        e.stopPropagation();
        actlogOpenDetail(evt);
    });
    cDetail.appendChild(btn);
    row.appendChild(cDetail);

    /* Clicking the row also opens the detail */
    row.addEventListener("click", () => actlogOpenDetail(evt));

    return row;
}

/* ---- Build table header row ---- */

function actlogBuildHeader() {
    const row = document.createElement("div");
    row.className = "actlog-row actlog-thead";
    row.setAttribute("role", "row");

    const cols = ["Time", "Equipment", "Type", "Status", "Source", "Point ID", ""];
    cols.forEach(label => {
        const cell = document.createElement("div");
        cell.className = "actlog-cell";
        cell.textContent = label;
        row.appendChild(cell);
    });
    return row;
}

/* ---- Build pagination bar ---- */

function actlogBuildPagination(data) {
    const bar = document.createElement("div");
    bar.className = "actlog-pagination";

    const total   = data.total || 0;
    const page    = data.page  || 1;
    const perPage = data.per_page || actlogState.perPage;
    const pages   = data.total_pages || 1;
    const from    = total === 0 ? 0 : (page - 1) * perPage + 1;
    const to      = Math.min(page * perPage, total);

    /* Left: info text */
    const info = document.createElement("div");
    info.className = "actlog-page-info";
    info.textContent = total === 0
        ? "No events found"
        : `Showing ${from}–${to} of ${total} events`;
    bar.appendChild(info);

    /* Right: controls */
    const ctrl = document.createElement("div");
    ctrl.className = "actlog-page-controls";

    /* Per-page selector */
    const perLabel = document.createElement("span");
    perLabel.className = "actlog-page-label";
    perLabel.textContent = "Per page:";
    ctrl.appendChild(perLabel);

    const perSel = document.createElement("select");
    perSel.className = "actlog-page-select";
    ACTLOG_PER_PAGE_OPTIONS.forEach(n => {
        const o = document.createElement("option");
        o.value = n;
        o.textContent = n;
        if (n === perPage) o.selected = true;
        perSel.appendChild(o);
    });
    perSel.addEventListener("change", () => {
        actlogState.perPage = parseInt(perSel.value, 10) || ACTLOG_DEFAULT_PER_PAGE;
        actlogState.page    = 1;
        loadActivityLogData();
    });
    ctrl.appendChild(perSel);

    /* Prev button */
    const prevBtn = document.createElement("button");
    prevBtn.type = "button";
    prevBtn.className = "actlog-page-btn";
    prevBtn.textContent = "← Prev";
    prevBtn.disabled = page <= 1;
    prevBtn.addEventListener("click", () => {
        actlogState.page = page - 1;
        loadActivityLogData();
    });
    ctrl.appendChild(prevBtn);

    /* Page indicator */
    const pageLabel = document.createElement("span");
    pageLabel.className = "actlog-page-label";
    pageLabel.textContent = `Page ${page} of ${pages}`;
    ctrl.appendChild(pageLabel);

    /* Next button */
    const nextBtn = document.createElement("button");
    nextBtn.type = "button";
    nextBtn.className = "actlog-page-btn";
    nextBtn.textContent = "Next →";
    nextBtn.disabled = page >= pages;
    nextBtn.addEventListener("click", () => {
        actlogState.page = page + 1;
        loadActivityLogData();
    });
    ctrl.appendChild(nextBtn);

    bar.appendChild(ctrl);
    return bar;
}

/* ---- Build quick filter switch rows (into #pageSwitch) ---- */

function actlogBuildPageSwitch(availableTypes) {
    clearPageSwitch();
    if (!pageSwitch) return;

    /* Row 1: Period quick filters */
    const periodRow = document.createElement("div");
    periodRow.className = "actlog-switch-row";

    const periodLabel = document.createElement("span");
    periodLabel.className = "actlog-switch-label";
    periodLabel.textContent = "PERIOD:";
    periodRow.appendChild(periodLabel);

    const periodGroup = document.createElement("div");
    periodGroup.className = "actlog-switch-group";

    const periodOptions = [
        { value: "all",   label: "ALL TIME" },
        { value: "today", label: "TODAY" },
        { value: "week",  label: "THIS WEEK" },
        { value: "month", label: "THIS MONTH" },
    ];

    periodOptions.forEach(opt => {
        const btn = document.createElement("button");
        btn.type = "button";
        btn.setAttribute("data-period", opt.value);
        const isActive = (actlogState.period === opt.value) && (!actlogState.dateFrom && !actlogState.dateTo);
        btn.className = "switch-button actlog-pill-btn" + (isActive ? " is-active" : "");
        btn.textContent = opt.label;
        btn.addEventListener("click", () => {
            if (actlogState.period === opt.value && !actlogState.dateFrom && !actlogState.dateTo) return;
            actlogState.period   = opt.value;
            actlogState.dateFrom = "";
            actlogState.dateTo   = "";
            actlogState.page     = 1;
            loadActivityLogData();
        });
        periodGroup.appendChild(btn);
    });
    periodRow.appendChild(periodGroup);
    pageSwitch.appendChild(periodRow);

    /* Row 2: Equipment type filters */
    const typeRow = document.createElement("div");
    typeRow.className = "actlog-switch-row";

    const typeLabel = document.createElement("span");
    typeLabel.className = "actlog-switch-label";
    typeLabel.textContent = "EQUIPMENT:";
    typeRow.appendChild(typeLabel);

    const typeGroup = document.createElement("div");
    typeGroup.className = "actlog-switch-group";

    const typeOptions = [{ value: "", label: "ALL TYPES" }];
    const preferredTypes = ["AHU", "CCP", "CHILLER", "CHWP", "CT"];
    const knownTypes = (availableTypes && availableTypes.length > 0)
        ? availableTypes
        : ["AHU", "CCP", "CHILLER", "CHWP", "CT", "EF"];

    preferredTypes.forEach(t => {
        if (!typeOptions.some(o => o.value === t)) {
            typeOptions.push({ value: t, label: t });
        }
    });

    knownTypes.forEach(t => {
        if (!typeOptions.some(o => o.value === t)) {
            typeOptions.push({ value: t, label: t });
        }
    });

    typeOptions.forEach(opt => {
        const btn = document.createElement("button");
        btn.type = "button";
        btn.setAttribute("data-equip", opt.value);
        const isActive = (actlogState.equipType === opt.value);
        btn.className = "switch-button actlog-pill-btn" + (isActive ? " is-active" : "");
        btn.textContent = opt.label;
        btn.addEventListener("click", () => {
            if (actlogState.equipType === opt.value) return;
            actlogState.equipType = opt.value;
            actlogState.page      = 1;
            loadActivityLogData();
        });
        typeGroup.appendChild(btn);
    });
    typeRow.appendChild(typeGroup);
    pageSwitch.appendChild(typeRow);
}

/* ---- Build export CSV URL with all active filters ---- */

function actlogBuildExportUrl() {
    const params = new URLSearchParams({
        export:     "csv",
        period:     actlogState.period || "all",
        date_from:  actlogState.dateFrom || "",
        date_to:    actlogState.dateTo || "",
        equip_type: actlogState.equipType || "",
        equip_id:   actlogState.equipId || "",
        search:     actlogState.search || "",
        new_status: actlogState.newStatus || "",
    });
    return "api_actlog.php?" + params.toString();
}

/* ---- Build filter bar (into #pageFilters) ---- */

function actlogBuildFilters(availableTypes) {
    clearPageFilters();
    if (!pageFilters) return;

    /* Quick Filter Control Row (Filter Tanggal button + inline search + Export CSV) */
    const quickBar = document.createElement("div");
    quickBar.className = "actlog-filter-quickbar";

    const hasCustomDate = Boolean(actlogState.dateFrom || actlogState.dateTo);

    /* 1. Toggle Button for Date Picker / Advanced Filter Drawer */
    const toggleBtn = document.createElement("button");
    toggleBtn.type = "button";
    toggleBtn.className = "actlog-date-toggle-btn"
        + (actlogState.dateDrawerOpen ? " is-open" : "")
        + (hasCustomDate ? " has-filter" : "");
    toggleBtn.setAttribute("aria-expanded", actlogState.dateDrawerOpen ? "true" : "false");

    const toggleText = hasCustomDate
        ? (actlogState.dateFrom && actlogState.dateTo
            ? `${actlogState.dateFrom} ~ ${actlogState.dateTo}`
            : (actlogState.dateFrom ? `Dari ${actlogState.dateFrom}` : `S/d ${actlogState.dateTo}`))
        : "Filter Tanggal";

    toggleBtn.innerHTML = `
        <span class="actlog-toggle-icon">📅</span>
        <span class="actlog-toggle-text">${toggleText}</span>
        <span class="actlog-toggle-chevron">${actlogState.dateDrawerOpen ? "▲" : "▼"}</span>
    `;
    quickBar.appendChild(toggleBtn);

    /* 2. Inline Search Input */
    const searchWrap = document.createElement("div");
    searchWrap.className = "actlog-search-wrap";

    const searchInput = document.createElement("input");
    searchInput.type = "search";
    searchInput.className = "filter-input actlog-search-input";
    searchInput.placeholder = "Cari Unit / Point ID…";
    searchInput.value = actlogState.search;
    searchWrap.appendChild(searchInput);

    const searchBtn = document.createElement("button");
    searchBtn.type = "button";
    searchBtn.className = "filter-button actlog-search-btn";
    searchBtn.textContent = "CARI";
    searchBtn.addEventListener("click", () => {
        actlogState.search = searchInput.value.trim();
        actlogState.page   = 1;
        loadActivityLogData();
    });
    searchWrap.appendChild(searchBtn);

    quickBar.appendChild(searchWrap);

    /* 3. Export CSV Button */
    const exportBtn = document.createElement("button");
    exportBtn.type = "button";
    exportBtn.id = "actlogExportBtn";
    exportBtn.className = "filter-button actlog-btn-export";
    exportBtn.setAttribute("title", "Export semua data yang difilter ke CSV");
    exportBtn.innerHTML = '<span class="actlog-export-icon">📥</span> <span class="actlog-export-label">Export CSV</span>';

    /* 4. Export Status Notice */
    const exportStatus = document.createElement("span");
    exportStatus.id = "actlogExportStatus";
    exportStatus.className = "actlog-export-status";
    exportStatus.setAttribute("aria-live", "polite");

    exportBtn.addEventListener("click", async () => {
        const exportUrl = actlogBuildExportUrl();
        exportStatus.textContent = "Menyiapkan...";
        exportStatus.className = "actlog-export-status is-busy";
        exportBtn.disabled = true;

        try {
            // Periksa response header via HEAD untuk mendeteksi status dan truncated header
            const headRes = await fetch(exportUrl, { method: "HEAD", cache: "no-store" });
            if (!headRes.ok) {
                throw new Error("HTTP error " + headRes.status);
            }

            const isTruncated = headRes.headers.get("X-Export-Truncated") === "1";
            const totalRows   = headRes.headers.get("X-Export-Total");

            // Unduhan langsung via elemen <a> tanpa memuat blob besar di memori browser (kompatibel WebView2)
            const a = document.createElement("a");
            a.href = exportUrl;
            a.setAttribute("download", "");
            a.style.display = "none";
            document.body.appendChild(a);
            a.click();
            setTimeout(() => { if (a.parentNode) a.parentNode.removeChild(a); }, 1000);

            if (isTruncated) {
                const totalFormatted = totalRows ? Number(totalRows).toLocaleString("id-ID") : "50.000+";
                exportStatus.textContent = `Diekspor 50.000 dari ${totalFormatted} baris (dibatasi)`;
                exportStatus.className = "actlog-export-status is-truncated";
            } else {
                exportStatus.textContent = "Unduhan dimulai";
                exportStatus.className = "actlog-export-status is-success";
                setTimeout(() => {
                    if (exportStatus.textContent === "Unduhan dimulai") {
                        exportStatus.textContent = "";
                        exportStatus.className = "actlog-export-status";
                    }
                }, 4000);
            }
        } catch (err) {
            console.error("[actlogExport] Gagal mengunduh CSV:", err);
            exportStatus.textContent = "Gagal mengunduh CSV";
            exportStatus.className = "actlog-export-status is-error";
            setTimeout(() => {
                if (exportStatus.textContent === "Gagal mengunduh CSV") {
                    exportStatus.textContent = "";
                    exportStatus.className = "actlog-export-status";
                }
            }, 5000);
        } finally {
            exportBtn.disabled = false;
        }
    });

    quickBar.appendChild(exportBtn);
    quickBar.appendChild(exportStatus);

    const updateText = document.createElement("span");
    updateText.id = "actlogUpdateText";
    updateText.className = "page-update-text";
    quickBar.appendChild(updateText);

    pageFilters.appendChild(quickBar);

    /* Collapsible Drawer (Date pickers + New Status + Inline Action buttons) */
    const drawer = document.createElement("div");
    drawer.className = "actlog-filter-drawer" + (actlogState.dateDrawerOpen ? " is-open" : "");

    /* Helper: label + input wrapper */
    function field(labelText, inputEl, extraClass) {
        const wrap = document.createElement("label");
        wrap.className = "filter-field" + (extraClass ? " " + extraClass : "");
        const lbl = document.createElement("span");
        lbl.className = "filter-label";
        lbl.textContent = labelText;
        wrap.appendChild(lbl);
        wrap.appendChild(inputEl);
        return wrap;
    }

    /* Date From */
    const fromInput = document.createElement("input");
    fromInput.type = "date";
    fromInput.className = "filter-input";
    fromInput.value = actlogState.dateFrom;
    drawer.appendChild(field("From", fromInput, "actlog-field-from"));

    /* Date To */
    const toInput = document.createElement("input");
    toInput.type = "date";
    toInput.className = "filter-input";
    toInput.value = actlogState.dateTo;
    drawer.appendChild(field("To", toInput, "actlog-field-to"));

    /* New Status (All, ON, OFF) */
    const statusSel = document.createElement("select");
    statusSel.className = "filter-input";
    [{ value: "", text: "All Status" }, { value: "ON", text: "ON" }, { value: "OFF", text: "OFF" }]
        .forEach(opt => {
            const o = document.createElement("option");
            o.value = opt.value;
            o.textContent = opt.text;
            if (opt.value === actlogState.newStatus) o.selected = true;
            statusSel.appendChild(o);
        });
    drawer.appendChild(field("Status", statusSel, "actlog-field-status"));

    /* Inline Action buttons: APPLY & RESET */
    const actionsWrap = document.createElement("div");
    actionsWrap.className = "actlog-filter-actions";

    const applyBtn = document.createElement("button");
    applyBtn.type = "button";
    applyBtn.className = "filter-button actlog-btn-apply";
    applyBtn.textContent = "APPLY";
    applyBtn.addEventListener("click", () => {
        actlogState.dateFrom  = fromInput.value;
        actlogState.dateTo    = toInput.value;
        if (actlogState.dateFrom || actlogState.dateTo) {
            actlogState.period = "";
        }
        actlogState.newStatus = statusSel.value;
        actlogState.search    = searchInput.value.trim();
        actlogState.page      = 1;
        loadActivityLogData();
    });
    actionsWrap.appendChild(applyBtn);

    const resetBtn = document.createElement("button");
    resetBtn.type = "button";
    resetBtn.className = "filter-button filter-button-reset actlog-btn-reset";
    resetBtn.textContent = "RESET";
    resetBtn.addEventListener("click", () => {
        actlogState.period         = "all";
        actlogState.dateFrom       = "";
        actlogState.dateTo         = "";
        actlogState.equipType      = "";
        actlogState.newStatus      = "";
        actlogState.search         = "";
        actlogState.page           = 1;
        actlogState.dateDrawerOpen = false;
        loadActivityLogData();
    });
    actionsWrap.appendChild(resetBtn);

    drawer.appendChild(actionsWrap);
    pageFilters.appendChild(drawer);

    /* Toggle Accordion Handler */
    toggleBtn.addEventListener("click", () => {
        actlogState.dateDrawerOpen = !actlogState.dateDrawerOpen;
        drawer.classList.toggle("is-open", actlogState.dateDrawerOpen);
        toggleBtn.classList.toggle("is-open", actlogState.dateDrawerOpen);
        toggleBtn.setAttribute("aria-expanded", actlogState.dateDrawerOpen ? "true" : "false");
        const chevron = toggleBtn.querySelector(".actlog-toggle-chevron");
        if (chevron) chevron.textContent = actlogState.dateDrawerOpen ? "▲" : "▼";
        actlogSyncStickyOffset();
    });

    /* Allow pressing Enter in search to apply */
    searchInput.addEventListener("keydown", e => {
        if (e.key === "Enter") {
            actlogState.search = searchInput.value.trim();
            actlogState.page   = 1;
            loadActivityLogData();
        }
    });
}

/* ---- Render the Activity Log page into #equipmentGrid ---- */

function renderActivityLog() {
    grid.innerHTML = "";
    sectionTitle.textContent = "ACTIVITY LOG";

    const data     = actlogState.data;
    const loading  = actlogState.loading;
    const errorMsg = actlogState.error;

    /* Rebuild filter bars with the latest available types */
    const availableTypes = (data && data.available_types && data.available_types.length > 0)
        ? data.available_types
        : ["AHU", "CHILLER", "CT", "CCP", "CHWP", "EF"];
    actlogBuildPageSwitch(availableTypes);
    actlogBuildFilters(availableTypes);

    /* Sync sticky offsets (same pattern as alarm page) */
    actlogSyncStickyOffset();

    const page = document.createElement("div");
    page.className = "actlog-page";

    /* ---- Summary stats ---- */
    const summary = document.createElement("div");
    summary.className = "actlog-summary";

    const totalEvents = data ? (data.total ?? 0) : 0;
    const totalOn     = data ? (data.total_on ?? 0) : 0;
    const totalOff    = data ? (data.total_off ?? 0) : 0;

    [
        { label: "TOTAL (FILTERED)", value: data ? totalEvents : "—", cls: "" },
        { label: "TOTAL ON",         value: data ? totalOn     : "—", cls: "actlog-stat-on" },
        { label: "TOTAL OFF",        value: data ? totalOff    : "—", cls: "actlog-stat-off" },
    ].forEach(stat => {
        const box = document.createElement("div");
        box.className = "actlog-stat" + (stat.cls ? " " + stat.cls : "");

        const val = document.createElement("div");
        val.className = "actlog-stat-value";
        val.textContent = stat.value;

        const lbl = document.createElement("div");
        lbl.className = "actlog-stat-label";
        lbl.textContent = stat.label;

        box.appendChild(val);
        box.appendChild(lbl);
        summary.appendChild(box);
    });

    page.appendChild(summary);

    /* ---- Source unavailable banner ---- */
    if (data && data.source_available === false) {
        const notice = document.createElement("div");
        notice.className = "actlog-notice";
        notice.textContent = "ACTIVITY LOG SOURCE UNAVAILABLE — equipment_status_events table not found. "
            + "No event data is being reported.";
        page.appendChild(notice);
        grid.appendChild(page);
        unitCount.textContent = "0 events";
        return;
    }

    /* ---- Table group ---- */
    const group = document.createElement("div");
    group.className = "actlog-group";

    const groupHeader = document.createElement("div");
    groupHeader.className = "actlog-group-header";

    const groupTitle = document.createElement("div");
    groupTitle.className = "actlog-group-title";
    groupTitle.textContent = "ON / OFF STATUS TRANSITIONS";

    const groupCount = document.createElement("div");
    groupCount.className = "actlog-group-count";
    groupCount.textContent = data ? (totalEvents + " matching") : "";

    groupHeader.appendChild(groupTitle);
    groupHeader.appendChild(groupCount);
    group.appendChild(groupHeader);

    /* Column header row */
    group.appendChild(actlogBuildHeader());

    /* ---- Loading state ---- */
    if (loading) {
        const loader = document.createElement("div");
        loader.className = "actlog-loading";
        loader.textContent = "Loading events…";
        group.appendChild(loader);
        page.appendChild(group);
        grid.appendChild(page);
        unitCount.textContent = "Loading…";
        return;
    }

    /* ---- Error state ---- */
    if (errorMsg) {
        const errEl = document.createElement("div");
        errEl.className = "actlog-empty";
        errEl.textContent = "Error loading events: " + errorMsg;
        group.appendChild(errEl);
        page.appendChild(group);
        grid.appendChild(page);
        unitCount.textContent = "Error";
        return;
    }

    /* ---- No data yet ---- */
    if (!data) {
        const loader = document.createElement("div");
        loader.className = "actlog-loading";
        loader.textContent = "Loading events…";
        group.appendChild(loader);
        page.appendChild(group);
        grid.appendChild(page);
        unitCount.textContent = "Loading…";
        return;
    }

    /* ---- Event rows ---- */
    const events = data.events || [];

    if (events.length === 0) {
        const empty = document.createElement("div");
        empty.className = "actlog-empty";
        empty.textContent = totalEvents === 0 && !actlogState.dateFrom && !actlogState.dateTo
            && !actlogState.equipType && !actlogState.search && !actlogState.newStatus
            ? "No events recorded yet."
            : "No events match the current filters.";
        group.appendChild(empty);
    } else {
        events.forEach(evt => group.appendChild(actlogBuildRow(evt)));
    }

    page.appendChild(group);

    /* ---- Pagination ---- */
    if (data.total_pages > 1 || events.length > 0) {
        page.appendChild(actlogBuildPagination(data));
    }

    grid.appendChild(page);
    unitCount.textContent = totalEvents + " event" + (totalEvents !== 1 ? "s" : "");
    actlogSyncStickyOffset();
    updateStatusTextUI("ACTIVITY_LOG");
}

/* ---- Sync sticky offset (mirrors syncAlarmStickyOffset) ---- */

function actlogSyncStickyOffset() {
    if (currentEquipment !== "ACTIVITY_LOG") return;

    const topbar = document.querySelector(".topbar");
    const nav    = document.getElementById("equipmentNav");
    if (!topbar || !nav) return;

    const topbarH = topbar.offsetHeight;
    const navH    = nav.offsetHeight;

    document.documentElement.style.setProperty("--actlog-nav-top",      topbarH + "px");
    document.documentElement.style.setProperty("--actlog-sticky-offset", (topbarH + navH) + "px");
}

/* ---- Fetch and render ---- */

async function loadActivityLogData(isAutoRefresh = false) {
    if (!isAutoRefresh) {
        actlogState.loading = true;
        actlogState.error   = null;

        if (currentEquipment === "ACTIVITY_LOG") {
            renderActivityLog();
        }
    }

    const params = new URLSearchParams({
        page:       actlogState.page,
        per_page:   actlogState.perPage,
        period:     actlogState.period || "all",
        date_from:  actlogState.dateFrom,
        date_to:    actlogState.dateTo,
        equip_type: actlogState.equipType,
        search:     actlogState.search,
        new_status: actlogState.newStatus,
        t:          Date.now(),
    });

    try {
        const res = await fetch(ACTLOG_API_URL + "?" + params.toString(), { cache: "no-store" });

        if (!res.ok) {
            throw new Error("HTTP " + res.status);
        }

        const resText = await res.text();
        const data = JSON.parse(resText);

        if (!data.success) {
            throw new Error("API returned success=false");
        }

        const regKey = "ACTIVITY_LOG";
        const state = refreshState[regKey];
        const isIdentical = (isAutoRefresh && state && state.lastSignature !== null && state.lastSignature === resText);

        if (state) {
            state.lastSignature = resText;
            state.lastSuccessTime = Date.now();
            state.backoffStep = 0;
        }

        actlogState.loading = false;
        actlogState.error   = null;

        if (isIdentical) {
            updateStatusTextUI(regKey);
            return { changed: false, data: actlogState.data };
        }

        actlogState.data    = data;
        actlogState.page    = data.page || actlogState.page;

        if (currentEquipment === "ACTIVITY_LOG") {
            const scrollY = window.scrollY;
            renderActivityLog();
            window.scrollTo(0, scrollY);
            setConnection(true);
            lastUpdate.textContent = actlogState.data && actlogState.data.events && actlogState.data.events.length > 0
                ? "Latest event: " + (actlogState.data.events[0].event_time || "--").slice(0, 19)
                : "Activity Log loaded";
            updateStatusTextUI(regKey);
        }

        return { changed: true, data: data };

    } catch (err) {
        console.error("Activity Log API error:", err);
        actlogState.loading = false;
        actlogState.error   = err.message || "Unknown error";

        if (currentEquipment === "ACTIVITY_LOG" && !isAutoRefresh) {
            renderActivityLog();
            setConnection(false);
        }
        throw err;
    }
}

/* Resize handler — re-sync sticky offset when viewport changes */
window.addEventListener("resize", () => {
    actlogSyncStickyOffset();
});

/* =========================================================
   AUTO-REFRESH REGISTRY CONTROLLER (ACTIVITY_LOG, ENERGY, ROOM_TEMP_RH)
   ========================================================= */

const REFRESH_REGISTRY = {
    ACTIVITY_LOG: {
        interval: ACTLOG_REFRESH_INTERVAL_MS,
        fetch: (isAuto) => loadActivityLogData(isAuto),
        staleAfterMs: ACTLOG_REFRESH_INTERVAL_MS * 3,
        updateTextId: "actlogUpdateText"
    },
    ENERGY: {
        interval: ENERGY_REFRESH_INTERVAL_MS,
        fetch: (isAuto) => fetchEnergyData(isAuto),
        staleAfterMs: ENERGY_REFRESH_INTERVAL_MS * 3,
        updateTextId: "energyUpdateText"
    },
    ROOM_TEMP_RH_HOURLY: {
        interval: STATISTICS_REFRESH_INTERVAL_MS,
        fetch: (isAuto) => fetchRoomHourlyData(isAuto),
        staleAfterMs: STATS_STALE_THRESHOLD_MS,
        updateTextId: "roomHourlyUpdateText"
    }
    /* Future views (e.g. STATISTICS) register with one entry */
};

function getActiveRefreshKey() {
    if (currentEquipment === "ACTIVITY_LOG") return "ACTIVITY_LOG";
    if (currentEquipment === "ENERGY") return "ENERGY";
    if (currentEquipment === "ROOM_TEMP_RH" && roomView === ROOM_VIEW_HOURLY) return "ROOM_TEMP_RH_HOURLY";
    return null;
}

function formatTimeHHMMSS(date) {
    const pad = (n) => String(n).padStart(2, "0");
    return pad(date.getHours()) + ":" + pad(date.getMinutes()) + ":" + pad(date.getSeconds());
}

function updateStatusTextUI(key) {
    const entry = REFRESH_REGISTRY[key];
    const state = refreshState[key];
    if (!entry || !state || !entry.updateTextId) return;

    const el = document.getElementById(entry.updateTextId);
    if (!el) return;

    if (!state.lastSuccessTime) {
        el.textContent = "";
        el.classList.remove("is-stale");
        return;
    }

    const elapsed = Date.now() - state.lastSuccessTime;
    const isStale = (elapsed > entry.staleAfterMs);
    const timeStr = formatTimeHHMMSS(new Date(state.lastSuccessTime));

    el.textContent = "Updated " + timeStr + (isStale ? " (stale)" : "");
    el.classList.toggle("is-stale", isStale);
}

function updateAllStatusTexts() {
    for (const key of Object.keys(REFRESH_REGISTRY)) {
        updateStatusTextUI(key);
    }
}

let lastUserInteractionTime = 0;

document.addEventListener("input", () => {
    lastUserInteractionTime = Date.now();
}, { passive: true });

document.addEventListener("change", () => {
    lastUserInteractionTime = Date.now();
}, { passive: true });

function isModalOrPopoverOpen() {
    if (document.body.classList.contains("modal-open")) return true;
    if (document.querySelector(".actlog-modal-backdrop")) return true;
    if (document.querySelector(".modal.show, .modal-backdrop")) return true;
    if (typeof activeDetailModal !== "undefined" && activeDetailModal !== null) return true;
    if (typeof activePopoverAnchor !== "undefined" && activePopoverAnchor !== null) return true;
    return false;
}

function isRefreshBlocked() {
    const isInteracting = (Date.now() - lastUserInteractionTime < 10000);
    return isInteracting || isModalOrPopoverOpen();
}

function scheduleNextTick(key, delayMs) {
    const entry = REFRESH_REGISTRY[key];
    const state = refreshState[key];
    if (!entry || !state) return;

    if (state.timerId) {
        clearTimeout(state.timerId);
        state.timerId = null;
    }

    if (getActiveRefreshKey() !== key || document.hidden) {
        return;
    }

    state.timerId = setTimeout(() => {
        state.timerId = null;
        executeRefresh(key, true);
    }, delayMs);
}

async function executeRefresh(key, isAuto = false) {
    const entry = REFRESH_REGISTRY[key];
    const state = refreshState[key];
    if (!entry || !state) return;

    /* Rule 2: Skip tick if already pending - no overlapping requests */
    if (state.isPending) {
        return;
    }

    /* Rule 8: If typing within 10s or modal open, defer auto-refresh */
    if (isAuto && isRefreshBlocked()) {
        state.pendingDeferred = true;
        return;
    }

    state.isPending = true;

    try {
        await entry.fetch(isAuto);
        state.backoffStep = 0;
        updateStatusTextUI(key);
    } catch (err) {
        console.warn("Auto-refresh error for " + key + ":", err);
        const delay = BACKOFF_STEPS[Math.min(state.backoffStep, BACKOFF_STEPS.length - 1)];
        state.backoffStep = Math.min(state.backoffStep + 1, BACKOFF_STEPS.length - 1);

        if (typeof entry.interval === "number") {
            scheduleNextTick(key, delay);
            return;
        }
    } finally {
        state.isPending = false;
    }

    /* Schedule next tick if periodic */
    if (typeof entry.interval === "number") {
        scheduleNextTick(key, entry.interval);
    }
}

let currentActiveRefreshKey = null;

function handleActivePageChanged() {
    const nextKey = getActiveRefreshKey();
    if (nextKey === currentActiveRefreshKey) {
        return;
    }

    /* Clear timer and deferred flag when leaving previous page */
    if (currentActiveRefreshKey && refreshState[currentActiveRefreshKey]) {
        if (refreshState[currentActiveRefreshKey].timerId) {
            clearTimeout(refreshState[currentActiveRefreshKey].timerId);
            refreshState[currentActiveRefreshKey].timerId = null;
        }
        refreshState[currentActiveRefreshKey].pendingDeferred = false;
    }

    currentActiveRefreshKey = nextKey;

    if (nextKey && REFRESH_REGISTRY[nextKey]) {
        const entry = REFRESH_REGISTRY[nextKey];
        updateStatusTextUI(nextKey);
        if (typeof entry.interval === "number") {
            scheduleNextTick(nextKey, entry.interval);
        }
    }
}

function triggerManualRefresh(key) {
    if (!key) key = getActiveRefreshKey();
    if (!key || !REFRESH_REGISTRY[key]) return;
    executeRefresh(key, false);
}

/* Visibility change: pause when hidden; on resume, refresh once and restart periodic timer */
document.addEventListener("visibilitychange", () => {
    if (document.hidden) {
        for (const k of Object.keys(refreshState)) {
            if (refreshState[k].timerId) {
                clearTimeout(refreshState[k].timerId);
                refreshState[k].timerId = null;
            }
        }
    } else {
        const key = getActiveRefreshKey();
        if (!key) return;

        const entry = REFRESH_REGISTRY[key];
        const state = refreshState[key];
        if (!entry || !state) return;

        if (typeof entry.interval === "number") {
            executeRefresh(key, true);
        } else if (entry.interval === "manual") {
            const elapsed = state.lastSuccessTime ? (Date.now() - state.lastSuccessTime) : Infinity;
            if (elapsed > STATS_VISIBILITY_REFRESH_MIN_MS) {
                executeRefresh(key, true);
            }
        }
    }
});

/* Deferred refresh processor (Rule 1 & 8): runs deferred refresh as soon as typing/modal unblocks */
setInterval(() => {
    const key = getActiveRefreshKey();
    if (!key) return;
    const state = refreshState[key];
    if (state && state.pendingDeferred && !state.isPending && !isRefreshBlocked()) {
        state.pendingDeferred = false;
        executeRefresh(key, true);
    }
}, 1000);

/* Stale textual cue updater (Rule 7) */
setInterval(updateAllStatusTexts, 5000);

/* Hook for automated test verification */
window.__autoRefreshTest = {
    registry: REFRESH_REGISTRY,
    state: refreshState,
    getActiveRefreshKey,
    isRefreshBlocked,
    executeRefresh,
    scheduleNextTick,
    handleActivePageChanged,
    triggerManualRefresh,
    getLastUserInteractionTime: () => lastUserInteractionTime,
    setLastUserInteractionTime: (t) => { lastUserInteractionTime = t; },
    isModalOrPopoverOpen
};


if (window.chrome && window.chrome.webview) {
    window.chrome.webview.addEventListener('message', function(event) {
        if (event.data === "ACK_FROM_C#") {
            if (activeAlarmTriggerKeys.size > 0) {
                /* Existing triggers present: acknowledge immediately */
                acknowledgeCurrentAlarms();
            } else if (!initialAlarmEvaluationDone) {
                /* Early ACK before initial poll finishes: hold as pending for up to 15s */
                pendingEarlyAckUntil = Date.now() + PENDING_EARLY_ACK_MAX_MS;
                if (window.chrome && window.chrome.webview) {
                    window.chrome.webview.postMessage("STOP_ALARM");
                }
            }
            /* If initialAlarmEvaluationDone is true and no triggers are active, ignore */
        }
    });

    /*
     * Teardown guard: send STOP_ALARM to wrapper on pagehide if alarms are actively sounding
     * so that the C# host process does not keep playing alarm audio when navigated away/reloaded.
     */
    window.addEventListener("pagehide", function() {
        let unackCount = 0;
        activeAlarmTriggerKeys.forEach(function(k) {
            if (!acknowledgedAlarmKeys.has(k)) {
                unackCount++;
            }
        });
        if (unackCount > 0) {
            window.chrome.webview.postMessage("STOP_ALARM");
        }
    });
}

/*
 * Read acknowledged alarm keys on initialization.
 */
acknowledgedAlarmKeys = readAcknowledgedAlarmKeys();

/*
 * Restore the persisted history window before the first alarm request, so the
 * initial load already asks for the window the user last chose.
 */
alarmWindowHours = readAlarmWindowHours();

safeLoadData();
handleActivePageChanged();
startNotesPolling();

/*
 * The alarm poll is independent of the visible page so an active alarm
 * sounds immediately regardless of which equipment view is on screen.
 */
safeLoadAlarmData();

/*
 * The 10s refresh re-fetches live equipment only. History views (ENERGY, and
 * ROOM TEMP & RH while its Hourly History mode is on) are left alone: their
 * data does not change between two polls, and re-rendering the table every
 * cycle would also throw away the reader's scroll position.
 */
setInterval(() => {
    if (!isHistoryPage()) {
        safeLoadData();
    }
}, 10000);


setInterval(safeLoadAlarmData, ALARM_POLL_MS);
</script>

</body>
</html>

