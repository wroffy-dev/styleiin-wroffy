/* =========================================================================
   Showcase theme motion (Website settings → Theme → Showcase).
   Runs after vendor/gsap.min.js, vendor/ScrollTrigger.min.js and
   vendor/lenis.min.js, and before site.js (all deferred, in that order).

   - Hero: text rises in line by line, the photo settles from a slight zoom
     and drifts as the page scrolls past it.
   - Sections: headings, cards and panels rise in as they enter the screen.
     Anything already on screen when the page loads is left alone, so the
     first paint never flashes.
   - Photos in cards drift slightly inside their frames (larger screens).
   - Large buttons follow the pointer a little (mouse only).
   - Smooth scrolling (Lenis), only when Website settings → Smooth scrolling
     is on, on desktop computers with a mouse.
   Visitors who have asked for reduced motion get none of it: the page is
   shown as it is.
   ========================================================================= */
(function () {
  'use strict';
  var root = document.documentElement;
  var gsap = window.gsap;
  var ScrollTrigger = window.ScrollTrigger;
  var reduced = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  var finePointer = window.matchMedia('(hover: hover) and (pointer: fine)').matches;

  var showAll = function () { root.classList.remove('has-motion'); };

  // Builder containers with a background of their own: the cards inside them turn white
  // (CSS .sc-tinted), so they still stand apart from it. Needed with or without motion.
  var pageBg = getComputedStyle(document.body).backgroundColor;
  Array.prototype.forEach.call(document.querySelectorAll('.bx-con'), function (c) {
    var cs = getComputedStyle(c);
    var bg = cs.backgroundColor;
    var tinted = cs.backgroundImage !== 'none' || (bg !== pageBg && bg !== 'transparent' && !/rgba\(.*,\s*0\)$/.test(bg));
    if (tinted) c.classList.add('sc-tinted');
  });

  // Capabilities explorer (as tabs, with "Connecting lines" switched on): a line runs from every capability to the open panel, as in
  // a diagram. The open one's line is lit and carries a moving spark; all lines flow towards the
  // panel while the section is on screen. Larger screens only (two columns). Set up once site.js
  // has turned the list into tabs: DOMContentLoaded comes after every deferred script.
  document.addEventListener('DOMContentLoaded', function () {
    var NS = 'http://www.w3.org/2000/svg';
    var wide = window.matchMedia('(min-width: 900px)');
    var make = function (tag, cls, parent) { var n = document.createElementNS(NS, tag); n.setAttribute('class', cls); parent.appendChild(n); return n; };
    Array.prototype.forEach.call(document.querySelectorAll('.mfg-explorer.is-linked.is-list.is-tabs .mfg-explorer-wrap'), function (wrap) {
      var tabs = Array.prototype.slice.call(wrap.querySelectorAll('[role="tab"]'));
      var panels = wrap.querySelector('.mfg-explorer-panels');
      if (tabs.length < 2 || !panels) return;
      var svg = document.createElementNS(NS, 'svg');
      svg.setAttribute('class', 'mfg-links');
      svg.setAttribute('aria-hidden', 'true');
      svg.setAttribute('focusable', 'false');
      var paths = tabs.map(function () { return make('path', 'mfg-link', svg); });
      var dots = tabs.map(function () { var c = make('circle', 'mfg-link-dot', svg); c.setAttribute('r', '3.5'); return c; });
      var port = make('circle', 'mfg-link-port', svg);
      port.setAttribute('r', '5');
      var spark = make('circle', 'mfg-link-spark', svg);
      spark.setAttribute('r', '3.5');
      wrap.insertBefore(svg, wrap.firstChild);
      wrap.classList.add('has-links');
      var active = 0;

      var draw = function () {
        if (!wide.matches) return;
        var w = wrap.getBoundingClientRect();
        var panel = panels.querySelector('.mfg-panel:not([hidden])') || panels;
        var target = panel.querySelector('.mfg-panel-media') || panel;
        var pr = panel.getBoundingClientRect();
        var tr = target.getBoundingClientRect();
        var ex = pr.left - w.left - 8;
        var cy = tr.top - w.top + Math.min(tr.height, 360) / 2;
        svg.setAttribute('viewBox', '0 0 ' + Math.round(w.width) + ' ' + Math.round(w.height));
        tabs.forEach(function (t, i) {
          var r = t.getBoundingClientRect();
          var sx = r.right - w.left;
          var sy = r.top - w.top + r.height / 2;
          var ey = cy + (i - (tabs.length - 1) / 2) * 5; // the lines fan in, side by side
          var dx = Math.max(24, (ex - sx) * 0.55);
          var on = t.getAttribute('aria-selected') === 'true';
          paths[i].setAttribute('d', 'M' + sx.toFixed(1) + ' ' + sy.toFixed(1) + 'C' + (sx + dx).toFixed(1) + ' ' + sy.toFixed(1) + ' ' + (ex - dx).toFixed(1) + ' ' + ey.toFixed(1) + ' ' + ex.toFixed(1) + ' ' + ey.toFixed(1));
          paths[i].setAttribute('class', on ? 'mfg-link is-active' : 'mfg-link');
          dots[i].setAttribute('cx', sx.toFixed(1));
          dots[i].setAttribute('cy', sy.toFixed(1));
          dots[i].setAttribute('class', on ? 'mfg-link-dot is-active' : 'mfg-link-dot');
          if (on) {
            active = i;
            port.setAttribute('cx', ex.toFixed(1));
            port.setAttribute('cy', ey.toFixed(1));
          }
        });
        svg.insertBefore(paths[active], dots[0]); // the lit line on top of the others
      };
      var queued = 0;
      var schedule = function () { if (!queued) queued = requestAnimationFrame(function () { queued = 0; draw(); }); };
      // While the chosen tab grows (CSS), follow it frame by frame.
      var until = 0;
      var follow = function () { draw(); if (performance.now() < until) requestAnimationFrame(follow); };

      draw();
      window.addEventListener('scroll', schedule, { passive: true });
      window.addEventListener('resize', schedule);
      if (window.ResizeObserver) { var ro = new ResizeObserver(schedule); ro.observe(wrap); ro.observe(panels); }
      new MutationObserver(function () { until = performance.now() + 600; follow(); restart(); })
        .observe(wrap.querySelector('.mfg-explorer-nav'), { attributes: true, subtree: true, attributeFilter: ['aria-selected'] });

      // The spark: travels the lit line from the capability to the panel, again and again.
      var live = false;
      var t0 = performance.now();
      var restart = function () { t0 = performance.now(); };
      var tick = function (now) {
        if (!live) return;
        var p = paths[active];
        var t = ((now - t0) % 1700) / 1700;
        var e = t < 0.5 ? 2 * t * t : 1 - Math.pow(-2 * t + 2, 2) / 2;
        var len = p.getTotalLength ? p.getTotalLength() : 0;
        if (len) {
          var pt = p.getPointAtLength(len * e);
          spark.setAttribute('cx', pt.x.toFixed(1));
          spark.setAttribute('cy', pt.y.toFixed(1));
          spark.style.opacity = String(Math.sin(Math.PI * t));
        }
        requestAnimationFrame(tick);
      };
      var io = new IntersectionObserver(function (entries) {
        var on = entries[0].isIntersecting;
        wrap.classList.toggle('is-live', on);
        if (on) {
          schedule();
          wrap.classList.add('is-drawn'); // the lines draw in from the left, once
          if (!live && !reduced) { live = true; requestAnimationFrame(tick); }
        } else {
          live = false;
        }
      }, { rootMargin: '0px 0px -15% 0px' });
      io.observe(wrap);
    });
  });

  if (reduced || !gsap || !ScrollTrigger) { showAll(); return; }
  gsap.registerPlugin(ScrollTrigger);

  var $$ = function (sel, ctx) { return Array.prototype.slice.call((ctx || document).querySelectorAll(sel)); };
  var main = document.getElementById('content');
  if (!main) { showAll(); return; }
  var ease = 'power3.out';
  // Elements the builder animates itself (Design → Motion) or the word-by-word headline.
  var ownMotion = function (el) { return !!el.closest('.bx-anim, [data-reveal]'); };
  var onScreen = function (el) { var r = el.getBoundingClientRect(); return r.top < window.innerHeight * 0.92 && r.bottom > 0; };

  // --- smooth scrolling ----------------------------------------------------------------
  var lenis = null;
  if (root.hasAttribute('data-smooth-scroll') && finePointer && typeof window.Lenis === 'function') {
    root.dataset.smoothScroll = 'lenis'; // site.js's own wheel smoothing stands down
    var header = document.querySelector('.site-header.is-sticky');
    lenis = new window.Lenis({
      lerp: 0.11,
      anchors: { offset: header ? -(header.offsetHeight + 16) : -16 },
      // Boxes that scroll on their own, the mobile menu and open dialogs keep native scrolling.
      prevent: function (node) { return !!(node.closest && node.closest('dialog, .mobile-nav, .table-scroll, [data-lenis-prevent]')); }
    });
    window.siteLenis = lenis; // site.js scrolls through it (form links, “scroll to” buttons)
    lenis.on('scroll', ScrollTrigger.update);
    gsap.ticker.add(function (time) { lenis.raf(time * 1000); });
    gsap.ticker.lagSmoothing(0);
    // Pause while a dialog (enquiry form, popup) is open.
    var dialogs = $$('dialog');
    if (dialogs.length && 'MutationObserver' in window) {
      var sync = function () { if (document.querySelector('dialog[open]')) { lenis.stop(); } else { lenis.start(); } };
      var mo = new MutationObserver(sync);
      dialogs.forEach(function (d) { mo.observe(d, { attributes: true, attributeFilter: ['open'] }); });
    }
  }

  // --- header: a hairline and shadow once the page has scrolled ------------------------------
  var siteHeader = document.querySelector('.site-header');
  if (siteHeader) {
    ScrollTrigger.create({
      start: 24,
      end: 'max',
      onToggle: function (self) { siteHeader.classList.toggle('is-scrolled', self.isActive); }
    });
  }

  // --- hero ------------------------------------------------------------------------------
  $$('.block-hero .hero', main).forEach(function (hero, index) {
    var content = hero.querySelector('.hero-content');
    var items = content ? Array.prototype.slice.call(content.children).filter(function (el) { return !el.matches('[data-reveal]'); }) : [];
    var photo = hero.querySelector('.hero-media img, .hero-bg-image img');
    var form = hero.querySelector('.hero-form');
    var from = { autoAlpha: 0, y: 32 };
    var to = { autoAlpha: 1, y: 0, duration: 0.95, ease: ease, stagger: 0.09, clearProps: 'transform' };

    if (index === 0 && onScreen(hero)) {
      var tl = gsap.timeline({ delay: 0.05 });
      // The photo is the page's largest paint: it is never hidden, only settles from a slight zoom.
      if (photo) tl.fromTo(photo, { scale: 1.1 }, { scale: 1, duration: 1.8, ease: 'power2.out' }, 0);
      if (items.length) tl.fromTo(items, from, to, 0.1);
      if (form) tl.fromTo(form, { autoAlpha: 0, y: 40 }, { autoAlpha: 1, y: 0, duration: 1, ease: ease, clearProps: 'transform' }, 0.3);
    } else if (items.length) {
      gsap.set(items, from);
      ScrollTrigger.create({ trigger: hero, start: 'top 85%', once: true, onEnter: function () { gsap.to(items, to); } });
    }

    // The photo drifts down a little as the hero scrolls away.
    if (photo) {
      gsap.to(photo, {
        yPercent: 10,
        ease: 'none',
        scrollTrigger: { trigger: hero, start: 'top top', end: 'bottom top', scrub: true }
      });
    }
  });
  showAll(); // the hero's own tweens now hold its starting state

  // --- sections rise in as they arrive -------------------------------------------------------
  var single = [
    '.section-head', '.mfg-head', '.split-content', '.split-media', '.cta', '.form-block',
    '.mfg-jv', '.mfg-explorer-wrap', '.spotlight', '.accordion-list', '.logo-wall', '.table-scroll', '.prose'
  ].join(',');
  var grouped = [
    '.grid > *', '.mfg-grid > *', '.faq-list > *', '.steps > *', '.mfg-steps > *',
    '.mfg-milestones > *', '.post-grid > *'
  ].join(',');
  var pick = function (sel) {
    return $$(sel, main).filter(function (el) {
      return !el.closest('.block-hero') && !ownMotion(el) && !onScreen(el);
    });
  };
  var singles = pick(single);
  // A grid inside an element that is already animating moves with it.
  var groups = pick(grouped).filter(function (el) { return !singles.some(function (s) { return s !== el && s.contains(el); }); });

  // Opacity only, never visibility: a part that has not risen in yet is still in the Tab order
  // and read by screen readers. Tabbing into one shows it at once.
  if (singles.length) {
    gsap.set(singles, { opacity: 0, y: 40 });
    ScrollTrigger.batch(singles, {
      start: 'top 88%',
      once: true,
      onEnter: function (batch) { gsap.to(batch, { opacity: 1, y: 0, duration: 1, ease: ease, stagger: 0.1, overwrite: true, clearProps: 'transform' }); }
    });
  }
  if (groups.length) {
    gsap.set(groups, { opacity: 0, y: 48 });
    ScrollTrigger.batch(groups, {
      start: 'top 90%',
      once: true,
      interval: 0.12,
      onEnter: function (batch) { gsap.to(batch, { opacity: 1, y: 0, duration: 0.9, ease: ease, stagger: 0.08, overwrite: true, clearProps: 'transform' }); }
    });
  }
  var waiting = singles.concat(groups);
  if (waiting.length) {
    document.addEventListener('focusin', function (e) {
      var t = e.target;
      waiting.forEach(function (el) {
        if (el.contains(t) && parseFloat(getComputedStyle(el).opacity) < 1) {
          gsap.to(el, { opacity: 1, y: 0, duration: 0.25, overwrite: true, clearProps: 'transform' });
        }
      });
    });
    // A gallery filter brings photos up from further down, which have not risen in yet: show them all
    // (site.js gives them their own entrance), then measure again, as the page's height has changed.
    document.addEventListener('click', function (e) {
      var btn = e.target.closest('.mfg-filters button, .mfg-more button');
      if (!btn) return;
      var box = btn.closest('.mfg-gallery');
      var photos = waiting.filter(function (el) { return box && box.contains(el) && el.hasAttribute('data-group'); });
      if (photos.length) {
        gsap.killTweensOf(photos);
        gsap.set(photos, { opacity: 1, clearProps: 'transform,translate,rotate,scale' });
      }
      ScrollTrigger.refresh();
    });
  }

  // --- larger screens: photo drift, magnetic buttons ---------------------------------------
  var mm = gsap.matchMedia();
  mm.add('(min-width: 900px)', function () {
    $$('.image-card .ratio, .mfg-card .mfg-media, .split-media', main).forEach(function (frame) {
      var img = frame.querySelector('img');
      if (!img || frame.closest('.block-hero')) return;
      if (getComputedStyle(frame).overflow === 'visible') frame.style.overflow = 'hidden';
      gsap.fromTo(img, { yPercent: -5, scale: 1.12 }, {
        yPercent: 5,
        scale: 1.12,
        ease: 'none',
        scrollTrigger: { trigger: frame, start: 'top bottom', end: 'bottom top', scrub: true }
      });
    });
  });
  if (finePointer) {
    $$('.btn-lg').forEach(function (btn) {
      var xTo = gsap.quickTo(btn, 'x', { duration: 0.5, ease: 'power3' });
      var yTo = gsap.quickTo(btn, 'y', { duration: 0.5, ease: 'power3' });
      btn.addEventListener('pointermove', function (e) {
        var r = btn.getBoundingClientRect();
        xTo((e.clientX - (r.left + r.width / 2)) * 0.18);
        yTo((e.clientY - (r.top + r.height / 2)) * 0.28);
      });
      btn.addEventListener('pointerleave', function () { xTo(0); yTo(0); });
    });
  }

  // --- moving gradients: the glow behind dark and light panels drifts with the scroll ----------
  var glowHosts = $$('.block-hero .hero, .cms-section.preset-dark, .cta, .site-footer, .page-hero, .mfg-stats .mfg-grid', document);
  glowHosts.forEach(function (host) {
    gsap.fromTo(host, { '--sc-shift': '12%' }, {
      '--sc-shift': '-12%',
      ease: 'none',
      scrollTrigger: { trigger: host, start: 'top bottom', end: 'bottom top', scrub: 0.8 }
    });
  });
  // A soft light follows the pointer across dark panels, feature cards and gallery tiles.
  if (finePointer) {
    $$('.block-hero .hero:not(.hero-split):not(.hero-bg), .cms-section.preset-dark, .cta, .site-footer, .features .feature, .mfg-gallery-grid figure', document).forEach(function (panel) {
      var frame = 0;
      panel.addEventListener('pointermove', function (e) {
        if (frame) return;
        frame = requestAnimationFrame(function () {
          var r = panel.getBoundingClientRect();
          panel.style.setProperty('--mx', (e.clientX - r.left) + 'px');
          panel.style.setProperty('--my', (e.clientY - r.top) + 'px');
          frame = 0;
        });
      });
      panel.addEventListener('pointerenter', function () { panel.classList.add('is-lit'); });
      panel.addEventListener('pointerleave', function () { panel.classList.remove('is-lit'); });
    });
  }

  // Images and fonts change the page's height: measure again once they have loaded.
  window.addEventListener('load', function () { ScrollTrigger.refresh(); });
  if (document.fonts && document.fonts.ready) document.fonts.ready.then(function () { ScrollTrigger.refresh(); });
})();
