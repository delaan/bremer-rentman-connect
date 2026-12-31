(() => {
  const root = document.querySelector("#brmx");
  if (!root) return;
  const q = (s) => root.querySelector(s),
    all = (s) => root.querySelectorAll(s);
  function route() {
    const hash =
      Array.from(all("nav a")).find((a) => a.hash === location.hash)?.hash ||
      "#home";
    all("nav a").forEach((a) =>
      a.hash === hash
        ? a.setAttribute("aria-current", "page")
        : a.removeAttribute("aria-current"),
    );
    all("article").forEach(
      (el) => (el.hidden = el.id !== "brm-" + hash.slice(1)),
    );
  }
  addEventListener("hashchange", route);
  route();
  const ring = q(".bring"),
    notice = q(".bnotice");
  let running = root.dataset.active === "1",
    waiting = false;
  q(".bhero form").addEventListener("submit", (e) => {
    if (
      running &&
      !confirm("Import stoppen? Al verwerkte producten blijven bewaard.")
    )
      e.preventDefault();
  });
  const strict = q('input[name="strict"]'),
    everything = q('input[name="all"]');
  function selectScope() {
    everything.disabled = strict.checked;
    if (strict.checked) everything.checked = false;
  }
  strict.addEventListener("change", selectScope);
  selectScope();
  function render(s) {
    if (
      running &&
      !s.active &&
      q("#brm-cleanup p a") &&
      !q("#brm-settings form :focus")
    ) {
      location.reload();
      return;
    }
    running = s.active;
    root.dataset.active = +running;
    const fields = { ...s, ...s.metrics };
    all("[data-field]").forEach((el) => {
      el.textContent = fields[el.dataset.field];
    });
    ring.style.setProperty("--pct", s.pct || 0);
    q(".bring strong").textContent = s.pct == null ? "—" : s.pct + "%";
    if (s.pct == null) ring.removeAttribute("aria-valuenow");
    else ring.setAttribute("aria-valuenow", s.pct);
    const btn = q(".bhero button");
    btn.value = running ? "stop" : "run";
    btn.textContent = running ? "Import stoppen" : "Nu synchroniseren";
    q("fieldset").disabled = running;
    notice.textContent = s.stale
      ? "Controleer de wachtrij onderaan. Er is al vijf minuten geen nieuwe voortgang gemeld."
      : "";
    all("[data-log]").forEach((el) =>
      el.replaceChildren(
        ...(s.log.length ? s.log : ["Nog geen meldingen."])
          .slice(0, +el.dataset.log)
          .map((txt) => {
            const li = document.createElement("li");
            li.textContent = txt;
            return li;
          }),
      ),
    );
  }
  async function poll() {
    if (waiting || document.hidden) return;
    waiting = true;
    try {
      const r = await fetch(brmView.endpoint, {
        method: "POST",
        credentials: "same-origin",
        body: new URLSearchParams({
          action: "brm_status",
          nonce: brmView.nonce,
        }),
        signal: AbortSignal.timeout(14000),
      });
      const json = await r.json();
      if (!json.success) throw Error();
      render(json.data);
    } catch {
      notice.textContent =
        "Live gegevens tijdelijk niet beschikbaar. Laatste cijfers blijven zichtbaar. Vernieuw de pagina als dit aanhoudt.";
    } finally {
      waiting = false;
    }
  }
  let ticks = 0;
  setInterval(() => {
    if (running || ++ticks % 6 === 0) poll();
  }, 5000);
  document.addEventListener("visibilitychange", poll);
  poll();
})();
