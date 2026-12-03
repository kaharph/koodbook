// "New message" picker in the messages sidebar: a developer search that links
// straight into a conversation. Without JavaScript the same input submits to
// the developer search page, and the empty panel's button is a plain link.
(function () {
  const instances = [...document.querySelectorAll('[data-new-chat]')].map((panel) => {
    const input = panel.querySelector('[data-new-chat-input]');
    const results = panel.querySelector('[data-new-chat-results]');
    return input && results ? { panel, input, results } : null;
  }).filter(Boolean);
  if (!instances.length) return;

  const triggers = document.querySelectorAll('[data-new-chat-open]');
  let summonTimer = null;

  function setExpanded(state) {
    triggers.forEach((trigger) => trigger.setAttribute('aria-expanded', state ? 'true' : 'false'));
  }

  // A short outline marks the picker that just opened, so the empty card's
  // button and the sidebar picker read as one action even on a stacked screen.
  function markSummoned(panel) {
    panel.classList.add('is-summoned');
    window.clearTimeout(summonTimer);
    summonTimer = window.setTimeout(() => panel.classList.remove('is-summoned'), 1800);
  }

  function open(instance) {
    instances.forEach((other) => {
      if (other !== instance) other.panel.open = false;
    });
    instance.panel.open = true;
    markSummoned(instance.panel);
    setExpanded(true);
    instance.input.focus({ preventScroll: true });
    // Bring the search field into view: on a narrow screen the picker sits
    // above the empty panel, so opening it from there has to travel up-page.
    const reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    instance.input.scrollIntoView({ block: 'center', behavior: reduce ? 'auto' : 'smooth' });
  }

  triggers.forEach((trigger) => {
    trigger.addEventListener('click', (event) => {
      event.preventDefault();
      const controlled = trigger.getAttribute('aria-controls');
      const panel = controlled ? document.getElementById(controlled) : null;
      const instance = (panel && instances.find((item) => item.panel === panel)) || instances[0];
      if (!instance) return;
      if (instance.panel.open) {
        instance.panel.open = false;
        setExpanded(false);
        return;
      }
      open(instance);
    });
  });

  instances.forEach(({ panel, input, results }) => {
    let timer = null;
    let seq = 0;

    function render(people, term) {
      results.textContent = '';
      if (term === '') {
        results.hidden = true;
        return;
      }
      results.hidden = false;
      if (!people.length) {
        const empty = document.createElement('p');
        empty.className = 'new-chat-empty';
        empty.textContent = 'No developers found for “' + term + '”.';
        results.appendChild(empty);
        return;
      }
      people.forEach((person) => {
        const link = document.createElement('a');
        link.className = 'new-chat-person';
        link.href = person.url;
        const avatar = document.createElement('span');
        avatar.className = 'new-chat-avatar';
        avatar.innerHTML = person.avatar || '';
        const body = document.createElement('span');
        body.className = 'new-chat-person-body';
        const name = document.createElement('strong');
        name.textContent = person.name || 'Developer';
        body.appendChild(name);
        if (person.headline) {
          const headline = document.createElement('small');
          headline.textContent = person.headline;
          body.appendChild(headline);
        }
        link.append(avatar, body);
        results.appendChild(link);
      });
    }

    function search() {
      const term = input.value.trim();
      const request = ++seq;
      if (term === '') {
        render([], '');
        return;
      }
      fetch('messages_people.php?q=' + encodeURIComponent(term), {
        headers: { Accept: 'application/json' },
        credentials: 'same-origin',
      })
        .then((response) => (response.ok ? response.json() : { people: [] }))
        .then((data) => {
          if (request === seq) render(Array.isArray(data.people) ? data.people : [], term);
        })
        .catch(() => {
          if (request === seq) render([], term);
        });
    }

    input.addEventListener('input', () => {
      clearTimeout(timer);
      timer = setTimeout(search, 180);
    });

    // Enter searches in place instead of leaving for the full search page.
    input.addEventListener('keydown', (event) => {
      if (event.key !== 'Enter') return;
      event.preventDefault();
      clearTimeout(timer);
      search();
    });

    panel.addEventListener('toggle', () => {
      setExpanded(panel.open);
      // Toggling by the summary keeps the keyboard in the search field too.
      if (panel.open) input.focus({ preventScroll: true });
    });
  });
})();

// The chat-list options menu opens over its trigger, so a click elsewhere or
// Escape closes it. Opening another row's menu closes the previous one.
(function () {
  const listMenus = [...document.querySelectorAll('.conversation-list-menu')];
  const headerMenus = [...document.querySelectorAll('.conversation-menu')];
  const menus = [...listMenus, ...headerMenus];
  if (!menus.length) return;

  function closeOthers(current) {
    menus.forEach((menu) => {
      if (menu !== current) menu.open = false;
    });
  }

  function positionMenu(menu) {
    const panel = menu.querySelector('.conversation-list-panel');
    const summary = menu.querySelector('summary');
    if (!panel || !summary) return;
    menu.classList.add('is-floating');
    const trigger = summary.getBoundingClientRect();
    const width = panel.offsetWidth;
    const height = panel.offsetHeight;
    const edge = 8;
    const left = Math.min(
      Math.max(edge, window.innerWidth - width - edge),
      Math.max(edge, trigger.right - width)
    );
    const top = trigger.top + height > window.innerHeight - edge
      ? Math.max(edge, trigger.bottom - height)
      : Math.max(edge, trigger.top);
    panel.style.left = left + 'px';
    panel.style.top = top + 'px';
  }

  function clearPosition(menu) {
    const panel = menu.querySelector('.conversation-list-panel');
    menu.classList.remove('is-floating');
    if (!panel) return;
    panel.style.removeProperty('left');
    panel.style.removeProperty('top');
  }

  document.addEventListener('click', (event) => {
    menus.forEach((menu) => {
      if (menu.open && !menu.contains(event.target)) menu.open = false;
    });
  });

  document.addEventListener('keydown', (event) => {
    if (event.key !== 'Escape') return;
    const open = menus.find((menu) => menu.open);
    if (!open) return;
    open.open = false;
    const summary = open.querySelector('summary');
    if (summary) summary.focus();
  });

  window.addEventListener('resize', () => {
    menus.forEach((menu) => { if (menu.open) menu.open = false; });
  });

  document.addEventListener('scroll', (event) => {
    if (event.target instanceof Element && event.target.closest('.conversation-list-panel')) return;
    menus.forEach((menu) => { if (menu.open) menu.open = false; });
  }, true);

  menus.forEach((menu) => {
    const summary = menu.querySelector('summary');
    if (summary) {
      // Close the previous menu before the browser toggles this one open.
      summary.addEventListener('click', () => closeOthers(menu));
    }
    menu.addEventListener('toggle', () => {
      if (!menu.open) {
        if (menu.classList.contains('conversation-list-menu')) clearPosition(menu);
        return;
      }
      closeOthers(menu);
      if (menu.classList.contains('conversation-list-menu')) {
        requestAnimationFrame(() => { if (menu.open) positionMenu(menu); });
      }
    });
  });
})();
