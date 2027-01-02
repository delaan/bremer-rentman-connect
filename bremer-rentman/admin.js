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
  const updates = q("#brm-updates");
  function progress(result, message) {
    const bar = document.createElement("span");
    bar.className = "brm-meter";
    bar.setAttribute("role","progressbar");
    bar.setAttribute("aria-label",message);
    result.replaceChildren(message,bar);
    return bar;
  }
  updates?.addEventListener("click", async event => {
    const link = event.target.closest("[data-brm-install]");
    if (!link || !window.fetch || !brmView.upgrade || event.ctrlKey || event.metaKey) return;
    event.preventDefault();
    if (updates.hasAttribute("aria-busy")) return;
    const result = updates.querySelector(".brm-result");
    updates.setAttribute("aria-busy","true");
    const buttons = [...updates.querySelectorAll("button:enabled")];
    buttons.forEach(b => b.disabled=true);
    link.hidden=true;
    const bar = progress(result,"WordPress downloadt en installeert de update…");
    const ctrl = new AbortController();
    const timeout = setTimeout(()=>ctrl.abort(),120000);
    try {
      const response = await fetch(brmView.endpoint,{
        method:"POST",credentials:"same-origin",signal:ctrl.signal,
        body:new URLSearchParams({action:"update-plugin",_ajax_nonce:brmView.upgrade,
          plugin:brmView.file,slug:"bremer-rentman"})
      });
      const data = await response.json();
      if (!response.ok || !data.success || data.data?.plugin !== brmView.file) {
        if (data?.data?.errorCode === "unable_to_connect_to_filesystem") {
          link.textContent="Verder via WordPress";
          link.removeAttribute("data-brm-install");
          link.hidden=false;
        }
        throw new Error();
      }
      bar.classList.add("done");
      bar.setAttribute("aria-valuenow","100");
      bar.setAttribute("aria-label","Bijgewerkt");
      result.firstChild.textContent="Update geïnstalleerd. De pagina wordt vernieuwd.";
      setTimeout(()=>location.reload(),1500);
    } catch {
      result.textContent=link.hidden ? "Installatie niet bevestigd. Controleer de versie onder Plugins voordat je opnieuw probeert." : "WordPress heeft toegang tot het bestandssysteem nodig.";
      buttons.forEach(b=>b.disabled=false);
      updates.removeAttribute("aria-busy");
    } finally {clearTimeout(timeout)}
  });
  updates?.addEventListener("submit", async (event) => {
    const button = event.submitter;
    if (button?.value !== "check" || !window.fetch) return;
    event.preventDefault();
    if (updates.hasAttribute("aria-busy")) return;
    const form = event.target;
    const label = button.textContent;
    const result = form.querySelector(".brm-result");
    const controller = new AbortController();
    const timeout = setTimeout(() => controller.abort(), 30000);
    updates.setAttribute("aria-busy", "true");
    form.querySelectorAll("button").forEach(el => el.disabled = true);
    button.classList.add("brm-searching");
    button.textContent = "Zoeken naar updates…";
    const install = form.querySelector("a.button-primary");
    if (install) install.hidden = true;
    if (result) progress(result,"GitHub wordt gecontroleerd…");
    try {
      const response = await fetch(brmView.endpoint, {
        method: "POST",
        credentials: "same-origin",
        signal: controller.signal,
        body: new URLSearchParams({
          action: "brm_check_updates",
          nonce: form.elements.namedItem("_wpnonce").value,
        }),
      });
      if (!response.ok) throw new Error(String(response.status));
      const data = await response.json();
      if (!data.success || !data.data?.panel) throw new Error();
      const template = document.createElement("template");
      template.innerHTML = data.data.panel;
      if (!template.content.querySelector("section form")) throw new Error();
      const expanded = [...form.querySelectorAll("details")].map(el => el.open);
      template.content.querySelectorAll("details").forEach((el,i) => el.open = !!expanded[i]);
      updates.replaceChildren(template.content);
      if (!updates.hidden) updates.querySelector('button[value="check"]')?.focus({preventScroll:true});
    } catch (error) {
      if (result) result.textContent = error.message === "403"
        ? "Je sessie is verlopen. Vernieuw de pagina en probeer opnieuw."
        : "Controle mislukt. Controleer je verbinding en probeer opnieuw.";
      form.querySelectorAll("button").forEach(el => el.disabled = false);
      button.textContent = label;
      button.classList.remove("brm-searching");
    } finally {
      clearTimeout(timeout);
      updates.removeAttribute("aria-busy");
    }
  });
  const ring = q(".bring"),
    notice = q(".bnotice");
  let running = root.dataset.active === "1",
    waiting = false;
  q(".bhero form").addEventListener("submit", (e) => {
    if (
      location.hash !== "#updates" &&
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
    btn.textContent = running ? "Import stoppen" : "Snel synchroniseren";
    const full = q('.bact button[value="full"]');
    if (full) full.closest("form").hidden = running;
    q("fieldset").disabled = running;
    q("[form=brm-config]").disabled = running;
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
