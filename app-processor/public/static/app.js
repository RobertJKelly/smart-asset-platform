// Dashboard behaviour. Loaded from 'self' only (strict CSP, no inline JS).
(function () {
  "use strict";

  // ---- live dashboard: poll asset states while anything is in flight
  const tbody = document.getElementById("asset-rows");
  if (tbody) {
    const live = document.getElementById("live");
    let delay = 2500;
    const tick = async () => {
      const params = new URLSearchParams({ format: "rows" });
      if (tbody.dataset.status) params.set("status", tbody.dataset.status);
      if (tbody.dataset.service) params.set("service", tbody.dataset.service);
      try {
        const r = await fetch("/api/assets.php?" + params, { headers: { Accept: "application/json" } });
        if (!r.ok) throw new Error(r.status);
        const data = await r.json();
        tbody.innerHTML = data.rows_html; // server-rendered + escaped
        for (const [st, n] of Object.entries(data.counts)) {
          const el = document.querySelector('[data-count="' + st + '"]');
          if (el) el.textContent = st === "queued" ? n + (data.counts.uploading || 0) : n;
        }
        // Poll fast while work is in flight, back off when idle.
        delay = data.pending > 0 ? 2500 : Math.min(delay * 2, 20000);
        if (live) live.textContent = data.pending > 0 ? data.pending + " in flight · live" : "idle";
      } catch (e) {
        delay = Math.min(delay * 2, 30000);
        if (live) live.textContent = "reconnecting…";
      }
      setTimeout(tick, delay);
    };
    setTimeout(tick, delay);
  }

  // ---- asset detail: reload when it reaches a terminal state
  const detail = document.querySelector("[data-poll-asset]");
  if (detail) {
    const id = detail.dataset.pollAsset;
    const poll = async () => {
      try {
        const r = await fetch("/api/assets.php?id=" + encodeURIComponent(id));
        const d = await r.json();
        if (["completed", "failed", "unsupported"].includes(d.asset.status)) return location.reload();
      } catch (e) { /* keep polling */ }
      setTimeout(poll, 2500);
    };
    setTimeout(poll, 2500);
  }

  // ---- upload form: filter file picker by the selected service's media kinds
  const svc = document.getElementById("service");
  const file = document.getElementById("file");
  if (svc && file) {
    const kindExt = {
      image: ".jpg,.jpeg,.png,.webp",
      document: ".pdf",
      audio: ".mp3,.wav,.ogg,.flac,.m4a",
    };
    const sync = () => {
      const kinds = svc.selectedOptions[0].dataset.kinds.split(",");
      file.accept = kinds.map((k) => kindExt[k]).join(",");
    };
    svc.addEventListener("change", sync);
    sync();
  }

  // ---- service usage meters (width set via CSSOM: allowed by CSP)
  document.querySelectorAll(".meter .fill").forEach((el) => {
    el.style.width = (parseInt(el.dataset.pct, 10) || 0) + "%";
  });
})();
