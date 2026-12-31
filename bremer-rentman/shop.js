(() => {
  const cfg = window.BremerRM,
    key = "bremer-rental-v1";
  let state = { items: {} };
  try {
    const saved = JSON.parse(localStorage.getItem(key));
    if (saved?.items) state = saved;
  } catch {}
  const store = () => {
    try {
      localStorage.setItem(key, JSON.stringify(state));
    } catch {}
  };
  const node = (tag, text) => {
    const el = document.createElement(tag);
    el.textContent = text;
    return el;
  };
  document
    .querySelectorAll(".brm[data-product],.brm[data-basket]")
    .forEach((root) => {
      const pid = root.dataset.product,
        find = (s) => root.querySelector(s),
        msg = find("[role=status]"),
        box = find("[data-items]");
      const say = (t) => (msg.textContent = t);
      let serial = 0,
        busy = false;
      const qty = () => Number(find("[name=qty]").value);
      const refresh = async (mode = "read") => {
        if (busy) return;
        const items = pid ? { [pid]: qty() } : state.items;
        const n = ++serial;
        if (!Object.keys(items).length) {
          box?.replaceChildren();
          say("Je huurlijst is leeg.");
          return;
        }
        if (pid && (!state.start || !state.end || !cfg.live)) {
          say("Beschikbaarheid op aanvraag.");
          return;
        }
        const submit = mode === "submit";
        const data = new FormData(submit ? root : undefined);
        for (const [k, v] of Object.entries({
          action: "brm_shop",
          nonce: cfg.nonce,
          mode,
          items: JSON.stringify(items),
          start: state.start || "",
          end: state.end || "",
        }))
          data.set(k, v);
        busy = submit;
        root.toggleAttribute("inert", busy);
        say(submit ? "Aanvraag versturen…" : "Gegevens ophalen…");
        try {
          const result = await fetch(cfg.url, {
            method: "POST",
            body: data,
            credentials: "same-origin",
          }).then((r) => r.json());
          if (n !== serial) return;
          if (!result.success)
            throw Error(
              result.data || "Vernieuw de pagina en probeer opnieuw.",
            );
          if (submit) {
            state.items = {};
            store();
            root.replaceChildren(
              node("h3", "Aanvraag ontvangen"),
              node("p", result.data),
            );
            return;
          }
          if (pid) {
            say(result.data[0].status);
            return;
          }
          box.replaceChildren();
          say("");
          result.data.forEach((line) => {
            const row = node("div", "");
            row.className = "brm-row";
            const title = node("div", "");
            title.append(
              node("strong", line.name),
              node("small", line.price + " · " + line.status),
            );
            const amount = node("input", "");
            amount.type = "number";
            amount.min = 1;
            amount.max = 999;
            amount.value = items[line.pid];
            amount.setAttribute("aria-label", "Aantal " + line.name);
            amount.onchange = () => {
              if (!amount.value || !amount.checkValidity()) {
                amount.value = items[line.pid];
                return;
              }
              state.items[line.pid] = Number(amount.value);
              store();
              refresh();
            };
            const remove = node("button", "Verwijder");
            remove.type = "button";
            remove.onclick = () => {
              delete state.items[line.pid];
              store();
              refresh();
            };
            row.append(title, amount, remove);
            box.append(row);
          });
        } catch (e) {
          say(e.message);
          if (box && !submit) {
            const clear = node("button", "Lijst wissen");
            clear.type = "button";
            clear.onclick = () => {
              state.items = {};
              store();
              refresh();
            };
            msg.append(clear);
          }
        } finally {
          busy = false;
          root.removeAttribute("inert");
        }
      };
      let timer;
      for (const field of root.querySelectorAll(
        "input[type=datetime-local],input[name=qty]",
      )) {
        if (state[field.name]) field.value = state[field.name];
        field.onchange = () => {
          if (field.name !== "qty") {
            state[field.name] = field.value;
            store();
          }
          clearTimeout(timer);
          timer = setTimeout(() => refresh(), 400);
        };
      }
      if (pid)
        find("[data-add]").onclick = () => {
          if (!Number.isInteger(qty()) || qty() < 1 || qty() > 999)
            return say("Kies een aantal van 1 tot 999.");
          if (!state.items[pid] && Object.keys(state.items).length >= 25)
            return say("Maximaal 25 verschillende producten.");
          if (!cfg.page) return say("De huurlijst is nog niet ingesteld.");
          state.items[pid] = qty();
          store();
          location.assign(cfg.page);
        };
      else {
        find("[data-check]").onclick = () => refresh();
        root.onsubmit = (e) => {
          e.preventDefault();
          clearTimeout(timer);
          refresh("submit");
        };
      }
      refresh();
    });
})();
