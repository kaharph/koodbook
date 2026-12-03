// @mention autocomplete for post and comment fields. It only inserts text:
// saving still runs the server-side mention parser, so plain "@Name" keeps
// working when this script never loads.
(function () {
  'use strict';

  const menuId = 'mention-menu';
  let menu = null;
  let field = null;
  let items = [];
  let activeIndex = -1;
  let request = null;
  let debounce = null;

  // The @token at the caret: up to four words, matching what the server parser
  // resolves. A leading letter before "@" (an email) never opens the menu.
  function tokenAt(input) {
    if (input.selectionStart !== input.selectionEnd) return null;
    const end = input.selectionStart;
    const before = input.value.slice(0, end);
    const match = before.match(/(^|[\s([{"'])@([\p{L}\p{N}'’_-]+(?:[ \t]+[\p{L}\p{N}'’_-]+){0,3})$/u);
    if (!match) return null;
    return { query: match[2], start: end - match[2].length - 1, end };
  }

  function buildMenu() {
    if (menu) return menu;
    menu = document.createElement('div');
    menu.className = 'mention-menu';
    menu.id = menuId;
    menu.hidden = true;
    menu.setAttribute('role', 'listbox');
    menu.setAttribute('aria-label', 'Mention suggestions');
    document.body.appendChild(menu);

    // Keep the caret in the field while clicking an option.
    menu.addEventListener('mousedown', (event) => {
      if (event.target.closest('[data-mention-option]')) event.preventDefault();
    });
    menu.addEventListener('click', (event) => {
      const option = event.target.closest('[data-mention-option]');
      if (option) choose(Number(option.dataset.mentionOption));
    });
    return menu;
  }

  function close() {
    if (!menu || menu.hidden) return;
    menu.hidden = true;
    menu.textContent = '';
    items = [];
    activeIndex = -1;
    if (field) {
      field.setAttribute('aria-expanded', 'false');
      field.removeAttribute('aria-activedescendant');
    }
  }

  function place() {
    if (!menu || !field || menu.hidden) return;
    const rect = field.getBoundingClientRect();
    const width = Math.min(Math.max(rect.width, 220), 340);
    menu.style.width = width + 'px';
    menu.style.left = Math.min(Math.max(8, rect.left), window.innerWidth - width - 8) + 'px';
    const height = menu.offsetHeight;
    const below = rect.bottom + 6;
    menu.style.top = (below + height > window.innerHeight - 8
      ? Math.max(8, rect.top - height - 6)
      : below) + 'px';
  }

  function paint() {
    if (!menu || !field) return;
    menu.textContent = '';
    if (!items.length) {
      const empty = document.createElement('p');
      empty.className = 'mention-empty';
      empty.textContent = 'No accounts match.';
      menu.appendChild(empty);
    } else {
      items.forEach((user, index) => {
        const option = document.createElement('button');
        option.type = 'button';
        option.className = 'mention-option' + (index === activeIndex ? ' is-active' : '');
        option.id = menuId + '-option-' + index;
        option.dataset.mentionOption = String(index);
        option.setAttribute('role', 'option');
        option.setAttribute('aria-selected', index === activeIndex ? 'true' : 'false');
        const at = document.createElement('span');
        at.className = 'mention-option-at';
        at.textContent = '@';
        const name = document.createElement('span');
        name.className = 'mention-option-name';
        name.textContent = user.name;
        option.append(at, name);
        menu.appendChild(option);
      });
    }
    menu.hidden = false;
    field.setAttribute('aria-expanded', 'true');
    if (activeIndex >= 0) field.setAttribute('aria-activedescendant', menuId + '-option-' + activeIndex);
    else field.removeAttribute('aria-activedescendant');
    place();
    const active = document.getElementById(menuId + '-option-' + activeIndex);
    if (active) active.scrollIntoView({ block: 'nearest' });
  }

  function choose(index) {
    const user = items[index];
    if (!user || !field) return;
    // Re-read the token so a caret that moved since the fetch cannot be replaced.
    const token = tokenAt(field);
    if (!token) { close(); return; }
    const inserted = '@' + user.name + ' ';
    const before = field.value.slice(0, token.start);
    const after = field.value.slice(token.end);
    field.value = before + inserted + after;
    const caret = before.length + inserted.length;
    field.setSelectionRange(caret, caret);
    field.dispatchEvent(new Event('input', { bubbles: true }));
    close();
    field.focus();
  }

  function search(query) {
    if (request) request.abort();
    request = new AbortController();
    const target = field;
    fetch('mention_search.php?q=' + encodeURIComponent(query), {
      credentials: 'same-origin',
      headers: { Accept: 'application/json' },
      signal: request.signal,
    })
      .then((response) => (response.ok ? response.json() : null))
      .then((data) => {
        if (!data || target !== field) return;
        const token = tokenAt(field);
        if (!token) { close(); return; }
        items = Array.isArray(data.users) ? data.users.slice(0, 8) : [];
        activeIndex = items.length ? 0 : -1;
        paint();
      })
      .catch(() => { /* suggestions are optional */ });
  }

  function open(input) {
    const token = tokenAt(input);
    if (!token) { close(); return; }
    if (_fieldChanged(input)) {
      field = input;
      field.setAttribute('aria-autocomplete', 'list');
      field.setAttribute('aria-controls', menuId);
    }
    buildMenu();
    clearTimeout(debounce);
    debounce = setTimeout(() => search(token.query), 140);
  }

  function _fieldChanged(input) {
    if (field === input) return false;
    if (field) {
      field.setAttribute('aria-expanded', 'false');
      field.removeAttribute('aria-activedescendant');
    }
    items = [];
    activeIndex = -1;
    return true;
  }

  document.addEventListener('input', (event) => {
    const input = event.target.closest ? event.target.closest('[data-mention-input]') : null;
    if (!input) return;
    open(input);
  });

  document.addEventListener('focusin', (event) => {
    const input = event.target.closest ? event.target.closest('[data-mention-input]') : null;
    if (input && tokenAt(input)) open(input);
  });

  document.addEventListener('keydown', (event) => {
    if (!menu || menu.hidden || !field || event.target !== field) return;
    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
      if (!items.length) return;
      event.preventDefault();
      activeIndex = (activeIndex + (event.key === 'ArrowDown' ? 1 : -1) + items.length) % items.length;
      paint();
      return;
    }
    if (event.key === 'Enter' || event.key === 'Tab') {
      if (activeIndex < 0) return;
      event.preventDefault();
      choose(activeIndex);
      return;
    }
    if (event.key === 'Escape') {
      event.preventDefault();
      close();
    }
  });

  // A click elsewhere, a scroll that moves the field, or a resize hides it.
  document.addEventListener('pointerdown', (event) => {
    if (!menu || menu.hidden) return;
    if (event.target === field || (event.target.closest && event.target.closest('#' + menuId))) return;
    close();
  });
  document.addEventListener('focusout', (event) => {
    if (event.target === field) setTimeout(close, 120);
  });
  window.addEventListener('scroll', (event) => {
    // The field's own scrolling keeps the menu anchored to it.
    if (event.target === field) return;
    close();
  }, true);
  window.addEventListener('resize', close);
})();
