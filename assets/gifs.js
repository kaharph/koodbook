// GIPHY GIF picker for the post composer and comment forms. The API key lives
// on the server, so this only asks gif_search.php for a short list of GIFs and
// records the chosen URL in the form's hidden gif_url field.
(function () {
  const ENDPOINT = 'gif_search.php';
  const loaded = new WeakMap();

  function find(panel, selector) {
    return panel.querySelector(selector);
  }

  function buildPanel(panel) {
    panel.textContent = '';

    const search = document.createElement('div');
    search.className = 'gif-search';
    const input = document.createElement('input');
    input.type = 'search';
    input.className = 'gif-query';
    input.placeholder = 'Search GIPHY';
    input.setAttribute('aria-label', 'Search GIFs');
    const submit = document.createElement('button');
    submit.type = 'button';
    submit.className = 'button button-small';
    submit.textContent = 'Search';
    search.append(input, submit);

    const status = document.createElement('p');
    status.className = 'gif-status';
    status.setAttribute('role', 'status');
    status.hidden = true;

    const grid = document.createElement('div');
    grid.className = 'gif-results';
    grid.dataset.gifResults = '';

    const credit = document.createElement('a');
    credit.className = 'gif-credit';
    credit.href = 'https://giphy.com/';
    credit.target = '_blank';
    credit.rel = 'noopener noreferrer';
    credit.textContent = 'Powered by GIPHY';

    const body = document.createElement('div');
    body.className = 'gif-panel';
    body.append(search, status, grid, credit);
    panel.appendChild(body);

    return { input, submit, status, grid };
  }

  function setStatus(ui, message, isError) {
    ui.status.textContent = message || '';
    ui.status.hidden = !message;
    ui.status.classList.toggle('is-error', !!isError);
  }

  function renderResults(ui, gifs) {
    ui.grid.textContent = '';
    gifs.forEach((gif) => {
      const button = document.createElement('button');
      button.type = 'button';
      button.className = 'gif-item';
      button.dataset.gifUrl = gif.url;
      button.title = gif.title || 'GIF';
      button.setAttribute('aria-label', (gif.title || 'GIF') + ' from GIPHY');
      const img = document.createElement('img');
      img.src = gif.preview;
      img.alt = '';
      img.loading = 'lazy';
      img.decoding = 'async';
      if (gif.width) img.width = gif.width;
      if (gif.height) img.height = gif.height;
      button.appendChild(img);
      ui.grid.appendChild(button);
    });
  }

  function load(toggle, panel, ui, query) {
    setStatus(ui, 'Loading GIFs…', false);
    const url = ENDPOINT + '?q=' + encodeURIComponent(query || '');
    fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
      .then((response) => response.json().catch(() => null).then((data) => ({ ok: response.ok, data })))
      .then((result) => {
        const data = result.data;
        if (!result.ok || !data || data.ok !== true) {
          ui.grid.textContent = '';
          setStatus(ui, (data && data.error) || 'GIF search is unavailable right now.', true);
          return;
        }
        const gifs = Array.isArray(data.gifs) ? data.gifs : [];
        renderResults(ui, gifs);
        setStatus(ui, gifs.length ? '' : 'No GIFs matched that search.', false);
      })
      .catch(() => {
        ui.grid.textContent = '';
        setStatus(ui, 'GIF search is unavailable right now.', true);
      });
  }

  function previewFor(panel) {
    const wrap = panel.closest('.gif-picker-wrap');
    return wrap ? wrap.querySelector('[data-gif-preview]') : null;
  }

  function fieldFor(panel) {
    const wrap = panel.closest('.gif-picker-wrap');
    return wrap ? wrap.querySelector('[data-gif-input]') : null;
  }

  function choose(panel, url) {
    const field = fieldFor(panel);
    if (field) field.value = url;
    const preview = previewFor(panel);
    if (preview) {
      preview.textContent = '';
      const image = document.createElement('img');
      image.className = 'gif-preview-thumb';
      image.src = url;
      image.alt = 'Selected GIF';
      const clear = document.createElement('button');
      clear.type = 'button';
      clear.className = 'gif-preview-remove';
      clear.setAttribute('aria-label', 'Remove GIF');
      clear.textContent = '×';
      clear.addEventListener('click', () => {
        if (field) field.value = '';
        preview.textContent = '';
        preview.hidden = true;
      });
      preview.append(image, clear);
      preview.hidden = false;
    }
  }

  function place(panel, toggle) {
    const gap = 8;
    const margin = 8;
    const rect = toggle.getBoundingClientRect();
    const header = document.querySelector('.topbar, header, .site-header');
    const headerBottom = header ? Math.max(0, header.getBoundingClientRect().bottom) : 0;
    const minTop = Math.max(margin, headerBottom + gap);
    panel.classList.add('is-floating');
    const width = Math.min(panel.offsetWidth || 340, window.innerWidth - margin * 2);
    panel.style.width = Math.round(width) + 'px';
    panel.style.maxHeight = 'none';
    const spaceAbove = Math.max(0, rect.top - gap - minTop);
    const spaceBelow = Math.max(0, window.innerHeight - rect.bottom - gap - margin);
    const openAbove = spaceAbove >= 240 || spaceAbove >= spaceBelow;
    const room = Math.max(180, Math.min(420, openAbove ? spaceAbove : spaceBelow));
    panel.style.maxHeight = Math.round(room) + 'px';
    const height = Math.min(panel.offsetHeight || room, room);
    let left = rect.left;
    left = Math.min(Math.max(margin, left), Math.max(margin, window.innerWidth - width - margin));
    const top = openAbove ? rect.top - gap - height : rect.bottom + gap;
    panel.style.left = Math.round(left) + 'px';
    panel.style.right = 'auto';
    panel.style.top = Math.round(Math.max(minTop, top)) + 'px';
    panel.style.bottom = 'auto';
  }

  function enhance(root) {
    const scope = root || document;
    scope.querySelectorAll('[data-gif-toggle]').forEach((toggle) => {
      if (toggle.dataset.gifReady === '1') return;
      const wrap = toggle.closest('.gif-picker-wrap');
      const panel = wrap ? wrap.querySelector('[data-gif-picker]') : null;
      if (!panel) return;
      toggle.dataset.gifReady = '1';

      const ui = buildPanel(panel);
      loaded.set(panel, ui);

      function close(returnFocus) {
        if (panel.hidden) return;
        panel.hidden = true;
        toggle.setAttribute('aria-expanded', 'false');
        if (returnFocus) {
          const field = toggle.closest('form') ? toggle.closest('form').querySelector('[data-emoji-input], textarea, input[name="comment"]') : null;
          if (field) field.focus();
        }
      }

      function open() {
        panel.hidden = false;
        toggle.setAttribute('aria-expanded', 'true');
        place(panel, toggle);
        if (!panel.dataset.gifLoaded) {
          panel.dataset.gifLoaded = '1';
          load(toggle, panel, ui, '');
        }
        ui.input.focus();
      }

      toggle.addEventListener('click', () => {
        if (panel.hidden) open();
        else close(true);
      });

      const search = () => {
        panel.dataset.gifLoaded = '1';
        load(toggle, panel, ui, ui.input.value.trim());
      };
      ui.submit.addEventListener('click', search);
      ui.input.addEventListener('keydown', (event) => {
        if (event.key !== 'Enter') return;
        event.preventDefault();
        search();
      });

      panel.addEventListener('click', (event) => {
        const item = event.target.closest ? event.target.closest('[data-gif-url]') : null;
        if (!item) return;
        event.preventDefault();
        choose(panel, item.getAttribute('data-gif-url'));
        close(true);
      });

      document.addEventListener('click', (event) => {
        if (panel.hidden || !event.target.closest) return;
        if (panel.contains(event.target) || toggle.contains(event.target)) return;
        if (event.target.closest('.gif-preview-remove')) return;
        close(false);
      });

      document.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape' || panel.hidden) return;
        event.preventDefault();
        close(true);
      });

      // The panel is fixed on the viewport, so it follows its button while the
      // page scrolls and only closes once the button has scrolled away.
      window.addEventListener('scroll', (event) => {
        if (panel.hidden || panel.contains(event.target)) return;
        const rect = toggle.getBoundingClientRect();
        if (rect.bottom < 0 || rect.top > window.innerHeight) {
          close(false);
          return;
        }
        place(panel, toggle);
      }, true);
      window.addEventListener('resize', () => {
        if (!panel.hidden) place(panel, toggle);
      });
    });
  }

  // The chat composer sends the GIF itself, so it empties the field and the
  // preview once a message with a GIF has gone.
  function clear(scope) {
    const root = scope || document;
    root.querySelectorAll('[data-gif-input]').forEach((field) => { field.value = ''; });
    root.querySelectorAll('[data-gif-preview]').forEach((preview) => {
      preview.textContent = '';
      preview.hidden = true;
    });
  }

  window.KoodbookGifs = { enhance, clear };
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => enhance(document));
  } else {
    enhance(document);
  }
})();
