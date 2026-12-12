// Koodbook frontend behavior: mobile menu, textarea auto-resize, copy/share feedback,
// and instant like / save / vote with a no-JS form fallback.
document.addEventListener('DOMContentLoaded', () => {
  /* ---------- screen-reader announcements ---------- */

  const live = (() => {
    let region = document.querySelector('[data-live-region]');
    if (!region) {
      region = document.createElement('div');
      region.className = 'sr-only';
      region.setAttribute('role', 'status');
      region.setAttribute('aria-live', 'polite');
      region.setAttribute('data-live-region', '');
      document.body.appendChild(region);
    }
    return region;
  })();

  function announce(message) {
    if (!message) return;
    live.textContent = '';
    // A fresh value on the next frame guarantees a repeat still gets announced.
    requestAnimationFrame(() => { live.textContent = message; });
  }

  /* ---------- mobile menu ---------- */

  const menuToggle = document.querySelector('[data-menu-toggle]');
  const mobileNav = document.querySelector('[data-mobile-nav]');
  if (menuToggle && mobileNav) {
    menuToggle.addEventListener('click', () => {
      const hidden = mobileNav.hasAttribute('hidden');
      if (hidden) {
        mobileNav.removeAttribute('hidden');
        menuToggle.setAttribute('aria-expanded', 'true');
      } else {
        mobileNav.setAttribute('hidden', '');
        menuToggle.setAttribute('aria-expanded', 'false');
      }
    });
  }

  /* ---------- theme + skin toggles ---------- */

  const root = document.documentElement;
  const THEME_KEY = 'koodbook-theme';
  const SKIN_KEY = 'koodbook-skin';

  function currentTone() {
    if (root.getAttribute('data-theme') === 'brutal') {
      return root.getAttribute('data-brutal-tone') === 'dark' ? 'dark' : 'light';
    }
    return root.getAttribute('data-theme') === 'dark' ? 'dark' : 'light';
  }

  function currentSkin() {
    return root.getAttribute('data-theme') === 'brutal' ? 'brutal' : 'green';
  }

  // The theme (light/dark) is separate from the skin (green/neobrutalist).
  function applyAppearance(skin, tone) {
    if (skin === 'brutal') {
      root.setAttribute('data-theme', 'brutal');
      if (tone === 'dark') root.setAttribute('data-brutal-tone', 'dark');
      else root.removeAttribute('data-brutal-tone');
      return;
    }
    root.removeAttribute('data-brutal-tone');
    if (tone === 'dark') root.setAttribute('data-theme', 'dark');
    else root.removeAttribute('data-theme');
  }

  function paintThemeButtons() {
    const tone = currentTone();
    const next = tone === 'dark' ? 'light' : 'dark';
    document.querySelectorAll('[data-theme-toggle]').forEach((btn) => {
      btn.setAttribute('aria-pressed', tone === 'dark' ? 'true' : 'false');
      btn.setAttribute('aria-label', 'Switch to ' + next + ' theme');
      btn.title = 'Switch to ' + next + ' theme';
    });
  }

  function paintSkinToggles() {
    const on = currentSkin() === 'brutal';
    document.querySelectorAll('[data-skin-toggle]').forEach((control) => {
      if (control.matches('input[type="checkbox"]')) control.checked = on;
      else control.setAttribute('aria-checked', on ? 'true' : 'false');
      const state = control.querySelector('[data-skin-state]');
      if (state) state.textContent = on ? 'On' : 'Off';
    });
  }

  // Signed-in users also store the choice on their account so it follows them.
  function saveThemeToAccount(theme) {
    if (!root.hasAttribute('data-theme-account')) return;
    const token = document.querySelector('meta[name="csrf-token"]');
    const endpoint = document.querySelector('meta[name="theme-endpoint"]');
    if (!token || !endpoint) return;
    fetch(endpoint.content, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded', Accept: 'application/json' },
      body: new URLSearchParams({ csrf_token: token.content, theme }),
    }).catch(() => { /* the theme still applies for this page */ });
  }

  document.querySelectorAll('[data-theme-toggle]').forEach((btn) => {
    btn.addEventListener('click', () => {
      const next = currentTone() === 'dark' ? 'light' : 'dark';
      applyAppearance(currentSkin(), next);
      try {
        localStorage.setItem(THEME_KEY, next);
      } catch { /* private mode: the theme still applies for this page */ }
      saveThemeToAccount(next);
      paintThemeButtons();
      announce(next === 'dark' ? 'Dark theme on.' : 'Light theme on.');
    });
  });

  document.querySelectorAll('[data-skin-toggle]').forEach((control) => {
    const eventName = control.matches('input[type="checkbox"]') ? 'change' : 'click';
    control.addEventListener(eventName, () => {
      skinMenuHoldUntil = Date.now() + 400;
      const next = currentSkin() === 'brutal' ? 'green' : 'brutal';
      applyAppearance(next, currentTone());
      try {
        localStorage.setItem(SKIN_KEY, next);
      } catch { /* private mode: the skin still applies for this page */ }
      paintSkinToggles();
      paintThemeButtons();
      announce(next === 'brutal' ? 'Neobrutalist skin on.' : 'Green skin on.');
    });
  });

  paintThemeButtons();
  paintSkinToggles();

  // Saving the light/dark choice in Settings keeps the account and browser aligned.
  const settingsTheme = document.querySelector('select[name="theme"]');
  if (settingsTheme && settingsTheme.form) {
    settingsTheme.form.addEventListener('submit', () => {
      try {
        localStorage.setItem(THEME_KEY, settingsTheme.value === 'dark' ? 'dark' : 'light');
      } catch { /* private mode: the account preference still applies */ }
    });
  }

  /* ---------- search: re-run the query when the filter changes ---------- */

  const searchForm = document.querySelector('[data-search-form]');
  const searchFilter = searchForm ? searchForm.querySelector('[data-search-filter]') : null;
  if (searchForm && searchFilter) {
    searchFilter.addEventListener('change', () => {
      const query = searchForm.querySelector('[name="q"]');
      // Nothing to re-run until there is a query; the Search button still works.
      if (!query || !query.value.trim()) return;
      searchForm.submit();
    });
  }

  /* ---------- card options menu (⋯) ---------- */

  const cardMenus = [];
  // Switching skins can resize the page and fire a scroll event; do not let
  // that dismiss the account menu around the switch the user just clicked.
  let skinMenuHoldUntil = 0;

  function closeCardMenu(menu) {
    const trigger = menu.querySelector('[data-card-menu-trigger]');
    const panel = menu.querySelector('[data-card-menu-panel]');
    if (panel) panel.hidden = true;
    if (trigger) trigger.setAttribute('aria-expanded', 'false');
  }

  function initCardMenus(root) {
    root.querySelectorAll('[data-card-menu]').forEach((menu) => {
      if (menu.dataset.menuBound) return;
      const trigger = menu.querySelector('[data-card-menu-trigger]');
      const panel = menu.querySelector('[data-card-menu-panel]');
      if (!trigger || !panel) return;
      menu.dataset.menuBound = '1';
      cardMenus.push(menu);

      trigger.addEventListener('click', (event) => {
        event.stopPropagation();
        const opening = panel.hidden;
        cardMenus.forEach((other) => { if (other !== menu) closeCardMenu(other); });
        panel.hidden = !opening;
        trigger.setAttribute('aria-expanded', opening ? 'true' : 'false');
        if (opening) {
          const first = panel.querySelector('a, button');
          if (first) first.focus();
        }
      });

      menu.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape' || panel.hidden) return;
        closeCardMenu(menu);
        trigger.focus();
      });
    });
  }

  initCardMenus(document);
  // Infinite-scroll comments append markup later; expose the binder for them.
  window.KoodbookCardMenus = { init: initCardMenus };

  document.addEventListener('click', (event) => {
    if (event.target.closest('[data-card-menu]')) return;
    cardMenus.forEach(closeCardMenu);
  });

  // A click outside an open menu only dismisses it. Without this, the same
  // click fell through to the post card's overlay link (or a button under the
  // panel) and opened that post while the menu was being closed. Capture phase
  // lets the guard run before the link's own handlers. Text fields are left
  // alone so clicking into a form still focuses it.
  document.addEventListener('click', (event) => {
    const menuOpen = cardMenus.some((menu) => {
      const panel = menu.querySelector('[data-card-menu-panel]');
      return panel && !panel.hidden;
    });
    if (!menuOpen) return;
    if (event.target.closest('[data-card-menu]')) return;
    // The confirm dialog opens while the card menu is still up; a click on
    // its buttons must work on the first press, not only close the menu.
    if (event.target.closest('.confirm-backdrop')) return;
    if (!event.target.closest('a, button, [role="button"]')) return;
    event.preventDefault();
    event.stopPropagation();
    cardMenus.forEach(closeCardMenu);
  }, true);

  // Scrolling dismisses floating menus so they do not drift away from their trigger.
  window.addEventListener('scroll', () => {
    if (mobileNav && menuToggle && !mobileNav.hasAttribute('hidden')) {
      mobileNav.setAttribute('hidden', '');
      menuToggle.setAttribute('aria-expanded', 'false');
    }
    if (Date.now() > skinMenuHoldUntil) cardMenus.forEach(closeCardMenu);
  }, { passive: true });

  /* ---------- admin: select posts for bulk deletion ---------- */

  const selectAllPosts = document.querySelector('[data-select-all-posts]');
  if (selectAllPosts) {
    const postBoxes = () => Array.from(document.querySelectorAll('[data-post-select]'));
    const bulkButton = document.querySelector('[data-bulk-delete]');
    const bulkCount = document.querySelector('[data-bulk-count]');

    const syncPostSelection = () => {
      const boxes = postBoxes();
      const chosen = boxes.filter((box) => box.checked).length;
      if (bulkButton) bulkButton.disabled = chosen === 0;
      if (bulkCount) bulkCount.textContent = chosen + ' selected';
      selectAllPosts.checked = boxes.length > 0 && chosen === boxes.length;
      selectAllPosts.indeterminate = chosen > 0 && chosen < boxes.length;
    };

    selectAllPosts.addEventListener('change', () => {
      postBoxes().forEach((box) => { box.checked = selectAllPosts.checked; });
      syncPostSelection();
    });
    document.addEventListener('change', (event) => {
      if (event.target && event.target.matches('[data-post-select]')) syncPostSelection();
    });
    // The button starts enabled so the page still works without JavaScript;
    // with scripts running it only becomes usable once something is selected.
    syncPostSelection();
  }

  /* ---------- syntax highlighting ---------- */

  function initHighlight(root) {
    if (!window.hljs) return;
    root.querySelectorAll('pre code').forEach((code) => {
      if (!code.dataset.highlighted) window.hljs.highlightElement(code);
    });
  }
  initHighlight(document);

  /* ---------- composer toolbar: icon menus and the visibility switch ---------- */

  const composerMenus = Array.from(document.querySelectorAll('[data-composer-menu]'));
  if (composerMenus.length) {
    const closeMenus = (except) => {
      composerMenus.forEach((menu) => {
        if (menu === except) return;
        const panel = menu.querySelector('[data-menu-panel]');
        const toggle = menu.querySelector('[data-menu-toggle]');
        if (panel) panel.hidden = true;
        if (toggle) toggle.setAttribute('aria-expanded', 'false');
      });
    };

    composerMenus.forEach((menu) => {
      const toggle = menu.querySelector('[data-menu-toggle]');
      const panel = menu.querySelector('[data-menu-panel]');
      const field = menu.querySelector('input[type="hidden"]');
      if (!toggle || !panel || !field) return;

      // A 196px wide, 280px tall panel opened from a phone toolbar or from the
      // composer dialog was clipped by the screen or the dialog's scroll box.
      // Float it on the viewport, like the emoji picker, and clamp it to the
      // room the screen actually has.
      const fitPanel = () => {
        const gap = 8;
        const margin = 8;
        const anchor = toggle.getBoundingClientRect();
        const header = document.querySelector('.topbar, header, .site-header');
        const headerBottom = header ? Math.max(0, header.getBoundingClientRect().bottom) : 0;
        const minTop = Math.max(margin, headerBottom + gap);
        panel.classList.add('is-floating');
        panel.style.left = 'auto';
        panel.style.right = 'auto';
        panel.style.top = 'auto';
        panel.style.bottom = 'auto';
        panel.style.maxHeight = 'none';
        const spaceAbove = Math.max(0, anchor.top - gap - minTop);
        const spaceBelow = Math.max(0, window.innerHeight - anchor.bottom - gap - margin);
        const openAbove = spaceAbove >= 160 || spaceAbove >= spaceBelow;
        const room = Math.max(140, Math.min(280, openAbove ? spaceAbove : spaceBelow));
        panel.style.maxHeight = Math.round(room) + 'px';
        const width = panel.offsetWidth;
        const height = Math.min(panel.offsetHeight, room);
        let left = anchor.left;
        left = Math.min(Math.max(margin, left), Math.max(margin, window.innerWidth - width - margin));
        const top = openAbove ? anchor.top - gap - height : anchor.bottom + gap;
        panel.style.left = Math.round(left) + 'px';
        panel.style.top = Math.round(Math.max(minTop, top)) + 'px';
      };

      toggle.addEventListener('click', () => {
        const open = panel.hidden;
        closeMenus(menu);
        panel.hidden = !open;
        toggle.setAttribute('aria-expanded', String(open));
        if (open) {
          fitPanel();
          const first = panel.querySelector('[data-menu-value]');
          if (first) first.focus();
        }
      });

      panel.addEventListener('click', (event) => {
        const choice = event.target instanceof Element ? event.target.closest('[data-menu-value]') : null;
        if (!choice) return;
        field.value = choice.dataset.menuValue || '';
        const prefix = menu.classList.contains('composer-type') ? 'Post type' : 'Category';
        const label = choice.dataset.menuLabel || '';
        toggle.setAttribute('aria-label', prefix + ': ' + label);
        toggle.title = prefix + ': ' + label;
        if (menu.classList.contains('composer-type')) menu.dataset.active = field.value;
        closeMenus();
        toggle.focus();
        // The post-type switch above listens for this to show its own fields.
        field.dispatchEvent(new Event('change', { bubbles: true }));
      });

      panel.addEventListener('keydown', (event) => {
        const items = Array.from(panel.querySelectorAll('[data-menu-value]'));
        const current = items.indexOf(document.activeElement);
        if (event.key === 'Escape') {
          event.preventDefault();
          closeMenus();
          toggle.focus();
          return;
        }
        if (event.key === 'ArrowDown' || event.key === 'ArrowRight') {
          event.preventDefault();
          const next = current < 0 ? 0 : (current + 1) % items.length;
          if (items[next]) items[next].focus();
          return;
        }
        if (event.key === 'ArrowUp' || event.key === 'ArrowLeft') {
          event.preventDefault();
          const prev = current < 0 ? items.length - 1 : (current - 1 + items.length) % items.length;
          if (items[prev]) items[prev].focus();
          return;
        }
        if (event.key === 'Home') {
          event.preventDefault();
          if (items[0]) items[0].focus();
          return;
        }
        if (event.key === 'End') {
          event.preventDefault();
          if (items[items.length - 1]) items[items.length - 1].focus();
          return;
        }
        if (event.key === 'Enter' || event.key === ' ') {
          // Let the click handler run; prevent double submission.
          event.preventDefault();
          if (current >= 0 && items[current]) items[current].click();
          return;
        }
      });
    });

    document.addEventListener('click', (event) => {
      if (!(event.target instanceof Element) || !event.target.closest('[data-composer-menu]')) closeMenus();
    });

    // Earth, people, lock: one button cycling how far the post travels.
    const visibilityOrder = [['public', 'Public'], ['followers', 'Followers'], ['private', 'Only me']];
    document.querySelectorAll('[data-composer-visibility]').forEach((wrap) => {
      const field = wrap.querySelector('input[type="hidden"]');
      const toggle = wrap.querySelector('[data-visibility-toggle]');
      if (!field || !toggle) return;
      toggle.addEventListener('click', () => {
        const index = visibilityOrder.findIndex(([value]) => value === field.value);
        const [value, label] = visibilityOrder[(index + 1) % visibilityOrder.length];
        field.value = value;
        wrap.dataset.active = value;
        toggle.setAttribute('aria-label', 'Who can see this: ' + label);
        toggle.title = 'Who can see this: ' + label;
      });
    });
  }

  /* ---------- composer poll options: two to six text fields ---------- */

  document.querySelectorAll('[data-poll-editor]').forEach((editor) => {
    const list = editor.querySelector('[data-poll-options]');
    const add = editor.querySelector('[data-poll-add]');
    if (!list || !add) return;
    const MAX_OPTIONS = 6;
    const MIN_OPTIONS = 2;

    // One optional image per option. The file input stays in its row, so the
    // posted option text and its file keep the same index.
    const resetImage = (row) => {
      if (!row) return;
      const file = row.querySelector('[data-poll-image]');
      const preview = row.querySelector('[data-poll-image-preview]');
      const clear = row.querySelector('[data-poll-image-clear]');
      if (file) file.value = '';
      if (preview) {
        if (preview.dataset.objectUrl) {
          URL.revokeObjectURL(preview.dataset.objectUrl);
          delete preview.dataset.objectUrl;
        }
        preview.removeAttribute('src');
        preview.hidden = true;
      }
      if (clear) clear.hidden = true;
    };

    list.addEventListener('change', (event) => {
      if (!(event.target instanceof Element)) return;
      const input = event.target.closest('[data-poll-image]');
      if (!input) return;
      const row = input.closest('.poll-option-input');
      const preview = row ? row.querySelector('[data-poll-image-preview]') : null;
      const clear = row ? row.querySelector('[data-poll-image-clear]') : null;
      const file = input.files && input.files[0] ? input.files[0] : null;
      // The server checks the type and size again; this is only a quick guard.
      if (!file || !file.type.startsWith('image/')) { resetImage(row); return; }
      if (preview) {
        if (preview.dataset.objectUrl) URL.revokeObjectURL(preview.dataset.objectUrl);
        const objectUrl = URL.createObjectURL(file);
        preview.dataset.objectUrl = objectUrl;
        preview.src = objectUrl;
        preview.hidden = false;
      }
      if (clear) clear.hidden = false;
    });

    list.addEventListener('click', (event) => {
      if (!(event.target instanceof Element)) return;
      const clear = event.target.closest('[data-poll-image-clear]');
      if (!clear) return;
      resetImage(clear.closest('.poll-option-input'));
    });

    const refresh = () => {
      const rows = Array.from(list.querySelectorAll('.poll-option-input'));
      rows.forEach((row, index) => {
        const input = row.querySelector('input');
        if (input) {
          input.placeholder = 'Option ' + (index + 1);
          input.setAttribute('aria-label', 'Poll option ' + (index + 1));
        }
        const remove = row.querySelector('[data-poll-remove]');
        if (remove) remove.hidden = rows.length <= MIN_OPTIONS;
      });
      add.hidden = rows.length >= MAX_OPTIONS;
    };

    add.addEventListener('click', () => {
      if (list.querySelectorAll('.poll-option-input').length >= MAX_OPTIONS) return;
      const row = list.lastElementChild ? list.lastElementChild.cloneNode(true) : null;
      if (!row) return;
      row.querySelectorAll('input').forEach((input) => { input.value = ''; });
      resetImage(row);
      list.appendChild(row);
      refresh();
      const first = row.querySelector('input');
      if (first) first.focus();
    });

    list.addEventListener('click', (event) => {
      if (!(event.target instanceof Element)) return;
      const remove = event.target.closest('[data-poll-remove]');
      if (!remove) return;
      const rows = list.querySelectorAll('.poll-option-input');
      if (rows.length <= MIN_OPTIONS) return;
      const row = remove.closest('.poll-option-input');
      if (row) row.remove();
      refresh();
    });

    refresh();
  });

  /* ---------- composer: fields revealed by the selected post type ---------- */

  const composerType = document.querySelector('#composer-post-type');
  if (composerType) {
    const composer = composerType.closest('form');
    const groups = composer.querySelectorAll('[data-for-type]');
    const titleField = composer.querySelector('[name="title"]');
    const titleFieldWrap = composer.querySelector('[data-title-field]');
    const contentField = composer.querySelector('[name="content"]');

    const applyComposerType = () => {
      let type = composerType.value;
      // Poll is a toggle, not a post type choice: it is only on while its
      // panel is open. A restored draft can carry post_type=poll with the
      // panel closed, which painted poll placeholders on a normal post.
      const pollPanelEl = composer.querySelector('[data-poll-panel]');
      if (pollPanelEl && pollPanelEl.hidden && type === 'poll') {
        type = 'discussion';
        composerType.value = 'discussion';
        const typeMenu = composer.querySelector('.composer-type');
        if (typeMenu) {
          typeMenu.dataset.active = 'discussion';
          const typeToggle = typeMenu.querySelector('[data-menu-toggle]');
          if (typeToggle) {
            typeToggle.setAttribute('aria-label', 'Post type: Discussion');
            typeToggle.title = 'Post type: Discussion';
          }
        }
      }
      groups.forEach((group) => {
        const active = group.dataset.forType === type;
        group.hidden = !active;
        // Only the visible type's fields may block the submit.
        group.querySelectorAll('input, textarea').forEach((field) => {
          field.required = active && field.dataset.required === 'true';
        });
      });
      if (titleField) {
        // Discussion posts don't use a title; poll posts do (the question).
        const needsTitle = type !== 'discussion';
        titleField.required = type === 'question' || type === 'snippet' || type === 'project' || type === 'poll';
        // A poll's title is its question, so the field asks for one.
        titleField.placeholder = type === 'poll'
          ? 'Ask a poll question'
          : (needsTitle ? 'Post title' : 'Post title (optional)');
        titleField.setAttribute('aria-label', type === 'poll' ? 'Poll question' : 'Post title');
        if (titleFieldWrap) titleFieldWrap.hidden = !needsTitle;
      }
      // A snippet's description is optional; the code and language carry it.
      if (contentField) {
        // Polls carry their question in the title; the description is optional.
      const needsContent = type !== 'snippet' && type !== 'poll';
        contentField.required = needsContent;
        contentField.placeholder = needsContent
          ? 'Share code, ask a programming question, or start a discussion...'
          : 'Add a short description (optional)…';
      }
    };

    composerType.addEventListener('change', applyComposerType);
    applyComposerType();

    // Inline client-side validation: catch obvious errors before the round-trip
    // so the user's draft stays intact and the message appears next to the field.
    function showComposerError(field, message) {
      if (!composer) return;
      const errorEl = composer.querySelector('[data-error-for="' + field + '"]');
      if (errorEl) {
        errorEl.textContent = message || '';
        errorEl.hidden = !message;
      }
      const input = composer.querySelector('[name="' + field + '"]');
      if (input) input.setAttribute('aria-invalid', message ? 'true' : 'false');
    }
    function clearComposerErrors() {
      composer.querySelectorAll('[data-error-for]').forEach((el) => { el.textContent = ''; el.hidden = true; });
      composer.querySelectorAll('[aria-invalid="true"]').forEach((el) => el.removeAttribute('aria-invalid'));
    }
    function validateComposer() {
      clearComposerErrors();
      const type = composerType.value;
      const content = (contentField ? contentField.value : '').trim();
      const title = (titleField ? titleField.value : '').trim();
      const tags = (composer.querySelector('[name="tags"]') ? composer.querySelector('[name="tags"]').value : '').trim();
      let valid = true;
      // Content
      const contentRequired = type !== 'snippet' && type !== 'poll';
      if (contentRequired && content === '') {
        showComposerError('content', 'Post content is required.');
        valid = false;
      } else if (content.length > 10000) {
        showComposerError('content', 'Post content too long (max 10,000 chars).');
        valid = false;
      }
      // Title
      const titleRequired = type === 'question' || type === 'snippet' || type === 'project' || type === 'poll';
      if (titleRequired && title === '') {
        showComposerError('title', type === 'poll' ? 'A poll needs a question.' : 'Title is required.');
        valid = false;
      } else if (title.length > 160) {
        showComposerError('title', 'Title too long (max 160 chars).');
        valid = false;
      }
      // Tags
      if (tags.length > 500) {
        showComposerError('tags', 'Topics too long (max 500 chars).');
        valid = false;
      }
      // Poll options
      if (pollOn()) {
        const opts = Array.from(composer.querySelectorAll('[name="poll_option[]"]'))
          .map((o) => o.value.trim()).filter((o) => o !== '');
        if (opts.length < 2 || opts.length > 6) {
          showComposerError('content', 'A poll needs between 2 and 6 options.');
          valid = false;
        }
        opts.forEach((o) => { if (o.length > 120) { showComposerError('content', 'Poll options can be at most 120 characters.'); valid = false; } });
        composer.querySelectorAll('.poll-option-input').forEach((row) => {
          const fileInput = row.querySelector('[data-poll-image]');
          const textInput = row.querySelector('[name="poll_option[]"]');
          if (!fileInput || !fileInput.files || !fileInput.files.length) return;
          if (textInput && textInput.value.trim() === '') {
            showComposerError('content', 'Each poll image needs option text beside it.');
            valid = false;
          } else if (fileInput.files[0].size > 5 * 1024 * 1024) {
            showComposerError('content', 'Each poll option image must be 5MB or smaller.');
            valid = false;
          }
        });
        if (new Set(opts).size !== opts.length) {
          showComposerError('content', 'Poll options have to be different from each other.');
          valid = false;
        }
      }
      // Snippet
      if (type === 'snippet') {
        const code = (composer.querySelector('[name="code_content"]') ? composer.querySelector('[name="code_content"]').value : '').trim();
        const lang = (composer.querySelector('[name="programming_language"]') ? composer.querySelector('[name="programming_language"]').value : '').trim();
        if (code === '') { showComposerError('content', 'Code content is required.'); valid = false; }
        if (lang === '') { showComposerError('content', 'Programming language required.'); valid = false; }
      }
      return valid;
    }
    composer.addEventListener('submit', (event) => {
      if (!validateComposer()) {
        event.preventDefault();
        // Focus the first invalid field
        const firstInvalid = composer.querySelector('[aria-invalid="true"]');
        if (firstInvalid) firstInvalid.focus();
      }
    }, true);
    // Clear a field's inline error as soon as the user edits it.
    ['content', 'title', 'tags'].forEach((name) => {
      const field = composer.querySelector('[name="' + name + '"]');
      if (field) field.addEventListener('input', () => showComposerError(name, ''));
    });

    // The poll button adds a poll, as on X, instead of sitting in the post type
    // menu. While a poll is open the other tools are off: a poll post has no
    // images, GIF or emoji, and its options are the whole post.
    const pollToggle = composer.querySelector('[data-poll-toggle]');
    const pollPanel = composer.querySelector('[data-poll-panel]');
    const pollClose = composer.querySelector('[data-poll-close]');
    const pollExtraWraps = [
      composer.querySelector('.composer-type'),
      composer.querySelector('.composer-category'),
      composer.querySelector('.emoji-picker-wrap'),
      composer.querySelector('.gif-picker-wrap'),
      composer.querySelector('.composer-toolbar .upload-field'),
    ].filter(Boolean);
    let typeBeforePoll = 'discussion';

    function pollOn() {
      return !!pollPanel && !pollPanel.hidden;
    }

    function setPoll(on) {
      if (!pollPanel || on === pollOn()) return;
      if (on) {
        typeBeforePoll = composerType.value === 'poll' ? 'discussion' : composerType.value;
        composerType.value = 'poll';
        // An open menu or picker would sit over the poll fields.
        composer.querySelectorAll('[data-emoji-picker], [data-gif-picker], [data-menu-panel]').forEach((panel) => {
          panel.hidden = true;
        });
        composer.querySelectorAll('[aria-expanded="true"]').forEach((button) => {
          button.setAttribute('aria-expanded', 'false');
        });
      } else {
        composerType.value = typeBeforePoll || 'discussion';
        composer.querySelectorAll('[name="poll_option[]"], [name="poll_option_image[]"], [name="poll_ends_at"]').forEach((field) => {
          field.value = '';
        });
        composer.querySelectorAll('[data-poll-image-preview]').forEach((preview) => {
          if (preview.dataset.objectUrl) {
            URL.revokeObjectURL(preview.dataset.objectUrl);
            delete preview.dataset.objectUrl;
          }
          preview.removeAttribute('src');
          preview.hidden = true;
        });
        composer.querySelectorAll('[data-poll-image-clear]').forEach((clear) => { clear.hidden = true; });
      }
      pollPanel.hidden = !on;
      if (pollToggle) {
        pollToggle.setAttribute('aria-pressed', on ? 'true' : 'false');
        pollToggle.title = on ? 'Remove poll' : 'Add a poll';
        pollToggle.setAttribute('aria-label', pollToggle.title);
      }
      pollExtraWraps.forEach((wrap) => {
        wrap.classList.toggle('is-off', on);
        wrap.querySelectorAll('button, input:not([type="hidden"]), textarea').forEach((control) => {
          control.disabled = on;
        });
      });
      applyComposerType();
      if (on) {
        const first = pollPanel.querySelector('[name="poll_option[]"]');
        if (first) first.focus();
      }
    }

    if (pollToggle) pollToggle.addEventListener('click', () => setPoll(!pollOn()));
    if (pollClose) pollClose.addEventListener('click', () => setPoll(false));

    // maxlength silently clips typing and pastes, so show how much room each
    // composer field has left. The limits come from the fields' own attributes.
    const limitCounters = [];
    composer.querySelectorAll('[data-limit-for]').forEach((counter) => {
      const field = composer.querySelector('[name="' + counter.dataset.limitFor + '"]');
      if (!field || !(field.maxLength > 0)) return;
      limitCounters.push({ field, counter, max: field.maxLength, label: counter.dataset.limitLabel || counter.dataset.limitFor });
    });
    if (limitCounters.length) {
      const paintLimit = ({ field, counter, max, label }) => {
        const used = field.value.length;
        counter.textContent = label + ' ' + used.toLocaleString() + '/' + max.toLocaleString();
        counter.classList.toggle('is-near', used >= max * 0.9);
        counter.classList.toggle('is-full', used >= max);
        counter.hidden = false;
      };
      limitCounters.forEach((entry) => {
        entry.field.addEventListener('input', () => paintLimit(entry));
        paintLimit(entry);
      });
    }

    // Cancel appears only once the composer has something to discard.
    const composerCancel = composer.querySelector('[data-composer-cancel]');
    if (composerCancel) {
      const updateCancel = () => {
        const hasText = contentField ? contentField.value.trim() !== '' : false;
        const hasTitle = titleField ? titleField.value.trim() !== '' : false;
        const hasImages = Array.from(composer.querySelectorAll('[data-upload-input]'))
          .some((input) => input.files && input.files.length > 0);
        composerCancel.hidden = !(hasText || hasTitle || hasImages);
      };

      [titleField, contentField].forEach((field) => {
        if (field) field.addEventListener('input', updateCancel);
      });
      composer.addEventListener('upload:change', updateCancel);

      composerCancel.addEventListener('click', () => {
        if (contentField) {
          contentField.value = '';
          contentField.dispatchEvent(new Event('input', { bubbles: true }));
        }
        if (titleField) {
          titleField.value = '';
          titleField.dispatchEvent(new Event('input', { bubbles: true }));
        }
        composer.querySelectorAll('[data-upload-input]').forEach((input) => {
          input.dispatchEvent(new Event('upload:clear'));
        });
        updateCancel();
        if (contentField) contentField.focus();
      });

      updateCancel();
    }
  }

  /* ---------- textarea auto-resize ---------- */

  document.querySelectorAll('textarea').forEach((el) => {
    el.addEventListener('input', () => {
      el.style.height = 'auto';
      el.style.height = Math.min(el.scrollHeight, 220) + 'px';
    });
  });

  /* ---------- Tab indents inside a textarea ---------- */

  const INDENT = '  ';

  function insertAtCursor(field, text) {
    const start = field.selectionStart;
    const end = field.selectionEnd;
    field.value = field.value.slice(0, start) + text + field.value.slice(end);
    field.selectionStart = field.selectionEnd = start + text.length;
    // Re-run the input listeners (auto-resize) as if the user had typed.
    field.dispatchEvent(new Event('input', { bubbles: true }));
  }

  document.querySelectorAll('textarea').forEach((el) => {
    el.addEventListener('keydown', (event) => {
      // Shift+Tab keeps normal backwards navigation, so focus can still leave.
      if (event.key !== 'Tab' || event.shiftKey || event.ctrlKey || event.metaKey || event.altKey) return;
      if (el.readOnly || el.disabled) return;
      event.preventDefault();
      insertAtCursor(el, INDENT);
    });
  });

  /* ---------- transient button labels (copy / share) ---------- */

  const labelTimers = new WeakMap();

  // The idle label is captured once, so a second click inside the timeout
  // window cannot overwrite it with the confirmation text.
  function flashLabel(btn, label, message) {
    if (!btn.dataset.idleLabel) btn.dataset.idleLabel = btn.textContent.trim();
    clearTimeout(labelTimers.get(btn));
    btn.textContent = label;
    announce(message);
    labelTimers.set(btn, setTimeout(() => {
      btn.textContent = btn.dataset.idleLabel;
    }, 1600));
  }

  function initCopyButtons(root) {
    root.querySelectorAll('[data-copy]').forEach((btn) => {
      if (btn.dataset.copyBound) return;
      btn.dataset.copyBound = '1';
      btn.addEventListener('click', async () => {
        const block = btn.closest('.code-block');
        const code = block ? block.querySelector('code') : null;
        if (!code) return;
        try {
          await navigator.clipboard.writeText(code.innerText);
          flashLabel(btn, 'Copied!', 'Code copied to clipboard.');
        } catch {
          flashLabel(btn, 'Copy failed', 'Could not copy the code. Select it and copy manually.');
        }
      });
    });
  }

  initCopyButtons(document);

  function initShareButtons(root) {
    root.querySelectorAll('[data-share]').forEach((btn) => {
      if (btn.dataset.shareBound) return;
      btn.dataset.shareBound = '1';
      btn.addEventListener('click', async () => {
        const path = btn.getAttribute('data-share');
        if (!path) return;
        const fullUrl = new URL(path, window.location.origin).href;
        try {
          await navigator.clipboard.writeText(fullUrl);
          flashLabel(btn, 'Link copied!', 'Link copied to clipboard.');
        } catch {
          // Clipboard access can be denied; show the link in the styled dialog
          // with the text selected, rather than a native prompt.
          if (window.KoodbookConfirm) {
            window.KoodbookConfirm('The link could not be copied automatically. It is selected below — press Ctrl+C (⌘C on a Mac) to copy it.', 'Done', {
              title: 'Copy this link',
              value: fullUrl,
              danger: false,
            });
          } else {
            flashLabel(btn, 'Copy link', 'Copy this link: ' + fullUrl);
          }
        }
      });
    });
  }

  initShareButtons(document);

  /* ---------- image picker previews ---------- */

  document.querySelectorAll('[data-upload-input]').forEach((input) => {
    const field = input.closest('[data-upload]');
    const previews = field ? field.querySelector('[data-upload-previews]') : null;
    if (!previews) return;
    const hint = field.querySelector('[data-upload-hint]');
    const max = parseInt(field.getAttribute('data-upload-max'), 10) || 6;
    const idleHint = hint ? hint.textContent : '';
    let files = [];
    let thumbUrls = [];

    // Rebuild input.files from the keep-list so removals reach the server.
    function syncInput() {
      if (typeof DataTransfer === 'undefined') return;
      const transfer = new DataTransfer();
      files.forEach((file) => transfer.items.add(file));
      input.files = transfer.files;
    }

    function render() {
      thumbUrls.forEach((url) => URL.revokeObjectURL(url));
      thumbUrls = [];
      previews.textContent = '';
      previews.hidden = files.length === 0;
      files.forEach((file, index) => {
        const item = document.createElement('figure');
        item.className = 'upload-preview';

        const thumb = document.createElement('img');
        thumb.alt = '';
        const url = URL.createObjectURL(file);
        thumbUrls.push(url);
        thumb.src = url;

        const remove = document.createElement('button');
        remove.type = 'button';
        remove.className = 'upload-remove';
        remove.setAttribute('aria-label', 'Remove ' + file.name);
        remove.textContent = '×';
        remove.addEventListener('click', () => {
          files.splice(index, 1);
          syncInput();
          render();
        });

        const edit = document.createElement('button');
        edit.type = 'button';
        edit.className = 'upload-edit';
        edit.textContent = 'Edit';
        edit.setAttribute('aria-label', 'Crop ' + file.name);
        edit.addEventListener('click', () => {
          if (!window.KoodbookImageEditor) return;
          window.KoodbookImageEditor.open(file, { preset: input.dataset.cropDefault || 'square' }).then((edited) => {
            if (!edited) return;
            const index = files.indexOf(file);
            if (index === -1) return;
            files[index] = edited;
            syncInput();
            render();
          });
        });

        const moveUp = document.createElement('button');
        moveUp.type = 'button';
        moveUp.className = 'upload-move';
        moveUp.textContent = '↑';
        moveUp.setAttribute('aria-label', 'Move ' + file.name + ' earlier');
        moveUp.disabled = index === 0;
        moveUp.addEventListener('click', () => {
          if (index <= 0) return;
          const tmp = files[index - 1];
          files[index - 1] = files[index];
          files[index] = tmp;
          syncInput();
          render();
        });

        const moveDown = document.createElement('button');
        moveDown.type = 'button';
        moveDown.className = 'upload-move';
        moveDown.textContent = '↓';
        moveDown.setAttribute('aria-label', 'Move ' + file.name + ' later');
        moveDown.disabled = index === files.length - 1;
        moveDown.addEventListener('click', () => {
          if (index >= files.length - 1) return;
          const tmp = files[index + 1];
          files[index + 1] = files[index];
          files[index] = tmp;
          syncInput();
          render();
        });

        const name = document.createElement('figcaption');
        name.textContent = file.name;

        const holder = document.createElement('div');
        holder.className = 'upload-item';
        holder.append(thumb, remove, edit, moveUp, moveDown, name);
        item.append(holder);
        previews.append(item);
      });
      if (hint) hint.textContent = files.length ? files.length + ' of ' + max + ' selected' : idleHint;
      input.dispatchEvent(new Event('upload:change', { bubbles: true }));
    }

    input.addEventListener('upload:clear', () => {
      files = [];
      syncInput();
      render();
    });

    input.addEventListener('change', () => {
      const picked = Array.from(input.files || []);
      picked.forEach((file) => {
        if (files.length >= max) return;
        const duplicate = files.some((f) => f.name === file.name && f.size === file.size && f.lastModified === file.lastModified);
        if (!duplicate) files.push(file);
      });
      syncInput();
      render();
      if (picked.length && files.length >= max) announce('Maximum of ' + max + ' images selected.');
    });

    const form = field.closest('form');
    if (form) form.addEventListener('reset', () => { files = []; render(); });
  });

  /* ---------- image viewer for post galleries ---------- */

  // A chat image can arrive after the page loads, so build the viewer on chat
  // pages even when the initial thread has no images yet.
  if (document.querySelector('[data-gallery-item], [data-message-thread], [data-room-thread]')) {
    const box = document.createElement('div');
    box.className = 'lightbox';
    box.hidden = true;
    box.setAttribute('role', 'dialog');
    box.setAttribute('aria-modal', 'true');
    box.setAttribute('aria-label', 'Image viewer');
    box.innerHTML =
      '<button type="button" class="lightbox-close" data-lightbox-close aria-label="Close image viewer">×</button>' +
      '<button type="button" class="lightbox-nav prev" data-lightbox-prev aria-label="Previous image">‹</button>' +
      '<img alt="">' +
      '<button type="button" class="lightbox-nav next" data-lightbox-next aria-label="Next image">›</button>' +
      '<div class="lightbox-bottom">' +
        '<div class="lightbox-count" data-lightbox-count aria-live="polite"></div>' +
        '<div class="lightbox-previews" data-lightbox-previews role="group" aria-label="Image previews"></div>' +
      '</div>';
    document.body.appendChild(box);

    const viewerImg = box.querySelector('img');
    const counter = box.querySelector('[data-lightbox-count]');
    const previews = box.querySelector('[data-lightbox-previews]');
    const prevBtn = box.querySelector('[data-lightbox-prev]');
    const nextBtn = box.querySelector('[data-lightbox-next]');
    const closeBtn = box.querySelector('[data-lightbox-close]');
    let items = [];
    let index = 0;
    let opener = null;

    function buildPreviews() {
      previews.textContent = '';
      items.forEach((item, i) => {
        const thumb = item.querySelector('img');
        const image = document.createElement('img');
        image.src = thumb ? (thumb.currentSrc || thumb.src) : item.getAttribute('data-full');
        image.alt = '';
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'lightbox-preview';
        button.dataset.lightboxIndex = String(i);
        button.setAttribute('aria-label', 'Show image ' + (i + 1) + ' of ' + items.length);
        button.appendChild(image);
        previews.appendChild(button);
      });
    }

    function show(next) {
      if (!items.length) return;
      index = (next + items.length) % items.length;
      const item = items[index];
      const thumb = item.querySelector('img');
      viewerImg.src = item.getAttribute('data-full');
      viewerImg.alt = thumb ? thumb.alt : '';
      const multiple = items.length > 1;
      counter.textContent = (index + 1) + ' / ' + items.length;
      counter.hidden = !multiple;
      prevBtn.hidden = !multiple;
      nextBtn.hidden = !multiple;
      Array.from(previews.children).forEach((button, i) => {
        button.classList.toggle('is-active', i === index);
        if (i === index) button.setAttribute('aria-current', 'true');
        else button.removeAttribute('aria-current');
      });
      const activePreview = previews.children[index];
      if (activePreview && previews.scrollWidth > previews.clientWidth) {
        activePreview.scrollIntoView({ block: 'nearest', inline: 'center' });
      }
    }

    function open(item) {
      const gallery = item.closest('[data-gallery]');
      items = gallery ? Array.from(gallery.querySelectorAll('[data-gallery-item]')) : [item];
      opener = item;
      box.hidden = false;
      document.body.classList.add('no-scroll');
      buildPreviews();
      show(items.indexOf(item));
      closeBtn.focus();
    }

    function close() {
      box.hidden = true;
      viewerImg.removeAttribute('src');
      previews.textContent = '';
      document.body.classList.remove('no-scroll');
      if (opener) opener.focus();
    }

    document.addEventListener('click', (event) => {
      const item = event.target.closest('[data-gallery-item]');
      if (!item) return;
      event.preventDefault();
      open(item);
    });
    box.addEventListener('click', (event) => {
      if (event.target === box) close();
    });
    closeBtn.addEventListener('click', close);
    prevBtn.addEventListener('click', () => show(index - 1));
    nextBtn.addEventListener('click', () => show(index + 1));
    previews.addEventListener('click', (event) => {
      const button = event.target.closest('[data-lightbox-index]');
      if (!button) return;
      show(Number(button.dataset.lightboxIndex));
    });
    document.addEventListener('keydown', (event) => {
      if (box.hidden) return;
      if (event.key === 'Escape') close();
      else if (event.key === 'ArrowLeft') show(index - 1);
      else if (event.key === 'ArrowRight') show(index + 1);
    });
  }

  /* ---------- instant like / save / vote ---------- */

  const TOGGLES = {
    'toggle_like.php': { activeClass: 'is-liked', onLabel: 'Liked', offLabel: 'Like', kind: 'like' },
    'toggle_bookmark.php': { activeClass: 'is-bookmarked', onLabel: 'Saved', offLabel: 'Save', kind: 'save' },
    'vote_answer.php': { activeClass: 'is-liked', onLabel: 'Helpful', offLabel: 'Helpful', kind: 'vote' },
  };

  function setLeadingText(btn, text) {
    // The label sits after the icon; keep a separating space when a counter follows.
    const value = ' ' + (btn.querySelector('span') ? text + ' ' : text);
    for (let node = btn.firstChild; node; node = node.nextSibling) {
      if (node.nodeType === Node.TEXT_NODE && node.nodeValue.trim() !== '') {
        node.nodeValue = value;
        return;
      }
    }
    btn.appendChild(document.createTextNode(value));
  }

  function paint(btn, config, active) {
    btn.classList.toggle(config.activeClass, active);
    setLeadingText(btn, active ? config.onLabel : config.offLabel);
  }

  function likeCounter(btn) {
    const card = btn.closest('.card');
    const stat = card ? card.querySelector('.post-stats > span') : null;
    if (!stat) return null;
    return { el: stat, value: parseInt(stat.textContent, 10) || 0 };
  }

  function paintLikeCount(counter, value) {
    if (!counter) return;
    counter.el.textContent = value + (value === 1 ? ' like' : ' likes');
  }

  function voteCounter(btn) {
    const el = btn.querySelector('span');
    return el ? { el, value: parseInt(el.textContent, 10) || 0 } : null;
  }

  function actionOf(form) {
    try {
      return new URL(form.action, window.location.href).pathname.split('/').pop();
    } catch {
      return '';
    }
  }

  function initInstantToggles(root) {
    root.querySelectorAll('.action-button').forEach((btn) => {
    if (btn.dataset.toggleBound) return;
    const form = btn.form;
    if (!form || btn.type !== 'submit') return;
    const config = TOGGLES[actionOf(form)];
    if (!config) return;
    btn.dataset.toggleBound = '1';

    form.addEventListener('submit', (event) => {
      event.preventDefault();

      const wasActive = btn.classList.contains(config.activeClass);
      const likes = config.kind === 'like' ? likeCounter(btn) : null;
      const votes = config.kind === 'vote' ? voteCounter(btn) : null;

      // Respond on the press: flip state and count before the request leaves.
      paint(btn, config, !wasActive);
      if (likes) paintLikeCount(likes, likes.value + (wasActive ? -1 : 1));
      if (votes) votes.el.textContent = votes.value + (wasActive ? -1 : 1);

      fetch(form.action, {
        method: 'POST',
        body: new FormData(form),
        credentials: 'same-origin',
        headers: { Accept: 'application/json' },
      })
        .then((response) => response.json()
          .catch(() => null)
          .then((data) => ({ ok: response.ok, data })))
        .then(({ ok, data }) => {
          if (!ok || !data || data.ok !== true) {
            throw new Error((data && data.error) || 'That did not save. Please try again.');
          }
          // Reconcile with the server, which is the source of truth for rapid taps.
          paint(btn, config, data.active === true);
          if (likes && typeof data.count === 'number') paintLikeCount(likes, data.count);
          if (votes && typeof data.count === 'number') votes.el.textContent = data.count;
        })
        .catch((error) => {
          // Never leave a state the server did not confirm.
          paint(btn, config, wasActive);
          if (likes) paintLikeCount(likes, likes.value);
          if (votes) votes.el.textContent = votes.value;
          announce(error.message);
        });
    });
    });
  }

  initInstantToggles(document);

  /* ---------- infinite scroll on the feed ---------- */

  const feed = document.querySelector('[data-feed]');
  if (feed) {
    const postList = feed.querySelector('[data-feed-posts]');
    const feedStatus = feed.querySelector('[data-feed-status]');
    const sentinel = feed.querySelector('[data-feed-sentinel]');
    const fallback = feed.querySelector('[data-feed-more]');
    let observer = null;
    let loading = false;

    const currentPage = () => parseInt(feed.getAttribute('data-page'), 10) || 1;
    const lastPage = () => parseInt(feed.getAttribute('data-total-pages'), 10) || 1;
    const setStatus = (text) => { if (feedStatus) feedStatus.textContent = text; };

    function pageUrl(page) {
      const target = new URL(window.location.href);
      target.searchParams.set('page', String(page));
      return target.href;
    }

    function stopLoading(message) {
      setStatus(message);
      if (observer) observer.disconnect();
      if (sentinel) sentinel.remove();
    }

    async function loadMore() {
      const next = currentPage() + 1;
      if (loading || !postList || next > lastPage()) return;
      loading = true;
      setStatus('Loading more posts…');
      try {
        const response = await fetch(pageUrl(next), {
          credentials: 'same-origin',
          headers: { 'X-Requested-With': 'fetch' },
        });
        if (!response.ok) throw new Error('Request failed');
        const doc = new DOMParser().parseFromString(await response.text(), 'text/html');
        const incoming = doc.querySelector('[data-feed-posts]');
        const cards = incoming ? Array.from(incoming.children) : [];
        if (!cards.length) {
          stopLoading('You have reached the end of the feed.');
          return;
        }
        const fragment = document.createDocumentFragment();
        cards.forEach((card) => fragment.appendChild(document.importNode(card, true)));
        postList.appendChild(fragment);
        feed.setAttribute('data-page', String(next));
        // New cards need the same behaviour as the first page's cards.
        initCardMenus(postList);
        initCopyButtons(postList);
        initShareButtons(postList);
        initInstantToggles(postList);
        initHighlight(postList);
        if (next >= lastPage()) {
          stopLoading('You have reached the end of the feed.');
          return;
        }
        setStatus('');
      } catch {
        // Fall back to the plain pagination links if a page cannot be fetched.
        stopLoading('Could not load more posts.');
        if (fallback) fallback.hidden = false;
        return;
      } finally {
        loading = false;
      }
      // A short page can leave the sentinel on screen; keep filling.
      if (observer && sentinel && sentinel.getBoundingClientRect().top < window.innerHeight + 600) {
        requestAnimationFrame(loadMore);
      }
    }

    if (postList && sentinel && currentPage() < lastPage()) {
      if (fallback) fallback.hidden = true;
      observer = new IntersectionObserver((entries) => {
        if (entries.some((entry) => entry.isIntersecting)) loadMore();
      }, { rootMargin: '600px 0px' });
      observer.observe(sentinel);
    }
  }
});

