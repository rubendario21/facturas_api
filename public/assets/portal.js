// Portal: tema, filas clicables, confirmaciones y generador de contraseñas.
(function () {
  const root = document.documentElement;

  // Tema: Sistema → Claro → Oscuro (se recuerda en este navegador).
  const order = ['system', 'light', 'dark'];
  const names = { system: 'Tema: sistema', light: 'Tema: claro', dark: 'Tema: oscuro' };
  const current = () => root.dataset.theme || 'system';
  const label = document.querySelector('[data-theme-label]');
  const paint = () => { if (label) label.textContent = names[current()]; };
  paint();
  document.querySelector('[data-theme-toggle]')?.addEventListener('click', () => {
    const next = order[(order.indexOf(current()) + 1) % order.length];
    if (next === 'system') delete root.dataset.theme; else root.dataset.theme = next;
    try { next === 'system' ? localStorage.removeItem('theme') : localStorage.setItem('theme', next); } catch (e) {}
    paint();
  });

  // La fila entera abre el detalle (el enlace interior sigue funcionando con teclado).
  // Delegado en el documento para que también valga en resultados de la búsqueda.
  document.addEventListener('click', (ev) => {
    const row = ev.target.closest('tr[data-href]');
    if (!row || ev.target.closest('a, button, form')) return;
    if (row.dataset.target === '_blank') window.open(row.dataset.href, '_blank', 'noopener');
    else window.location.href = row.dataset.href;
  });

  // Avisos: los de éxito se cierran solos; los de error, al pulsar la X.
  document.querySelectorAll('.toast').forEach((el) => bootstrap.Toast.getOrCreateInstance(el).show());

  // Acciones destructivas: pregunta con el detalle de lo que va a pasar.
  // El botón seguro (Cancelar) queda enfocado: Enter no confirma por accidente.
  const modalEl = document.getElementById('confirmar');
  if (modalEl) {
    const modal = bootstrap.Modal.getOrCreateInstance(modalEl);
    const ok = modalEl.querySelector('[data-confirm-ok]');
    let pending = null;
    document.querySelectorAll('form[data-confirm]').forEach((form) => {
      form.addEventListener('submit', (ev) => {
        ev.preventDefault();
        pending = form;
        modalEl.querySelector('[data-confirm-title]').textContent = form.dataset.confirmTitle || '¿Confirmas esta acción?';
        modalEl.querySelector('[data-confirm-text]').textContent = form.dataset.confirm;
        ok.textContent = form.dataset.confirmOk || 'Confirmar';
        ok.disabled = false;
        modal.show();
      });
    });
    modalEl.addEventListener('shown.bs.modal', () => modalEl.querySelector('[data-confirm-cancel]').focus());
    ok.addEventListener('click', () => {
      ok.disabled = true;
      pending.submit();
    });
  }

  // Contraseña aleatoria legible (sin caracteres que se confunden: 0/O, 1/l).
  document.querySelectorAll('[data-generate]').forEach((btn) => {
    btn.addEventListener('click', () => {
      const chars = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
      const bytes = crypto.getRandomValues(new Uint32Array(10));
      const input = btn.closest('.input-row').querySelector('[data-password]');
      input.value = Array.from(bytes, (b) => chars[b % chars.length]).join('');
      input.focus();
      input.select();
    });
  });
})();

// Buscador de facturas: filtra mientras se escribe, sin recargar la página
// (así no se pierde el foco). Sin JavaScript sigue funcionando con Enter.
document.querySelectorAll('[data-live-search]').forEach((form) => {
  const input = form.querySelector('input[type="search"]');
  let timer = 0;
  let pending = null;
  const run = async () => {
    const params = new URLSearchParams(new FormData(form));
    if (!params.get('q').trim()) params.delete('q');
    const url = form.action + (params.size ? '?' + params : '');
    pending?.abort();
    pending = new AbortController();
    try {
      const res = await fetch(url, { signal: pending.signal, headers: { Accept: 'text/html' } });
      if (!res.ok) throw new Error(res.status);
      const doc = new DOMParser().parseFromString(await res.text(), 'text/html');
      document.querySelectorAll('[data-live]').forEach((el) => {
        const fresh = doc.querySelector('[data-live="' + el.dataset.live + '"]');
        if (fresh) el.replaceWith(fresh);
      });
      history.replaceState(null, '', url);
    } catch (e) {
      if (e.name !== 'AbortError') form.submit();
    }
  };
  input.addEventListener('input', () => {
    clearTimeout(timer);
    timer = setTimeout(run, 250);
  });
  form.addEventListener('submit', (ev) => {
    ev.preventDefault();
    clearTimeout(timer);
    run();
  });
});

