/*
 * glpi-wallboard client (CSP-strict, textContent-only DOM rendering).
 * Subscribes to glpi-realtime events when available; falls back gracefully to
 * a long refresh interval to avoid MariaDB polling spam.
 */
(function () {
    "use strict";

    const root = document.getElementById("wallboard-root");
    if (!root) {
        return;
    }

    const snapshotUrl = root.dataset.snapshotUrl || "";
    const kioskToken = root.dataset.kioskToken || "";
    let fallbackSeconds = Math.max(15, parseInt(root.dataset.fallbackRefresh || "60", 10) || 60);
    let rotationSeconds = Math.max(5, parseInt(root.dataset.rotationInterval || "30", 10) || 30);

    const els = {
        banner: document.getElementById("warroom-banner"),
        entityPill: document.getElementById("wb-entity-pill"),
        status: document.getElementById("wb-live-indicator"),
        clock: document.getElementById("wb-clock"),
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

        // glpi-hive alerts card
        const hive = ecosystem && ecosystem.hive ? ecosystem.hive : null;
        if (hive && hive.available) {
            const card = document.createElement("div");
            card.className = "eco-card";
            const title = document.createElement("div");
            title.className = "eco-card-title";
            title.textContent = "glpi-hive Live Alerts";
            const body = document.createElement("div");
            body.className = "eco-card-body";
            const alerts = Array.isArray(hive.alerts) ? hive.alerts : [];
            body.textContent = alerts.length === 0
                ? "No active ticket storms or Dynatrace problems."
                : alerts.map(function (a) { return "[" + String(a.severity || "HIGH") + "] " + String(a.title || "Alert"); }).join(" • ");
            card.appendChild(title);
            card.appendChild(body);
            els.ecosystem.appendChild(card);
        }

        // glpi-documentaliste RGPD card
        const doc = ecosystem && ecosystem.documentaliste ? ecosystem.documentaliste : null;
        if (doc && doc.available) {
            const card = document.createElement("div");
            card.className = "eco-card";
            const title = document.createElement("div");
            title.className = "eco-card-title";
            title.textContent = "glpi-documentaliste RGPD Guard";
            const body = document.createElement("div");
            body.className = "eco-card-body";
            body.textContent = "Pending approvals: " + String(doc.pending_approvals || 0) + " • Blocked today: " + String(doc.daily_blocks || 0);
            card.appendChild(title);
            card.appendChild(body);
            els.ecosystem.appendChild(card);
        }

        if (!els.ecosystem.firstChild) {
            const empty = document.createElement("div");
            empty.className = "eco-card";
            empty.textContent = "Standalone mode (no companion ecosystem feeds active).";
            els.ecosystem.appendChild(empty);
        }
    }

    function renderCurrentSlide() {
        if (!lastSnapshot) {
            return;
        }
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

    function fetchSnapshot() {
        if (!snapshotUrl || document.hidden) {
            return;
        }
        const headers = { Accept: "application/json" };
        if (kioskToken) {
            headers["X-Wallboard-Token"] = kioskToken;
        }

        fetch(snapshotUrl, { method: "GET", headers: headers, credentials: "same-origin" })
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
                setStatus("Live", "wb-status-live");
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

    // Hook into glpi-realtime live events when present (zero polling spam).
    window.addEventListener("glpi-realtime:event", scheduleDebouncedRefresh);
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
