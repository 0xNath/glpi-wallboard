/*
 * glpi-wallboard client (CSP-strict, textContent-only DOM rendering, zero inline styles).
 * Supports multi-screen layout presets, SEV1 crisis takeover, SLA breach ticker,
 * traffic-light pulse badges, and glpi-realtime WS/SSE live push triggers.
 */
(function () {
    "use strict";

    const root = document.getElementById("wallboard-root");
    if (!root) {
        return;
    }

    const snapshotUrl = root.dataset.snapshotUrl || "";
    const kioskToken = root.dataset.kioskToken || "";
    const initialPreset = root.dataset.preset || "noc";
    let fallbackSeconds = Math.max(15, parseInt(root.dataset.fallbackRefresh || "60", 10) || 60);
    let rotationSeconds = Math.max(5, parseInt(root.dataset.rotationInterval || "30", 10) || 30);

    const els = {
        banner: document.getElementById("warroom-banner"),
        presetPill: document.getElementById("wb-preset-pill"),
        entityPill: document.getElementById("wb-entity-pill"),
        healthBadge: document.getElementById("wb-health-badge"),
        status: document.getElementById("wb-live-indicator"),
        clock: document.getElementById("wb-clock"),
        crisisPanel: document.getElementById("wb-crisis-panel"),
        crisisComms: document.getElementById("wb-crisis-comms"),
        crisisTimeline: document.getElementById("wb-crisis-timeline"),
        slaTickerBar: document.getElementById("wb-sla-ticker-bar"),
        slaTickerList: document.getElementById("wb-sla-ticker"),
        unassigned: document.getElementById("kpi-unassigned"),
        overdue: document.getElementById("kpi-overdue"),
        slaCritical: document.getElementById("kpi-sla-critical"),
        incidents: document.getElementById("kpi-incidents"),
        technicians: document.getElementById("kpi-technicians"),
        changesProblems: document.getElementById("kpi-changes-problems"),
        highlights: document.getElementById("wb-highlights"),
        ecosystem: document.getElementById("wb-ecosystem"),
    };

    let lastSnapshot = null;
    let rotationIndex = -1; // -1 = All Entities aggregate, >= 0 = index into by_entity
    let debounceTimer = null;

    function updateClock() {
        if (!els.clock) {
            return;
        }
        const now = new Date();
        els.clock.textContent = now.toLocaleTimeString([], {
            hour: "2-digit",
            minute: "2-digit",
            second: "2-digit",
        });
    }

    function setStatus(label, cssClass) {
        if (!els.status) {
            return;
        }
        els.status.textContent = label;
        els.status.className = "wb-status " + cssClass;
    }

    function clearElement(node) {
        while (node && node.firstChild) {
            node.removeChild(node.firstChild);
        }
    }

    function formatRemaining(seconds) {
        const s = parseInt(seconds, 10) || 0;
        if (s <= 0) {
            return "BREACHED";
        }
        const mins = Math.ceil(s / 60);
        return String(mins) + "m left";
    }

    function appendEcoCard(titleText, bodyText) {
        if (!els.ecosystem) {
            return;
        }
        const card = document.createElement("div");
        card.className = "eco-card";
        const title = document.createElement("div");
        title.className = "eco-card-title";
        title.textContent = titleText;
        const body = document.createElement("div");
        body.className = "eco-card-body";
        body.textContent = bodyText;
        card.appendChild(title);
        card.appendChild(body);
        els.ecosystem.appendChild(card);
    }

    function renderPresetAndHealth(snapshot) {
        const presetInfo = snapshot.preset || null;
        if (presetInfo && presetInfo.definition) {
            const themeClass = String(presetInfo.definition.theme_class || "wb-preset-noc");
            root.className = themeClass;
            if (els.presetPill) {
                const suffix = presetInfo.auto_switched ? " (AUTO-CRISIS)" : "";
                els.presetPill.textContent = String(presetInfo.definition.name || "NOC") + suffix;
            }
        }

        const thresholds = snapshot.thresholds || null;
        if (els.healthBadge && thresholds && thresholds.overall) {
            const state = String(thresholds.overall.state || "ok");
            els.healthBadge.className = String(thresholds.overall.badge_class || "wb-badge wb-state-ok");
            els.healthBadge.textContent = state.toUpperCase();
        }
    }

    function renderCrisisPanel(snapshot) {
        if (!els.crisisPanel || !els.crisisTimeline) {
            return;
        }
        const presetInfo = snapshot.preset || {};
        const warroom = snapshot.ecosystem && snapshot.ecosystem.warroom ? snapshot.ecosystem.warroom : null;
        const isCrisis = presetInfo.effective_preset === "crisis" && warroom && warroom.available;

        if (!isCrisis) {
            els.crisisPanel.className = "crisis-panel crisis-hidden";
            clearElement(els.crisisTimeline);
            return;
        }

        els.crisisPanel.className = "crisis-panel";
        if (els.crisisComms) {
            const cadence = parseInt(warroom.comms_cadence_minutes || 0, 10);
            const nextAt = warroom.next_comms_at ? " • Next: " + String(warroom.next_comms_at) : "";
            els.crisisComms.textContent = cadence > 0
                ? "Comms every " + String(cadence) + "m" + nextAt
                : "Major Incident Active" + nextAt;
        }

        clearElement(els.crisisTimeline);
        const timeline = Array.isArray(warroom.timeline) ? warroom.timeline : [];
        if (timeline.length === 0) {
            const li = document.createElement("li");
            li.className = "crisis-timeline-item";
            li.textContent = "War Room active — awaiting next incident commander update.";
            els.crisisTimeline.appendChild(li);
            return;
        }
        timeline.forEach(function (entry) {
            const li = document.createElement("li");
            li.className = "crisis-timeline-item";
            const prefix = entry.at ? "[" + String(entry.at) + "] " : "";
            li.textContent = prefix + String(entry.summary || "Update");
            els.crisisTimeline.appendChild(li);
        });
    }

    function renderSlaTicker(ticker) {
        if (!els.slaTickerBar || !els.slaTickerList) {
            return;
        }
        clearElement(els.slaTickerList);
        if (!Array.isArray(ticker) || ticker.length === 0) {
            els.slaTickerBar.className = "sla-ticker-bar sla-ticker-hidden";
            return;
        }
        els.slaTickerBar.className = "sla-ticker-bar";
        ticker.forEach(function (item) {
            const li = document.createElement("li");
            li.className = "sla-ticker-item";

            const badge = document.createElement("span");
            badge.className = String(item.badge_class || "wb-badge wb-state-warning");
            badge.textContent = formatRemaining(item.remaining_seconds);

            const text = document.createElement("span");
            text.textContent = "#" + String(item.id || 0) + " " + String(item.title || item.category || "Ticket");

            li.appendChild(badge);
            li.appendChild(text);
            els.slaTickerList.appendChild(li);
        });
    }

    function renderKpis(kpis, label) {
        if (els.entityPill) {
            els.entityPill.textContent = label;
        }
        if (els.unassigned) {
            els.unassigned.textContent = String(kpis.unassigned_tickets ?? 0);
        }
        if (els.overdue) {
            els.overdue.textContent = String(kpis.overdue_tickets ?? 0);
        }
        if (els.slaCritical) {
            els.slaCritical.textContent = String(kpis.sla_critical_tickets ?? 0);
        }
        if (els.incidents) {
            els.incidents.textContent = String(kpis.open_incidents ?? 0);
        }
        if (els.technicians) {
            els.technicians.textContent = String(kpis.active_technicians ?? 0);
        }
        if (els.changesProblems) {
            els.changesProblems.textContent = String(kpis.recent_changes_problems ?? 0);
        }
    }

    function renderHighlights(highlights, entityFilterId) {
        if (!els.highlights) {
            return;
        }
        clearElement(els.highlights);

        const filtered = entityFilterId === null
            ? highlights
            : highlights.filter(function (h) {
                  return h.entities_id === entityFilterId;
              });

        if (filtered.length === 0) {
            const li = document.createElement("li");
            li.className = "highlight-item";
            li.textContent = "No urgent or overdue tickets in current scope.";
            els.highlights.appendChild(li);
            return;
        }

        filtered.forEach(function (item) {
            const li = document.createElement("li");
            li.className = "highlight-item";

            const left = document.createElement("div");
            const idSpan = document.createElement("span");
            idSpan.className = "highlight-id";
            idSpan.textContent = "#" + String(item.id);
            const titleSpan = document.createElement("span");
            titleSpan.textContent = item.title || item.category || "Ticket";
            left.appendChild(idSpan);
            left.appendChild(titleSpan);

            const badge = document.createElement("span");
            const state = item.sla_state || "ok";
            badge.className = "highlight-badge badge-" + (state === "overdue" || state === "critical" ? state : "ok");
            badge.textContent = state === "ok" ? (item.unassigned ? "UNASSIGNED" : "P" + String(item.urgency || 3)) : state.toUpperCase();

            li.appendChild(left);
            li.appendChild(badge);
            els.highlights.appendChild(li);
        });
    }

    function renderEcosystem(ecosystem) {
        if (!els.ecosystem) {
            return;
        }
        clearElement(els.ecosystem);

        // Warroom major incident banner
        const warroom = ecosystem && ecosystem.warroom ? ecosystem.warroom : null;
        if (els.banner) {
            if (warroom && warroom.available && Array.isArray(warroom.active_incidents) && warroom.active_incidents.length > 0) {
                const top = warroom.active_incidents[0];
                els.banner.textContent = "MAJOR INCIDENT [" + String(top.severity || "P1") + "] #" + String(top.id) + " — " + String(top.title || "Active War Room");
                els.banner.className = "banner";
            } else {
                els.banner.textContent = "";
                els.banner.className = "banner banner-hidden";
            }
        }

        // glpi-oncall
        const oncall = ecosystem && ecosystem.oncall ? ecosystem.oncall : null;
        if (oncall && oncall.available) {
            appendEcoCard(
                "glpi-oncall Responder",
                String(oncall.current_responder || "Unassigned") + " • " + String(oncall.schedule_name || "Primary") + " (L" + String(oncall.escalation_level || 1) + ")"
            );
        }

        // glpi-csat-pulse
        const csat = ecosystem && ecosystem.csat_pulse ? ecosystem.csat_pulse : null;
        if (csat && csat.available) {
            appendEcoCard(
                "glpi-csat-pulse Live CSAT",
                String(csat.score_pct || 0) + "% (" + String(csat.trend || "flat") + ") • Weak signals: " + String(csat.weak_signals || 0)
            );
        }

        // glpi-changeguard
        const cg = ecosystem && ecosystem.changeguard ? ecosystem.changeguard : null;
        if (cg && cg.available) {
            const freezeLabel = cg.freeze_active ? "FREEZE ACTIVE" : "Open";
            appendEcoCard(
                "glpi-changeguard CAB & Freeze",
                freezeLabel + " • Upcoming CAB: " + String(cg.upcoming_cab_count || 0) + " • High-risk: " + String(cg.high_risk_changes || 0)
            );
        }

        // glpi-cmdb-drift
        const drift = ecosystem && ecosystem.cmdb_drift ? ecosystem.cmdb_drift : null;
        if (drift && drift.available) {
            appendEcoCard(
                "glpi-cmdb-drift Shadow IT",
                "Shadow IT: " + String(drift.shadow_it_count || 0) + " • Unreconciled: " + String(drift.unreconciled_assets || 0)
            );
        }

        // glpi-hive
        const hive = ecosystem && ecosystem.hive ? ecosystem.hive : null;
        if (hive && hive.available) {
            const alerts = Array.isArray(hive.alerts) ? hive.alerts : [];
            const alertSummary = alerts.length === 0
                ? "No active storms"
                : alerts.map(function (a) { return "[" + String(a.severity || "HIGH") + "] " + String(a.title || "Alert"); }).join(" • ");
            appendEcoCard(
                "glpi-hive Alerts & FinOps",
                alertSummary + " • Budget: " + String(hive.budget_used_pct || 0) + "% • Deflected: " + String(hive.deflected_tickets || 0)
            );
        }

        // glpi-onboarding
        const onb = ecosystem && ecosystem.onboarding ? ecosystem.onboarding : null;
        if (onb && onb.available) {
            appendEcoCard(
                "glpi-onboarding Arrivals",
                "Active arrivals: " + String(onb.active_arrivals || 0) + " • Pending gear: " + String(onb.pending_equipment || 0)
            );
        }

        // glpi-documentaliste
        const doc = ecosystem && ecosystem.documentaliste ? ecosystem.documentaliste : null;
        if (doc && doc.available) {
            appendEcoCard(
                "glpi-documentaliste RGPD Guard",
                "Pending approvals: " + String(doc.pending_approvals || 0) + " • Blocked today: " + String(doc.daily_blocks || 0)
            );
        }

        if (!els.ecosystem.firstChild) {
            appendEcoCard("Standalone Mode", "No companion ecosystem feeds active.");
        }
    }

    function renderCurrentSlide() {
        if (!lastSnapshot) {
            return;
        }
        renderPresetAndHealth(lastSnapshot);
        renderCrisisPanel(lastSnapshot);
        renderSlaTicker(lastSnapshot.sla_ticker || []);

        const byEntity = Array.isArray(lastSnapshot.by_entity) ? lastSnapshot.by_entity : [];
        if (rotationIndex >= 0 && rotationIndex < byEntity.length) {
            const slice = byEntity[rotationIndex];
            renderKpis(slice.kpis || {}, slice.name || ("Entity #" + String(slice.entities_id)));
            renderHighlights(lastSnapshot.highlights || [], slice.entities_id);
        } else {
            renderKpis(lastSnapshot.kpis || {}, "All Entities");
            renderHighlights(lastSnapshot.highlights || [], null);
        }
        renderEcosystem(lastSnapshot.ecosystem || {});
    }

    function advanceRotation() {
        if (!lastSnapshot || !Array.isArray(lastSnapshot.by_entity) || lastSnapshot.by_entity.length <= 1) {
            rotationIndex = -1;
            return;
        }
        rotationIndex += 1;
        if (rotationIndex >= lastSnapshot.by_entity.length) {
            rotationIndex = -1;
        }
        renderCurrentSlide();
    }

    function buildRequestUrl() {
        if (!snapshotUrl) {
            return "";
        }
        const sep = snapshotUrl.indexOf("?") === -1 ? "?" : "&";
        return snapshotUrl + sep + "preset=" + encodeURIComponent(initialPreset);
    }

    function fetchSnapshot() {
        const url = buildRequestUrl();
        if (!url || document.hidden) {
            return;
        }
        const headers = { Accept: "application/json" };
        if (kioskToken) {
            headers["X-Wallboard-Token"] = kioskToken;
        }

        fetch(url, { method: "GET", headers: headers, credentials: "same-origin" })
            .then(function (resp) {
                if (!resp.ok) {
                    throw new Error("HTTP " + String(resp.status));
                }
                return resp.json();
            })
            .then(function (data) {
                lastSnapshot = data;
                if (data.fallback_refresh_seconds) {
                    fallbackSeconds = Math.max(15, parseInt(data.fallback_refresh_seconds, 10) || fallbackSeconds);
                }
                if (data.rotation_interval_seconds) {
                    rotationSeconds = Math.max(5, parseInt(data.rotation_interval_seconds, 10) || rotationSeconds);
                }
                const rt = data.ecosystem && data.ecosystem.realtime ? data.ecosystem.realtime : null;
                const modeLabel = rt && rt.push_trigger_available ? "Live (" + String(rt.transport || "WS").toUpperCase() + ")" : "Live";
                setStatus(modeLabel, "wb-status-live");
                renderCurrentSlide();
            })
            .catch(function () {
                setStatus("Offline (retrying)", "wb-status-error");
            });
    }

    function scheduleDebouncedRefresh() {
        if (debounceTimer !== null) {
            return;
        }
        debounceTimer = window.setTimeout(function () {
            debounceTimer = null;
            fetchSnapshot();
        }, 2000);
    }

    // Hook into glpi-realtime live WS and SSE push events when present (zero polling spam).
    window.addEventListener("glpi-realtime:event", scheduleDebouncedRefresh);
    window.addEventListener("glpi-realtime:sse", scheduleDebouncedRefresh);
    document.addEventListener("visibilitychange", function () {
        if (!document.hidden) {
            fetchSnapshot();
        }
    });

    updateClock();
    window.setInterval(updateClock, 1000);
    fetchSnapshot();
    window.setInterval(fetchSnapshot, fallbackSeconds * 1000);
    window.setInterval(advanceRotation, rotationSeconds * 1000);
})();