/* Flash messages: auto-dismiss, with an explicit close and hover pause. */
(function () {
  document.querySelectorAll('[data-flash-toast]').forEach(function (toast) {
    var timer = null;
    var delay = 4500;

    function hide() {
      if (!toast.isConnected) return;
      toast.classList.add('is-leaving');
      window.setTimeout(function () { toast.remove(); }, 200);
    }

    function start() {
      window.clearTimeout(timer);
      timer = window.setTimeout(hide, delay);
    }

    function stop() {
      window.clearTimeout(timer);
      timer = null;
    }

    var close = toast.querySelector('[data-flash-close]');
    if (close) close.addEventListener('click', function () { stop(); hide(); });

    toast.addEventListener('mouseenter', stop);
    toast.addEventListener('mouseleave', start);
    toast.addEventListener('focusin', stop);
    toast.addEventListener('focusout', start);
    document.addEventListener('keydown', function (event) {
      if (event.key === 'Escape') { stop(); hide(); }
    });

    start();
  });
})();

/* Infinite comment threads. A server-rendered fallback covers no-JS visits. */
(function () {
  var items = document.querySelector('[data-comments-items]');
  if (!items || !window.fetch) return;

  var sentinel = document.querySelector('[data-comments-sentinel]');
  var fallback = document.querySelector('[data-comments-fallback]');
  var postId = items.getAttribute('data-post-id');
  var context = items.getAttribute('data-context') || 'post';
  var commentSort = items.getAttribute('data-comments-sort') || '';
  var commentSortParam = commentSort ? '&comments=' + encodeURIComponent(commentSort) : '';

  // A hash may point at a comment on another page or outside the reply
  // preview. Ask the server where it lives, then reopen that page expanded.
  var hashComment = window.location.hash.match(/^#comment-(\d+)$/);
  if (hashComment && !document.getElementById('comment-' + hashComment[1])) {
    var locateParams = 'post_id=' + encodeURIComponent(postId)
      + '&comment_id=' + encodeURIComponent(hashComment[1])
      + '&context=' + encodeURIComponent(context)
      + commentSortParam;
    fetch('comments_load.php?' + locateParams, {
      headers: { Accept: 'application/json' },
      credentials: 'same-origin'
    }).then(function (response) {
      if (!response.ok) throw new Error('HTTP ' + response.status);
      return response.json();
    }).then(function (data) {
      if (!data || !data.ok || !data.page || !data.root_id) return;
      window.location.replace(context + '.php?id=' + encodeURIComponent(postId)
        + '&page=' + encodeURIComponent(data.page)
        + '&all_replies=' + encodeURIComponent(data.root_id)
        + commentSortParam
        + '#comment-' + hashComment[1]);
    }).catch(function () { /* leave the current page in place */ });
  }

  if (!sentinel || !('IntersectionObserver' in window)) return;
  if (fallback) fallback.hidden = true;

  var nextPage = parseInt(sentinel.getAttribute('data-next-page'), 10) || 2;
  var loading = false;
  var button = sentinel.querySelector('[data-comments-load-more]');
  var status = sentinel.querySelector('[data-comments-status]');

  sentinel.hidden = false;

  var observer = new IntersectionObserver(function (entries) {
    if (entries[0].isIntersecting) load();
  }, { rootMargin: '300px 0px' });

  if (button) button.addEventListener('click', load);

  function setStatus(message) {
    if (status) status.textContent = message;
  }

  function finish(firstNewComment) {
    observer.disconnect();
    sentinel.remove();
    if (firstNewComment) {
      firstNewComment.setAttribute('tabindex', '-1');
      firstNewComment.focus();
    }
  }

  function fail() {
    sentinel.classList.remove('is-loading');
    sentinel.removeAttribute('aria-busy');
    if (button) button.textContent = 'Retry loading comments';
    setStatus('Could not load more comments.');
  }

  function load() {
    if (loading) return;
    loading = true;
    var focusNewComments = document.activeElement === button;
    sentinel.classList.add('is-loading');
    sentinel.setAttribute('aria-busy', 'true');
    if (button) button.textContent = 'Loading comments…';
    setStatus('Loading more comments…');

    var params = 'post_id=' + encodeURIComponent(postId)
      + '&page=' + encodeURIComponent(nextPage)
      + '&context=' + encodeURIComponent(context)
      + commentSortParam;

    fetch('comments_load.php?' + params, {
      headers: { Accept: 'application/json' },
      credentials: 'same-origin'
    }).then(function (response) {
      if (!response.ok) throw new Error('HTTP ' + response.status);
      return response.json();
    }).then(function (data) {
      if (!data || !data.ok) throw new Error('Invalid response');
      var previousLast = items.lastElementChild;
      if (data.html) items.insertAdjacentHTML('beforeend', data.html);
      // Comment options menus and emoji pickers in the new rows need the same wiring.
      if (window.KoodbookCardMenus) window.KoodbookCardMenus.init(items);
      if (window.KoodbookCommentReplies) window.KoodbookCommentReplies.init(items);
      if (window.KoodbookCommentTrim) window.KoodbookCommentTrim.init(items);
      if (window.KoodbookGifs) window.KoodbookGifs.enhance(items);
      if (window.KoodbookEmoji) window.KoodbookEmoji.enhance(items);
      var firstNewComment = previousLast ? previousLast.nextElementSibling : items.firstElementChild;
      loading = false;
      sentinel.classList.remove('is-loading');
      sentinel.removeAttribute('aria-busy');
      if (button) button.textContent = 'Load more comments';
      setStatus('More comments loaded.');
      if (!data.has_more) { finish(focusNewComments ? firstNewComment : null); return; }

      nextPage = (parseInt(data.page, 10) || nextPage) + 1;
      // Keep filling while the sentinel is still in view after appending.
      if (sentinel.getBoundingClientRect().top < window.innerHeight + 300) load();
    }).catch(function () {
      loading = false;
      fail();
    });
  }

  observer.observe(sentinel);
})();

/* Comments: a long comment shows six lines and a Show more button. The clamp is
   applied here, not in the stylesheet, so a no-JS visit reads the whole comment. */
(function () {
  var selector = '[data-comment-long]';

  function init(root) {
    (root || document).querySelectorAll(selector).forEach(function (text) {
      if (text.dataset.trimReady === '1') return;
      text.dataset.trimReady = '1';
      var button = text.parentElement ? text.parentElement.querySelector('[data-comment-more]') : null;
      text.classList.add('is-trimmed');
      // A comment that fits in six lines has nothing to reveal, so leave it be.
      if (!button || text.scrollHeight <= text.clientHeight + 2) {
        text.classList.remove('is-trimmed');
        return;
      }
      button.hidden = false;
      button.addEventListener('click', function () {
        var expanded = text.classList.toggle('is-trimmed') === false;
        button.textContent = expanded ? 'Show less' : 'Show more';
        button.setAttribute('aria-expanded', expanded ? 'true' : 'false');
      });
    });
  }

  init(document);
  window.KoodbookCommentTrim = { init: init };
})();

/* Comments: each reply form stays hidden until its Reply button is used. The
   form is rendered for no-JS visits, so the button appears only once JS runs. */
(function () {
  var toggleSelector = '[data-reply-toggle]';
  var mentionSelector = '[data-reply-target]';

  function formFor(id) {
    return document.getElementById(id || '');
  }

  function clearReplyTarget(button) {
    var form = formFor(button.getAttribute('data-reply-toggle'));
    var hidden = form ? form.querySelector('[data-reply-to-input]') : null;
    if (hidden) hidden.value = '';
  }

  function setOpen(button, open) {
    var form = formFor(button.getAttribute('data-reply-toggle'));
    if (!form) return;
    form.hidden = !open;
    button.setAttribute('aria-expanded', open ? 'true' : 'false');
    if (!open) {
      button.focus();
      return;
    }
    var input = form.querySelector('input[name="comment"]');
    if (input) input.focus();
  }

  function enhance(root) {
    (root || document).querySelectorAll(toggleSelector).forEach(function (button) {
      if (button.dataset.replyReady) return;
      var form = formFor(button.getAttribute('data-reply-toggle'));
      if (!form) return;
      button.dataset.replyReady = '1';
      button.hidden = false;
      form.hidden = true;
    });
    // Reply buttons under a reply answer it through the thread's own form.
    (root || document).querySelectorAll(mentionSelector).forEach(function (button) {
      button.hidden = false;
    });
  }

  document.addEventListener('click', function (event) {
    if (!event.target.closest) return;
    var toggle = event.target.closest(toggleSelector);
    if (toggle) {
      event.preventDefault();
      clearReplyTarget(toggle);
      setOpen(toggle, toggle.getAttribute('aria-expanded') !== 'true');
      return;
    }
    var mention = event.target.closest(mentionSelector);
    if (!mention) return;
    event.preventDefault();
    var targetId = mention.getAttribute('data-reply-target') || '';
    var form = formFor(targetId);
    if (!form) return;
    var toggleButton = document.querySelector(toggleSelector + '[data-reply-toggle="' + targetId + '"]');
    if (toggleButton) setOpen(toggleButton, true); else form.hidden = false;
    var targetInput = form.querySelector('[data-reply-to-input]');
    if (targetInput) targetInput.value = mention.getAttribute('data-reply-to') || '';
    var input = form.querySelector('input[name="comment"]');
    var name = (mention.getAttribute('data-reply-name') || '').trim();
    if (input) {
      var prefix = '@' + name + ' ';
      if (name && input.value.indexOf(prefix) !== 0) {
        input.value = prefix + input.value.replace(/^@[^\s]+\s*/, '');
      }
      input.focus();
      input.setSelectionRange(input.value.length, input.value.length);
    }
    if (form.getBoundingClientRect().top > window.innerHeight - 80) {
      form.scrollIntoView({ block: 'nearest' });
    }
  });

  enhance(document);
  window.KoodbookCommentReplies = { init: enhance };
})();

/* Comments: post and reply without reloading the page. The endpoint returns the
   same markup the page renders, so the new row drops straight into the thread.
   Plain form posts still work when this script never runs. */
(function () {
  var items = document.querySelector('[data-comments-items]');
  if (!items || !window.fetch || !window.FormData) return;

  var sort = items.getAttribute('data-comments-sort') || 'newest';
  var status = document.createElement('p');
  status.className = 'sr-only';
  status.setAttribute('role', 'status');
  status.setAttribute('aria-live', 'polite');
  document.body.appendChild(status);

  function announce(message) {
    status.textContent = '';
    window.setTimeout(function () { status.textContent = message; }, 30);
  }

  function isCommentForm(form) {
    if (!form || form.tagName !== 'FORM') return false;
    return /(^|\/)add_comment\.php(\?|$)/.test(form.getAttribute('action') || '');
  }

  function enhance(node) {
    if (!node) return;
    if (window.KoodbookCardMenus) window.KoodbookCardMenus.init(node);
    if (window.KoodbookCommentReplies) window.KoodbookCommentReplies.init(node);
    if (window.KoodbookCommentTrim) window.KoodbookCommentTrim.init(node);
    if (window.KoodbookGifs) window.KoodbookGifs.enhance(node);
    if (window.KoodbookEmoji) window.KoodbookEmoji.enhance(node);
  }

  function clearEmptyState() {
    var first = items.firstElementChild;
    if (first && first.tagName === 'P') first.remove();
  }

  function clearDraft(form) {
    var key = form.getAttribute('data-draft-key');
    if (!key) return;
    try { localStorage.removeItem('koodbook-draft:' + key); } catch (error) { /* storage blocked */ }
  }

  function paintCount(count) {
    if (typeof count !== 'number') return;
    document.querySelectorAll('.post-stats > span').forEach(function (span) {
      if (!/comment/i.test(span.textContent)) return;
      span.textContent = count + (count === 1 ? ' comment' : ' comments');
    });
  }

  function applyRow(form, data) {
    var before = null;

    if (data.is_reply) {
      var root = form.closest('.thread-root');
      if (!root) return;
      form.insertAdjacentHTML('beforebegin', data.html);
      before = form.previousElementSibling;
      // The reply landed, so the form closes and forgets who it was answering.
      form.hidden = true;
      root.querySelectorAll('[data-reply-toggle="' + form.id + '"], [data-reply-target="' + form.id + '"]').forEach(function (button) {
        button.setAttribute('aria-expanded', 'false');
      });
      var targetInput = form.querySelector('[data-reply-to-input]');
      if (targetInput) targetInput.value = '';
      var more = root.querySelector('.comments-all-replies');
      if (more && typeof data.reply_count === 'number' && data.reply_count > 10) {
        more.textContent = 'View all ' + data.reply_count + ' replies';
      }
    } else {
      clearEmptyState();
      if (sort === 'newest') {
        items.insertAdjacentHTML('afterbegin', data.html);
        before = items.firstElementChild;
      } else {
        items.insertAdjacentHTML('beforeend', data.html);
        before = items.lastElementChild;
      }
    }

    var input = form.querySelector('[name="comment"]');
    if (input) input.value = '';
    var picker = form.querySelector('.emoji-picker');
    if (picker) picker.hidden = true;
    form.querySelectorAll('[aria-expanded="true"]').forEach(function (button) {
      button.setAttribute('aria-expanded', 'false');
    });
    clearDraft(form);
    paintCount(data.count);

    if (before) {
      before.setAttribute('tabindex', '-1');
      before.scrollIntoView({ block: 'nearest' });
      before.focus({ preventScroll: true });
      enhance(before);
    }
    announce(data.is_reply ? 'Reply added.' : 'Comment added.');
  }

  function send(form, submitter) {
    var button = submitter && submitter.tagName === 'BUTTON' ? submitter : form.querySelector('[type="submit"]');
    var label = button ? button.textContent : '';
    form.dataset.instantSending = '1';
    if (button) { button.disabled = true; button.textContent = 'Sending…'; }

    fetch(form.action, {
      method: 'POST',
      body: new FormData(form),
      credentials: 'same-origin',
      headers: { Accept: 'application/json' },
    })
      .then(function (response) {
        return response.json()
          .catch(function () { return null; })
          .then(function (data) { return { ok: response.ok, data: data }; });
      })
      .then(function (result) {
        if (!result.ok || !result.data || result.data.ok !== true) {
          throw new Error((result.data && result.data.error) || 'That comment did not save. Please try again.');
        }
        applyRow(form, result.data);
      })
      .catch(function (error) { announce(error.message); })
      .then(function () {
        form.dataset.instantSending = '0';
        if (button) { button.disabled = false; button.textContent = label; }
      });
  }

  document.addEventListener('submit', function (event) {
    var form = event.target;
    if (!isCommentForm(form) || form.dataset.instantSending === '1') return;
    event.preventDefault();
    send(form, event.submitter);
  });
})();

/* Comments: the like control and emoji reactions round-trip to
   comment_reaction.php and repaint the comment in place. Delegated, so it also
   covers rows appended by infinite scroll. */
(function () {
  var endpoint = 'comment_reaction.php';

  function token() {
    var meta = document.querySelector('meta[name="csrf-token"]');
    return meta ? meta.content : '';
  }

  function chip(reaction) {
    var button = document.createElement('button');
    button.type = 'button';
    button.className = 'message-reaction' + (reaction.mine ? ' is-mine' : '');
    button.dataset.commentEmoji = reaction.emoji;
    button.setAttribute('aria-pressed', reaction.mine ? 'true' : 'false');
    button.setAttribute('aria-label', reaction.emoji + ' ' + reaction.count + (reaction.count === 1 ? ' reaction' : ' reactions'));
    var emoji = document.createElement('span');
    emoji.className = 'message-reaction-emoji';
    emoji.setAttribute('aria-hidden', 'true');
    emoji.textContent = reaction.emoji;
    var count = document.createElement('span');
    count.className = 'message-reaction-count';
    count.textContent = String(reaction.count);
    button.append(emoji, count);
    return button;
  }

  // The element holding one comment's own footer. A reply row is nested inside
  // its root's .thread-root, so looking up the row by id and querying inside it
  // would reach other comments' chips; the like control scopes us to this one.
  function commentBubble(commentId) {
    var like = document.querySelector('[data-comment-like="' + commentId + '"]');
    if (like) {
      var bubble = like.closest('.comment-bubble');
      if (bubble) return bubble;
    }
    var row = document.getElementById('comment-' + commentId);
    if (!row) return null;
    return row.classList.contains('thread-root')
      ? row.querySelector('.comment-row > .comment-bubble')
      : row.querySelector('.comment-bubble');
  }

  function paint(commentId, state) {
    document.querySelectorAll('[data-comment-like="' + commentId + '"]').forEach(function (button) {
      button.classList.toggle('is-liked', !!state.liked);
      button.setAttribute('aria-pressed', state.liked ? 'true' : 'false');
      button.title = state.liked ? 'Remove like' : 'Like this comment';
      var count = button.querySelector('[data-comment-like-count]');
      if (count) count.textContent = String(state.likes || 0);
    });
    var bubble = commentBubble(commentId);
    if (!bubble) return;
    var existing = bubble.querySelector('.comment-reactions');
    if (existing) existing.remove();
    var reactions = Array.isArray(state.reactions) ? state.reactions : [];
    if (!reactions.length) return;
    var wrap = document.createElement('div');
    wrap.className = 'message-reactions comment-reactions';
    reactions.forEach(function (reaction) { wrap.appendChild(chip(reaction)); });
    var interactions = bubble.querySelector('.comment-interactions');
    if (interactions) interactions.insertAdjacentElement('afterend', wrap);
    else bubble.appendChild(wrap);
  }

  function send(commentId, body) {
    body.append('csrf_token', token());
    body.append('comment_id', String(commentId));
    fetch(endpoint, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { Accept: 'application/json', 'Content-Type': 'application/x-www-form-urlencoded' },
      body: body.toString(),
    })
      .then(function (response) { return response.ok ? response.json() : null; })
      .then(function (data) { if (data && typeof data.likes === 'number') paint(commentId, data); })
      .catch(function () { /* keep the current state */ });
  }

  function closePalettes(except) {
    document.querySelectorAll('[data-comment-palette]').forEach(function (palette) {
      if (palette === except) return;
      palette.hidden = true;
      var toggle = document.querySelector('[data-comment-react="' + palette.getAttribute('data-comment-palette') + '"]');
      if (toggle) toggle.setAttribute('aria-expanded', 'false');
    });
  }

  document.addEventListener('click', function (event) {
    if (!event.target.closest) return;
    var like = event.target.closest('[data-comment-like]');
    if (like) {
      event.preventDefault();
      var likeBody = new URLSearchParams();
      likeBody.append('action', 'like');
      send(Number(like.getAttribute('data-comment-like')), likeBody);
      return;
    }
    var emoji = event.target.closest('[data-comment-emoji]');
    if (emoji) {
      event.preventDefault();
      var row = emoji.closest('[id^="comment-"]');
      var commentId = row ? Number(row.id.replace('comment-', '')) : 0;
      if (!commentId) return;
      var body = new URLSearchParams();
      body.append('action', 'emoji');
      body.append('emoji', emoji.getAttribute('data-comment-emoji'));
      send(commentId, body);
      closePalettes(null);
      return;
    }
    var toggle = event.target.closest('[data-comment-react]');
    if (!toggle) {
      closePalettes(null);
      return;
    }
    event.preventDefault();
    var palette = document.querySelector('[data-comment-palette="' + toggle.getAttribute('data-comment-react') + '"]');
    if (!palette) return;
    var opening = palette.hidden;
    closePalettes(palette);
    palette.hidden = !opening;
    toggle.setAttribute('aria-expanded', opening ? 'true' : 'false');
  });
})();

