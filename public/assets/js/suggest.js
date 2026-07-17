/* Aide à la saisie du formulaire d'édition (§5.6).
   - <input data-suggest="<champ>"> : auto-complétion (valeurs déjà en base). data-suggest-sep="&"
     ou "," pour compléter le DERNIER terme d'un champ multi-valeurs.
   - <input data-suggest="tags" data-tags> : champ à « jetons » (chips) avec la même
     auto-complétion. L'input d'origine est conservé (masqué) et porte la valeur « a, b, c »
     soumise par le formulaire → dégradation gracieuse si le JS ne se charge pas.
   Zéro dépendance. */
(function () {
  'use strict';

  var JOIN = { '&': ' & ', ',': ', ' };

  function debounce(fn, ms) {
    var t;
    return function () {
      var ctx = this, args = arguments;
      clearTimeout(t);
      t = setTimeout(function () { fn.apply(ctx, args); }, ms);
    };
  }

  /* Moteur de liste de suggestions attaché à un <input> (entry).
     opts : { field, getQuery, onPick, anchor, onKey } */
  function dropdown(entry, opts) {
    var box = document.createElement('ul');
    box.className = 'suggest-box';
    box.setAttribute('role', 'listbox');
    box.hidden = true;
    opts.anchor.appendChild(box);

    var items = [], active = -1, ctrl = null;

    function hide() { box.hidden = true; box.innerHTML = ''; items = []; active = -1; }
    function setActive(i) {
      var lis = box.children;
      if (active >= 0 && lis[active]) lis[active].classList.remove('is-active');
      active = i;
      if (active >= 0 && lis[active]) lis[active].classList.add('is-active');
    }
    function render(list) {
      items = list;
      if (!list.length) { hide(); return; }
      box.innerHTML = '';
      list.forEach(function (v, i) {
        var li = document.createElement('li');
        li.className = 'suggest-item';
        li.setAttribute('role', 'option');
        li.textContent = v;
        li.addEventListener('mousedown', function (e) { e.preventDefault(); opts.onPick(v); hide(); });
        li.addEventListener('mouseenter', function () { setActive(i); });
        box.appendChild(li);
      });
      active = -1;
      box.hidden = false;
    }

    var run = debounce(function () {
      var q = opts.getQuery();
      if (q.length < 1) { hide(); return; }
      if (ctrl) ctrl.abort();
      ctrl = new AbortController();
      fetch('/api/suggest?field=' + encodeURIComponent(opts.field) + '&q=' + encodeURIComponent(q),
        { signal: ctrl.signal, headers: { 'Accept': 'application/json' } })
        .then(function (r) { return r.ok ? r.json() : []; })
        .then(function (list) { if (Array.isArray(list)) render(list); })
        .catch(function () { /* réseau/annulation ignoré */ });
    }, 150);

    entry.addEventListener('input', run);
    entry.addEventListener('keydown', function (e) {
      if (!box.hidden) {
        if (e.key === 'ArrowDown') { e.preventDefault(); setActive(Math.min(active + 1, items.length - 1)); return; }
        if (e.key === 'ArrowUp') { e.preventDefault(); setActive(Math.max(active - 1, 0)); return; }
        if (e.key === 'Enter' && active >= 0) { e.preventDefault(); opts.onPick(items[active]); hide(); return; }
        if (e.key === 'Escape') { hide(); return; }
      }
      if (opts.onKey) opts.onKey(e, hide);
    });
    entry.addEventListener('blur', function () { setTimeout(hide, 120); });
    entry.setAttribute('autocomplete', 'off');
  }

  /* Champ simple (mono ou multi-valeurs séparées) */
  function attachPlain(input) {
    var field = input.getAttribute('data-suggest');
    var sep = input.getAttribute('data-suggest-sep') || '';

    var wrap = document.createElement('span');
    wrap.className = 'suggest-wrap';
    input.parentNode.insertBefore(wrap, input);
    wrap.appendChild(input);

    function currentText() {
      if (!sep) return input.value.trim();
      var parts = input.value.split(sep);
      return parts[parts.length - 1].trim();
    }
    function pick(value) {
      if (!sep) {
        input.value = value;
      } else {
        var parts = input.value.split(sep).map(function (s) { return s.trim(); });
        parts[parts.length - 1] = value;
        input.value = parts.join(JOIN[sep] || sep);
      }
      input.focus();
    }

    dropdown(input, { field: field, getQuery: currentText, onPick: pick, anchor: wrap });
  }

  /* Champ à jetons (chips) */
  function attachTags(input) {
    var field = input.getAttribute('data-suggest') || 'tags';
    input.hidden = true; // reste dans le DOM pour porter la valeur soumise

    var wrap = document.createElement('span');
    wrap.className = 'suggest-wrap';
    input.parentNode.insertBefore(wrap, input.nextSibling);

    var widget = document.createElement('div');
    widget.className = 'taginput';
    wrap.appendChild(widget);

    var entry = document.createElement('input');
    entry.type = 'text';
    entry.className = 'taginput-entry';
    entry.setAttribute('aria-label', 'Ajouter un tag');

    var tags = [];
    input.value.split(',').forEach(function (t) { t = t.trim(); if (t) tags.push(t); });

    function sync() { input.value = tags.join(', '); }
    function removeAt(i) { tags.splice(i, 1); redraw(); entry.focus(); }
    function addTag(v) {
      v = v.trim();
      if (v === '') return;
      var exists = tags.some(function (t) { return t.toLowerCase() === v.toLowerCase(); });
      if (!exists) tags.push(v);
      entry.value = '';
      redraw();
    }
    function redraw() {
      var chips = widget.querySelectorAll('.taginput-chip');
      for (var i = 0; i < chips.length; i++) chips[i].remove();
      tags.forEach(function (t, i) {
        var chip = document.createElement('span');
        chip.className = 'taginput-chip';
        chip.appendChild(document.createTextNode(t));
        var b = document.createElement('button');
        b.type = 'button';
        b.setAttribute('aria-label', 'Retirer ' + t);
        b.textContent = '×';
        b.addEventListener('click', function () { removeAt(i); });
        chip.appendChild(b);
        widget.insertBefore(chip, entry);
      });
      sync();
    }

    widget.appendChild(entry);
    redraw();
    widget.addEventListener('mousedown', function (e) { if (e.target === widget) { e.preventDefault(); entry.focus(); } });

    dropdown(entry, {
      field: field,
      anchor: wrap,
      getQuery: function () { return entry.value.trim(); },
      onPick: function (v) { addTag(v); },
      onKey: function (e, hide) {
        if (e.key === ',' || e.key === 'Enter') {
          if (entry.value.trim() !== '') { e.preventDefault(); addTag(entry.value); hide(); }
        } else if (e.key === 'Backspace' && entry.value === '' && tags.length) {
          removeAt(tags.length - 1);
        }
      },
    });
  }

  function init() {
    var inputs = document.querySelectorAll('[data-suggest]');
    for (var i = 0; i < inputs.length; i++) {
      inputs[i].hasAttribute('data-tags') ? attachTags(inputs[i]) : attachPlain(inputs[i]);
    }
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
