(function () {
  const ACCOUNT = "1640fddd-334f-4905-8a64-5dde6e62c399";
  const MODALIDADES = {
    adulto: {
      label: "Natação Adulto",
      sub: "Iniciante ao condicionamento",
      code: "c0c47d13-9647-4195-a2a5-d7657c3befcd",
      icon: "🏊"
    },
    bebe: {
      label: "Natação para Bebês",
      sub: "6 meses a 5 anos",
      code: "5af60443-57b9-41cc-9522-a304999b92e0",
      icon: "👶"
    },
    infantil: {
      label: "Natação Infantil",
      sub: "6 a 16 anos",
      code: "8295a390-5b07-49eb-84f1-01ef1d85b5ab",
      icon: "🧒"
    },
    hidro: {
      label: "Hidroginástica",
      sub: "Saúde, coluna e articulações",
      code: "4ff4cf59-712c-409e-8172-f40fe45009c2",
      icon: "💧"
    }
  };

  const TURNOS = [
    { id: "Manhã", label: "Manhã", sub: "07h às 11h" },
    { id: "Tarde", label: "Tarde", sub: "14h às 17h" },
    { id: "Noite", label: "Noite", sub: "18h às 21h" },
    { id: "Sábado", label: "Sábados", sub: "08h às 11h30" }
  ];

  const IDADES_INFANTIL = [
    { id: "6 a 8 anos", label: "6 a 8 anos", sub: "Iniciação / Adaptação" },
    { id: "9 a 12 anos", label: "9 a 12 anos", sub: "Intermediário / Nados" },
    { id: "13 a 17 anos", label: "13 a 17 anos", sub: "Juvenil" },
    { id: "Menor de 6 anos", label: "Menor de 6 anos", sub: "Turma Bebês / Infantil" }
  ];

  const CODE_TO_KEY = Object.fromEntries(
    Object.entries(MODALIDADES).map(([k, v]) => [v.code, k])
  );

  let state = {
    step: 1,
    totalSteps: 3,
    modalidadeKey: null,
    turno: null,
    idade: null,
    fallbackHref: `https://tintim.link/whatsapp/${ACCOUNT}/6c3eccfe-13ce-4230-bbd0-d989de53227a`
  };

  function getTotalSteps() {
    return state.modalidadeKey === "infantil" ? 4 : 3;
  }

  function pushDL(eventName, extra) {
    window.dataLayer = window.dataLayer || [];
    window.dataLayer.push(Object.assign({ event: eventName }, extra || {}));
  }

  function appendTintimParams(urlObj) {
    document.cookie.split("; ").forEach((cookie) => {
      const idx = cookie.indexOf("=");
      if (idx === -1) return;
      const fullName = cookie.slice(0, idx);
      const value = cookie.slice(idx + 1);
      if (fullName.startsWith("tt_") && value) {
        const paramName = fullName.slice(3);
        if (!urlObj.searchParams.has(paramName)) {
          urlObj.searchParams.append(paramName, decodeURIComponent(value));
        }
      }
    });
    const pageParams = new URLSearchParams(window.location.search);
    ["gclid", "gad_source", "wbraid", "gbraid", "fbclid", "utm_source", "utm_medium", "utm_campaign", "utm_content", "utm_term", "utm_id"].forEach((k) => {
      const v = pageParams.get(k);
      if (v && !urlObj.searchParams.has(k)) {
        urlObj.searchParams.append(k, v);
      }
    });
    return urlObj;
  }

  function injectStyles() {
    if (document.getElementById("av-triagem-style")) return;
    const style = document.createElement("style");
    style.id = "av-triagem-style";
    style.textContent = `
      #av-triagem-backdrop {
        position: fixed; inset: 0; z-index: 99999;
        background: rgba(15, 23, 42, 0.72);
        backdrop-filter: blur(4px);
        display: none; align-items: center; justify-content: center;
        padding: 16px;
        animation: avFadeIn 0.18s ease-out;
      }
      #av-triagem-backdrop.open { display: flex; }
      #av-triagem-card {
        background: #ffffff; color: #111827;
        width: 100%; max-width: 460px;
        border-radius: 24px; overflow: hidden;
        box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.35);
        font-family: 'Montserrat', system-ui, -apple-system, sans-serif;
        position: relative;
      }
      .av-progress-track { height: 5px; background: #e5e7eb; width: 100%; }
      .av-progress-bar { height: 100%; background: #00AD57; transition: width 0.25s ease; }
      .av-opt-btn {
        width: 100%; text-align: left;
        border: 2px solid #e5e7eb; border-radius: 14px;
        padding: 14px 16px; background: #fff;
        display: flex; align-items: center; justify-content: space-between;
        gap: 12px; cursor: pointer; transition: all 0.15s ease;
      }
      .av-opt-btn:hover { border-color: #0284c7; background: #f0f9ff; transform: translateY(-1px); }
      .av-opt-btn.selected { border-color: #00AD57; background: #ecfdf5; }
      @keyframes avFadeIn { from { opacity: 0; } to { opacity: 1; } }
    `;
    document.head.appendChild(style);
  }

  function createModal() {
    if (document.getElementById("av-triagem-backdrop")) return;
    injectStyles();
    const el = document.createElement("div");
    el.id = "av-triagem-backdrop";
    el.setAttribute("role", "dialog");
    el.setAttribute("aria-modal", "true");
    el.innerHTML = `
      <div id="av-triagem-card">
        <div class="av-progress-track">
          <div id="av-progress-bar" class="av-progress-bar" style="width: 33%"></div>
        </div>
        <div style="padding: 20px 24px 24px;">
          <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:14px;">
            <span id="av-step-label" style="font-size:12px; font-weight:700; color:#0284c7; text-transform:uppercase; letter-spacing:0.06em;">Passo 1 de 3</span>
            <button id="av-close-btn" type="button" aria-label="Fechar" style="background:#f3f4f6; border:none; width:32px; height:32px; border-radius:999px; cursor:pointer; font-size:18px; color:#4b5563; display:flex; align-items:center; justify-content:center;">&times;</button>
          </div>
          <div id="av-triagem-body"></div>
          <div style="margin-top:14px; padding-top:10px; border-top:1px solid #f3f4f6; font-size:11.5px; color:#6b7280; text-align:center;">
            📍 Rua Barros Sobrinho, 142 — Areias, Recife
          </div>
          <div style="margin-top:10px; display:flex; align-items:center; justify-content:space-between; font-size:12px;">
            <button id="av-back-btn" type="button" style="background:none; border:none; color:#6b7280; font-weight:600; cursor:pointer; padding:4px 0;">&larr; Voltar</button>
            <a id="av-direct-link" href="#" target="_blank" style="color:#6b7280; text-decoration:underline;">Ir direto sem preencher &rarr;</a>
          </div>
        </div>
      </div>
    `;
    document.body.appendChild(el);

    el.addEventListener("click", (e) => {
      if (e.target === el) closeModal();
    });
    document.getElementById("av-close-btn").addEventListener("click", closeModal);
    document.getElementById("av-back-btn").addEventListener("click", () => {
      if (state.step > 1) {
        state.step -= 1;
        render();
      }
    });
    document.addEventListener("keydown", (e) => {
      if (e.key === "Escape" && el.classList.contains("open")) closeModal();
    });
  }

  function render() {
    const bar = document.getElementById("av-progress-bar");
    const label = document.getElementById("av-step-label");
    const body = document.getElementById("av-triagem-body");
    const backBtn = document.getElementById("av-back-btn");
    const directLink = document.getElementById("av-direct-link");

    state.totalSteps = getTotalSteps();
    const isLastStep = state.step === state.totalSteps;
    bar.style.width = `${Math.round((state.step / state.totalSteps) * 100)}%`;
    label.textContent = `Passo ${state.step} de ${state.totalSteps}`;
    backBtn.style.visibility = state.step > 1 ? "visible" : "hidden";
    directLink.style.visibility = isLastStep ? "visible" : "hidden";
    if (isLastStep) {
      const mod = MODALIDADES[state.modalidadeKey] || MODALIDADES.adulto;
      const modSummary = state.modalidadeKey === "infantil" && state.idade ? `${mod.label} (${state.idade})` : mod.label;
      const skipMsg = `Olá! Tenho interesse em ${modSummary} no turno da ${state.turno} e gostaria de saber horários e valores para aula experimental.`;
      try {
        const skipUrl = new URL(`https://tintim.link/whatsapp/${ACCOUNT}/${mod.code}`);
        const src = new URL(state.fallbackHref);
        src.searchParams.forEach((v, k) => skipUrl.searchParams.set(k, v));
        appendTintimParams(skipUrl);
        skipUrl.searchParams.set("text", skipMsg);
        directLink.href = skipUrl.toString();
      } catch (_) {
        directLink.href = `https://tintim.link/whatsapp/${ACCOUNT}/${mod.code}?text=${encodeURIComponent(skipMsg)}`;
      }
    } else {
      try {
        directLink.href = appendTintimParams(new URL(state.fallbackHref)).toString();
      } catch (_) {
        directLink.href = state.fallbackHref;
      }
    }

    if (state.step === 1) {
      body.innerHTML = `
        <h3 style="font-size:20px; font-weight:800; color:#111827; margin:0 0 6px;">Qual modalidade você procura?</h3>
        <p style="font-size:13px; color:#6b7280; margin:0 0 16px;">Toque em uma opção para já ver horários e valores:</p>
        <div style="display:flex; flex-direction:column; gap:10px;">
          ${Object.entries(MODALIDADES).map(([key, m]) => `
            <button type="button" class="av-opt-btn ${state.modalidadeKey === key ? "selected" : ""}" data-mod="${key}">
              <div style="display:flex; align-items:center; gap:12px;">
                <span style="font-size:22px;">${m.icon}</span>
                <div>
                  <div style="font-weight:700; font-size:15px; color:#111827;">${m.label}</div>
                  <div style="font-size:12px; color:#6b7280;">${m.sub}</div>
                </div>
              </div>
              <span style="color:#0284c7; font-weight:700;">&rarr;</span>
            </button>
          `).join("")}
        </div>
      `;
      body.querySelectorAll("[data-mod]").forEach((btn) => {
        btn.addEventListener("click", () => {
          state.modalidadeKey = btn.getAttribute("data-mod");
          state.idade = null;
          pushDL("triagem_step", { step: 1, modalidade: MODALIDADES[state.modalidadeKey].label });
          state.step = 2;
          render();
        });
      });
    } else if (state.step === 2) {
      const modLabel = MODALIDADES[state.modalidadeKey]?.label || "Natação";
      body.innerHTML = `
        <h3 style="font-size:20px; font-weight:800; color:#111827; margin:0 0 6px;">Qual o melhor turno para ${modLabel}?</h3>
        <p style="font-size:13px; color:#6b7280; margin:0 0 16px;">Assim nossa equipe já envia os horários disponíveis:</p>
        <div style="display:grid; grid-template-columns:1fr 1fr; gap:10px;">
          ${TURNOS.map((t) => `
            <button type="button" class="av-opt-btn ${state.turno === t.id ? "selected" : ""}" data-turno="${t.id}" style="flex-direction:column; align-items:flex-start; gap:4px;">
              <div style="font-weight:700; font-size:15px; color:#111827;">${t.label}</div>
              <div style="font-size:12px; color:#6b7280;">${t.sub}</div>
            </button>
          `).join("")}
        </div>
      `;
      body.querySelectorAll("[data-turno]").forEach((btn) => {
        btn.addEventListener("click", () => {
          state.turno = btn.getAttribute("data-turno");
          pushDL("triagem_step", {
            step: 2,
            modalidade: MODALIDADES[state.modalidadeKey]?.label,
            turno: state.turno
          });
          state.step = 3;
          render();
        });
      });
    } else if (state.step === 3 && state.modalidadeKey === "infantil") {
      body.innerHTML = `
        <h3 style="font-size:20px; font-weight:800; color:#111827; margin:0 0 6px;">Qual a idade da criança?</h3>
        <p style="font-size:13px; color:#6b7280; margin:0 0 16px;">Para indicarmos a turma certa na aula experimental:</p>
        <div style="display:grid; grid-template-columns:1fr 1fr; gap:10px;">
          ${IDADES_INFANTIL.map((a) => `
            <button type="button" class="av-opt-btn ${state.idade === a.id ? "selected" : ""}" data-idade="${a.id}" style="flex-direction:column; align-items:flex-start; gap:4px;">
              <div style="font-weight:700; font-size:15px; color:#111827;">${a.label}</div>
              <div style="font-size:12px; color:#6b7280;">${a.sub}</div>
            </button>
          `).join("")}
        </div>
      `;
      body.querySelectorAll("[data-idade]").forEach((btn) => {
        btn.addEventListener("click", () => {
          state.idade = btn.getAttribute("data-idade");
          pushDL("triagem_step", {
            step: 3,
            modalidade: MODALIDADES[state.modalidadeKey]?.label,
            turno: state.turno,
            idade: state.idade
          });
          state.step = 4;
          render();
        });
      });
    } else {
      const mod = MODALIDADES[state.modalidadeKey] || MODALIDADES.adulto;
      const modSummary = state.modalidadeKey === "infantil" && state.idade ? `${mod.label} (${state.idade})` : mod.label;
      body.innerHTML = `
        <h3 style="font-size:20px; font-weight:800; color:#111827; margin:0 0 6px;">Como podemos te chamar?</h3>
        <p style="font-size:13px; color:#6b7280; margin:0 0 14px;">
          Você escolheu <strong>${modSummary}</strong> (${state.turno}). Digite seu nome para abrir o WhatsApp:
        </p>
        <form id="av-triagem-form" style="display:flex; flex-direction:column; gap:12px;">
          <input id="av-nome-input" type="text" placeholder="Seu primeiro nome" autocomplete="given-name"
            style="width:100%; box-sizing:border-box; padding:13px 16px; border:2px solid #d1d5db; border-radius:12px; font-size:15px; outline:none;" />
          <button type="submit"
            style="width:100%; background:#00AD57; color:#ffffff; border:none; border-radius:999px; padding:14px 20px; font-size:15px; font-weight:800; cursor:pointer; display:flex; align-items:center; justify-content:center; gap:8px; box-shadow:0 10px 15px -3px rgba(0,173,87,0.3);">
            Continuar no WhatsApp &rarr;
          </button>
        </form>
      `;
      const input = document.getElementById("av-nome-input");
      setTimeout(() => input && input.focus(), 50);

      document.getElementById("av-triagem-form").addEventListener("submit", (e) => {
        e.preventDefault();
        const nome = (input.value || "").trim();
        const msg = nome
          ? `Olá! Me chamo ${nome}, tenho interesse em ${modSummary} no turno da ${state.turno} e gostaria de saber horários e valores para aula experimental.`
          : `Olá! Tenho interesse em ${modSummary} no turno da ${state.turno} e gostaria de saber horários e valores para aula experimental.`;

        let targetUrl;
        try {
          const base = new URL(`https://tintim.link/whatsapp/${ACCOUNT}/${mod.code}`);
          const src = new URL(state.fallbackHref);
          src.searchParams.forEach((v, k) => base.searchParams.set(k, v));
          appendTintimParams(base);
          base.searchParams.set("text", msg);
          targetUrl = base.toString();
        } catch (_) {
          targetUrl = `https://tintim.link/whatsapp/${ACCOUNT}/${mod.code}?text=${encodeURIComponent(msg)}`;
        }
        pushDL("triagem_whatsapp_submit", {
          modalidade: modSummary,
          turno: state.turno,
          idade: state.idade || undefined,
          has_name: Boolean(nome)
        });
        window.open(targetUrl, "_blank", "noopener");
        closeModal();
      });
    }
  }

  function openModal(preselectedKey, fallbackHref) {
    createModal();
    state.modalidadeKey = preselectedKey || null;
    state.turno = null;
    state.idade = null;
    state.step = preselectedKey ? 2 : 1;
    state.fallbackHref = fallbackHref || state.fallbackHref;
    pushDL("triagem_open", { preselected: preselectedKey || "geral" });
    render();
    document.getElementById("av-triagem-backdrop").classList.add("open");
  }

  function closeModal() {
    const el = document.getElementById("av-triagem-backdrop");
    if (el) el.classList.remove("open");
  }

  document.addEventListener("click", (e) => {
    const anchor = e.target.closest('a[href*="tintim.link/whatsapp/"]');
    if (!anchor) return;
    if (anchor.id === "av-direct-link") return;

    e.preventDefault();
    e.stopPropagation();
    e.stopImmediatePropagation();
    const href = anchor.getAttribute("href");
    const match = href.match(/tintim\.link\/whatsapp\/[^/]+\/([a-f0-9-]+)/i);
    const code = match ? match[1] : null;
    const preselectedKey = code && CODE_TO_KEY[code] ? CODE_TO_KEY[code] : null;
    openModal(preselectedKey, anchor.href || href);
  }, true);
})();
