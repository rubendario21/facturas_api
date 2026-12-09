// Listas desplegables con buscador, para el portal (/admin) y para /app.
// Mejora un <select> normal: el original queda oculto y sigue guardando el valor,
// así que formularios, eventos "change" y v-model funcionan igual. Si el navegador
// no admite popover, se queda el <select> de siempre.
window.SearchSelect = (function () {
  const supported = 'popover' in HTMLElement.prototype;
  const plain = (s) => s.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
  const make = (tag, className, attrs = {}) => {
    const el = document.createElement(tag);
    el.className = className;
    for (const [k, v] of Object.entries(attrs)) el.setAttribute(k, v);
    return el;
  };
  let count = 0;

  function enhance(select) {
    if (!supported || select.multiple || select.searchSelect) return;
    const id = 'ss-' + (++count);
    const label = select.labels[0] || select.parentElement.querySelector('label');
    const name = select.getAttribute('aria-label')
      || (label && (label.querySelector('span') || label).textContent.trim()) || 'Opciones';

    const button = make('button', 'ss-button', { type: 'button', 'aria-haspopup': 'listbox', 'aria-expanded': 'false' });
    const text = make('span', 'ss-button__text');
    button.append(text);
    const panel = make('div', 'ss-panel', { popover: 'auto', tabindex: '-1' });
    const search = make('input', 'ss-search', {
      type: 'text', placeholder: 'Buscar…', autocomplete: 'off', spellcheck: 'false', role: 'combobox',
      'aria-label': 'Buscar en ' + name, 'aria-expanded': 'true', 'aria-autocomplete': 'list', 'aria-controls': id,
    });
    const list = make('ul', 'ss-list', { id, role: 'listbox', 'aria-label': name });
    const empty = make('p', 'ss-empty', { role: 'status' });
    panel.append(search, list, empty);
    select.before(button);
    select.classList.add('ss-native');
    select.tabIndex = -1;
    select.setAttribute('aria-hidden', 'true');

    let active = null;
    let wasOpen = false;
    const isOpen = () => panel.isConnected && panel.matches(':popover-open');

    function refresh() {
      const current = select.selectedOptions[0];
      text.textContent = current ? current.textContent.trim() : '';
      button.disabled = select.disabled;
      button.setAttribute('aria-label', name + ': ' + text.textContent);
      if (isOpen()) render();
    }

    function activate(item, scroll = true) {
      active?.classList.remove('is-active');
      active = item;
      if (!item) {
        search.removeAttribute('aria-activedescendant');
        return;
      }
      item.classList.add('is-active');
      search.setAttribute('aria-activedescendant', item.id);
      if (scroll) item.scrollIntoView({ block: 'nearest' });
    }

    function render() {
      const words = plain(search.value).split(/\s+/).filter(Boolean);
      list.replaceChildren();
      let first = null;
      [...select.options].forEach((option, i) => {
        const title = option.textContent.trim();
        if (option.hidden || !words.every((w) => plain(title).includes(w))) return;
        const item = make('li', 'ss-option', { id: id + '-' + i, role: 'option', 'aria-selected': String(option.selected) });
        item.textContent = title;
        if (option.disabled) {
          item.setAttribute('aria-disabled', 'true');
        } else {
          item.addEventListener('click', () => choose(i));
          item.addEventListener('pointermove', () => { if (item !== active) activate(item, false); });
          if (!first || (!words.length && option.selected)) first = item;
        }
        list.append(item);
      });
      empty.textContent = list.children.length ? '' : 'Sin resultados';
      activate(first);
    }

    /** Debajo del campo, o encima si abajo no cabe. */
    function place() {
      const box = button.getBoundingClientRect();
      const width = Math.min(Math.max(box.width, 220), innerWidth - 16);
      const below = innerHeight - box.bottom - 14;
      const above = box.top - 14;
      const up = below < 240 && above > below;
      panel.style.width = width + 'px';
      panel.style.left = Math.max(8, Math.min(box.left, innerWidth - width - 8)) + 'px';
      panel.style.maxHeight = Math.max(140, Math.min(340, up ? above : below)) + 'px';
      panel.style.top = up ? 'auto' : box.bottom + 6 + 'px';
      panel.style.bottom = up ? innerHeight - box.top + 6 + 'px' : 'auto';
    }

    function open() {
      if (isOpen() || select.disabled) return;
      document.body.append(panel);
      search.value = '';
      place();
      panel.showPopover();
      render();
      // En pantallas táctiles no se abre el teclado hasta tocar el buscador.
      (matchMedia('(pointer: coarse)').matches ? panel : search).focus({ preventScroll: true });
    }

    function close() {
      if (isOpen()) panel.hidePopover();
      button.focus({ preventScroll: true });
    }

    function choose(i) {
      const changed = select.selectedIndex !== i;
      select.selectedIndex = i;
      close();
      refresh();
      if (changed) {
        select.dispatchEvent(new Event('input', { bubbles: true }));
        select.dispatchEvent(new Event('change', { bubbles: true }));
      }
    }

    const moved = (e) => { if (!panel.contains(e.target)) place(); };
    panel.addEventListener('toggle', (e) => {
      const opened = e.newState === 'open';
      button.setAttribute('aria-expanded', String(opened));
      if (opened) {
        window.addEventListener('scroll', moved, true);
        window.addEventListener('resize', place);
      } else {
        window.removeEventListener('scroll', moved, true);
        window.removeEventListener('resize', place);
        panel.remove();
      }
    });
    // Pulsar el campo con la lista abierta la cierra (el popover se cierra antes del click).
    button.addEventListener('pointerdown', () => { wasOpen = isOpen(); });
    button.addEventListener('click', () => {
      if (!wasOpen) open();
      wasOpen = false;
    });
    button.addEventListener('keydown', (e) => {
      if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
        e.preventDefault();
        open();
      }
    });
    search.addEventListener('input', render);
    panel.addEventListener('keydown', (e) => {
      const items = [...list.querySelectorAll('.ss-option:not([aria-disabled])')];
      const at = items.indexOf(active);
      if (e.key === 'ArrowDown') activate(items[Math.min(at + 1, items.length - 1)] ?? null);
      else if (e.key === 'ArrowUp') activate(items[Math.max(at - 1, 0)] ?? null);
      else if (e.key === 'Enter') active?.click();
      else if (e.key === 'Escape' || e.key === 'Tab') close();
      else return;
      if (e.key !== 'Tab') e.preventDefault();
      e.stopPropagation();
    });
    select.addEventListener('change', refresh);
    select.addEventListener('focus', () => button.focus());
    select.form?.addEventListener('reset', () => setTimeout(refresh));
    const observer = new MutationObserver(refresh);
    observer.observe(select, {
      childList: true, subtree: true, characterData: true, attributes: true, attributeFilter: ['disabled'],
    });

    select.searchSelect = {
      refresh,
      destroy() {
        observer.disconnect();
        if (isOpen()) panel.hidePopover();
        panel.remove();
        button.remove();
      },
    };
    refresh();
  }

  return { enhance };
})();