// Selector de negocio: se cierra al tocar fuera o con Esc.
document.querySelectorAll('[data-switcher]').forEach((box) => {
  document.addEventListener('click', (ev) => {
    if (box.open && !box.contains(ev.target)) box.open = false;
  });
  box.addEventListener('keydown', (ev) => {
    if (ev.key !== 'Escape' || !box.open) return;
    ev.stopPropagation();
    box.open = false;
    box.querySelector('summary').focus();
  });
});

// Salir cierra también la sesión de /app (STORAGE_KEY en resources/js/app/api.ts).
document.querySelector('[data-logout]')?.addEventListener('submit', () => localStorage.removeItem('vendora.session'));

// Listas desplegables con buscador (search-select.js).
document.querySelectorAll('select').forEach((sel) => window.SearchSelect?.enhance(sel));

// Formulario de usuario: resumen de los permisos del rol elegido.
document.querySelectorAll("[data-role-select]").forEach((sel) => {
  const out = sel.form.querySelector("[data-role-summary]");
  if (!out) return;
  const show = () => { out.textContent = sel.selectedOptions[0]?.dataset.summary || ""; };
  sel.addEventListener("change", show);
  show();
});

// Formularios con filas (factura y compra): añadir y quitar filas, y totales
// en vivo (como en la app). El impuesto solo existe en la factura.
document.querySelectorAll('[data-lines-form]').forEach((form) => {
  const body = form.querySelector('[data-items]');
  const currency = form.dataset.currency || '';
  const money = (n) => currency + ' ' + n.toLocaleString('es-CO', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  const set = (sel, text) => { const el = form.querySelector(sel); if (el) el.textContent = text; };

  const renumber = () => {
    body.querySelectorAll('[data-item]').forEach((row, i) => {
      row.querySelectorAll('input').forEach((input) => {
        input.name = input.name.replace(/items\[\d+\]/, 'items[' + i + ']');
      });
    });
  };
  const recalc = () => {
    let subtotal = 0;
    const rows = body.querySelectorAll('[data-item]');
    rows.forEach((row) => {
      const line = parseNumber(row.querySelector('[data-qty]').value) * parseNumber(row.querySelector('[data-price]').value);
      subtotal += line;
      row.querySelector('[data-line]').textContent = money(line);
      row.querySelector('[data-remove]').hidden = rows.length === 1;
    });
    const taxInput = form.querySelector('[data-tax]');
    const tax = taxInput ? subtotal * parseNumber(taxInput.value) / 100 : 0;
    set('[data-subtotal]', money(subtotal));
    set('[data-taxamount]', money(tax));
    set('[data-total]', money(subtotal + tax));
  };

  form.querySelector('[data-add]').addEventListener('click', () => {
    const row = body.querySelector('[data-item]').cloneNode(true);
    row.querySelectorAll('input').forEach((input) => { input.value = input.hasAttribute('data-qty') ? '1' : ''; });
    row.querySelectorAll('[data-combo-info]').forEach((el) => { el.textContent = ''; el.className = 'combo__info'; });
    row.querySelectorAll('[data-combo-list]').forEach((el) => { el.hidden = true; el.innerHTML = ''; });
    body.appendChild(row);
    renumber();
    recalc();
    row.querySelector('input').focus();
  });
  body.addEventListener('click', (ev) => {
    const btn = ev.target.closest('[data-remove]');
    if (!btn || body.querySelectorAll('[data-item]').length === 1) return;
    btn.closest('[data-item]').remove();
    renumber();
    recalc();
  });
  form.addEventListener('input', recalc);
  recalc();
});

// Acepta "1.234,5", "1234,5", "1234.5" y "18.500" (puntos de miles), igual que el servidor.
function parseNumber(v) {
  let s = String(v).trim();
  if (s.includes(',') || /^-?\d{1,3}(\.\d{3})+$/.test(s)) s = s.replace(/\./g, '').replace(',', '.');
  const n = parseFloat(s);
  return isNaN(n) ? 0 : n;
}

// Buscador de artículos en las filas (factura y compra). Filtra por nombre o
// código, sin mayúsculas ni tildes y con las palabras en cualquier orden.
// - Factura: muestra stock y precio de venta; los que no tienen stock no se
//   pueden elegir. Se puede escribir un concepto libre (no descuenta stock).
// - Compra: muestra stock y último costo; hay que elegir un artículo.
(function () {
  const dataEl = document.getElementById('product-data');
  if (!dataEl) return;
  const products = JSON.parse(dataEl.textContent);
  const byId = new Map(products.map((p) => [p.id, p]));
  const norm = (s) => String(s).toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '');
  const qty = (n) => Number(n).toLocaleString('es-CO', { maximumFractionDigits: 3 });
  const money = (form, n) => (form.dataset.currency || '') + ' ' + Number(n).toLocaleString('es-CO', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  const modeOf = (el) => el.closest('[data-lines-form]').dataset.linesForm;
  const stockOf = (p) => (p.available ?? p.stock);

  const describe = (form, p, mode) => mode === 'invoice'
    ? `${p.code} · Stock: ${qty(stockOf(p))} ${p.unit} · ${money(form, p.price)}`
    : `${p.code} · Stock: ${qty(p.stock)} ${p.unit} · Último costo: ${p.cost > 0 ? money(form, p.cost) : '—'}`;

  // Línea bajo el buscador: lo elegido, o el aviso si falta stock.
  const showInfo = (row, typing = false) => {
    const info = row.querySelector('[data-combo-info]');
    if (!info) return;
    const form = row.closest('form');
    const mode = modeOf(row);
    const p = byId.get(row.querySelector('[data-product-id]').value);
    const text = row.querySelector('[data-combo-input]').value.trim();
    info.className = 'combo__info';
    if (!p) {
      if (text && mode === 'invoice') info.textContent = 'Concepto libre: no descuenta stock.';
      else if (text && mode === 'purchase' && !typing) { info.textContent = 'Elige un artículo de la lista.'; info.classList.add('is-warn'); }
      else info.textContent = '';
      return;
    }
    const wanted = parseNumber(row.querySelector('[data-qty]').value);
    if (mode === 'invoice') {
      const available = stockOf(p);
      info.textContent = `Stock disponible: ${qty(available)} ${p.unit} · Precio de venta: ${money(form, p.price)}`;
      if (wanted > available + 0.0005) {
        info.textContent = `Solo hay ${qty(available)} ${p.unit} disponibles · Precio de venta: ${money(form, p.price)}`;
        info.classList.add('is-warn');
      }
    } else {
      info.textContent = `Stock actual: ${qty(p.stock)} ${p.unit} · Último costo: ${p.cost > 0 ? money(form, p.cost) : '—'}`;
    }
  };

  const close = (combo) => {
    combo.querySelector('[data-combo-list]').hidden = true;
    const input = combo.querySelector('[data-combo-input]');
    input.setAttribute('aria-expanded', 'false');
    input.removeAttribute('aria-activedescendant');
  };

  const choose = (combo, p) => {
    const row = combo.closest('[data-item]');
    const form = row.closest('form');
    const mode = modeOf(row);
    combo.querySelector('[data-combo-input]').value = p.name;
    combo.querySelector('[data-product-id]').value = p.id;
    const price = row.querySelector('[data-price]');
    const plain = (n) => Number(n).toLocaleString('es-CO', { maximumFractionDigits: 2 });
    if (mode === 'invoice') price.value = plain(p.price);
    else if (p.cost > 0 && !price.value.trim()) price.value = plain(p.cost);
    close(combo);
    showInfo(row);
    form.dispatchEvent(new Event('input'));
    const q = row.querySelector('[data-qty]');
    q.focus();
    q.select();
  };

  const render = (combo) => {
    const input = combo.querySelector('[data-combo-input]');
    const list = combo.querySelector('[data-combo-list]');
    const form = combo.closest('form');
    const mode = modeOf(combo);
    const words = norm(input.value).split(/\s+/).filter(Boolean);
    const found = products.filter((p) => words.every((w) => norm(p.name + ' ' + p.code).includes(w))).slice(0, 8);
    list.innerHTML = '';
    found.forEach((p, i) => {
      const li = document.createElement('li');
      li.setAttribute('role', 'option');
      li.id = input.name.replace(/\W+/g, '-') + '-opt-' + i;
      li.dataset.id = p.id;
      const blocked = mode === 'invoice' && stockOf(p) <= 0;
      if (blocked) li.setAttribute('aria-disabled', 'true');
      const name = document.createElement('strong');
      name.textContent = p.name;
      const meta = document.createElement('span');
      meta.textContent = blocked ? `${p.code} · Sin stock` : describe(form, p, mode);
      li.append(name, meta);
      list.appendChild(li);
    });
    if (!found.length) {
      const li = document.createElement('li');
      li.className = 'combo__empty';
      li.textContent = mode === 'invoice'
        ? 'Ningún artículo coincide: se guardará como concepto libre.'
        : 'Ningún artículo coincide. Créalo en Inventario.';
      list.appendChild(li);
    }
    list.hidden = false;
    input.setAttribute('aria-expanded', 'true');
  };

  const options = (combo) => Array.from(combo.querySelectorAll('[role="option"]:not([aria-disabled])'));
  const move = (combo, step) => {
    const opts = options(combo);
    if (!opts.length) return;
    const current = opts.findIndex((o) => o.classList.contains('is-active'));
    opts.forEach((o) => o.classList.remove('is-active'));
    const next = opts[(current + step + opts.length) % opts.length];
    next.classList.add('is-active');
    next.scrollIntoView({ block: 'nearest' });
    combo.querySelector('[data-combo-input]').setAttribute('aria-activedescendant', next.id);
  };

  document.addEventListener('input', (ev) => {
    const input = ev.target.closest('[data-combo-input]');
    if (input) {
      const combo = input.closest('[data-combo]');
      const hidden = combo.querySelector('[data-product-id]');
      // Al cambiar el texto deja de ser el artículo elegido.
      if (hidden.value && byId.get(hidden.value)?.name !== input.value) hidden.value = '';
      render(combo);
      showInfo(combo.closest('[data-item]'), true);
      return;
    }
    const q = ev.target.closest('[data-qty]');
    if (q && q.closest('[data-item]')) showInfo(q.closest('[data-item]'));
  });
  document.addEventListener('focusin', (ev) => {
    const input = ev.target.closest('[data-combo-input]');
    if (input && !input.closest('[data-combo]').querySelector('[data-product-id]').value) render(input.closest('[data-combo]'));
  });
  document.addEventListener('focusout', (ev) => {
    const input = ev.target.closest('[data-combo-input]');
    if (input) {
      setTimeout(() => {
        close(input.closest('[data-combo]'));
        showInfo(input.closest('[data-item]'));
      }, 150);
    }
  });
  document.addEventListener('keydown', (ev) => {
    const input = ev.target.closest('[data-combo-input]');
    if (!input) return;
    const combo = input.closest('[data-combo]');
    const list = combo.querySelector('[data-combo-list]');
    if (ev.key === 'ArrowDown' || ev.key === 'ArrowUp') {
      ev.preventDefault();
      if (list.hidden) render(combo);
      move(combo, ev.key === 'ArrowDown' ? 1 : -1);
    } else if (ev.key === 'Enter' && !list.hidden) {
      const opts = options(combo);
      const active = combo.querySelector('[role="option"].is-active') || (opts.length === 1 ? opts[0] : null);
      if (active) {
        ev.preventDefault();
        choose(combo, byId.get(active.dataset.id));
      }
    } else if (ev.key === 'Escape' && !list.hidden) {
      ev.stopPropagation();
      close(combo);
    }
  });
  document.addEventListener('mousedown', (ev) => {
    const li = ev.target.closest('[data-combo-list] [role="option"]');
    if (!li) return;
    ev.preventDefault();
    if (li.getAttribute('aria-disabled') === 'true') return;
    choose(li.closest('[data-combo]'), byId.get(li.dataset.id));
  });
  document.querySelectorAll('[data-item]').forEach(showInfo);
})();

// Código de un artículo nuevo: «Código automático» marcado muestra el
// aleatorio (solo lectura); desmarcado deja escribirlo, en mayúsculas.
document.querySelectorAll('[data-code-field]').forEach((box) => {
  const input = box.querySelector('[data-code-input]');
  const auto = box.querySelector('[data-code-auto]');
  const help = box.querySelector('[data-code-help]');
  const generated = box.querySelector('[data-auto-code]').value;
  let typed = auto.checked ? '' : input.value;
  auto.addEventListener('change', () => {
    if (auto.checked) {
      typed = input.value;
      input.value = generated;
    } else {
      input.value = typed;
    }
    input.readOnly = auto.checked;
    input.required = !auto.checked;
    help.textContent = auto.checked
      ? 'Generado al azar. Si ya lo tuviera otro artículo, se asigna otro al guardar.'
      : 'De 3 a 20 letras sin tildes, cifras o guiones (por ejemplo TOR-14). No puede repetirse.';
    if (!auto.checked) input.focus();
  });
  input.addEventListener('input', () => {
    const pos = input.selectionStart;
    input.value = input.value.toUpperCase();
    input.setSelectionRange(pos, pos);
  });
});