/* Live notification badge: keep the header count fresh without a reload. */
(function () {
  var link = document.querySelector('[data-notification-link]');
  var badge = document.querySelector('[data-notification-badge]');
  var endpoint = link ? link.getAttribute('data-notification-url') : '';
  if (!link || !badge || !endpoint || !window.fetch) return;
  var baseLabel = link.getAttribute('data-notification-label') || 'Notifications';

  // A soft two-note chime for a new notification. It is made in the browser
  // with the Web Audio API, so the site ships no sound file, like the call
  // tones. A browser starts audio only after the person used the page once;
  // until then the chime stays silent and the badge still updates.
  var audioCtx = null;
  var lastChime = 0;
  function chime() {
    var now = Date.now();
    if (now - lastChime < 1500) return; // one chime per arrival burst
    lastChime = now;
    var Ctor = window.AudioContext || window.webkitAudioContext;
    if (!Ctor) return;
    if (!audioCtx) {
      try {
        audioCtx = new Ctor();
      } catch {
        return;
      }
    }
    if (audioCtx.state === 'suspended') audioCtx.resume().catch(function () { /* next click */ });
    var at = audioCtx.currentTime;
    [[880, 0], [1318.5, 0.1]].forEach(function (note) {
      var start = at + note[1];
      var osc = audioCtx.createOscillator();
      var gain = audioCtx.createGain();
      osc.type = 'sine';
      osc.frequency.setValueAtTime(note[0], start);
      gain.gain.setValueAtTime(0.0001, start);
      gain.gain.exponentialRampToValueAtTime(0.07, start + 0.01);
      gain.gain.exponentialRampToValueAtTime(0.0001, start + 0.16);
      osc.connect(gain);
      gain.connect(audioCtx.destination);
      osc.start(start);
      osc.stop(start + 0.18);
    });
  }

  // The tone plays only when the count rises while the page is open, so
  // opening a page with old unread items stays quiet.
  var seenCount = null;

  function paint(count) {
    count = Math.max(0, parseInt(count, 10) || 0);
    badge.textContent = count > 9 ? '9+' : String(count);
    badge.hidden = count === 0;
    link.setAttribute('aria-label', count ? baseLabel + ' (' + count + ' unread)' : baseLabel);
  }

  // One count request at a time: focus and visibility can fire together, and
  // two overlapping answers would chime twice for one arrival.
  var busy = false;
  function refresh() {
    if (busy || document.visibilityState === 'hidden') return;
    busy = true;
    fetch(endpoint, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
      .then(function (response) {
        if (!response.ok) throw new Error('HTTP ' + response.status);
        return response.json();
      })
      .then(function (data) {
        if (!data || !data.ok) return;
        var count = Math.max(0, parseInt(data.count, 10) || 0);
        if (seenCount !== null && count > seenCount) chime();
        seenCount = count;
        paint(count);
        busy = false;
      })
      .catch(function () { busy = false; /* keep the last known count */ });
  }

  refresh();
  window.setInterval(refresh, 20000);
  document.addEventListener('visibilitychange', function () {
    if (document.visibilityState === 'visible') refresh();
  });
  window.addEventListener('focus', refresh);
})();

/* Draft autosave for long compose forms. */
(function () {
  function fieldValue(field) {
    if (field.type === 'checkbox') return field.checked ? '1' : '';
    return field.value || '';
  }

  document.querySelectorAll('form[data-draft-key]').forEach(function (form) {
    var key = 'koodbook-draft:' + form.getAttribute('data-draft-key');
    var fields = Array.from(form.querySelectorAll('input, textarea, select')).filter(function (field) {
      if (!field.name || field.type === 'file' || field.type === 'password' || field.type === 'submit') return false;
      // Keep the composer's type/category/visibility selectors in the draft so a
      // restored draft reopens on the same post type (and keeps its title visible).
      if (field.type === 'hidden' && !/^(post_type|category_id|visibility)$/.test(field.name)) return false;
      return true;
    });
    if (!fields.length) return;
    var status = document.createElement('div');
    status.className = 'draft-status';
    status.setAttribute('role', 'status');
    var statusText = document.createElement('span');
    var clear = document.createElement('button');
    clear.type = 'button';
    clear.className = 'draft-clear';
    clear.textContent = 'Clear draft';
    clear.hidden = true;
    status.appendChild(statusText);
    status.appendChild(clear);
    form.parentNode.insertBefore(status, form);

    var saved = null;
    try { saved = JSON.parse(localStorage.getItem(key) || 'null'); } catch (error) { saved = null; }
    var current = {};
    fields.forEach(function (field) { current[field.name] = fieldValue(field); });
    // Only visible text fields count as "content" for the restore guard; hidden
    // selectors (post_type, category_id, visibility) always carry a value.
    var hasContent = fields.some(function (field) {
      return field.type !== 'hidden' && fieldValue(field) !== '';
    });
    if (saved && saved.values && !hasContent) {
      fields.forEach(function (field) {
        if (!(field.name in saved.values)) return;
        // Poll is a toggle, not a saved type: a poll draft reopens as a normal
        // post instead of replaying post_type=poll with the panel shut, which
        // painted poll placeholders on an empty composer.
        if (field.name === 'post_type' && saved.values[field.name] === 'poll') return;
        if (field.type === 'checkbox') field.checked = saved.values[field.name] === '1';
        else field.value = saved.values[field.name];
      });
      // Re-run type-dependent field visibility now that post_type may have changed.
      var postTypeField = form.querySelector('[name="post_type"]');
      if (postTypeField) postTypeField.dispatchEvent(new Event('change', { bubbles: true }));
      statusText.textContent = 'Draft restored';
      clear.hidden = false;
    } else if (saved) {
      statusText.textContent = 'Draft available';
      clear.hidden = false;
    }

    var timer = 0;
    function save() {
      var values = {};
      var empty = true;
      fields.forEach(function (field) {
        values[field.name] = fieldValue(field);
        if (field.type !== 'hidden' && values[field.name] !== '') empty = false;
      });
      if (empty) {
        localStorage.removeItem(key);
        statusText.textContent = '';
        clear.hidden = true;
        return;
      }
      try {
        localStorage.setItem(key, JSON.stringify({ values: values, savedAt: Date.now() }));
        statusText.textContent = 'Draft saved ' + new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
        clear.hidden = false;
      } catch (error) { /* storage can be unavailable */ }
    }
    form.addEventListener('input', function () {
      window.clearTimeout(timer);
      timer = window.setTimeout(save, 600);
    });
    form.addEventListener('submit', function () {
      window.clearTimeout(timer);
      try { localStorage.removeItem(key); } catch (error) {}
    });
    clear.addEventListener('click', function () {
      window.clearTimeout(timer);
      try { localStorage.removeItem(key); } catch (error) {}
      fields.forEach(function (field) {
        if (field.type === 'checkbox') field.checked = field.defaultChecked;
        else field.value = field.defaultValue || '';
      });
      statusText.textContent = 'Draft cleared';
      clear.hidden = true;
    });
  });

})();

/* Profile editor: live header/photo previews, re-crop and character counters. */
(function () {
  function editButtonFor(input) {
    var form = input.closest('form');
    return form ? form.querySelector(input.hasAttribute('data-banner-input') ? '[data-banner-edit]' : '[data-avatar-edit]') : null;
  }

  function syncEditButton(input) {
    var button = editButtonFor(input);
    if (button) button.hidden = !(input.files && input.files[0]);
  }

  /** Re-open the cropper on the chosen file, so a crop can be redone or undone. */
  function bindEdit(input) {
    var button = editButtonFor(input);
    if (!button) return;
    button.addEventListener('click', function () {
      var file = input.files && input.files[0];
      if (!file || !window.KoodbookImageEditor) return;
      window.KoodbookImageEditor.open(file, { preset: input.dataset.crop || 'custom' }).then(function (edited) {
        if (!edited || !window.KoodbookImageEditor.setFile(input, edited)) return;
        // Repaint the preview without re-triggering the crop-on-select handler.
        input.dataset.cropApplying = '1';
        input.dispatchEvent(new Event('change'));
        input.dataset.cropApplying = '0';
      });
    });
    syncEditButton(input);
  }

  document.querySelectorAll('[data-banner-input]').forEach(function (input) {
    input.addEventListener('change', function () {
      var file = input.files && input.files[0];
      var preview = input.closest('[data-banner-preview]');
      if (file && preview) {
        preview.style.backgroundImage = 'url("' + URL.createObjectURL(file) + '")';
        preview.classList.add('has-image');
      }
      syncEditButton(input);
    });
    bindEdit(input);
  });

  document.querySelectorAll('[data-avatar-input]').forEach(function (input) {
    input.addEventListener('change', function () {
      var file = input.files && input.files[0];
      var holder = input.closest('[data-avatar-preview]');
      if (file && holder) {
        var url = URL.createObjectURL(file);
        var image = holder.querySelector('[data-avatar-img]');
        if (image && image.tagName === 'IMG') {
          image.src = url;
        } else if (image) {
          var replacement = document.createElement('img');
          replacement.className = image.className;
          replacement.alt = '';
          replacement.setAttribute('data-avatar-img', '');
          replacement.src = url;
          image.replaceWith(replacement);
        }
      }
      syncEditButton(input);
    });
    bindEdit(input);
  });

  document.querySelectorAll('form [data-maxlength]').forEach(function (field) {
    var output = document.querySelector('[data-count-for="' + field.name + '"]');
    if (!output) return;
    var max = parseInt(field.getAttribute('data-maxlength'), 10) || Number(field.getAttribute('maxlength')) || 0;
    var update = function () { output.textContent = Math.max(0, max - field.value.length) + ' left'; };
    field.addEventListener('input', update);
    update();
  });
})();

/* Posting feedback: a pressed submit button shows a spinner and a second press
   is ignored until the page moves on. Forms that send in the background (likes,
   saves, chat) cancel their own submit, so they are left alone. */
(function () {
  function stopLoading(form, button) {
    form.removeAttribute('aria-busy');
    delete form.dataset.submitting;
    if (!button) return;
    button.classList.remove('is-loading');
    button.removeAttribute('aria-disabled');
    var spinner = button.querySelector('.button-spinner');
    if (spinner) spinner.remove();
  }

  document.addEventListener('submit', function (event) {
    var form = event.target;
    if (!(form instanceof HTMLFormElement) || event.defaultPrevented) return;
    if ((form.getAttribute('method') || 'get').toLowerCase() !== 'post') return;
    if (form.dataset.submitting === '1') {
      // A second press while the first one is on its way.
      event.preventDefault();
      return;
    }
    // A button with no type attribute submits too, so it counts as the button.
    var button = event.submitter || form.querySelector('button[type="submit"], button:not([type]), input[type="submit"]');
    if (!button) return;
    form.dataset.submitting = '1';
    form.setAttribute('aria-busy', 'true');
    button.classList.add('is-loading');
    button.setAttribute('aria-disabled', 'true');
    if (!button.querySelector('.button-spinner')) {
      var spinner = document.createElement('span');
      spinner.className = 'button-spinner';
      spinner.setAttribute('aria-hidden', 'true');
      button.insertBefore(spinner, button.firstChild);
    }
  });

  // Coming back from the history cache must not leave a button spinning.
  window.addEventListener('pageshow', function (event) {
    if (!event.persisted) return;
    document.querySelectorAll('form[data-submitting]').forEach(function (form) {
      stopLoading(form, form.querySelector('.is-loading'));
    });
  });
})();

/* Back to top: the floating button appears after the reader has scrolled more
   than one viewport plus 500px, and returns to the top (instantly if motion is
   reduced). On feed pages it lines up with the feed column. Once the scroll has
   finished, focus moves to the feed heading and the move is announced, so
   keyboard and screen-reader users land where the page now starts. */
(function () {
  var button = document.querySelector('[data-to-top]');
  if (!button) return;
  var feed = document.querySelector('.feed');

  function place() {
    if (!feed) {
      button.style.right = '';
      return;
    }
    var inset = window.innerWidth <= 768 ? 14 : 12;
    var viewport = document.documentElement.clientWidth || window.innerWidth;
    var right = Math.max(inset, Math.round(viewport - feed.getBoundingClientRect().right + inset));
    button.style.right = right + 'px';
  }

  function update() {
    place();
    button.hidden = window.scrollY <= window.innerHeight + 500;
  }

  window.addEventListener('scroll', update, { passive: true });
  window.addEventListener('resize', update);
  // The feed column changes width when the sidebars collapse or the window
  // resizes; keep the button aligned even when no resize event reaches us.
  if (feed && 'ResizeObserver' in window) new ResizeObserver(place).observe(feed);

  function feedHeading() {
    return document.querySelector('.feed-heading h2') ||
      document.querySelector('h2.feed-heading') ||
      document.getElementById('posts');
  }

  function announce(message) {
    if (!message) return;
    var region = document.querySelector('[data-live-region]');
    if (!region) {
      region = document.createElement('div');
      region.className = 'sr-only';
      region.setAttribute('role', 'status');
      region.setAttribute('aria-live', 'polite');
      region.setAttribute('data-live-region', '');
      document.body.appendChild(region);
    }
    region.textContent = '';
    // A fresh value on the next frame guarantees a repeat still gets announced.
    requestAnimationFrame(function () { region.textContent = message; });
  }

  function handoff() {
    var heading = feedHeading();
    if (heading) {
      if (!heading.hasAttribute('tabindex')) heading.setAttribute('tabindex', '-1');
      heading.focus({ preventScroll: true });
    }
    var name = heading ? heading.textContent.trim() : '';
    announce(name ? 'Top of page. ' + name : 'Top of page.');
  }

  // Smooth scrolling gives no "finished" event, so poll on each frame until the
  // page reaches the top, with a timeout in case the animation never settles.
  function afterScrollSettles(done) {
    var finished = false;
    var frame = 0;
    var timer = 0;
    function finish() {
      if (finished) return;
      finished = true;
      if (frame) cancelAnimationFrame(frame);
      if (timer) clearTimeout(timer);
      done();
    }
    function watch() {
      if (finished) return;
      if (window.scrollY <= 0) { finish(); return; }
      frame = requestAnimationFrame(watch);
    }
    watch();
    timer = setTimeout(finish, 1500);
  }

  button.addEventListener('click', function () {
    var reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    window.scrollTo({ top: 0, behavior: reduce ? 'auto' : 'smooth' });
    afterScrollSettles(handoff);
  });
  update();
})();
