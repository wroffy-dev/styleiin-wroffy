/* Public site behaviour. Vanilla JS, CSP-safe (no inline handlers, no eval). */
(function () {
  'use strict';
  const $ = (s, r = document) => r.querySelector(s);
  const $$ = (s, r = document) => Array.from(r.querySelectorAll(s));
  document.documentElement.classList.add('bx-js');

  // --- a menu too long for the header row folds into the menu button ---------------
  const headerRow = $('.header-inner');
  if (headerRow && $('.main-nav', headerRow)) {
    const fit = () => {
      headerRow.classList.remove('header-compact');
      // The last item may not reach into the row's side padding either.
      const last = $('.header-actions', headerRow) || headerRow.lastElementChild;
      const edge = headerRow.getBoundingClientRect().right - parseFloat(getComputedStyle(headerRow).paddingRight);
      if (headerRow.scrollWidth > headerRow.clientWidth + 1 || last.getBoundingClientRect().right > edge + 1) headerRow.classList.add('header-compact');
    };
    fit();
    window.addEventListener('resize', fit, { passive: true });
    if (document.fonts && document.fonts.ready) document.fonts.ready.then(fit);
  }

  // --- mobile navigation ---------------------------------------------------------
  const toggle = $('[data-nav-toggle]');
  if (toggle) {
    const nav = $('#mobile-nav');
    const header = toggle.closest('header') || nav.parentElement;
    const setOpen = (open) => {
      nav.hidden = !open;
      toggle.setAttribute('aria-expanded', String(open));
      toggle.setAttribute('aria-label', open ? 'Close menu' : 'Open menu');
      document.body.style.overflow = open ? 'hidden' : '';
      // While the menu is open the page behind it is out of reach, so Tab stays in the header
      // instead of landing on links the menu covers.
      Array.from(document.body.children).forEach((el) => {
        if (el !== header && !el.contains(header) && el.tagName !== 'SCRIPT') el.inert = open;
      });
    };
    toggle.addEventListener('click', () => setOpen(nav.hidden));
    // Following a link (also one to a section of this page) closes the menu.
    nav.addEventListener('click', (e) => { if (e.target.closest('a[href]')) setOpen(false); });
    // Escape closes the open menu and puts focus back on the menu button.
    document.addEventListener('keydown', (e) => {
      if (e.key === 'Escape' && !nav.hidden) { setOpen(false); toggle.focus(); }
    });
  }
  // Close the market switcher when clicking elsewhere.
  document.addEventListener('click', (e) => {
    $$('details.market-switch[open]').forEach((d) => { if (!d.contains(e.target)) d.open = false; });
  });

  // --- billing toggle --------------------------------------------------------------
  $$('[data-billing-scope]').forEach((scope) => {
    $$('[data-billing]', scope).forEach((btn) => btn.addEventListener('click', () => {
      const period = btn.dataset.billing;
      $$('[data-billing]', scope).forEach((b) => b.setAttribute('aria-pressed', String(b === btn)));
      $$('[data-price]', scope).forEach((p) => {
        const amount = p.dataset[period] || p.dataset.annual;
        if (amount) $('[data-amount]', p).textContent = amount;
        const note = $('[data-note]', p);
        if (note) note.textContent = p.dataset[period + 'Note'] || '';
      });
    }));
  });

  // --- page URL + attribution on every form -------------------------------------------
  function prepareForm(form) {
    const page = form.querySelector('input[name="page_url"]');
    if (page) page.value = location.href.slice(0, 1000);
  }

  // --- lead forms --------------------------------------------------------------------
  // An error is shown under its field and tied to it (aria-invalid + aria-describedby),
  // so screen readers read it with the field; it goes as soon as the value is fixed.
  let errorSeq = 0;
  const fieldControls = (field) => $$('input:not([type="hidden"]), select, textarea', field);
  function showFieldError(field, msg) {
    const err = $('.field-error', field);
    field.classList.add('invalid');
    if (!err) return;
    if (!err.id) err.id = 'field-error-' + (++errorSeq);
    err.textContent = msg;
    err.hidden = false;
    fieldControls(field).forEach((c) => {
      c.setAttribute('aria-invalid', 'true');
      const ids = (c.getAttribute('aria-describedby') || '').split(' ').filter(Boolean);
      if (!ids.includes(err.id)) c.setAttribute('aria-describedby', ids.concat(err.id).join(' '));
    });
  }
  function clearFieldError(field) {
    const err = $('.field-error', field);
    field.classList.remove('invalid');
    fieldControls(field).forEach((c) => {
      c.removeAttribute('aria-invalid');
      if (!err || !err.id) return;
      const ids = (c.getAttribute('aria-describedby') || '').split(' ').filter((id) => id && id !== err.id);
      if (ids.length) c.setAttribute('aria-describedby', ids.join(' ')); else c.removeAttribute('aria-describedby');
    });
    if (err) { err.hidden = true; err.textContent = ''; }
  }
  const focusFirstError = (form) => { const c = $('.form-field.invalid [aria-invalid="true"]', form); if (c) c.focus(); };
  ['input', 'change'].forEach((type) => document.addEventListener(type, (e) => {
    const field = e.target.closest && e.target.closest('[data-lead-form] .form-field.invalid');
    if (field && fieldControls(field).every((c) => c.checkValidity())) clearFieldError(field);
  }));

  // Leaving a field that has been filled in wrongly says so at once; an empty one waits for "Send".
  document.addEventListener('focusout', (e) => {
    const field = e.target.closest && e.target.closest('[data-lead-form] .form-field');
    if (field && e.target.value && !e.target.checkValidity()) showFieldError(field, e.target.validationMessage);
  });

  async function submitForm(form) {
    prepareForm(form);
    const status = $('.form-status', form);
    const btn = $('button[type="submit"]', form);
    $$('.form-field', form).forEach(clearFieldError);
    if (!form.checkValidity()) {
      $$(':invalid', form).forEach((input) => {
        const field = input.closest('.form-field');
        if (field && !field.classList.contains('invalid')) showFieldError(field, input.validationMessage);
      });
      focusFirstError(form);
      return;
    }
    btn.disabled = true;
    const label = btn.textContent;
    btn.textContent = 'Sending…';
    status.hidden = true;
    try {
      const res = await fetch(form.action, { method: 'POST', body: new FormData(form), headers: { Accept: 'application/json' }, credentials: 'same-origin' });
      const data = await res.json().catch(() => ({ ok: false, error: 'Something went wrong. Please try again.' }));
      if (data.ok) {
        form.classList.add('done');
        status.className = 'form-status ok';
        status.textContent = data.message || 'Thank you!';
        status.hidden = false;
        const dialog = form.closest('#cta-dialog');
        if (dialog) {
          dialog.classList.add('is-sent');
          const done = document.createElement('button');
          done.type = 'button';
          done.className = 'btn btn-secondary cta-done';
          done.setAttribute('data-close-dialog', '');
          done.textContent = 'Close';
          status.after(done);
        }
        status.tabIndex = -1; // the button that had the focus is gone
        status.focus({ preventScroll: true });
        if (window.dataLayer) window.dataLayer.push({ event: 'lead_submitted', form: form.querySelector('[name=form]').value });
        if (typeof window.gtag === 'function') window.gtag('event', 'generate_lead');
        if (typeof window.fbq === 'function') window.fbq('track', 'Lead');
        if (data.redirect) setTimeout(() => { location.href = data.redirect; }, 600);
        if (data.download) setTimeout(() => { location.href = data.download; }, 400);
        return;
      }
      if (data.fieldErrors) {
        Object.entries(data.fieldErrors).forEach(([name, msg]) => {
          const err = form.querySelector('[data-error-for="' + CSS.escape(name) + '"]');
          const field = err && err.closest('.form-field');
          if (field) showFieldError(field, msg);
        });
      }
      status.className = 'form-status err';
      status.textContent = data.error || 'Please check the form and try again.';
      status.hidden = false;
      focusFirstError(form);
    } catch (err) {
      status.className = 'form-status err';
      status.textContent = 'Could not send. Check your connection and try again.';
      status.hidden = false;
    } finally {
      btn.disabled = false;
      btn.textContent = label;
    }
  }
  document.addEventListener('submit', (e) => {
    const form = e.target.closest('[data-lead-form]');
    if (!form) return;
    e.preventDefault();
    submitForm(form);
  });

  // --- product CTA: open the configured form in a dialog -------------------------------
  const ctaDialog = $('#cta-dialog');
  document.addEventListener('click', async (e) => {
    const btn = e.target.closest('[data-cta-form]');
    if (!btn || !ctaDialog) return;
    e.preventDefault();
    const key = btn.dataset.ctaForm || 'default';
    const body = $('[data-cta-dialog-body]', ctaDialog);
    const kicker = $('.cta-kicker', ctaDialog), title = $('#cta-dialog-title', ctaDialog), photo = $('.cta-photo', ctaDialog);
    // What the enquiry is about, with the photo of the card, gallery tile or slide the button sits in.
    kicker.textContent = '';
    title.textContent = btn.dataset.ctaAbout || btn.dataset.ctaLabel || 'Enquiry';
    const holder = btn.closest('.feature, figure, .hero-slide');
    const from = holder && $('img', holder);
    photo.hidden = !from;
    if (from) $('img', photo).src = from.currentSrc || from.src;
    ctaDialog.classList.toggle('has-photo', !!from);
    ctaDialog.classList.toggle('from-slide', !!from && holder.matches('.hero-slide'));
    ctaDialog.classList.remove('is-sent');
    body.innerHTML = '<div class="cta-loading" role="status"><span class="sr-only">Loading the form…</span><i></i><i></i><i></i><i></i></div>';
    ctaDialog.showModal();
    // Start at the heading, not at the close button, which would show its focus ring.
    title.tabIndex = -1;
    title.focus({ preventScroll: true });
    try {
      const params = new URLSearchParams({ product: btn.dataset.productId || '', label: btn.dataset.ctaLabel || '', location: btn.dataset.ctaLocation || '' });
      const res = await fetch('/forms/render/' + encodeURIComponent(key) + '?' + params, { headers: { Accept: 'text/html' } });
      if (!res.ok) throw new Error('missing');
      body.innerHTML = await res.text();
      // The form's own name and the plan's name move up into the dialog's heading.
      const name = $('h2', body), plan = $(':scope > .eyebrow', body);
      const formName = name ? name.textContent : '';
      if (!btn.dataset.ctaAbout) title.textContent = plan ? plan.textContent : (formName || title.textContent);
      kicker.textContent = formName === title.textContent ? '' : formName;
      if (name) name.remove();
      if (plan) plan.remove();
      // Not the hidden trap field for bots: a visitor typing there would be taken for one.
      const first = $$('input:not([type=hidden]), select, textarea', body).find((el) => !el.closest('.hp'));
      // On a phone the cursor would open the keyboard over the form before it has been read.
      if (first && !matchMedia('(pointer: coarse)').matches) first.focus();
    } catch (err) {
      body.innerHTML = '<p>Sorry, the form could not be loaded. Please use the contact page.</p>';
    }
  });

  // Smooth scroll to an element. With the Showcase theme's smooth scrolling on (window.siteLenis),
  // Lenis must make the move: it would cancel the browser's own smooth scroll.
  const smoothTo = (t, done) => {
    const lenis = window.siteLenis;
    if (lenis) {
      lenis.scrollTo(t, { offset: -(parseFloat(getComputedStyle(document.documentElement).scrollPaddingTop) || 0), onComplete: done });
    } else {
      t.scrollIntoView({ behavior: 'smooth' });
      if (done) setTimeout(done, 500);
    }
  };

  document.addEventListener('click', (e) => {
    const close = e.target.closest('[data-close-dialog]');
    if (close) close.closest('dialog').close();
    const scroll = e.target.closest('[data-scroll-to]');
    if (scroll) { const t = document.getElementById(scroll.dataset.scrollTo); if (t) { const i = $$('input:not([type=hidden])', t).find((el) => !el.closest('.hp')); smoothTo(t, i ? () => i.focus() : null); } }
    const link = e.target.closest('a[href="#form"]');
    if (link) { const t = document.getElementById('form'); if (t) { e.preventDefault(); smoothTo(t); } }
    const copy = e.target.closest('[data-copy-link]');
    if (copy && navigator.clipboard) navigator.clipboard.writeText(copy.dataset.copyLink).then(() => { copy.title = 'Copied'; });
  });
  // Close a dialog by clicking the backdrop.
  $$('dialog').forEach((d) => d.addEventListener('click', (e) => { if (e.target === d) d.close(); }));

  // --- popups ------------------------------------------------------------------------
  const isMobile = matchMedia('(max-width: 768px)').matches;
  function seen(id, days) {
    try {
      const at = parseInt(localStorage.getItem('popup-' + id) || '0', 10);
      return at && (Date.now() - at) < days * 86400000;
    } catch (e) { return false; }
  }
  function remember(id) { try { localStorage.setItem('popup-' + id, String(Date.now())); } catch (e) { /* ignore */ } }
  function openPopup(p) { if (!p.open) { p.showModal(); remember(p.dataset.popup); } }
  $$('dialog[data-popup]').forEach((p) => {
    const trigger = p.dataset.trigger, device = p.dataset.device;
    if (trigger === 'CLICK') return;
    if ((device === 'MOBILE' && !isMobile) || (device === 'DESKTOP' && isMobile)) return;
    if (seen(p.dataset.popup, parseInt(p.dataset.frequency || '7', 10))) return;
    if (trigger === 'IMMEDIATE') setTimeout(() => openPopup(p), 300);
    else if (trigger === 'DELAY') setTimeout(() => openPopup(p), parseInt(p.dataset.delay || '5', 10) * 1000);
    else if (trigger === 'SCROLL') {
      const pct = parseInt(p.dataset.scroll || '50', 10);
      const onScroll = () => {
        const scrolled = (scrollY + innerHeight) / document.documentElement.scrollHeight * 100;
        if (scrolled >= pct) { openPopup(p); removeEventListener('scroll', onScroll); }
      };
      addEventListener('scroll', onScroll, { passive: true });
    } else if (trigger === 'EXIT_INTENT') {
      const onLeave = (e) => { if (e.clientY <= 0) { openPopup(p); document.removeEventListener('mouseout', onLeave); } };
      if (isMobile) setTimeout(() => openPopup(p), 15000); else document.addEventListener('mouseout', onLeave);
    }
  });
  document.addEventListener('click', (e) => {
    const opener = e.target.closest('[data-popup-open], a[href^="#popup-"]');
    if (!opener) return;
    const id = opener.dataset.popupOpen || opener.getAttribute('href').replace('#popup-', '');
    const p = document.querySelector('dialog[data-popup="' + CSS.escape(id) + '"]');
    if (p) { e.preventDefault(); p.showModal(); }
  });

  // --- slider -------------------------------------------------------------------------
  $$('[data-slider]').forEach((slider) => {
    const track = $('.slider-track', slider), slides = $$('.slide', slider), dots = $$('.slider-dots button', slider);
    let i = 0, timer = null, paused = false;
    const go = (n) => {
      i = (n + slides.length) % slides.length;
      track.style.transform = 'translateX(' + (-100 * i) + '%)';
      dots.forEach((d, k) => d.setAttribute('aria-current', String(k === i)));
      // Slides out of view are out of reach too: no screen reader text, no Tab stops.
      slides.forEach((s, k) => {
        s.setAttribute('aria-hidden', String(k !== i));
        $$('a', s).forEach((a) => { a.tabIndex = k === i ? 0 : -1; });
      });
    };
    $$('[data-slide]', slider).forEach((b) => b.addEventListener('click', () => { go(i + parseInt(b.dataset.slide, 10)); restart(); }));
    dots.forEach((d) => d.addEventListener('click', () => { go(parseInt(d.dataset.goto, 10)); restart(); }));
    const auto = parseInt(slider.dataset.autoplay || '0', 10);
    const moving = auto > 0 && !matchMedia('(prefers-reduced-motion: reduce)').matches;
    const stop = () => { if (timer) clearInterval(timer); timer = null; };
    const restart = () => { stop(); if (moving && !paused) timer = setInterval(() => go(i + 1), auto); };
    // Pause while the visitor points at or tabs into the slider, or the tab is hidden; the
    // pause button stops it for good.
    slider.addEventListener('mouseenter', stop);
    slider.addEventListener('mouseleave', restart);
    slider.addEventListener('focusin', stop);
    slider.addEventListener('focusout', (e) => { if (!slider.contains(e.relatedTarget)) restart(); });
    document.addEventListener('visibilitychange', () => (document.hidden ? stop() : restart()));
    const pause = $('[data-slider-pause]', slider);
    if (pause && moving) {
      pause.hidden = false;
      pause.addEventListener('click', () => {
        paused = !paused;
        pause.setAttribute('aria-label', paused ? 'Play slideshow' : 'Pause slideshow');
        pause.setAttribute('aria-pressed', String(paused));
        if (paused) stop(); else restart();
      });
    }
    let x0 = null;
    slider.addEventListener('touchstart', (e) => { x0 = e.touches[0].clientX; }, { passive: true });
    slider.addEventListener('touchend', (e) => { if (x0 === null) return; const dx = e.changedTouches[0].clientX - x0; if (Math.abs(dx) > 40) go(i + (dx < 0 ? 1 : -1)); x0 = null; restart(); });
    go(0); restart();
  });

  // --- hero slideshow -----------------------------------------------------------------
  $$('[data-hero-slider]').forEach((box) => {
    const slides = $$('.hero-slide', box), dots = $$('[data-hero-goto]', box), controls = $('.hero-controls', box), pause = $('[data-hero-pause]', box);
    if (slides.length < 2 || !controls) return;
    const time = parseInt(box.dataset.autoplay, 10) || 0;
    const auto = time > 0 && !matchMedia('(prefers-reduced-motion: reduce)').matches;
    let i = 0, timer = null, began = 0, left = time, held = false, paused = false;
    const stop = () => { if (timer) { clearTimeout(timer); timer = null; left = Math.max(400, left - (performance.now() - began)); } };
    const run = () => { stop(); if (auto && !paused && !held && !document.hidden) { began = performance.now(); timer = setTimeout(() => { timer = null; go(i + 1); }, left); } box.classList.toggle('is-held', auto && held); box.classList.toggle('is-moving', auto && !paused); };
    const go = (n) => {
      stop();
      const next = (n + slides.length) % slides.length;
      if (next !== i) box.classList.add('has-moved');
      i = next;
      left = time;
      // Slides out of view are out of reach too: no Tab stops, nothing for a screen reader.
      slides.forEach((s, k) => { s.classList.toggle('is-active', k === i); s.inert = k !== i; });
      dots.forEach((d, k) => { if (k === i) d.setAttribute('aria-current', 'true'); else d.removeAttribute('aria-current'); });
      run();
    };
    const hold = (on) => { held = on; run(); };
    controls.hidden = false;
    box.style.setProperty('--hero-time', time + 'ms');
    $$('[data-hero-step]', box).forEach((b) => b.addEventListener('click', () => go(i + parseInt(b.dataset.heroStep, 10))));
    dots.forEach((d) => d.addEventListener('click', () => go(parseInt(d.dataset.heroGoto, 10))));
    // Waits while the visitor points at the controls or a button, tabs into the hero, or the browser tab is
    // hidden; the pause button stops it for good.
    $$('a, button', box).forEach((el) => { el.addEventListener('mouseenter', () => hold(true)); el.addEventListener('mouseleave', () => hold(false)); });
    box.addEventListener('focusin', (e) => { if (e.target.matches(':focus-visible')) hold(true); });
    box.addEventListener('focusout', (e) => { if (!box.contains(e.relatedTarget)) hold(false); });
    document.addEventListener('visibilitychange', () => (document.hidden ? stop() : run()));
    if (pause && auto) {
      pause.hidden = false;
      pause.addEventListener('click', () => {
        paused = !paused;
        pause.setAttribute('aria-label', paused ? 'Play slideshow' : 'Pause slideshow');
        pause.setAttribute('aria-pressed', String(paused));
        run();
      });
    }
    let x0 = null, y0 = 0;
    box.addEventListener('touchstart', (e) => { x0 = e.touches[0].clientX; y0 = e.touches[0].clientY; }, { passive: true });
    box.addEventListener('touchend', (e) => {
      if (x0 === null) return;
      const dx = e.changedTouches[0].clientX - x0, dy = e.changedTouches[0].clientY - y0;
      x0 = null;
      if (Math.abs(dx) > 40 && Math.abs(dx) > Math.abs(dy) * 1.5) go(i + (dx < 0 ? 1 : -1));
    }, { passive: true });
    go(0);
  });
  // --- video facades: load the player only when asked -----------------------------------
  document.addEventListener('click', (e) => {
    const facade = e.target.closest('[data-video]');
    if (!facade) return;
    const src = facade.dataset.video;
    if (!/^https:\/\/(www\.youtube-nocookie\.com|player\.vimeo\.com)\//.test(src)) return;
    const iframe = document.createElement('iframe');
    iframe.src = src;
    iframe.allow = 'accelerometer; autoplay; encrypted-media; gyroscope; picture-in-picture; fullscreen';
    iframe.allowFullscreen = true;
    iframe.title = facade.getAttribute('aria-label') || 'Video';
    facade.replaceWith(iframe);
  });

  // --- builder widgets: entrance animations, counters, tabs ---------------------------
  const reveal = (el) => {
    el.classList.add('bx-in');
    $$('[data-count-to]', el).concat(el.matches('[data-count-to]') ? [el] : []).forEach(countUp);
  };
  function countUp(el) {
    if (el.dataset.counted) return;
    el.dataset.counted = '1';
    const to = parseFloat(el.dataset.countTo) || 0;
    const decimals = (String(el.dataset.countTo).split('.')[1] || '').length;
    if (matchMedia('(prefers-reduced-motion: reduce)').matches) return;
    const final = el.textContent; // ends on the exact text the server wrote (e.g. Indian digit grouping)
    const start = performance.now();
    const tick = (t) => {
      const p = Math.min(1, (t - start) / 1400);
      el.textContent = p < 1 ? (to * (1 - Math.pow(1 - p, 3))).toLocaleString(undefined, { minimumFractionDigits: decimals, maximumFractionDigits: decimals }) : final;
      if (p < 1) requestAnimationFrame(tick);
    };
    requestAnimationFrame(tick);
  }
  const watched = $$('.bx-anim, [data-count-to], [data-reveal]');
  if (watched.length) {
    if ('IntersectionObserver' in window) {
      const io = new IntersectionObserver((entries) => entries.forEach((en) => {
        if (en.isIntersecting) { reveal(en.target); io.unobserve(en.target); }
      }), { rootMargin: '0px 0px -8% 0px' });
      watched.forEach((el) => io.observe(el));
    } else {
      watched.forEach(reveal);
    }
  }
  $$('[data-bx-tabs]').forEach((tabs) => {
    const list = $$('[role=tab]', tabs);
    const select = (tab) => list.forEach((t) => {
      const on = t === tab;
      t.setAttribute('aria-selected', String(on));
      t.tabIndex = on ? 0 : -1;
      const panel = document.getElementById(t.getAttribute('aria-controls'));
      if (panel) panel.hidden = !on;
    });
    list.forEach((t, i) => {
      t.addEventListener('click', () => select(t));
      t.addEventListener('keydown', (e) => {
        const d = e.key === 'ArrowRight' ? 1 : e.key === 'ArrowLeft' ? -1 : 0;
        if (d) { const n = list[(i + d + list.length) % list.length]; select(n); n.focus(); }
      });
    });
  });

  // --- builder image slider -------------------------------------------------------------
  $$('[data-bx-slider]').forEach((slider) => {
    const slides = $$('.bx-slide', slider);
    const dots = $$('[data-bx-dot]', slider);
    if (slides.length < 2) return;
    let index = 0;
    let timer = null;
    const go = (to) => {
      index = (to + slides.length) % slides.length;
      slides.forEach((sl, i) => {
        const on = i === index;
        sl.classList.toggle('is-active', on);
        sl.setAttribute('aria-hidden', String(!on));
        $$('a', sl).forEach((a) => { a.tabIndex = on ? 0 : -1; });
      });
      dots.forEach((d, i) => { if (i === index) d.setAttribute('aria-current', 'true'); else d.removeAttribute('aria-current'); });
    };
    const interval = parseInt(slider.dataset.interval, 10) || 0;
    let paused = false;
    const stop = () => { clearInterval(timer); timer = null; };
    const start = () => {
      stop();
      if (interval > 0 && !paused && !matchMedia('(prefers-reduced-motion: reduce)').matches) timer = setInterval(() => go(index + 1), interval);
    };
    const prev = $('[data-bx-prev]', slider);
    const next = $('[data-bx-next]', slider);
    if (prev) prev.addEventListener('click', () => { go(index - 1); start(); });
    if (next) next.addEventListener('click', () => { go(index + 1); start(); });
    dots.forEach((d) => d.addEventListener('click', () => { go(parseInt(d.dataset.bxDot, 10) || 0); start(); }));
    slider.addEventListener('keydown', (e) => {
      if (e.key === 'ArrowLeft') { go(index - 1); start(); }
      if (e.key === 'ArrowRight') { go(index + 1); start(); }
    });
    // Pause while the visitor points at or tabs into the slider, or the tab is hidden.
    slider.addEventListener('mouseenter', stop);
    slider.addEventListener('mouseleave', start);
    slider.addEventListener('focusin', stop);
    slider.addEventListener('focusout', (e) => { if (!slider.contains(e.relatedTarget)) start(); });
    document.addEventListener('visibilitychange', () => (document.hidden ? stop() : start()));
    // The pause button stops the slideshow for good (until pressed again).
    const pause = $('[data-bx-pause]', slider);
    if (pause && interval > 0 && !matchMedia('(prefers-reduced-motion: reduce)').matches) {
      pause.hidden = false;
      pause.addEventListener('click', () => {
        paused = !paused;
        pause.setAttribute('aria-label', paused ? 'Play slideshow' : 'Pause slideshow');
        pause.setAttribute('aria-pressed', String(paused));
        if (paused) stop(); else start();
      });
    }
    let x0 = null;
    slider.addEventListener('touchstart', (e) => { x0 = e.touches[0].clientX; }, { passive: true });
    slider.addEventListener('touchend', (e) => {
      if (x0 === null) return;
      const dx = e.changedTouches[0].clientX - x0;
      if (Math.abs(dx) > 40) { go(index + (dx < 0 ? 1 : -1)); start(); }
      x0 = null;
    }, { passive: true });
    start();
  });

  // --- builder menu widget: menu button on small screens ------------------------------
  $$('[data-bx-nav]').forEach((nav) => {
    const btn = $('[data-bx-nav-toggle]', nav);
    if (!btn) return;
    const lock = (on) => document.documentElement.classList.toggle('bx-nav-locked', on && getComputedStyle(btn).display !== 'none');
    const close = () => { nav.classList.remove('is-open'); btn.setAttribute('aria-expanded', 'false'); lock(false); };
    // The opened menu spans the screen just below its header bar.
    const place = () => {
      if (!nav.classList.contains('is-open')) return;
      const bar = nav.closest('.bx-con.bx-top') || nav;
      nav.style.setProperty('--bx-nav-top', Math.max(0, Math.round(bar.getBoundingClientRect().bottom)) + 'px');
    };
    window.addEventListener('scroll', place, { passive: true });
    window.addEventListener('resize', () => { if (getComputedStyle(btn).display === 'none') close(); else place(); });
    btn.addEventListener('click', (e) => {
      e.stopPropagation();
      const open = !nav.classList.contains('is-open');
      nav.classList.toggle('is-open', open);
      btn.setAttribute('aria-expanded', String(open));
      lock(open);
      place();
    });
    // In the opened menu, sub-menus start closed: the arrow (or a parent link with no page) opens one.
    nav.addEventListener('click', (e) => {
      if (!nav.classList.contains('is-open')) return;
      const toggle = e.target.closest('[data-bx-sub-toggle]');
      const parent = e.target.closest('.has-sub > a');
      if (!toggle && !(parent && ['', '#'].includes(parent.getAttribute('href') || ''))) return;
      e.preventDefault();
      const li = (toggle || parent).closest('li');
      const open = !li.classList.contains('sub-open');
      // Keep the tapped row where it was, even when a sub-menu above it closes.
      const list = li.closest('.bx-nav-list');
      const before = li.getBoundingClientRect().top;
      $$('.has-sub.sub-open', nav).forEach((o) => { if (o !== li) { o.classList.remove('sub-open'); const b = $('[data-bx-sub-toggle]', o); if (b) b.setAttribute('aria-expanded', 'false'); } });
      li.classList.toggle('sub-open', open);
      const b = $('[data-bx-sub-toggle]', li);
      if (b) b.setAttribute('aria-expanded', String(open));
      if (list) list.scrollTop += li.getBoundingClientRect().top - before;
    });
    document.addEventListener('click', (e) => { if (!nav.contains(e.target)) close(); });
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape') close(); });
  });

  // --- manufacturing widgets ----------------------------------------------------------------
  // Each works without JavaScript; these only enhance it.

  // Gallery filters: the buttons appear only when they can work.
  // Gallery with "Photos shown at first": the rest stay folded until asked for. A filter starts folded again.
  const foldGallery = (box, open) => {
    const first = parseInt(box.dataset.mfgFirst || '0', 10);
    const more = $('.mfg-more', box);
    if (!first || !more) return;
    const list = $$('.mfg-gallery-grid > li', box).filter((li) => !li.hidden);
    list.forEach((li, i) => li.classList.toggle('is-folded', !open && i >= first));
    more.hidden = open || list.length <= first;
    $('button', more).textContent = 'Show all ' + list.length + ' photos';
  };
  $$('[data-mfg-first]').forEach((box) => {
    foldGallery(box, false);
    $('.mfg-more button', box).addEventListener('click', () => {
      const next = $('.mfg-gallery-grid > li.is-folded:not([hidden])', box);
      foldGallery(box, true);
      // On to the first photo that has just appeared: the button that had the focus is gone.
      const zoom = next && $('.mfg-zoom', next);
      if (zoom) zoom.focus({ preventScroll: true });
    });
  });

  $$('[data-mfg-filter]').forEach((box) => {
    const bar = $('.mfg-filters', box);
    if (!bar) return;
    bar.hidden = false;
    bar.addEventListener('click', (e) => {
      const btn = e.target.closest('button[data-filter]');
      if (!btn) return;
      const f = btn.dataset.filter;
      $$('button', bar).forEach((b) => { const on = b === btn; b.classList.toggle('is-active', on); b.setAttribute('aria-pressed', String(on)); });
      // Photos that come into view rise in one after another (not with reduced motion).
      const still = matchMedia('(prefers-reduced-motion: reduce)').matches;
      let k = 0;
      $$('[data-group]', box).forEach((li) => {
        li.hidden = f !== '' && li.dataset.group !== f;
      });
      foldGallery(box, false);
      $$('[data-group]', box).forEach((li) => {
        if (!li.hidden && !li.classList.contains('is-folded') && !still && li.animate) {
          li.animate([{ opacity: 0, transform: 'translateY(16px) scale(.98)' }, { opacity: 1, transform: 'none' }], { duration: 500, delay: 40 * k++, easing: 'cubic-bezier(.22, 1, .36, 1)', fill: 'backwards' });
        }
      });
    });
  });

  // Gallery: a photo opens large in a dialog. Arrows (buttons or keys) move through the photos shown;
  // Esc, the close button or a click outside closes it, and focus returns to the photo.
  // The same for a process timeline whose steps have photos; there the step's title is the caption.
  $$('.mfg-gallery-grid, .mfg-steps.has-photos').forEach((grid) => {
    const items = $$('li', grid).filter((li) => $('img', li));
    if (!items.length || typeof HTMLDialogElement === 'undefined') return;
    const svg = (d) => '<svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="' + d + '"/></svg>';
    let dlg = null;
    let at = 0;
    const shown = () => items.filter((li) => !li.hidden && !li.classList.contains('is-folded'));
    const show = (li) => {
      const img = $('img', li);
      const cap = $('figcaption, h3', li);
      const big = $('img', dlg);
      // The enlarged photo picks its own size from the copies the tile lists (the tile's own
      // copy is too small to show this big).
      if (img.srcset) { big.srcset = img.srcset; big.sizes = '92vw'; } else { big.removeAttribute('srcset'); big.removeAttribute('sizes'); }
      big.src = img.getAttribute('src') || img.currentSrc;
      big.alt = img.alt;
      $('.lb-caption', dlg).textContent = cap ? cap.textContent : '';
      const list = shown();
      at = list.indexOf(li);
      $('.lb-count', dlg).textContent = (at + 1) + ' / ' + list.length;
      const many = list.length > 1;
      $('.lb-prev', dlg).hidden = !many;
      $('.lb-next', dlg).hidden = !many;
    };
    const step = (d) => { const list = shown(); if (list.length) show(list[(at + d + list.length) % list.length]); };
    const build = () => {
      dlg = document.createElement('dialog');
      dlg.className = 'lightbox';
      dlg.setAttribute('aria-label', 'Photo');
      dlg.setAttribute('data-lenis-prevent', '');
      dlg.innerHTML = '<figure><img alt=""><figcaption><span class="lb-caption"></span><span class="lb-count"></span></figcaption></figure>'
        + '<button type="button" class="lb-close" aria-label="Close">' + svg('M6 6l12 12M18 6L6 18') + '</button>'
        + '<button type="button" class="lb-prev" aria-label="Previous photo">' + svg('M15 6l-6 6 6 6') + '</button>'
        + '<button type="button" class="lb-next" aria-label="Next photo">' + svg('M9 6l6 6-6 6') + '</button>';
      document.body.appendChild(dlg);
      $('.lb-close', dlg).addEventListener('click', () => dlg.close());
      $('.lb-prev', dlg).addEventListener('click', () => step(-1));
      $('.lb-next', dlg).addEventListener('click', () => step(1));
      dlg.addEventListener('click', (e) => { if (e.target === dlg) dlg.close(); });
      // Back to the photo the visitor opened (or stepped to), whatever closed the dialog.
      dlg.addEventListener('close', () => {
        const li = shown()[at];
        const back = li && $('.mfg-zoom', li);
        if (back) back.focus({ preventScroll: true });
      });
      dlg.addEventListener('keydown', (e) => {
        if (e.key === 'ArrowLeft') { e.preventDefault(); step(-1); }
        if (e.key === 'ArrowRight') { e.preventDefault(); step(1); }
      });
    };
    items.forEach((li) => {
      const fig = $('figure', li);
      const cap = $('figcaption, h3', li);
      const b = document.createElement('button');
      b.type = 'button';
      b.className = 'mfg-zoom';
      b.setAttribute('aria-label', 'Enlarge photo' + (cap ? ': ' + cap.textContent : ''));
      b.innerHTML = '<span>' + svg('M15 3h6v6M9 21H3v-6M21 3l-7 7M3 21l7-7') + '</span>';
      fig.appendChild(b);
      b.addEventListener('click', () => { if (!dlg) build(); show(li); dlg.showModal(); });
    });
  });

  // Capabilities explorer: links + panels become tabs (arrow keys move between them).
  $$('[data-mfg-tabs]').forEach((box) => {
    const links = $$('.mfg-explorer-nav a[data-tab]', box);
    if (links.length < 2) return;
    const list = $('.mfg-explorer-nav ul', box);
    list.setAttribute('role', 'tablist');
    list.setAttribute('aria-orientation', 'vertical');
    const panels = links.map((a) => document.getElementById(a.dataset.tab));
    const show = (i, focus) => {
      links.forEach((a, j) => { const on = i === j; a.setAttribute('aria-selected', String(on)); a.tabIndex = on ? 0 : -1; if (panels[j]) panels[j].hidden = !on; });
      if (focus) links[i].focus();
    };
    links.forEach((a, i) => {
      a.setAttribute('role', 'tab');
      a.setAttribute('aria-controls', a.dataset.tab);
      a.id = a.dataset.tab + '-tab';
      a.parentElement.setAttribute('role', 'presentation');
      if (panels[i]) { panels[i].setAttribute('role', 'tabpanel'); panels[i].setAttribute('aria-labelledby', a.id); panels[i].tabIndex = 0; }
      a.addEventListener('click', (e) => { e.preventDefault(); show(i, false); });
      a.addEventListener('keydown', (e) => {
        const next = { ArrowDown: i + 1, ArrowRight: i + 1, ArrowUp: i - 1, ArrowLeft: i - 1, Home: 0, End: links.length - 1 }[e.key];
        if (next === undefined) return;
        e.preventDefault();
        show((next + links.length) % links.length, true);
      });
    });
    const start = Math.max(0, links.findIndex((a) => '#' + a.dataset.tab === location.hash));
    box.classList.add('is-tabs');
    show(start, false);
    // Tabs change on click or keys only: on hover the panel would switch whenever the page scrolls under the pointer.
  });

  // Timeline "highlight as you scroll": the line fills to the middle of the screen and
  // every milestone above that point is marked as reached.
  $$('[data-mfg-scroll]').forEach((box) => {
    const list = $('.mfg-milestones', box);
    const items = $$('.mfg-milestone', box);
    if (!list || !items.length) return;
    let queued = false;
    const update = () => {
      queued = false;
      const root = document.documentElement;
      const atEnd = window.scrollY + window.innerHeight >= root.scrollHeight - 2; // the last milestones may never reach the middle
      const line = atEnd ? window.innerHeight : window.innerHeight * 0.55;
      const r = list.getBoundingClientRect();
      list.style.setProperty('--p', Math.max(0, Math.min(1, (line - r.top) / (r.height || 1))).toFixed(4));
      items.forEach((li) => li.classList.toggle('is-reached', li.getBoundingClientRect().top < line));
    };
    const queue = () => { if (!queued) { queued = true; requestAnimationFrame(update); } };
    window.addEventListener('scroll', queue, { passive: true });
    window.addEventListener('resize', queue);
    update();
  });

  // Feature grid "Spotlight list": on wide screens the titles become buttons and one item
  // shows at a time. Without JavaScript, and on small screens, every item shows.
  const wideScreen = matchMedia('(min-width: 900px)');
  $$('[data-spotlight]').forEach((box) => {
    let buttons = null;
    const enhance = () => {
      if (!wideScreen.matches) {
        if (buttons) buttons.forEach((b) => b.setAttribute('aria-expanded', 'true')); // all visible again
        return;
      }
      const titles = $$('.spot-title', box);
      const bodies = titles.map((t) => t.nextElementSibling);
      const show = (i) => buttons.forEach((b, j) => { const on = i === j; b.setAttribute('aria-expanded', String(on)); bodies[j].classList.toggle('is-on', on); });
      if (!buttons) {
        buttons = titles.map((t, i) => {
          const b = document.createElement('button');
          b.type = 'button';
          b.setAttribute('aria-controls', bodies[i].id);
          b.append(...t.childNodes);
          t.append(b);
          b.addEventListener('click', () => show(i));
          b.addEventListener('focus', () => show(i));
          if (matchMedia('(hover: hover)').matches) b.addEventListener('mouseenter', () => show(i));
          return b;
        });
        box.classList.add('is-live');
      }
      show(Math.max(0, bodies.findIndex((b) => b.classList.contains('is-on'))));
    };
    enhance();
    if (wideScreen.addEventListener) wideScreen.addEventListener('change', enhance);
  });

  // Feature grid "Accordion": the titles become buttons. One item is open at a time; opening
  // the open one again closes it. Closed items are inert (out of the tab order and hidden from
  // screen readers). Without JavaScript every item shows.
  $$('[data-accordion]').forEach((box) => {
    const items = $$('.acc-item', box);
    if (!items.length) return;
    let buttons = [];
    const set = (open) => items.forEach((item, j) => {
      const on = j === open;
      item.classList.toggle('is-open', on);
      buttons[j].setAttribute('aria-expanded', String(on));
      $('.acc-panel', item).inert = !on;
    });
    buttons = items.map((item, i) => {
      const title = $('.acc-title', item);
      const b = document.createElement('button');
      b.type = 'button';
      b.setAttribute('aria-controls', $('.acc-panel', item).id);
      b.append(...title.childNodes);
      const sign = document.createElement('span');
      sign.className = 'acc-sign';
      sign.setAttribute('aria-hidden', 'true');
      b.append(sign);
      title.append(b);
      b.addEventListener('click', () => set(b.getAttribute('aria-expanded') === 'true' ? -1 : i));
      b.addEventListener('keydown', (e) => {
        const next = { ArrowDown: i + 1, ArrowUp: i - 1, Home: 0, End: items.length - 1 }[e.key];
        if (next === undefined) return;
        e.preventDefault();
        buttons[(next + items.length) % items.length].focus();
      });
      return b;
    });
    box.classList.add('is-live');
    set(0);
  });

  // --- smooth scrolling (Settings → Theme) -------------------------------------------------
  // Only the mouse wheel on desktop computers: touch, keyboard, scrollbar and reduced-motion
  // visitors keep the browser's own scrolling. Scrollable boxes, zoom (Ctrl + wheel) and open
  // dialogs are left alone. A theme that brings its own smooth scrolling (Showcase: Lenis) marks
  // data-smooth-scroll="lenis" first, and this one stands down.
  if (document.documentElement.hasAttribute('data-smooth-scroll') && document.documentElement.dataset.smoothScroll !== 'lenis'
      && matchMedia('(hover: hover) and (pointer: fine)').matches
      && !matchMedia('(prefers-reduced-motion: reduce)').matches) {
    const root = document.documentElement;
    let target = 0;
    let current = 0;
    let running = false;
    const innerScroller = (el) => {
      for (; el && el !== document.body && el !== root; el = el.parentElement) {
        if (/(auto|scroll)/.test(getComputedStyle(el).overflowY) && el.scrollHeight > el.clientHeight) return true;
      }
      return false;
    };
    const step = () => {
      current += (target - current) * 0.12;
      if (Math.abs(target - current) < 0.5) { current = target; running = false; }
      window.scrollTo(0, current);
      if (running) { requestAnimationFrame(step); } else { root.style.scrollBehavior = ''; }
    };
    window.addEventListener('wheel', (e) => {
      if (e.ctrlKey || e.defaultPrevented || Math.abs(e.deltaX) > Math.abs(e.deltaY)) return;
      if (innerScroller(e.target) || document.querySelector('dialog[open]')) return;
      e.preventDefault();
      if (!running) { target = current = window.scrollY; }
      const unit = e.deltaMode === 1 ? 40 : e.deltaMode === 2 ? window.innerHeight : 1;
      target = Math.max(0, Math.min(root.scrollHeight - window.innerHeight, target + e.deltaY * unit));
      if (!running) {
        running = true;
        root.style.scrollBehavior = 'auto'; // the stylesheet's smooth anchor scrolling would fight each frame
        requestAnimationFrame(step);
      }
    }, { passive: false });
  }

  // Video hero: load and play only for visitors who have not asked for reduced motion.
  $$('[data-mfg-video]').forEach((video) => {
    if (matchMedia('(prefers-reduced-motion: reduce)').matches) return;
    if (navigator.connection && navigator.connection.saveData) return;
    const src = document.createElement('source');
    src.src = video.dataset.mfgVideo;
    src.type = video.dataset.type || 'video/mp4';
    video.append(src);
    video.load();
    video.addEventListener('playing', () => video.closest('.mfg-hero').classList.add('is-playing'), { once: true });
    const p = video.play();
    if (p && p.catch) p.catch(() => {});
    const toggle = video.parentElement.querySelector('[data-mfg-video-toggle]');
    if (toggle) {
      toggle.hidden = false;
      toggle.addEventListener('click', () => {
        const paused = video.paused;
        if (paused) { video.play(); } else { video.pause(); }
        toggle.textContent = paused ? 'Pause' : 'Play';
        toggle.setAttribute('aria-label', (paused ? 'Pause' : 'Play') + ' background video');
      });
    }
  });
})();
