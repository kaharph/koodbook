// Chat message actions sit in a hover-only row: the ... control opens a small
// menu, and a click elsewhere, Escape, or choosing an item closes it again.
(function () {
  // The menu opens upward by default; when the action row sits too close to the
  // top of the viewport for that, flip it below the row instead of clipping.
  function placeMenu(menu, toggle) {
    menu.classList.remove('is-below', 'is-side');
    menu.style.top = '';
    menu.style.left = '';
    const row = toggle.closest('.message-row');
    const gap = 8;
    // Messages with attachments are much taller than the one-line action row,
    // so a menu pinned above that row used to float in the middle of the bubble
    // (and, with several files, drift beside the action row instead of the
    // message). Anchor those menus to the bubble's inner edge instead, just
    // below it, or above it when the bottom of the viewport is close. Fixed
    // positioning keeps them out of the thread's scroll clipping.
    const actions = toggle.closest('.message-actions');
    const bubble = row ? row.querySelector('.message-bubble') : null;
    const attached = row ? row.querySelector('.message-media, .message-file, .message-audio') : null;
    if (row && actions && bubble && attached) {
      const fromMe = row.classList.contains('from-me');
      const bubbleRect = bubble.getBoundingClientRect();
      const width = menu.offsetWidth;
      const height = menu.offsetHeight;
      // The menu shares the bubble's inner edge: right edges line up for your
      // own messages, left edges for theirs.
      let left = fromMe ? bubbleRect.right - width : bubbleRect.left;
      left = Math.min(Math.max(gap, left), window.innerWidth - width - gap);
      let top = bubbleRect.bottom + gap;
      if (top + height > window.innerHeight - gap) top = bubbleRect.top - height - gap;
      top = Math.min(Math.max(gap, top), window.innerHeight - height - gap);
      menu.classList.add('is-side');
      menu.style.top = top + 'px';
      menu.style.left = left + 'px';
      return;
    }
    const toggleRect = toggle.getBoundingClientRect();
    // The menu is clipped by the thread's scroll box, so leave room inside that
    // box rather than only below the top of the viewport: a message near the
    // top of a thread that sits low on the page would otherwise be cut off.
    const scroller = toggle.closest('.message-thread');
    const scrollerRect = scroller ? scroller.getBoundingClientRect() : null;
    const clipTop = scrollerRect ? Math.max(0, scrollerRect.top) : 0;
    const clipBottom = scrollerRect ? Math.min(window.innerHeight, scrollerRect.bottom) : window.innerHeight;
    const spaceAbove = toggleRect.top - clipTop;
    const spaceBelow = clipBottom - toggleRect.bottom;
    if (spaceAbove < menu.offsetHeight + gap && spaceBelow >= spaceAbove) {
      menu.classList.add('is-below');
    }
  }

  function closeMenus() {
    document.querySelectorAll('[data-actions-menu]').forEach((menu) => {
      if (menu.hidden) return;
      menu.hidden = true;
      menu.classList.remove('is-below', 'is-side');
      menu.style.top = '';
      menu.style.left = '';
      const wrap = menu.closest('.message-actions');
      if (!wrap) return;
      wrap.classList.remove('is-open');
      const toggle = wrap.querySelector('[data-actions-toggle]');
      if (toggle) toggle.setAttribute('aria-expanded', 'false');
    });
  }

  // An open actions menu owns the next outside click: it only dismisses the
  // menu, so clicking an image or another control in the thread does not also
  // open the viewer or fire that control. Capture phase runs before those
  // handlers; text fields are left alone so clicking into a form still focuses.
  document.addEventListener('click', (event) => {
    const target = event.target;
    if (!target || !target.closest) return;
    if (!document.querySelector('[data-actions-menu]:not([hidden])')) return;
    if (target.closest('.message-actions')) return;
    if (!target.closest('a, button, [role="button"]')) return;
    event.preventDefault();
    event.stopPropagation();
    closeMenus();
  }, true);

  document.addEventListener('click', (event) => {
    const target = event.target;
    if (!target || !target.closest) return;
    const toggle = target.closest('[data-actions-toggle]');
    const wrap = toggle ? toggle.closest('.message-actions') : null;
    const menu = wrap ? wrap.querySelector('[data-actions-menu]') : null;
    if (menu) {
      const opening = menu.hidden;
      closeMenus();
      menu.hidden = !opening;
      wrap.classList.toggle('is-open', opening);
      toggle.setAttribute('aria-expanded', opening ? 'true' : 'false');
      if (opening) placeMenu(menu, toggle);
      return;
    }
    // Reply, forward and delete run their own handlers first; this then closes.
    closeMenus();
  });

  document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') closeMenus();
  });

  // A fixed menu would drift away from its message, so any scroll or resize
  // closes it instead of leaving it behind.
  function closeFixedMenus() {
    if (document.querySelector('.message-actions-menu.is-side:not([hidden])')) closeMenus();
  }
  window.addEventListener('scroll', closeFixedMenus, true);
  window.addEventListener('resize', closeFixedMenus);
})();
