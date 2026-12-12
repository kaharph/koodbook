/* Koodbook image editor: preview and crop a selected image before upload.
 * Exposed as window.KoodbookImageEditor.open(file, { aspect }) -> Promise<File|null>.
 * A future "enhance with AI" step can post the cropped blob from applyCrop().
 */
(function () {
  'use strict';

  var root = null;
  var stage = null;
  var canvas = null;
  var cropBox = null;
  var current = null;
  var lastFocus = null;
  var drag = null;
  var MIN_SIZE = 40;
  // Presets mirror the crop shapes a photo can take on the site: a square post
  // image, a circular avatar and a 3:1 header. "Custom" is a free crop.
  var PRESET_ASPECTS = { square: 1, circle: 1, rect: 3, custom: 0 };
  // A crop is a new file, so remember which untouched file each crop came from;
  // reopening the editor on a cropped image can then offer the original back.
  var originals = typeof WeakMap === 'function' ? new WeakMap() : null;

  function build() {
    if (root) return;

    // A <dialog> shown with showModal() lives in the top layer, so the cropper
    // paints above the "New post" dialog instead of behind it.
    root = document.createElement('dialog');
    root.className = 'image-editor';
    root.setAttribute('aria-labelledby', 'image-editor-title');
    root.setAttribute('aria-describedby', 'image-editor-hint');
    root.innerHTML =
      '<div class="image-editor-backdrop" data-editor-close></div>' +
      '<div class="image-editor-dialog">' +
        '<div class="image-editor-head">' +
          '<strong id="image-editor-title">Crop image</strong>' +
          '<button class="image-editor-close" type="button" data-editor-close aria-label="Close image editor">&times;</button>' +
        '</div>' +
        '<div class="image-editor-presets" role="group" aria-label="Crop shape">' +
          '<button class="image-editor-preset" type="button" data-editor-preset="square" aria-pressed="false">Square</button>' +
          '<button class="image-editor-preset" type="button" data-editor-preset="circle" aria-pressed="false">Circle</button>' +
          '<button class="image-editor-preset" type="button" data-editor-preset="rect" aria-pressed="false">Rectangle</button>' +
          '<button class="image-editor-preset" type="button" data-editor-preset="custom" aria-pressed="false">Custom</button>' +
        '</div>' +
        '<div class="image-editor-stage" data-editor-stage>' +
          '<canvas data-editor-canvas></canvas>' +
          '<div class="image-editor-crop" data-editor-crop role="group" tabindex="0" aria-label="Crop area. Arrow keys move it, Shift with arrow keys resizes it.">' +
            '<span class="image-editor-handle" data-editor-handle></span>' +
          '</div>' +
        '</div>' +
        '<p class="image-editor-hint" id="image-editor-hint">Drag the crop to reposition it, or focus it and use the arrow keys (Shift + arrows to resize).</p>' +
        '<div class="image-editor-actions">' +
          '<button class="button button-small button-secondary" type="button" data-editor-reset>Reset crop</button>' +
          '<button class="button button-small button-secondary" type="button" data-editor-original hidden>Original image</button>' +
          '<span class="image-editor-spacer"></span>' +
          '<button class="button button-small button-secondary" type="button" data-editor-cancel>Cancel</button>' +
          '<button class="button button-small" type="button" data-editor-apply>Apply crop</button>' +
        '</div>' +
      '</div>';

    document.body.appendChild(root);
    stage = root.querySelector('[data-editor-stage]');
    canvas = root.querySelector('[data-editor-canvas]');
    cropBox = root.querySelector('[data-editor-crop]');

    root.querySelectorAll('[data-editor-close], [data-editor-cancel]').forEach(function (button) {
      button.addEventListener('click', function () { close(null); });
    });
    root.querySelector('[data-editor-reset]').addEventListener('click', resetCrop);
    root.querySelector('[data-editor-original]').addEventListener('click', restoreOriginal);
    root.querySelector('[data-editor-apply]').addEventListener('click', applyCrop);
    root.querySelectorAll('[data-editor-preset]').forEach(function (button) {
      button.addEventListener('click', function () { applyPreset(button.dataset.editorPreset); });
    });

    cropBox.addEventListener('pointerdown', function (event) { beginDrag(event, 'move'); });
    cropBox.querySelector('[data-editor-handle]').addEventListener('pointerdown', function (event) {
      beginDrag(event, 'resize');
    });
    cropBox.addEventListener('keydown', onCropKeydown);

    // Esc closes through the same path as the buttons, resolving the promise.
    root.addEventListener('cancel', function (event) {
      event.preventDefault();
      close(null);
    });

    // Keep Tab inside the dialog while it is open.
    root.addEventListener('keydown', function (event) {
      if (event.key !== 'Tab' || !root.open) return;
      var focusable = root.querySelectorAll('button, [href], input, select, textarea, [tabindex]:not([tabindex="-1"])');
      if (!focusable.length) return;
      var first = focusable[0];
      var last = focusable[focusable.length - 1];
      if (event.shiftKey && (document.activeElement === first || document.activeElement === cropBox)) {
        event.preventDefault();
        last.focus();
      } else if (!event.shiftKey && document.activeElement === last) {
        event.preventDefault();
        first.focus();
      }
    });

    document.addEventListener('keydown', function (event) {
      if (event.key !== 'Escape' || !root || !root.open) return;
      // A native modal dialog reports Esc through its own cancel event; closing
      // here would leave the default action to close the dialog beneath it.
      if (typeof root.showModal === 'function') return;
      close(null);
    });
  }

  function stageSize() {
    return {
      width: parseInt(stage.dataset.width, 10) || 1,
      height: parseInt(stage.dataset.height, 10) || 1,
    };
  }

  function clamp(value, min, max) {
    return Math.min(Math.max(value, min), Math.max(min, max));
  }

  /** Switch crop shape, keeping the box centred. */
  function applyPreset(name) {
    if (!current || !(name in PRESET_ASPECTS)) return;
    current.preset = name;
    current.aspect = PRESET_ASPECTS[name];
    stage.classList.toggle('is-circle', name === 'circle');
    root.querySelectorAll('[data-editor-preset]').forEach(function (button) {
      var active = button.dataset.editorPreset === name;
      button.classList.toggle('is-active', active);
      button.setAttribute('aria-pressed', active ? 'true' : 'false');
    });
    resetCrop();
  }

  function resetCrop() {
    if (!current) return;
    var size = stageSize();
    var aspect = current.aspect;
    var width;
    var height;

    if (aspect > 0) {
      width = Math.round(Math.min(size.width, size.height * aspect) * 0.8);
      height = Math.round(width / aspect);
    } else {
      width = Math.round(size.width * 0.8);
      height = Math.round(size.height * 0.8);
    }

    setCrop({
      x: Math.round((size.width - width) / 2),
      y: Math.round((size.height - height) / 2),
      width: width,
      height: height,
    });
  }

  /** Show "Original image" only when the open file is a crop of another one. */
  function updateOriginalButton() {
    var button = root.querySelector('[data-editor-original]');
    if (!button) return;
    button.hidden = !current || !current.original || current.original === current.file;
  }

  /** Hard reset: put the untouched original back on the canvas. */
  function restoreOriginal() {
    if (!current || !current.original || current.original === current.file) return;
    var session = current;
    var file = session.original;
    var url = URL.createObjectURL(file);
    var image = new Image();

    image.onload = function () {
      URL.revokeObjectURL(url);
      if (current !== session) return;
      session.file = file;
      session.image = image;
      session.restored = true;
      draw();
      if (session.preset) applyPreset(session.preset);
      updateOriginalButton();
    };
    image.onerror = function () { URL.revokeObjectURL(url); };
    image.src = url;
  }

  function setCrop(box) {
    var size = stageSize();
    var width = clamp(box.width, MIN_SIZE, size.width);
    var height = clamp(box.height, MIN_SIZE, size.height);
    var x = clamp(box.x, 0, size.width - width);
    var y = clamp(box.y, 0, size.height - height);

    current.crop = { x: x, y: y, width: width, height: height };
    cropBox.style.left = x + 'px';
    cropBox.style.top = y + 'px';
    cropBox.style.width = width + 'px';
    cropBox.style.height = height + 'px';
  }

  function draw() {
    var image = current.image;
    // Leave room for the dialog's padding and page gutter on small screens.
    var maxWidth = Math.min(660, window.innerWidth - 80);
    var maxHeight = Math.max(220, Math.min(540, window.innerHeight * 0.55));
    var scale = Math.min(maxWidth / image.naturalWidth, maxHeight / image.naturalHeight, 1);
    var width = Math.max(1, Math.round(image.naturalWidth * scale));
    var height = Math.max(1, Math.round(image.naturalHeight * scale));

    stage.dataset.width = String(width);
    stage.dataset.height = String(height);
    stage.style.width = width + 'px';
    stage.style.height = height + 'px';

    canvas.width = width;
    canvas.height = height;
    canvas.getContext('2d').drawImage(image, 0, 0, width, height);

    resetCrop();
  }

  /** Arrow keys nudge the crop; Shift + arrow resizes it. */
  function onCropKeydown(event) {
    if (!current) return;
    var step = event.shiftKey ? 10 : 5;
    var box = current.crop;
    var next = null;

    if (event.key === 'ArrowLeft') next = { x: box.x - step, y: box.y, width: box.width, height: box.height };
    else if (event.key === 'ArrowRight') next = { x: box.x + step, y: box.y, width: box.width, height: box.height };
    else if (event.key === 'ArrowUp') next = { x: box.x, y: box.y - step, width: box.width, height: box.height };
    else if (event.key === 'ArrowDown') next = { x: box.x, y: box.y + step, width: box.width, height: box.height };
    else return;

    event.preventDefault();
    if (!event.shiftKey) {
      setCrop(next);
      return;
    }

    // Shift resizes from the bottom-right corner, keeping the aspect preset.
    var width = box.width + (event.key === 'ArrowRight' ? step : event.key === 'ArrowLeft' ? -step : 0);
    var height = box.height + (event.key === 'ArrowDown' ? step : event.key === 'ArrowUp' ? -step : 0);
    if (current.aspect > 0) {
      width = clamp(width, MIN_SIZE, stageSize().width);
      height = width / current.aspect;
    }
    setCrop({ x: box.x, y: box.y, width: width, height: height });
  }

  function beginDrag(event, mode) {
    if (!current) return;
    event.preventDefault();
    event.stopPropagation();
    drag = {
      mode: mode,
      startX: event.clientX,
      startY: event.clientY,
      box: { x: current.crop.x, y: current.crop.y, width: current.crop.width, height: current.crop.height },
    };
    window.addEventListener('pointermove', onDrag);
    window.addEventListener('pointerup', endDrag, { once: true });
    window.addEventListener('pointercancel', endDrag, { once: true });
  }

  function onDrag(event) {
    if (!drag || !current) return;
    var size = stageSize();
    var dx = event.clientX - drag.startX;
    var dy = event.clientY - drag.startY;
    var box = drag.box;

    if (drag.mode === 'move') {
      setCrop({ x: box.x + dx, y: box.y + dy, width: box.width, height: box.height });
      return;
    }

    var width = clamp(box.width + dx, MIN_SIZE, size.width - box.x);
    var height = current.aspect > 0
      ? Math.min(width / current.aspect, size.height - box.y)
      : clamp(box.height + dy, MIN_SIZE, size.height - box.y);
    if (current.aspect > 0) width = height * current.aspect;

    setCrop({ x: box.x, y: box.y, width: width, height: height });
  }

  function endDrag() {
    drag = null;
    window.removeEventListener('pointermove', onDrag);
  }

  function applyCrop() {
    if (!current) return;
    var session = current;
    var image = session.image;
    var size = stageSize();
    var scaleX = image.naturalWidth / size.width;
    var scaleY = image.naturalHeight / size.height;
    var sourceWidth = session.crop.width * scaleX;
    var sourceHeight = session.crop.height * scaleY;

    var output = document.createElement('canvas');
    var maxOutput = 2400;
    var outputScale = Math.min(1, maxOutput / Math.max(sourceWidth, sourceHeight));
    output.width = Math.max(1, Math.round(sourceWidth * outputScale));
    output.height = Math.max(1, Math.round(sourceHeight * outputScale));
    output.getContext('2d').drawImage(
      image,
      session.crop.x * scaleX,
      session.crop.y * scaleY,
      sourceWidth,
      sourceHeight,
      0,
      0,
      output.width,
      output.height
    );

    var type = session.file.type === 'image/png' ? 'image/png' : 'image/jpeg';

    output.toBlob(function (blob) {
      if (!blob || current !== session) return;
      var extension = type === 'image/png' ? 'png' : 'jpg';
      var base = session.file.name.replace(/\.[^.]+$/, '') || 'image';
      var file;
      try {
        file = new File([blob], base + '-crop.' + extension, { type: type, lastModified: Date.now() });
      } catch (error) {
        blob.name = base + '-crop.' + extension;
        file = blob;
      }
      if (originals) originals.set(file, session.original || session.file);
      close(file);
    }, type, 0.9);
  }

  function close(result) {
    if (!current) return;
    var resolve = current.resolve;
    // Dismissing after "Original image" hands the untouched file back, so the
    // picker (and its preview) no longer holds the applied crop.
    if (result === null && current.restored && current.original) result = current.original;
    current = null;
    drag = null;
    window.removeEventListener('pointermove', onDrag);
    if (root.open) root.close();
    else root.removeAttribute('open');
    document.body.classList.remove('image-editor-open');
    if (lastFocus && typeof lastFocus.focus === 'function') lastFocus.focus();
    resolve(result);
  }

  function open(file, options) {
    if (!file) return Promise.resolve(null);
    options = options || {};
    build();

    return new Promise(function (resolve) {
      var url = URL.createObjectURL(file);
      var image = new Image();

      image.onload = function () {
        URL.revokeObjectURL(url);
        if (current) {
          var pending = current.resolve;
          current = null;
          pending(null);
        }
        var preset = options.preset in PRESET_ASPECTS ? options.preset : 'custom';
        current = {
          file: file,
          image: image,
          original: (options.original || (originals && originals.get(file)) || file),
          restored: false,
          preset: preset,
          // An explicit aspect (legacy callers) wins over the preset's shape.
          aspect: options.preset ? PRESET_ASPECTS[preset] : (Number(options.aspect) || 0),
          crop: { x: 0, y: 0, width: 1, height: 1 },
          resolve: resolve,
        };
        lastFocus = document.activeElement;
        if (typeof root.showModal === 'function') {
          if (!root.open) root.showModal();
        } else {
          root.setAttribute('open', '');
        }
        document.body.classList.add('image-editor-open');
        draw();
        if (options.preset) applyPreset(preset);
        updateOriginalButton();
        root.querySelector('[data-editor-apply]').focus();
        cropBox.setAttribute('aria-label', 'Crop area. Arrow keys move it, Shift with arrow keys resizes it.');
      };

      image.onerror = function () {
        URL.revokeObjectURL(url);
        resolve(null);
      };

      image.src = url;
    });
  }

  // setFile lets a page put a cropped (or restored) file back into a picker.
  window.KoodbookImageEditor = { open: open, setFile: setInputFile };

  /* Single-image pickers: profile photo and edit-post cover. */
  function setInputFiles(input, files) {
    if (typeof DataTransfer === 'undefined') return false;
    var transfer = new DataTransfer();
    files.forEach(function (file) { transfer.items.add(file); });
    input.files = transfer.files;
    return true;
  }

  function setInputFile(input, file) {
    return setInputFiles(input, [file]);
  }

  function initSinglePreviews() {
    document.querySelectorAll('input[type="file"]:not(.upload-input)').forEach(function (input) {
      // A poll option image is used exactly as chosen: no preview box, no Edit.
      if (input.hasAttribute('data-poll-image')) return;
      if (input.dataset.editorPreview) return;
      // Editor and wizard pickers already preview through app.js, so they only
      // get the crop step; plain form pickers (Settings) get preview + Edit.
      if (input.hasAttribute('data-avatar-input') || input.hasAttribute('data-banner-input')) return;
      input.dataset.editorPreview = '1';

      var wrap = document.createElement('div');
      wrap.className = 'single-upload';
      wrap.hidden = true;
      wrap.innerHTML =
        '<img alt="Selected image preview">' +
        '<div class="single-upload-actions">' +
          '<button class="button button-small button-secondary" type="button" data-single-edit>Edit</button>' +
          '<button class="button button-small button-secondary" type="button" data-single-remove>Remove</button>' +
        '</div>';

      var anchor = input.closest('label') || input;
      anchor.insertAdjacentElement('afterend', wrap);

      var preview = wrap.querySelector('img');
      var selected = null;
      var objectUrl = null;

      function show(file) {
        if (objectUrl) URL.revokeObjectURL(objectUrl);
        objectUrl = null;
        selected = file;
        if (!file) {
          wrap.hidden = true;
          preview.removeAttribute('src');
          return;
        }
        objectUrl = URL.createObjectURL(file);
        preview.src = objectUrl;
        wrap.hidden = false;
      }

      input.addEventListener('change', function () {
        show(input.files && input.files[0] ? input.files[0] : null);
      });

      wrap.querySelector('[data-single-edit]').addEventListener('click', function (event) {
        event.preventDefault();
        if (!selected) return;
        var preset = input.dataset.crop || (input.name === 'profile_picture' ? 'circle' : 'custom');
        open(selected, { preset: preset }).then(function (file) {
          if (!file) return;
          setInputFile(input, file);
          show(file);
        });
      });

      wrap.querySelector('[data-single-remove]').addEventListener('click', function (event) {
        event.preventDefault();
        input.value = '';
        show(null);
      });

      var form = input.closest('form');
      if (form) form.addEventListener('reset', function () { window.setTimeout(function () { show(null); }, 0); });
    });
  }

  /*
   * Pickers that ask for a crop before upload (profile photo, header): open the
   * editor as soon as a file is chosen and put the cropped file back into the
   * input, so the existing PHP upload pipeline sees a normal upload.
   */
  function initCropInputs() {
    // Poll option images are never cropped; app.js shows their own preview.
    document.querySelectorAll('input[type="file"][data-crop]:not([data-poll-image])').forEach(function (input) {
      input.addEventListener('change', function () {
        if (input.dataset.cropApplying === '1') return;
        var picked = Array.prototype.slice.call(input.files || []);
        if (!picked.length) return;

        var preset = input.dataset.crop || 'custom';
        var results = [];
        picked.reduce(function (chain, file) {
          return chain.then(function () {
            // Animated GIFs would be flattened; leave them untouched.
            if (!/^image\/(jpeg|png|webp)$/.test(file.type)) {
              results.push(file);
              return;
            }
            return open(file, { preset: preset }).then(function (edited) {
              results.push(edited || file);
            });
          });
        }, Promise.resolve()).then(function () {
          if (results.length !== picked.length) return;
          if (!setInputFiles(input, results)) return;
          // Let the page's own previews react to the cropped file.
          input.dataset.cropApplying = '1';
          input.dispatchEvent(new Event('change', { bubbles: true }));
          input.dataset.cropApplying = '0';
        });
      });
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', function () {
      initSinglePreviews();
      initCropInputs();
    });
  } else {
    initSinglePreviews();
    initCropInputs();
  }
})();
